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
    <oxd-table-filter :filter-title="$t('wfo.daily_report')">
      <oxd-form @submit-valid="onSearch" @reset="onReset">
        <oxd-form-row>
          <oxd-grid :cols="4" class="orangehrm-full-width-grid">
            <oxd-grid-item>
              <date-input
                v-model="filters.date"
                :label="$t('general.date')"
                :rules="rules.date"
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
              <oxd-input-field
                v-model="filters.status"
                type="select"
                :label="$t('general.status')"
                :options="statusOptions"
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
          {{ $t('wfo.daily_report') }}
        </oxd-text>
        <div v-if="searched" class="wfo-header-actions">
          <a
            :href="csvUrl"
            class="oxd-button oxd-button--medium oxd-button--ghost wfo-csv-link wfo-csv-daily"
          >
            {{ $t('wfo.download_csv') }}
          </a>
        </div>
      </div>
      <div class="wfo-daily-notes">
        <oxd-text tag="p" class="wfo-hint">
          {{ $t('wfo.results_update_nightly') }}
        </oxd-text>
        <oxd-text v-if="provisional" tag="p" class="wfo-provisional">
          {{ $t('wfo.provisional_not_final') }}
        </oxd-text>
      </div>
      <div class="wfo-segmented wfo-daily-tabs" role="group">
        <oxd-button
          class="wfo-tab-expected"
          type="button"
          :display-type="filters.tab === 'expected' ? 'secondary' : 'ghost'"
          :label="$t('wfo.expected')"
          @click="onTab('expected')"
        />
        <oxd-button
          class="wfo-tab-extra"
          type="button"
          :display-type="filters.tab === 'extra' ? 'secondary' : 'ghost'"
          :label="$t('wfo.present_not_expected')"
          @click="onTab('extra')"
        />
        <oxd-button
          class="wfo-tab-not-in"
          type="button"
          :display-type="filters.tab === 'not_in' ? 'secondary' : 'ghost'"
          :label="$t('wfo.expected_not_in')"
          @click="onTab('not_in')"
        />
      </div>
      <div v-if="totals" class="wfo-totals">
        <span class="wfo-total">
          {{ $t('wfo.expected') }} <b>{{ totals.expected }}</b>
        </span>
        <span class="wfo-total">
          {{ $t('wfo.status_attended') }} <b>{{ totals.attended }}</b>
        </span>
        <span class="wfo-total">
          {{ $t('wfo.status_excused') }} <b>{{ totals.excused }}</b>
        </span>
        <span class="wfo-total">
          {{ $t('wfo.missed') }} <b>{{ totals.missed }}</b>
        </span>
      </div>
      <table-header :total="total" :loading="isLoading"></table-header>
      <div class="orangehrm-container wfo-rule-table-wrap">
        <table v-if="rows.length" class="wfo-rule-table">
          <thead>
            <tr>
              <th>{{ $t('general.employee_id') }}</th>
              <th>{{ $t('general.employee_name') }}</th>
              <th>{{ $t('general.location') }}</th>
              <th>{{ $t('general.sub_unit') }}</th>
              <th>{{ $t('general.job_title') }}</th>
              <th>{{ $t('wfo.policy') }}</th>
              <th v-if="isExpectedTab">{{ $t('wfo.why_expected') }}</th>
              <th>{{ $t('general.status') }}</th>
              <th>{{ $t('wfo.first_device_punch') }}</th>
              <th>{{ $t('wfo.last_device_punch') }}</th>
              <th>{{ $t('wfo.correction') }}</th>
              <th v-if="isHr">{{ $t('general.actions') }}</th>
            </tr>
          </thead>
          <tbody>
            <tr
              v-for="item in rows"
              :key="item.empNumber"
              class="wfo-daily-row"
            >
              <td>{{ item.employeeId ?? '' }}</td>
              <td>{{ item.name }}</td>
              <td>{{ item.location }}</td>
              <td>{{ item.subunit }}</td>
              <td>{{ item.jobTitle }}</td>
              <td>{{ item.policy }}</td>
              <td v-if="isExpectedTab">{{ whyExpected(item) }}</td>
              <td>
                {{ statusLabel(item) }}
                <div v-if="item.statusReason" class="wfo-hint">
                  {{ $t(`wfo.day_reason_${item.statusReason.toLowerCase()}`) }}
                </div>
              </td>
              <td>{{ item.deviceIn ?? '' }}</td>
              <td>{{ item.deviceOut ?? '' }}</td>
              <td>
                <template v-if="item.correction">
                  {{
                    item.correction.present
                      ? $t('wfo.correction_present')
                      : $t('wfo.correction_absent')
                  }}: {{ item.correction.reason }}
                </template>
              </td>
              <td v-if="isHr">
                <oxd-button
                  class="wfo-correct"
                  display-type="text"
                  size="medium"
                  :label="$t('wfo.correct_day')"
                  @click="correcting = item"
                />
                <oxd-button
                  v-if="item.correction"
                  class="wfo-remove-correction"
                  display-type="text"
                  size="medium"
                  :label="$t('wfo.remove_correction')"
                  @click="onRemoveCorrection(item)"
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
    <correction-dialog
      v-if="correcting"
      :employee="correcting"
      :date="searched.date"
      @close="correcting = null"
      @saved="onCorrectionSaved"
    />
    <delete-confirmation ref="deleteDialog"></delete-confirmation>
  </div>
</template>

<script>
import {computed, ref} from 'vue';
import usePaginate from '@/core/util/composable/usePaginate';
import {APIService} from '@/core/util/services/api.service';
import DeleteConfirmationDialog from '@/core/components/dialogs/DeleteConfirmationDialog';
import {loadWfoLookups} from '@/orangehrmWfoPlugin/util/lookups';
import {wfoToday} from '@/orangehrmWfoPlugin/util/wfo';
import useWfoError from '@/orangehrmWfoPlugin/util/useWfoError';
import CorrectionDialog from '@/orangehrmWfoPlugin/components/CorrectionDialog';

// WfoDailyReportAPI::STATUSES
const STATUSES = [
  'ATTENDED',
  'ATTENDED_MANUAL',
  'EXCUSED',
  'EXCUSED_PENDING',
  'MISSED_OPEN',
  'MADE_UP',
  'VIOLATION',
  'NOT_EVALUATED',
  'EXTRA',
  'NOT_YET',
];

const defaultFilters = () => ({
  date: wfoToday(),
  tab: 'expected',
  location: null,
  subunit: null,
  jobTitle: null,
  policy: null,
  status: null,
});

// The API's query (and the CSV link's): empty filters left out, in a fixed order
const toQuery = (filters) => {
  const query = {
    date: filters.date,
    tab: filters.tab,
    locationId: filters.location?.id,
    subunitId: filters.subunit?.id,
    jobTitleId: filters.jobTitle?.id,
    policyId: filters.policy?.id,
    status: filters.status?.id,
  };
  Object.keys(query).forEach((key) => {
    if (query[key] === undefined || query[key] === null || query[key] === '') {
      delete query[key];
    }
  });
  return query;
};

/**
 * WFO › Daily Report for WFO HR and viewers (FR-6): one date's stored results with today's live overlay, in two
 * tabs, with totals, a CSV export under the same filters and, for WFO HR, corrections of a day
 */
export default {
  name: 'WfoDailyReport',
  components: {
    'correction-dialog': CorrectionDialog,
    'delete-confirmation': DeleteConfirmationDialog,
  },
  props: {
    // Only WFO HR can correct a day
    isHr: {
      type: Boolean,
      default: false,
    },
    // {id, label} of every policy, active or not (past days may be under an inactive one)
    policies: {
      type: Array,
      default: () => [],
    },
  },

  setup() {
    const filters = ref(defaultFilters());
    // The query of the last search, null until the first: the table, the corrections and the CSV link follow it
    const searched = ref(null);
    const http = new APIService(
      window.appGlobal.baseUrl,
      '/api/v2/wfo/reports/daily',
    );
    const correctionsHttp = new APIService(
      window.appGlobal.baseUrl,
      '/api/v2/wfo/corrections',
    );
    correctionsHttp.setIgnorePath('/wfo/corrections');
    const {handleError} = useWfoError();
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
      correctionsHttp,
      handleError,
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
    return {
      lookups: {locations: [], subunits: [], jobTitles: []},
      correcting: null,
      rules: {
        date: [(value) => !!value || this.$t('general.required')],
      },
    };
  },

  computed: {
    rows() {
      return this.items?.data ?? [];
    },
    totals() {
      return this.items?.meta?.totals ?? null;
    },
    provisional() {
      return this.items?.meta?.provisional === true;
    },
    isExpectedTab() {
      return this.searched?.tab !== 'extra';
    },
    statusOptions() {
      return STATUSES.map((id) => ({
        id,
        label: this.$t(`wfo.status_${id.toLowerCase()}`),
      }));
    },
    csvUrl() {
      const query = new URLSearchParams(this.searched).toString();
      return `${window.appGlobal.baseUrl}/wfo/export/daily.csv?${query}`;
    },
  },

  created() {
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
    statusLabel(item) {
      // FR-6.2: a miss where the employee only has web or bot punches
      if (
        item.webPunchOnly &&
        (item.status === 'MISSED_OPEN' || item.status === 'VIOLATION')
      ) {
        return this.$t('wfo.missed_web_punch_only');
      }
      return this.$t(`wfo.status_${item.status.toLowerCase()}`);
    },
    whyExpected(item) {
      return item.reason === 'NONE'
        ? ''
        : this.$t(`wfo.expected_${item.reason.toLowerCase()}`);
    },
    onSearch() {
      this.currentPage = 1;
      this.execQuery();
    },
    onTab(tab) {
      this.filters.tab = tab;
      this.onSearch();
    },
    onReset() {
      this.filters = defaultFilters();
      this.onSearch();
    },
    onCorrectionSaved() {
      this.correcting = null;
      this.execQuery();
    },
    onRemoveCorrection(item) {
      this.$refs.deleteDialog.showDialog().then((confirmation) => {
        if (confirmation !== 'ok') return;
        this.correctionsHttp
          .deleteAll({ids: [item.correction.id]})
          .then(() => {
            this.$toast.deleteSuccess();
            this.execQuery();
          })
          .catch((error) => {
            this.handleError(error);
          });
      });
    },
  },
};
</script>

<style src="./wfo.scss" lang="scss" scoped></style>
