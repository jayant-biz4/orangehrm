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

<!-- Fork patch (WFO) -->
<template>
  <div class="orangehrm-paper-container">
    <div class="orangehrm-header-container">
      <oxd-text tag="h6" class="orangehrm-main-title">
        {{ $t('wfo.office_days') }}
      </oxd-text>
    </div>
    <oxd-text v-if="!isLoading" tag="p" class="wfo-hint">
      {{ policyText }}
    </oxd-text>
    <div class="orangehrm-container">
      <oxd-card-table
        :headers="headers"
        :items="schedules"
        :clickable="false"
        :loading="isLoading"
        row-decorator="oxd-table-decorator-card"
      />
    </div>
    <oxd-divider />
    <oxd-form :loading="isSaving" @submit-valid="onSave">
      <oxd-form-row>
        <oxd-grid :cols="3" class="orangehrm-full-width-grid">
          <oxd-grid-item>
            <date-input
              v-model="schedule.effectiveFrom"
              :label="$t('wfo.effective_from')"
              :rules="rules.effectiveFrom"
              required
            />
          </oxd-grid-item>
        </oxd-grid>
      </oxd-form-row>
      <oxd-form-row>
        <div class="wfo-weekdays">
          <oxd-input-field
            v-for="day in weekdays"
            :key="day"
            v-model="schedule.days[day]"
            type="checkbox"
            :true-value="true"
            :false-value="false"
            :option-label="day"
          />
        </div>
        <oxd-text
          v-if="noWeekdayChosen"
          tag="p"
          class="oxd-input-field-error-message"
        >
          {{ $t('wfo.choose_weekdays') }}
        </oxd-text>
      </oxd-form-row>
      <oxd-form-actions>
        <required-text />
        <oxd-button
          class="orangehrm-left-space"
          display-type="secondary"
          :label="$t('wfo.set_office_days')"
          type="submit"
        />
      </oxd-form-actions>
    </oxd-form>
  </div>
</template>

<script>
import {APIService} from '@/core/util/services/api.service';
import {required, validDateFormat} from '@/core/util/validation/rules';
import useDateFormat from '@/core/util/composable/useDateFormat';
import useWfoDate from '@/orangehrmWfoPlugin/util/useWfoDate';
import useWfoError from '@/orangehrmWfoPlugin/util/useWfoError';
import {isMonday, WEEKDAYS, wfoToday} from '@/orangehrmWfoPlugin/util/wfo';

/**
 * One employee's fixed office weekdays (history, newest first, and add), with the policy they serve shown read-only
 */
export default {
  name: 'WfoEmployeeSchedule',
  props: {
    empNumber: {
      type: Number,
      required: true,
    },
  },

  setup(props) {
    const {userDateFormat} = useDateFormat();
    const {formatApiDate} = useWfoDate();
    const assignmentsHttp = new APIService(
      window.appGlobal.baseUrl,
      '/api/v2/wfo/assignments',
    );
    const http = new APIService(
      window.appGlobal.baseUrl,
      `/api/v2/wfo/employees/${props.empNumber}/schedules`,
    );
    http.setIgnorePath('/schedules');
    const {handleError} = useWfoError();
    return {userDateFormat, formatApiDate, assignmentsHttp, http, handleError};
  },

  data() {
    return {
      isLoading: false,
      isSaving: false,
      // The assignment in force today, else the next one: {policy, effectiveFrom} or null
      policyAssignment: null,
      schedules: [],
      weekdays: WEEKDAYS,
      schedule: {
        effectiveFrom: null,
        days: Object.fromEntries(WEEKDAYS.map((day) => [day, false])),
      },
      noWeekdayChosen: false,
      rules: {
        effectiveFrom: [
          required,
          validDateFormat(this.userDateFormat),
          (value) =>
            !value || isMonday(value) || this.$t('wfo.date_must_be_a_monday'),
        ],
      },
      headers: [
        {
          name: 'effectiveFrom',
          title: this.$t('wfo.effective_from'),
          style: {flex: 1},
        },
        {name: 'weekdays', title: this.$t('wfo.office_days'), style: {flex: 2}},
      ],
    };
  },

  computed: {
    policyText() {
      if (!this.policyAssignment) return this.$t('wfo.reason_no_policy');
      return this.$t('wfo.policy_from', {
        policy: this.policyAssignment.policy
          ? this.policyAssignment.policy.name
          : this.$t('wfo.exempt'),
        date: this.formatApiDate(this.policyAssignment.effectiveFrom),
      });
    },
  },

  watch: {
    'schedule.days': {
      deep: true,
      handler() {
        if (this.weekdays.some((day) => this.schedule.days[day])) {
          this.noWeekdayChosen = false;
        }
      },
    },
  },

  created() {
    this.load();
  },

  methods: {
    load() {
      this.isLoading = true;
      Promise.all([
        this.assignmentsHttp.getAll({empNumber: this.empNumber}),
        this.http.getAll(),
      ])
        .then(([assignments, schedules]) => {
          // Newest first: the first one started is in force; otherwise the earliest of those to come
          const today = wfoToday();
          const list = assignments.data.data;
          this.policyAssignment =
            list.find((item) => item.effectiveFrom <= today) ??
            list[list.length - 1] ??
            null;
          this.schedules = schedules.data.data.map((item) => ({
            effectiveFrom: this.formatApiDate(item.effectiveFrom),
            weekdays: item.weekdays.join(', '),
          }));
        })
        .finally(() => {
          this.isLoading = false;
        });
    },
    onSave() {
      const weekdays = this.weekdays.filter((day) => this.schedule.days[day]);
      this.noWeekdayChosen = weekdays.length === 0;
      if (this.noWeekdayChosen) return;
      this.isSaving = true;
      this.http
        .create({weekdays, effectiveFrom: this.schedule.effectiveFrom})
        .then(() => {
          this.$toast.saveSuccess();
          this.schedule.effectiveFrom = null;
          this.load();
        })
        .catch((error) => {
          this.handleError(error, {
            weekdays: this.$t('wfo.weekdays_not_allowed'),
            effectiveFrom: this.$t('wfo.schedule_date_not_allowed'),
          });
        })
        .finally(() => {
          this.isSaving = false;
        });
    },
  },
};
</script>

<style src="../pages/wfo.scss" lang="scss" scoped></style>
