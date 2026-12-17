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
  <oxd-dialog class="orangehrm-dialog-modal wfo-root" @update:show="onClose">
    <div class="orangehrm-modal-header">
      <oxd-text type="card-title">
        {{ $t('wfo.correct_day_of', {name: employee.name, date: date}) }}
      </oxd-text>
    </div>
    <oxd-divider />
    <oxd-form :loading="isSaving" @submit-valid="onSave">
      <oxd-form-row>
        <oxd-input-field
          v-model="form.presence"
          type="select"
          :label="$t('wfo.correction')"
          :options="presenceOptions"
          :rules="rules.required"
          required
        />
      </oxd-form-row>
      <oxd-form-row>
        <oxd-input-field
          v-model="form.reason"
          :label="$t('wfo.reason')"
          :rules="rules.reason"
          required
        />
      </oxd-form-row>
      <oxd-divider />
      <oxd-form-actions>
        <required-text />
        <oxd-button
          type="button"
          display-type="ghost"
          :label="$t('general.cancel')"
          @click="onClose"
        />
        <submit-button />
      </oxd-form-actions>
    </oxd-form>
  </oxd-dialog>
</template>

<script>
import {OxdDialog} from '@ohrm/oxd';
import {APIService} from '@/core/util/services/api.service';
import {
  required,
  shouldNotExceedCharLength,
} from '@/core/util/validation/rules';
import useWfoError from '@/orangehrmWfoPlugin/util/useWfoError';

/**
 * The HR correction of one employee's day (FR-6.5): in the office or not, with a reason. It replaces the
 * employee's earlier correction of the day.
 */
export default {
  name: 'WfoCorrectionDialog',
  components: {
    'oxd-dialog': OxdDialog,
  },
  props: {
    // A report row: {empNumber, name, ...}
    employee: {
      type: Object,
      required: true,
    },
    // yyyy-MM-dd
    date: {
      type: String,
      required: true,
    },
  },
  emits: ['close', 'saved'],

  setup() {
    const http = new APIService(
      window.appGlobal.baseUrl,
      '/api/v2/wfo/corrections',
    );
    // 422 (a future date) is explained here
    http.setIgnorePath('/wfo/corrections');
    const {handleError} = useWfoError();
    return {http, handleError};
  },

  data() {
    return {
      isSaving: false,
      form: {presence: null, reason: ''},
      presenceOptions: [
        {id: 'IN', label: this.$t('wfo.in_office')},
        {id: 'OUT', label: this.$t('wfo.not_in_office')},
      ],
      rules: {
        required: [required],
        reason: [required, shouldNotExceedCharLength(255)],
      },
    };
  },

  methods: {
    onSave() {
      this.isSaving = true;
      this.http
        .create({
          empNumber: this.employee.empNumber,
          date: this.date,
          present: this.form.presence.id === 'IN',
          reason: this.form.reason,
        })
        .then(() => {
          this.$toast.saveSuccess();
          this.$emit('saved');
        })
        .catch((error) => {
          this.handleError(error);
        })
        .finally(() => {
          this.isSaving = false;
        });
    },
    onClose() {
      this.$emit('close');
    },
  },
};
</script>
