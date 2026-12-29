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
  <div class="wfo-today-schedule">
    <div class="wfo-set-top">
      <oxd-text v-if="meta.date" tag="p" class="wfo-set-hint">
        {{ $t('wfo.today_schedule_hint', {date: dateText}) }}
      </oxd-text>
      <a
        class="wfo-today-download oxd-button oxd-button--medium oxd-button--ghost"
        :href="downloadUrl"
      >
        {{ $t('wfo.download_excel') }}
      </a>
    </div>
    <div class="orangehrm-paper-container">
      <oxd-grid :cols="4" class="orangehrm-full-width-grid">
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
          <wfo-employee-autocomplete
            v-model="filters.employee"
            :label="$t('general.employee_name')"
          />
        </oxd-grid-item>
      </oxd-grid>
    </div>
    <div class="orangehrm-paper-container">
      <div class="wfo-tiles wfo-today-counts">
        <div class="wfo-tile wfo-count-due">
          <div class="wfo-tile-count">{{ meta.dueInOffice }}</div>
          <div>{{ $t('wfo.due_in_office') }}</div>
        </div>
        <div class="wfo-tile wfo-count-makeup">
          <div class="wfo-tile-count">{{ meta.makeup }}</div>
          <div>{{ $t('wfo.makeup_days') }}</div>
        </div>
        <div class="wfo-tile wfo-count-client">
          <div class="wfo-tile-count">{{ meta.atClient }}</div>
          <div>{{ $t('wfo.at_client_site') }}</div>
        </div>
      </div>
      <oxd-text tag="p" class="wfo-hint">
        {{ $t('wfo.today_flex_note') }}
      </oxd-text>
      <div class="orangehrm-container wfo-rule-table-wrap">
        <table class="wfo-rule-table">
          <thead>
            <tr>
              <th>{{ $t('general.id') }}</th>
              <th>{{ $t('general.employee_name') }}</th>
              <th>{{ $t('general.job_title') }}</th>
              <th>{{ $t('general.location') }}</th>
              <th>{{ $t('general.sub_unit') }}</th>
              <th>{{ $t('wfo.why_today') }}</th>
              <th>{{ $t('wfo.office_days_this_week') }}</th>
            </tr>
          </thead>
          <tbody>
            <tr v-for="item in rows" :key="item.empNumber">
              <td>{{ item.employeeId ?? '' }}</td>
              <td>{{ item.name }}</td>
              <td>{{ item.jobTitle ?? '' }}</td>
              <td>{{ item.locations.join(', ') }}</td>
              <td>{{ item.subunit ?? '' }}</td>
              <td>{{ whyText(item) }}</td>
              <td>
                {{
                  item.why === 'POSTING'
                    ? $t('wfo.client_site')
                    : item.weekdays.join(', ')
                }}
              </td>
            </tr>
          </tbody>
        </table>
        <oxd-text
          v-if="!isLoading && !rows.length"
          tag="p"
          class="wfo-hint wfo-empty"
        >
          {{ $t('wfo.nobody_due_today') }}
        </oxd-text>
      </div>
      <oxd-text tag="p" class="wfo-hint wfo-today-footer">
        <template v-if="canViewDailyReport">
          {{ $t('wfo.today_footer_before') }}
          <a class="wfo-daily-report-link" :href="dailyReportUrl">{{
            $t('wfo.daily_report')
          }}</a
          >.
        </template>
        <template v-else>{{ $t('wfo.today_footer_always_today') }}</template>
      </oxd-text>
    </div>
  </div>
</template>

<script>
import {APIService} from '@/core/util/services/api.service';
import {loadWfoLookups} from '@/orangehrmWfoPlugin/util/lookups';
import {longDate} from '@/orangehrmWfoPlugin/util/scheduleView';
import useWfoError from '@/orangehrmWfoPlugin/util/useWfoError';
import {getErrorMessage} from '@/orangehrmWfoPlugin/util/wfo';
import WfoEmployeeAutocomplete from '@/orangehrmWfoPlugin/components/WfoEmployeeAutocomplete';

/**
 * Schedules › Today's Schedule: who is due in the office today (always today), with the reason and counts.
 */
export default {
  name: 'WfoTodayScheduleTab',
  components: {
    'wfo-employee-autocomplete': WfoEmployeeAutocomplete,
  },

  props: {
    // The Daily Report screen is for WFO HR and Viewer, not a Planner
    canViewDailyReport: {
      type: Boolean,
      default: false,
    },
  },

  setup() {
    const {showError} = useWfoError();
    const http = new APIService(
      window.appGlobal.baseUrl,
      '/api/v2/wfo/schedule-today',
    );
    // 400 and 422 are shown here, with the server's message
    http.setIgnorePath('/wfo/schedule-today');
    return {showError, http};
  },

  data() {
    return {
      lookups: {locations: [], subunits: [], jobTitles: []},
      filters: {location: null, subunit: null, jobTitle: null, employee: null},
      rows: [],
      meta: {date: null, dueInOffice: 0, makeup: 0, atClient: 0},
      isLoading: false,
      loadToken: 0,
    };
  },

  computed: {
    query() {
      const query = {
        locationId: this.filters.location?.id,
        subunitId: this.filters.subunit?.id,
        jobTitleId: this.filters.jobTitle?.id,
        empNumber: this.filters.employee?.id,
      };
      Object.keys(query).forEach((key) => {
        if (query[key] === undefined || query[key] === null) delete query[key];
      });
      return query;
    },
    dateText() {
      return this.meta.date ? longDate(this.meta.date) : '';
    },
    downloadUrl() {
      const search = new URLSearchParams(this.query).toString();
      return `${window.appGlobal.baseUrl}/wfo/export/today-schedule.xlsx${
        search ? `?${search}` : ''
      }`;
    },
    dailyReportUrl() {
      return `${window.appGlobal.baseUrl}/wfo/dailyReport`;
    },
  },

  watch: {
    filters: {
      deep: true,
      handler() {
        this.load();
      },
    },
  },

  created() {
    this.load();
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
    load() {
      const token = ++this.loadToken;
      this.isLoading = true;
      return this.http
        .getAll(this.query)
        .then(({data}) => {
          if (token !== this.loadToken) return;
          this.rows = data.data;
          this.meta = data.meta;
        })
        .catch((error) => {
          if (token !== this.loadToken) return;
          this.rows = [];
          this.showError(getErrorMessage(error));
        })
        .finally(() => {
          if (token === this.loadToken) this.isLoading = false;
        });
    },
    whyText(item) {
      switch (item.why) {
        case 'POSTING':
          return this.$t('wfo.why_client_posting', {client: item.clientName});
        case 'MAKEUP':
          return item.leavePending
            ? this.$t('wfo.why_makeup_leave_pending')
            : this.$t('wfo.legend_makeup_day');
        default:
          return item.leavePending || item.why === 'LEAVE_PENDING'
            ? this.$t('wfo.why_schedule_leave_pending')
            : this.$t('wfo.why_schedule');
      }
    },
  },
};
</script>

<style src="../pages/wfo.scss" lang="scss" scoped></style>
<style lang="scss" scoped>
.wfo-today-schedule {
  display: flex;
  flex-direction: column;
  gap: 1rem;
}
.wfo-set-top {
  display: flex;
  justify-content: space-between;
  align-items: center;
  flex-wrap: wrap;
  gap: 0.75rem;
}
.wfo-today-counts {
  grid-template-columns: repeat(3, minmax(0, 1fr));
}
.wfo-tile {
  cursor: default;
}
.wfo-today-footer {
  margin: 1rem 1.25rem 0;
}
</style>
