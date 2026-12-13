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
        <oxd-grid :cols="4" class="orangehrm-full-width-grid">
          <oxd-grid-item>
            <oxd-input-field
              v-model="filters.subunits"
              type="multiselect"
              :label="$t('general.sub_unit')"
              :options="lookups.subunits"
            />
          </oxd-grid-item>
          <oxd-grid-item>
            <oxd-input-field
              v-model="filters.jobTitles"
              type="multiselect"
              :label="$t('general.job_title')"
              :options="lookups.jobTitles"
            />
          </oxd-grid-item>
          <oxd-grid-item>
            <oxd-input-field
              v-model="filters.empStatuses"
              type="multiselect"
              :label="$t('general.employment_status')"
              :options="lookups.employmentStatuses"
            />
          </oxd-grid-item>
          <oxd-grid-item>
            <oxd-input-field
              v-model="filters.locations"
              type="multiselect"
              :label="$t('general.location')"
              :options="lookups.locations"
            />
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
        {{ $t('wfo.bulk_assigned_count', {count: result.assigned.length}) }}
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
import {APIService} from '@/core/util/services/api.service';
import {required, validDateFormat} from '@/core/util/validation/rules';
import useDateFormat from '@/core/util/composable/useDateFormat';
import {loadWfoLookups} from '@/orangehrmWfoPlugin/util/lookups';
import useWfoError from '@/orangehrmWfoPlugin/util/useWfoError';
import {EXEMPT, withExempt} from '@/orangehrmWfoPlugin/util/wfo';

/**
 * Assign a policy to every current employee matching the filters (no filter: all current employees)
 */
export default {
  name: 'WfoBulkAssign',
  components: {
    'confirmation-dialog': ConfirmationDialog,
  },
  props: {
    // {id, label} of the active policies
    policyOptions: {
      type: Array,
      default: () => [],
    },
  },
  emits: ['saved'],

  setup() {
    const {userDateFormat} = useDateFormat();
    const http = new APIService(
      window.appGlobal.baseUrl,
      '/api/v2/wfo/assignments',
    );
    http.setIgnorePath('/wfo/assignments');
    const employeesHttp = new APIService(
      window.appGlobal.baseUrl,
      '/api/v2/wfo/employees',
    );
    const {showError, handleError} = useWfoError();
    return {http, employeesHttp, userDateFormat, showError, handleError};
  },

  data() {
    return {
      isLoading: false,
      filters: {subunits: [], jobTitles: [], empStatuses: [], locations: []},
      lookups: {
        subunits: [],
        jobTitles: [],
        employmentStatuses: [],
        locations: [],
      },
      policy: null,
      effectiveFrom: null,
      confirmSubtitle: '',
      // {assigned: number, skipped: {empNumber, name, reason}[]} of the last run
      result: null,
      rules: {
        required: [required],
        effectiveFrom: [required, validDateFormat(this.userDateFormat)],
      },
      skippedHeaders: [
        {
          name: 'name',
          title: this.$t('general.name'),
          style: {flex: 2},
        },
        {name: 'reason', title: this.$t('wfo.reason'), style: {flex: 4}},
      ],
    };
  },

  computed: {
    assignOptions() {
      return withExempt(this.policyOptions, this.$t('wfo.exempt'));
    },
    // The filters as the assignments and employees APIs take them: lists of ids, empty lists left out
    apiFilters() {
      const lists = {
        subunitIds: this.filters.subunits,
        jobTitleIds: this.filters.jobTitles,
        empStatusIds: this.filters.empStatuses,
        locationIds: this.filters.locations,
      };
      const filters = {};
      Object.entries(lists).forEach(([key, selected]) => {
        if (selected.length > 0) filters[key] = selected.map((item) => item.id);
      });
      return filters;
    },
  },

  beforeMount() {
    loadWfoLookups().then((lookups) => {
      const options = (items) =>
        items.map((item) => ({id: item.id, label: item.name}));
      this.lookups = {
        subunits: lookups.subunits.map((item) => ({
          id: item.id,
          label: item.name,
          _indent: item.level + 1,
        })),
        jobTitles: options(lookups.jobTitles),
        employmentStatuses: options(lookups.employmentStatuses),
        locations: options(lookups.locations),
      };
    });
  },

  methods: {
    /**
     * How many current employees the filters match
     */
    countMatching() {
      return this.employeesHttp
        .getAll({
          limit: 1,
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
          this.$emit('saved');
        })
        .catch((error) => {
          this.handleError(error, {
            policyId: this.$t('wfo.policy_must_be_active'),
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
