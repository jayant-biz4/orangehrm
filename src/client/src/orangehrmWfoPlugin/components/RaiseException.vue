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
  <oxd-dialog
    class="orangehrm-dialog-modal wfo-root wfo-raise-dialog"
    @update:show="onClose"
  >
    <div class="orangehrm-modal-header">
      <oxd-text type="card-title">{{ $t('wfo.raise_on_behalf') }}</oxd-text>
    </div>
    <oxd-divider />
    <oxd-form :loading="isLoading">
      <oxd-form-row>
        <oxd-grid :cols="2" class="orangehrm-full-width-grid">
          <oxd-grid-item>
            <wfo-employee-autocomplete
              v-model="form.employee"
              :label="$t('general.employee_name')"
              required
            />
            <oxd-text v-if="errors.empNumber" tag="p" class="wfo-field-error">
              {{ errors.empNumber }}
            </oxd-text>
          </oxd-grid-item>
          <oxd-grid-item>
            <date-input
              v-model="form.date"
              :label="$t('general.date')"
              required
            />
            <oxd-text v-if="errors.date" tag="p" class="wfo-field-error">
              {{ errors.date }}
            </oxd-text>
          </oxd-grid-item>
          <oxd-grid-item>
            <oxd-input-field
              v-model="form.category"
              type="select"
              :label="$t('wfo.exception_category')"
              :options="categoryOptions"
              required
            />
            <oxd-text v-if="errors.category" tag="p" class="wfo-field-error">
              {{ errors.category }}
            </oxd-text>
          </oxd-grid-item>
          <oxd-grid-item>
            <date-input
              v-model="form.makeupDate"
              :label="$t('wfo.makeup_date')"
            />
            <oxd-text v-if="errors.makeupDate" tag="p" class="wfo-field-error">
              {{ errors.makeupDate }}
            </oxd-text>
          </oxd-grid-item>
        </oxd-grid>
      </oxd-form-row>
      <oxd-form-row>
        <oxd-input-field
          v-model="form.reason"
          type="textarea"
          :label="$t('wfo.reason')"
          required
        />
        <oxd-text v-if="errors.reason" tag="p" class="wfo-field-error">
          {{ errors.reason }}
        </oxd-text>
      </oxd-form-row>
      <oxd-form-row>
        <oxd-grid :cols="2" class="orangehrm-full-width-grid">
          <oxd-grid-item>
            <oxd-input-field
              v-model="form.decision"
              type="select"
              :label="$t('wfo.decision')"
              :options="decisionOptions"
            />
          </oxd-grid-item>
          <oxd-grid-item>
            <oxd-input-field
              v-model="form.comment"
              type="textarea"
              :label="$t('general.comment')"
            />
            <oxd-text v-if="errors.comment" tag="p" class="wfo-field-error">
              {{ errors.comment }}
            </oxd-text>
          </oxd-grid-item>
        </oxd-grid>
      </oxd-form-row>
      <oxd-text v-if="errors.other" tag="p" class="wfo-field-error">
        {{ errors.other }}
      </oxd-text>
      <oxd-divider />
      <oxd-form-actions>
        <oxd-button
          type="button"
          display-type="ghost"
          :label="$t('general.cancel')"
          @click="onClose"
        />
        <oxd-button
          class="wfo-raise-save orangehrm-left-space"
          display-type="secondary"
          :label="$t('general.save')"
          @click="onSave"
        />
      </oxd-form-actions>
    </oxd-form>
  </oxd-dialog>
</template>

<script>
import {OxdDialog} from '@ohrm/oxd';
import {APIService} from '@/core/util/services/api.service';
import WfoEmployeeAutocomplete from '@/orangehrmWfoPlugin/components/WfoEmployeeAutocomplete';
import {
  getErrorMessage,
  getErrorStatus,
  getInvalidParamKeys,
} from '@/orangehrmWfoPlugin/util/wfo';

const EXCEPTIONS_PATH = '/api/v2/wfo/exceptions';
const CATEGORIES = ['PERSONAL', 'ILLNESS', 'OFFICIAL', 'OTHER'];
const DECISIONS = ['APPROVED_MAKEUP', 'APPROVED_WAIVED', 'REJECTED'];
const FIELDS = [
  'empNumber',
  'date',
  'category',
  'reason',
  'makeupDate',
  'comment',
];

/**
 * WFO HR raises an exception on behalf of an employee (FR-7.7) and may decide it in the same request
 */
export default {
  name: 'WfoRaiseException',
  components: {
    'oxd-dialog': OxdDialog,
    'wfo-employee-autocomplete': WfoEmployeeAutocomplete,
  },
  emits: ['close', 'saved'],

  setup() {
    const http = new APIService(window.appGlobal.baseUrl, EXCEPTIONS_PATH);
    http.setIgnorePath(EXCEPTIONS_PATH);
    return {http};
  },

  data() {
    return {
      isLoading: false,
      form: {
        employee: null,
        date: null,
        category: null,
        reason: '',
        makeupDate: null,
        decision: null,
        comment: '',
      },
      errors: {},
    };
  },

  computed: {
    categoryOptions() {
      return CATEGORIES.map((id) => ({
        id,
        label: this.$t(`wfo.exception_category_${id.toLowerCase()}`),
      }));
    },
    decisionOptions() {
      return DECISIONS.map((id) => ({
        id,
        label: this.$t(`wfo.exception_status_${id.toLowerCase()}`),
      }));
    },
  },

  methods: {
    onSave() {
      const {form} = this;
      const required = this.$t('general.required');
      const errors = {};
      if (!form.employee?.id) errors.empNumber = required;
      if (!form.date) errors.date = required;
      if (!form.category) errors.category = required;
      if (!form.reason.trim()) errors.reason = required;
      this.errors = errors;
      if (Object.keys(errors).length) return;

      this.isLoading = true;
      this.http
        .create({
          empNumber: form.employee.id,
          date: form.date,
          category: form.category.id,
          reason: form.reason,
          makeupDate: form.makeupDate || null,
          decision: form.decision?.id ?? null,
          comment: form.comment.trim() || null,
        })
        .then(() => {
          this.$toast.saveSuccess();
          this.$emit('saved');
        })
        .catch((error) => {
          // Other statuses are toasted by the API service
          if (getErrorStatus(error) !== 422) return;
          const key =
            getInvalidParamKeys(error).find((name) => FIELDS.includes(name)) ??
            'other';
          this.errors = {
            [key]: getErrorMessage(error) ?? this.$t('general.invalid'),
          };
        })
        .finally(() => {
          this.isLoading = false;
        });
    },
    onClose() {
      this.$emit('close');
    },
  },
};
</script>

<style src="../pages/wfo.scss" lang="scss" scoped></style>
