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
        {{ $t('wfo.bulk_assign') }}
      </oxd-text>
    </div>
    <oxd-text tag="p" class="wfo-hint">
      {{ $t('wfo.bulk_assign_hint') }}
    </oxd-text>
    <oxd-form :loading="isLoading" @submit-valid="onSubmit">
      <oxd-form-row>
        <oxd-grid :cols="3" class="orangehrm-full-width-grid">
          <oxd-grid-item>
            <subunit-dropdown v-model="filters.subunit" />
          </oxd-grid-item>
          <oxd-grid-item>
            <jobtitle-dropdown v-model="filters.jobTitle" />
          </oxd-grid-item>
          <oxd-grid-item>
            <employment-status-dropdown v-model="filters.empStatus" />
          </oxd-grid-item>
        </oxd-grid>
      </oxd-form-row>
      <oxd-form-row>
        <oxd-grid :cols="3" class="orangehrm-full-width-grid">
          <oxd-grid-item>
            <oxd-input-field
              v-model="policy"
              type="select"
              :label="$t('wfo.policy')"
              :options="assignOptions"
              :rules="rules.required"
              required
            />
          </oxd-grid-item>
          <oxd-grid-item>
            <date-input
              v-model="effectiveFrom"
              :label="$t('wfo.effective_from')"
              :rules="rules.effectiveFrom"
              required
            />
          </oxd-grid-item>
        </oxd-grid>
      </oxd-form-row>
      <oxd-form-actions>
        <required-text />
        <oxd-button
          class="orangehrm-left-space"
          display-type="secondary"
          :label="$t('wfo.assign_policy')"
          type="submit"
        />
      </oxd-form-actions>
    </oxd-form>
    <template v-if="result">
      <oxd-divider />
      <oxd-text tag="p">
        {{ $t('wfo.bulk_assigned_count', {count: result.assigned}) }}
      </oxd-text>
      <template v-if="result.skipped.length > 0">
        <oxd-text tag="p" class="wfo-skipped">
          {{ $t('wfo.bulk_skipped_count', {count: result.skipped.length}) }}
        </oxd-text>
        <div class="orangehrm-container">
          <oxd-card-table
            :headers="skippedHeaders"
            :items="result.skipped"
            :clickable="false"
            row-decorator="oxd-table-decorator-card"
          />
        </div>
      </template>
    </template>
    <confirmation-dialog
      ref="confirmDialog"
      :title="$t('wfo.bulk_assign')"
      :subtitle="confirmSubtitle"
      :cancel-label="$t('general.cancel')"
      :confirm-label="$t('wfo.assign_policy')"
      confirm-button-type="secondary"
    ></confirmation-dialog>
  </div>
</template>

<script>
import ConfirmationDialog from '@/core/components/dialogs/ConfirmationDialog';
import EmploymentStatusDropdown from '@/orangehrmPimPlugin/components/EmploymentStatusDropdown';
import JobtitleDropdown from '@/orangehrmPimPlugin/components/JobtitleDropdown';
import SubunitDropdown from '@/orangehrmPimPlugin/components/SubunitDropdown';
import {APIService} from '@/core/util/services/api.service';
import {required, validDateFormat} from '@/core/util/validation/rules';
import useDateFormat from '@/core/util/composable/useDateFormat';
import {
  getErrorStatus,
  getInvalidParamKeys,
} from '@/orangehrmWfoPlugin/util/wfo';

const EXEMPT = 0;

/**
 * Assign a policy to every current employee matching the filters (no filter: all current employees)
 */
export default {
  name: 'WfoBulkAssign',
  components: {
    'confirmation-dialog': ConfirmationDialog,
    'subunit-dropdown': SubunitDropdown,
    'jobtitle-dropdown': JobtitleDropdown,
    'employment-status-dropdown': EmploymentStatusDropdown,
  },
  props: {
    // {id, label} of the active policies
    policyOptions: {
      type: Array,
      default: () => [],
    },
  },

  setup() {
    const {userDateFormat} = useDateFormat();
    const http = new APIService(
      window.appGlobal.baseUrl,
      '/api/v2/wfo/assignments',
    );
    http.setIgnorePath('/wfo/assignments');
    const employeesHttp = new APIService(
      window.appGlobal.baseUrl,
      '/api/v2/pim/employees',
    );
    return {http, employeesHttp, userDateFormat};
  },

  data() {
    return {
      isLoading: false,
      filters: {subunit: null, jobTitle: null, empStatus: null},
      policy: null,
      effectiveFrom: null,
      confirmSubtitle: '',
      // {assigned: number, skipped: {empNumber, reason}[]} of the last run
      result: null,
      rules: {
        required: [required],
        effectiveFrom: [required, validDateFormat(this.userDateFormat)],
      },
      skippedHeaders: [
        {
          name: 'empNumber',
          title: this.$t('wfo.employee_number'),
          style: {flex: 1},
        },
        {name: 'reason', title: this.$t('wfo.reason'), style: {flex: 4}},
      ],
    };
  },

  computed: {
    assignOptions() {
      return [
        {id: EXEMPT, label: this.$t('wfo.exempt')},
        ...this.policyOptions,
      ];
    },
    // The filters as the assignments API takes them
    apiFilters() {
      const filters = {};
      if (this.filters.subunit) filters.subunitId = this.filters.subunit.id;
      if (this.filters.jobTitle) filters.jobTitleId = this.filters.jobTitle.id;
      if (this.filters.empStatus) {
        filters.empStatusId = this.filters.empStatus.id;
      }
      return filters;
    },
  },

  methods: {
    /**
     * How many current employees the filters match
     */
    countMatching() {
      return this.employeesHttp
        .getAll({
          limit: 1,
          includeEmployees: 'onlyCurrent',
          ...this.apiFilters,
        })
        .then(({data}) => data.meta.total);
    },
    async onSubmit() {
      this.result = null;
      this.isLoading = true;
      let count;
      try {
        count = await this.countMatching();
      } finally {
        this.isLoading = false;
      }
      this.confirmSubtitle = this.$t('wfo.bulk_assign_confirm', {count});
      const confirmation = await this.$refs.confirmDialog.showDialog();
      if (confirmation !== 'ok') return;

      this.isLoading = true;
      this.http
        .create({
          filters: this.apiFilters,
          policyId: this.policy.id === EXEMPT ? null : this.policy.id,
          effectiveFrom: this.effectiveFrom,
        })
        .then(({data}) => {
          this.result = data.data;
        })
        .catch((error) => {
          if (getErrorStatus(error) !== 422) return;
          const keys = getInvalidParamKeys(error);
          this.$toast.error({
            title: this.$t('general.error'),
            message: this.$t(
              keys.includes('policyId')
                ? 'wfo.policy_must_be_active'
                : 'general.unexpected_error',
            ),
          });
        })
        .finally(() => {
          this.isLoading = false;
        });
    },
  },
};
</script>

<style src="../pages/wfo.scss" lang="scss" scoped></style>
