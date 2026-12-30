<!--
/**
 * OrangeHRM is a comprehensive Human Resource Management (HRM) System that captures
 * all the essential functionalities required for any enterprise.
 * Copyright (C) 2006 OrangeHRM Inc., http://www.orangehrm.com
 *
 * OrangeHRM is free software: you can redistribute it and/or modify it under the terms of
 * the GNU General Public License as published by the Free Software Foundation, either
 * version 3 of the License, or (at your option) any later version.
 *
 * OrangeHRM is distributed in the hope that it will be useful, but WITHOUT ANY WARRANTY;
 * without even the implied warranty of MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.
 * See the GNU General Public License for more details.
 *
 * You should have received a copy of the GNU General Public License along with OrangeHRM.
 * If not, see <https://www.gnu.org/licenses/>.
 */
 -->

<!-- Fork patch (leave policy), see docs/fork-leave-policy.md -->
<template>
  <div class="orangehrm-background-container">
    <div class="orangehrm-card-container">
      <oxd-text tag="h6" class="orangehrm-main-title">
        {{
          optionalHolidayId
            ? $t('leave.edit_optional_holiday')
            : $t('leave.add_optional_holiday')
        }}
      </oxd-text>

      <oxd-divider />

      <oxd-form :loading="isLoading" @submit-valid="onSave">
        <oxd-form-row>
          <oxd-grid :cols="3" class="orangehrm-full-width-grid">
            <oxd-grid-item>
              <oxd-input-field
                v-model="optionalHoliday.name"
                :label="$t('general.name')"
                :rules="rules.name"
                required
              />
            </oxd-grid-item>
            <oxd-grid-item>
              <date-input
                v-model="optionalHoliday.date"
                :label="$t('general.date')"
                :rules="rules.date"
                :years="yearArray"
                required
              />
            </oxd-grid-item>
            <oxd-grid-item>
              <oxd-input-field
                v-model="optionalHoliday.locations"
                type="multiselect"
                :label="$t('general.location')"
                :options="locations"
              />
              <oxd-text tag="p" class="orangehrm-location-hint">
                {{ $t('leave.locations_hint') }}
              </oxd-text>
            </oxd-grid-item>
          </oxd-grid>
        </oxd-form-row>

        <oxd-divider />

        <oxd-form-actions>
          <required-text />
          <oxd-button
            type="button"
            display-type="ghost"
            :label="$t('general.cancel')"
            @click="onCancel"
          />
          <submit-button />
        </oxd-form-actions>
      </oxd-form>
    </div>
  </div>
</template>

<script>
import {navigate} from '@ohrm/core/util/helper/navigation';
import {APIService} from '@ohrm/core/util/services/api.service';
import {
  required,
  shouldNotExceedCharLength,
  validDateFormat,
} from '@ohrm/core/util/validation/rules';
import {promiseDebounce} from '@ohrm/oxd';
import {
  buildSavePayload,
  clashMessage,
  findOptionalClash,
} from '../../../util/holidayGroups';
import {yearRange} from '@/core/util/helper/year-range';
import useDateFormat from '@/core/util/composable/useDateFormat';

export default {
  props: {
    optionalHolidayId: {
      type: Number,
      default: null,
    },
    locations: {
      type: Array,
      default: () => [],
    },
  },

  setup() {
    const http = new APIService(
      window.appGlobal.baseUrl,
      '/api/v2/leave/optional-holidays',
    );
    const {userDateFormat} = useDateFormat();

    return {
      http,
      userDateFormat,
    };
  },

  data() {
    return {
      yearArray: [...yearRange(201)],
      isLoading: false,
      optionalHoliday: {
        name: '',
        date: '',
        locations: [],
        ids: [],
      },
      rules: {
        name: [required, shouldNotExceedCharLength(200)],
        date: [
          required,
          validDateFormat(this.userDateFormat),
          promiseDebounce(this.validateDate, 500),
        ],
      },
    };
  },

  watch: {
    'optionalHoliday.locations'() {
      if (!this.isLoading) this.revalidateDate();
    },
  },

  created() {
    if (!this.optionalHolidayId) return;
    this.isLoading = true;
    this.http
      .get(this.optionalHolidayId)
      .then((response) => {
        const {data} = response.data;
        this.optionalHoliday.name = data.name;
        this.optionalHoliday.date = data.date;
        this.optionalHoliday.ids = data.ids;
        this.optionalHoliday.locations = data.locations.map(
          (l) =>
            this.locations.find((o) => o.id === l.id) ?? {
              id: l.id,
              label: l.name,
            },
        );
      })
      .finally(() => {
        this.isLoading = false;
      });
  },

  methods: {
    // Same rule as the server (OptionalHolidayService::validateOptionalHoliday)
    validateDate(date) {
      return new Promise((resolve) => {
        this.http
          .getAll({fromDate: date, toDate: date, limit: 0, grouped: true})
          .then(({data}) => {
            const clash = findOptionalClash(
              data.data,
              this.optionalHoliday.locations.map((l) => ({
                id: l.id,
                name: l.label,
              })),
              this.optionalHoliday.ids,
            );
            resolve(
              clash
                ? clashMessage('clash', clash.location, this.$t, true)
                : true,
            );
          })
          .catch(() => resolve(true));
      });
    },
    revalidateDate() {
      const date = this.optionalHoliday.date;
      if (!date) return;
      // Field validation only runs when its value changes
      this.optionalHoliday.date = '';
      this.$nextTick(() => {
        this.optionalHoliday.date = date;
      });
    },
    onSave() {
      this.isLoading = true;
      const payload = buildSavePayload(
        {name: this.optionalHoliday.name, date: this.optionalHoliday.date},
        this.optionalHoliday.locations,
        this.optionalHolidayId ? this.optionalHoliday.ids : undefined,
      );
      const request = this.optionalHolidayId
        ? this.http.update(this.optionalHolidayId, payload)
        : this.http.create(payload);
      request
        .then(() => {
          return this.optionalHolidayId
            ? this.$toast.updateSuccess()
            : this.$toast.saveSuccess();
        })
        .then(() => {
          this.onCancel();
        })
        .catch(() => {
          this.isLoading = false;
        });
    },
    onCancel() {
      navigate('/leave/viewOptionalHolidays');
    },
  },
};
</script>

<style src="../holiday/holiday.scss" lang="scss" scoped></style>
