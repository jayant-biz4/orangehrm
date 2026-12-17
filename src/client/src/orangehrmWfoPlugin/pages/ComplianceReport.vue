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
  <div class="orangehrm-background-container wfo-root">
    <oxd-table-filter :filter-title="$t('wfo.compliance_report')">
      <oxd-form @submit-valid="onSearch" @reset="onReset">
        <oxd-form-row>
          <oxd-grid :cols="4" class="orangehrm-full-width-grid">
            <oxd-grid-item>
              <date-input
                v-model="filters.fromDate"
                :label="$t('general.from_date')"
                :rules="rules.fromDate"
                required
              />
            </oxd-grid-item>
            <oxd-grid-item>
              <date-input
                v-model="filters.toDate"
                :label="$t('general.to_date')"
                :rules="rules.toDate"
                required
              />
            </oxd-grid-item>
            <oxd-grid-item>
              <oxd-input-field
                v-model="filters.location"
                type="select"
                :label="$t('general.location')"
                :options="lookups.locations"
              />
            </oxd-grid-item>
            <oxd-grid-item>
              <oxd-input-field
                v-model="filters.subunit"
                type="select"
                :label="$t('general.sub_unit')"
                :options="lookups.subunits"
              />
            </oxd-grid-item>
            <oxd-grid-item>
              <oxd-input-field
                v-model="filters.jobTitle"
                type="select"
                :label="$t('general.job_title')"
                :options="lookups.jobTitles"
              />
            </oxd-grid-item>
            <oxd-grid-item>
              <oxd-input-field
                v-model="filters.policy"
                type="select"
                :label="$t('wfo.policy')"
                :options="policies"
              />
            </oxd-grid-item>
            <oxd-grid-item>
              <wfo-employee-autocomplete
                v-model="filters.employee"
                :label="$t('general.employee_name')"
              />
            </oxd-grid-item>
          </oxd-grid>
        </oxd-form-row>
        <oxd-form-row>
          <oxd-grid :cols="4" class="orangehrm-full-width-grid">
            <oxd-grid-item>
              <oxd-input-field
                v-model="filters.includePastEmployees"
                type="checkbox"
                :option-label="$t('leave.include_past_employees')"
              />
            </oxd-grid-item>
            <oxd-grid-item>
              <oxd-input-field
                v-model="filters.onlyWithViolations"
                type="checkbox"
                :option-label="$t('wfo.only_with_violations')"
              />
            </oxd-grid-item>
          </oxd-grid>
        </oxd-form-row>
        <oxd-divider />
        <oxd-form-actions>
          <oxd-button
            display-type="ghost"
            :label="$t('general.reset')"
            type="reset"
          />
          <oxd-button
            class="orangehrm-left-space"
            display-type="secondary"
            :label="$t('general.search')"
            type="submit"
          />
        </oxd-form-actions>
      </oxd-form>
    </oxd-table-filter>
    <br />
    <div class="orangehrm-paper-container">
      <div class="orangehrm-header-container">
        <oxd-text tag="h6" class="orangehrm-main-title">
          {{ $t('wfo.compliance_report') }}
        </oxd-text>
        <div v-if="searched" class="wfo-header-actions">
          <a
            :href="csvUrl('compliance')"
            class="oxd-button oxd-button--medium oxd-button--ghost wfo-csv-link wfo-csv-summary"
          >
            {{ $t('wfo.summary_csv') }}
          </a>
          <a
            :href="csvUrl('compliance-days')"
            class="oxd-button oxd-button--medium oxd-button--ghost wfo-csv-link wfo-csv-days"
          >
            {{ $t('wfo.day_by_day_csv') }}
          </a>
        </div>
      </div>
      <table-header :total="total" :loading="isLoading"></table-header>
      <div class="orangehrm-container wfo-rule-table-wrap">
        <table v-if="rows.length" class="wfo-rule-table">
          <thead>
            <tr>
              <th>{{ $t('general.employee_id') }}</th>
              <th>{{ $t('general.employee_name') }}</th>
              <th>{{ $t('wfo.policy') }}</th>
              <th>{{ $t('general.required') }}</th>
              <th>{{ $t('wfo.status_attended') }}</th>
              <th>{{ $t('wfo.status_excused') }}</th>
              <th>{{ $t('wfo.status_made_up') }}</th>
              <th>{{ $t('wfo.compliance_open') }}</th>
              <th>{{ $t('wfo.violations') }}</th>
              <th>{{ $t('wfo.missed_without_approval') }}</th>
              <th>{{ $t('wfo.compliance_pct') }}</th>
              <th>{{ $t('general.actions') }}</th>
            </tr>
          </thead>
          <tbody>
            <tr
              v-for="item in rows"
              :key="item.empNumber"
              class="wfo-compliance-row"
            >
              <td>{{ item.employeeId ?? '' }}</td>
              <td>
                {{ item.name }}
                {{ item.terminationId ? $t('general.past_employee') : '' }}
              </td>
              <td>{{ item.policy }}</td>
              <td>{{ item.required }}</td>
              <td>{{ item.attended }}</td>
              <td>{{ item.excused }}</td>
              <td>{{ item.madeUp }}</td>
              <td>{{ item.open }}</td>
              <td>{{ item.violations }}</td>
              <td>{{ item.missedWithoutApproval }}</td>
              <td>{{ formatCompliance(item.compliance) }}</td>
              <td>
                <oxd-button
                  class="wfo-days"
                  display-type="text"
                  size="medium"
                  :label="$t('general.view')"
                  @click="selected = item"
                />
              </td>
            </tr>
          </tbody>
        </table>
      </div>
      <div class="orangehrm-bottom-container">
        <oxd-pagination
          v-if="showPaginator"
          v-model:current="currentPage"
          :length="pages"
        />
      </div>
    </div>
    <compliance-days
      v-if="selected"
      :employee="selected"
      :filters="daysFilters"
      @close="selected = null"
    />
  </div>
</template>

<script>
import {computed, ref} from 'vue';
import usePaginate from '@/core/util/composable/usePaginate';
import {APIService} from '@/core/util/services/api.service';
import {loadWfoLookups} from '@/orangehrmWfoPlugin/util/lookups';
import {wfoToday} from '@/orangehrmWfoPlugin/util/wfo';
import ComplianceDays from '@/orangehrmWfoPlugin/components/ComplianceDays';
import WfoEmployeeAutocomplete from '@/orangehrmWfoPlugin/components/WfoEmployeeAutocomplete';

// The filters the drill-down API takes (WfoComplianceFilterParamsTrait); the employee is in its path
const DAYS_FILTER_KEYS = [
  'fromDate',
  'toDate',
  'locationId',
  'subunitId',
  'jobTitleId',
  'policyId',
];
// WfoComplianceReportAPI::MAX_RANGE_DAYS, both ends included
const MAX_RANGE_DAYS = 366;
const DAY_MS = 24 * 60 * 60 * 1000;

const defaultFilters = () => ({
  fromDate: `${wfoToday().slice(0, 8)}01`,
  toDate: wfoToday(),
  location: null,
  subunit: null,
  jobTitle: null,
  policy: null,
  employee: null,
  includePastEmployees: false,
  onlyWithViolations: false,
});

// The API's query (and the CSV links'): empty filters left out, in a fixed order
const toQuery = (filters) => {
  const query = {
    fromDate: filters.fromDate,
    toDate: filters.toDate,
    locationId: filters.location?.id,
    subunitId: filters.subunit?.id,
    jobTitleId: filters.jobTitle?.id,
    policyId: filters.policy?.id,
    empNumber: filters.employee?.id,
    includePastEmployees: filters.includePastEmployees || undefined,
    onlyWithViolations: filters.onlyWithViolations || undefined,
  };
  Object.keys(query).forEach((key) => {
    if (query[key] === undefined || query[key] === null || query[key] === '') {
      delete query[key];
    }
  });
  return query;
};

/**
 * WFO › Compliance Report for WFO HR and viewers (FR-9.1–9.6): one row per employee over a date range, from the
 * stored day results, with a drill-down to the employee's days and CSV exports under the same filters
 */
export default {
  name: 'WfoComplianceReport',
  components: {
    'compliance-days': ComplianceDays,
    'wfo-employee-autocomplete': WfoEmployeeAutocomplete,
  },
  props: {
    // {id, label} of every policy, active or not (past days may be under an inactive one)
    policies: {
      type: Array,
      default: () => [],
    },
  },

  setup() {
    const filters = ref(defaultFilters());
    // The query of the last search, null until the first: the table, its drill-down and the CSV links follow it
    const searched = ref(null);
    const http = new APIService(
      window.appGlobal.baseUrl,
      '/api/v2/wfo/reports/compliance',
    );
    const {
      showPaginator,
      currentPage,
      total,
      pages,
      response,
      isLoading,
      execQuery: runQuery,
    } = usePaginate(http, {
      query: computed(() => searched.value ?? {}),
      prefetch: false,
    });
    const execQuery = () => {
      searched.value = toQuery(filters.value);
      return runQuery();
    };

    return {
      filters,
      searched,
      showPaginator,
      currentPage,
      total,
      pages,
      isLoading,
      execQuery,
      items: response,
    };
  },

  data() {
    const required = (value) => !!value || this.$t('general.required');
    return {
      lookups: {locations: [], subunits: [], jobTitles: []},
      selected: null,
      rules: {
        fromDate: [required],
        toDate: [
          required,
          (value) =>
            !value ||
            !this.filters.fromDate ||
            value >= this.filters.fromDate ||
            this.$t('general.to_date_should_be_after_from_date'),
          (value) =>
            !value ||
            !this.filters.fromDate ||
            (Date.parse(value) - Date.parse(this.filters.fromDate)) / DAY_MS +
              1 <=
              MAX_RANGE_DAYS ||
            this.$t('wfo.date_range_too_long'),
        ],
      },
    };
  },

  computed: {
    rows() {
      return this.items?.data ?? [];
    },
    daysFilters() {
      const filters = {};
      DAYS_FILTER_KEYS.filter((key) => key in this.searched).forEach((key) => {
        filters[key] = this.searched[key];
      });
      return filters;
    },
  },

  created() {
    // The first search: this month to date
    this.execQuery();
    loadWfoLookups().then(({locations, subunits, jobTitles}) => {
      const options = (list) => list.map(({id, name}) => ({id, label: name}));
      this.lookups = {
        locations: options(locations),
        subunits: options(subunits),
        jobTitles: options(jobTitles),
      };
    });
  },

  methods: {
    formatCompliance(compliance) {
      return compliance === null ? '–' : `${compliance}%`;
    },
    csvUrl(report) {
      const query = new URLSearchParams(this.searched).toString();
      return `${window.appGlobal.baseUrl}/wfo/export/${report}.csv?${query}`;
    },
    onSearch() {
      this.currentPage = 1;
      this.execQuery();
    },
    onReset() {
      this.filters = defaultFilters();
      this.onSearch();
    },
  },
};
</script>

<style src="./wfo.scss" lang="scss" scoped></style>
