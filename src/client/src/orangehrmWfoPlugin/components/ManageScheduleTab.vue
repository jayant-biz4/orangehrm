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
  <div class="wfo-manage-schedule">
    <div class="wfo-set-top">
      <oxd-text tag="p" class="wfo-set-hint">
        {{ $t('wfo.set_schedule_hint') }}
      </oxd-text>
      <a
        class="wfo-download-current oxd-button oxd-button--medium oxd-button--ghost"
        :href="downloadUrl"
      >
        {{ $t('wfo.download_excel') }}
      </a>
    </div>
    <div class="orangehrm-paper-container">
      <oxd-grid :cols="5" class="orangehrm-full-width-grid">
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
        <oxd-grid-item>
          <oxd-input-field
            v-model="filters.show"
            type="select"
            :label="$t('wfo.show_employees')"
            :options="showOptions"
            :clear="false"
          />
        </oxd-grid-item>
      </oxd-grid>
    </div>
    <div class="orangehrm-paper-container">
      <div class="wfo-set-list-head">
        <oxd-text tag="h6" class="orangehrm-main-title wfo-count-line">
          {{
            $t('wfo.employees_count_selected', {
              count: employees.length,
              selected: selected.length,
            })
          }}
        </oxd-text>
        <oxd-button
          v-if="canEdit"
          class="wfo-set-new"
          display-type="secondary"
          :label="$t('wfo.set_new_schedule_n', {count: selected.length})"
          :disabled="selected.length === 0 || isLoading"
          @click="showDialog = true"
        />
      </div>
      <oxd-text v-if="capMessage" class="wfo-cap-hint" role="status">
        {{ capMessage }}
      </oxd-text>
      <div class="orangehrm-container wfo-rule-table-wrap">
        <table class="wfo-rule-table">
          <thead>
            <tr>
              <th v-if="canEdit">
                <input
                  type="checkbox"
                  class="wfo-select-all"
                  :aria-label="$t('wfo.select_all')"
                  :checked="allSelected"
                  @change="onSelectAll($event.target.checked)"
                />
              </th>
              <th>{{ $t('general.id') }}</th>
              <th>{{ $t('general.employee_name') }}</th>
              <th>{{ $t('general.job_title') }}</th>
              <th>{{ $t('general.location') }}</th>
              <th>{{ $t('wfo.policy') }}</th>
              <th>{{ $t('wfo.type_column') }}</th>
              <th>{{ $t('wfo.office_days_col') }}</th>
              <th>{{ $t('general.from') }}</th>
              <th>{{ $t('wfo.set_by') }}</th>
              <th>{{ $t('general.actions') }}</th>
            </tr>
          </thead>
          <tbody>
            <tr v-for="item in employees" :key="item.empNumber">
              <td v-if="canEdit">
                <input
                  type="checkbox"
                  class="wfo-select-row"
                  :aria-label="$t('wfo.select_employee', {name: item.name})"
                  :checked="selected.includes(item.empNumber)"
                  @change="onSelectRow(item.empNumber, $event.target.checked)"
                />
              </td>
              <td>{{ item.employeeId ?? '' }}</td>
              <td>{{ item.name }}</td>
              <td>{{ item.jobTitle ?? '' }}</td>
              <td>{{ (item.locations ?? []).join(', ') }}</td>
              <td>
                {{ item.shown.policy?.name ?? '' }}
                <div v-if="nextPolicy(item)" class="wfo-next-change">
                  {{ nextPolicy(item) }}
                </div>
              </td>
              <td>{{ typeText(item) }}</td>
              <td>
                <span v-if="officeDays(item) === null" class="wfo-chip">
                  {{ $t('wfo.source_not_set') }}
                </span>
                <template v-else>{{ officeDays(item) }}</template>
                <div v-if="nextSchedule(item)" class="wfo-next-change">
                  {{ nextSchedule(item) }}
                </div>
              </td>
              <td>{{ fromText(item) }}</td>
              <td>{{ setByText(item) }}</td>
              <td>
                <oxd-button
                  class="wfo-history-open"
                  display-type="text"
                  size="medium"
                  :label="$t('wfo.history')"
                  @click="historyOf = item"
                />
              </td>
            </tr>
          </tbody>
        </table>
      </div>
      <oxd-text tag="p" class="wfo-hint wfo-manage-footer">
        {{ $t('wfo.manage_footer_note') }}
      </oxd-text>
    </div>
    <set-schedule-dialog
      v-if="showDialog"
      :employees="selectedRows"
      @close="onDialogClose"
    />
    <employee-schedule-history
      v-if="historyOf"
      :emp-number="historyOf.empNumber"
      :name="historyOf.name"
      @close="historyOf = null"
    />
  </div>
</template>

<script>
import {APIService} from '@/core/util/services/api.service';
import {loadWfoLookups} from '@/orangehrmWfoPlugin/util/lookups';
import {
  fromDate,
  nextPolicyText,
  nextScheduleText,
  officeDaysText,
  typeText,
} from '@/orangehrmWfoPlugin/util/scheduleView';
import useWfoDate from '@/orangehrmWfoPlugin/util/useWfoDate';
import useWfoError from '@/orangehrmWfoPlugin/util/useWfoError';
import {getErrorMessage} from '@/orangehrmWfoPlugin/util/wfo';
import EmployeeScheduleHistory from '@/orangehrmWfoPlugin/components/EmployeeScheduleHistory';
import SetScheduleDialog from '@/orangehrmWfoPlugin/components/SetScheduleDialog';
import WfoEmployeeAutocomplete from '@/orangehrmWfoPlugin/components/WfoEmployeeAutocomplete';

const DASH = '—';

/**
 * Schedules › Manage Schedule: everyone's policy and office days (with changes that start later); tick
 * employees and open the Set new schedule popup.
 */
export default {
  name: 'WfoManageScheduleTab',
  components: {
    'set-schedule-dialog': SetScheduleDialog,
    'employee-schedule-history': EmployeeScheduleHistory,
    'wfo-employee-autocomplete': WfoEmployeeAutocomplete,
  },
  props: {
    // Set (name resolved by the server) when arriving from Needs Setup
    empNumber: {
      type: Number,
      default: null,
    },
    empName: {
      type: String,
      default: '',
    },
    // WFO HR sets schedules; a WFO Planner only reads them
    canEdit: {
      type: Boolean,
      default: true,
    },
  },

  setup() {
    const {formatApiDate} = useWfoDate();
    const {showError} = useWfoError();
    const employeesHttp = new APIService(
      window.appGlobal.baseUrl,
      '/api/v2/wfo/schedule-employees',
    );
    // 422 and 400 are shown here, with the server's message
    employeesHttp.setIgnorePath('/wfo/schedule-employees');
    return {formatApiDate, showError, employeesHttp};
  },

  data() {
    return {
      lookups: {locations: [], subunits: [], jobTitles: []},
      filters: {
        location: null,
        subunit: null,
        jobTitle: null,
        employee: this.empNumber
          ? {id: this.empNumber, label: this.empName}
          : null,
        show: {id: 'all', label: this.$t('wfo.show_all')},
      },
      showOptions: [
        {id: 'all', label: this.$t('wfo.show_all')},
        {id: 'notSet', label: this.$t('wfo.not_set_only')},
        {id: 'changesComing', label: this.$t('wfo.show_changes_coming')},
      ],
      employees: [],
      selected: [],
      isLoading: false,
      showDialog: false,
      historyOf: null,
      loadToken: 0,
      capMessage: null,
    };
  },

  computed: {
    allSelected() {
      return (
        this.employees.length > 0 &&
        this.selected.length === this.employees.length
      );
    },
    selectedRows() {
      return this.employees.filter((item) =>
        this.selected.includes(item.empNumber),
      );
    },
    downloadUrl() {
      return `${window.appGlobal.baseUrl}/wfo/export/current-schedule.xlsx`;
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
      const query = {
        locationId: this.filters.location?.id,
        subunitId: this.filters.subunit?.id,
        jobTitleId: this.filters.jobTitle?.id,
        empNumber: this.filters.employee?.id,
        show: this.filters.show?.id,
      };
      Object.keys(query).forEach((key) => {
        if (query[key] === undefined || query[key] === null) delete query[key];
      });
      const token = ++this.loadToken;
      this.isLoading = true;
      this.capMessage = null;
      return this.employeesHttp
        .getAll(query)
        .then(({data}) => {
          if (token !== this.loadToken) return;
          this.employees = data.data;
          // Keep the ticks of the rows still listed
          this.selected = this.selected.filter((empNumber) =>
            this.employees.some((item) => item.empNumber === empNumber),
          );
        })
        .catch((error) => {
          if (token !== this.loadToken) return;
          this.employees = [];
          this.selected = [];
          // Over the cap: a hint above the empty table, not an error toast
          if ((error?.response?.status ?? error?.status) === 422) {
            this.capMessage = getErrorMessage(error);
          } else {
            this.showError(getErrorMessage(error));
          }
        })
        .finally(() => {
          if (token === this.loadToken) this.isLoading = false;
        });
    },
    typeText(item) {
      return typeText(item, this.$t);
    },
    // null: a fixed policy with no schedule (the "Not set" chip)
    officeDays(item) {
      return item.shown.policy ? officeDaysText(item, this.$t) : DASH;
    },
    nextSchedule(item) {
      return nextScheduleText(item, this.$t);
    },
    nextPolicy(item) {
      return nextPolicyText(item, this.$t);
    },
    fromText(item) {
      const from = fromDate(item);
      return from ? this.formatApiDate(from) : DASH;
    },
    setByText(item) {
      const schedule = item.shown.schedule;
      if (item.shown.policy?.scheduleType !== 'FIXED' || !schedule) {
        return DASH;
      }
      const date = this.formatApiDate(schedule.source.date ?? schedule.from);
      switch (schedule.source.type) {
        case 'UPLOAD':
          return this.$t('wfo.source_upload', {date});
        case 'EDIT':
          return this.$t('wfo.source_edit', {date});
        case 'EARLIER':
          return this.$t('wfo.source_earlier');
        default:
          return this.$t('wfo.source_not_set');
      }
    },
    onSelectAll(checked) {
      this.selected = checked
        ? this.employees.map((item) => item.empNumber)
        : [];
    },
    onSelectRow(empNumber, checked) {
      this.selected = checked
        ? [...this.selected, empNumber]
        : this.selected.filter((item) => item !== empNumber);
    },
    // savedEmpNumbers: who the popup saved; they stay ticked after the reload
    onDialogClose(savedEmpNumbers) {
      this.showDialog = false;
      if (!savedEmpNumbers?.length) return;
      this.selected = savedEmpNumbers;
      this.load();
    },
  },
};
</script>

<style src="../pages/wfo.scss" lang="scss" scoped></style>
<style lang="scss" scoped>
.wfo-manage-schedule {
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
.wfo-set-list-head {
  display: flex;
  justify-content: space-between;
  align-items: center;
}
.wfo-cap-hint {
  margin: 0.5rem 1.25rem;
  color: #8a5a00;
}
.wfo-next-change {
  color: #c05a00;
  font-size: 0.8125rem;
  font-weight: 600;
}
.wfo-manage-footer {
  margin: 1rem 1.25rem 0;
}
</style>
