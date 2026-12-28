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
  <div class="wfo-set-schedule">
    <div class="wfo-set-top">
      <oxd-text tag="p" class="wfo-set-hint">
        {{ $t('wfo.set_schedule_hint') }}
      </oxd-text>
      <oxd-button
        class="wfo-download-current"
        display-type="ghost"
        :label="$t('wfo.download_current_schedule')"
        @click="onDownload"
      />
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
    <div class="wfo-set-columns">
      <div class="orangehrm-paper-container wfo-set-list">
        <div class="wfo-set-list-head">
          <oxd-text tag="h6" class="orangehrm-main-title">
            {{ $t('wfo.employees_count', {count: employees.length}) }}
          </oxd-text>
          <span v-if="canEdit" class="wfo-hint">
            {{ $t('wfo.selected_count', {count: selected.length}) }}
          </span>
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
                <th>{{ $t('general.employee_name') }}</th>
                <th>{{ $t('general.id') }}</th>
                <th>{{ $t('general.job_title') }}</th>
                <th>{{ $t('wfo.policy') }}</th>
                <th>{{ $t('wfo.office_days_now') }}</th>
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
                <td>{{ item.name }}</td>
                <td>{{ item.employeeId ?? '' }}</td>
                <td>{{ item.jobTitle ?? '' }}</td>
                <td>{{ item.policy.name ?? '' }}</td>
                <td>{{ item.weekdays.join(', ') }}</td>
                <td>{{ sourceText(item) }}</td>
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
      </div>
      <div v-if="canEdit" class="orangehrm-paper-container wfo-set-panel">
        <oxd-text tag="h6" class="orangehrm-main-title">
          {{ $t('wfo.new_schedule_for', {count: selected.length}) }}
        </oxd-text>
        <div class="wfo-set-field">
          <oxd-text tag="p" class="wfo-set-label">
            {{ $t('wfo.office_days') }}
          </oxd-text>
          <weekday-tiles v-model="form.weekdays" />
        </div>
        <div class="wfo-set-field wfo-effective">
          <date-input
            v-model="form.effectiveFrom"
            :label="$t('wfo.effective_from')"
            :rules="rules.effectiveFrom"
            required
          />
        </div>
        <div class="wfo-set-field wfo-remark">
          <oxd-input-field
            v-model="form.remark"
            type="textarea"
            :label="$t('wfo.remark')"
            :rules="rules.remark"
            required
          />
        </div>
        <div v-if="preview && preview.skipped.length" class="wfo-skipped-box">
          <oxd-text tag="p" class="wfo-set-label">
            {{ $t('wfo.will_be_skipped') }}
          </oxd-text>
          <oxd-text
            v-for="item in preview.skipped"
            :key="item.empNumber"
            tag="p"
            class="wfo-skipped-line"
          >
            {{ item.name }}: {{ item.reason }}
          </oxd-text>
        </div>
        <div class="wfo-set-actions">
          <oxd-button
            class="wfo-set-save"
            display-type="secondary"
            :label="saveLabel"
            :disabled="!canSave"
            @click="onSave"
          />
        </div>
      </div>
    </div>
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
import {
  required,
  shouldNotExceedCharLength,
} from '@/core/util/validation/rules';
import {loadWfoLookups} from '@/orangehrmWfoPlugin/util/lookups';
import useWfoDate from '@/orangehrmWfoPlugin/util/useWfoDate';
import useWfoError from '@/orangehrmWfoPlugin/util/useWfoError';
import {
  getErrorMessage,
  isMonday,
  wfoToday,
} from '@/orangehrmWfoPlugin/util/wfo';
import {nextMonday} from '@/orangehrmWfoPlugin/util/weekDays';
import EmployeeScheduleHistory from '@/orangehrmWfoPlugin/components/EmployeeScheduleHistory';
import WeekdayTiles from '@/orangehrmWfoPlugin/components/WeekdayTiles';
import WfoEmployeeAutocomplete from '@/orangehrmWfoPlugin/components/WfoEmployeeAutocomplete';

/**
 * Schedules › Set schedule: filter employees, tick some, pick office days, an effective Monday and a remark. Save
 * first checks (dry run) who the policy would skip, then saves the rest.
 */
export default {
  name: 'WfoSetScheduleTab',
  components: {
    'weekday-tiles': WeekdayTiles,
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
    const bulkHttp = new APIService(
      window.appGlobal.baseUrl,
      '/api/v2/wfo/schedules/bulk',
    );
    // 422 and 400 are shown here, with the server's message
    employeesHttp.setIgnorePath('/wfo/schedule-employees');
    bulkHttp.setIgnorePath('/wfo/schedules/bulk');
    return {formatApiDate, showError, employeesHttp, bulkHttp};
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
      ],
      employees: [],
      selected: [],
      form: {
        weekdays: [],
        effectiveFrom: nextMonday(wfoToday()),
        remark: '',
      },
      // The dry run of the current form: {saved, skipped} or null
      preview: null,
      isSaving: false,
      isLoading: false,
      historyOf: null,
      loadToken: 0,
      capMessage: null,
      rules: {
        effectiveFrom: [
          required,
          (value) =>
            !value || isMonday(value) || this.$t('wfo.date_must_be_a_monday'),
        ],
        remark: [required, shouldNotExceedCharLength(255)],
      },
    };
  },

  computed: {
    allSelected() {
      return (
        this.employees.length > 0 &&
        this.selected.length === this.employees.length
      );
    },
    canSave() {
      return (
        !this.isSaving &&
        !this.isLoading &&
        !this.capMessage &&
        this.selected.length > 0 &&
        this.form.weekdays.length > 0 &&
        this.form.remark.trim() !== '' &&
        !!this.form.effectiveFrom &&
        isMonday(this.form.effectiveFrom) &&
        !(this.preview && this.preview.saved.length === 0)
      );
    },
    saveLabel() {
      return this.preview?.skipped.length
        ? this.$t('wfo.save_for_of', {
            saved: this.preview.saved.length,
            total: this.selected.length,
          })
        : this.$t('general.save');
    },
  },

  watch: {
    filters: {
      deep: true,
      handler() {
        this.load();
      },
    },
    form: {
      deep: true,
      handler() {
        this.preview = null;
      },
    },
    selected() {
      this.preview = null;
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
        notSetOnly: this.filters.show?.id === 'notSet' ? true : undefined,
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
    sourceText(item) {
      const date = this.formatApiDate(item.source.date ?? item.effectiveFrom);
      switch (item.source.type) {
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
    post(empNumbers, dryRun) {
      return this.bulkHttp
        .create({
          empNumbers,
          weekdays: this.form.weekdays,
          effectiveFrom: this.form.effectiveFrom,
          remark: this.form.remark.trim(),
          dryRun,
        })
        .then(({data}) => data.data);
    },
    onSave() {
      // The dry run was shown with people to skip: this click confirms it
      if (this.preview) {
        this.saveFor(this.preview.saved.map((item) => item.empNumber));
        return;
      }
      this.isSaving = true;
      this.post(this.selected, true)
        .then((result) => {
          if (result.skipped.length === 0) {
            return this.saveFor(result.saved.map((item) => item.empNumber));
          }
          this.preview = result;
          return null;
        })
        .catch((error) => {
          this.showError(getErrorMessage(error));
        })
        .finally(() => {
          this.isSaving = false;
        });
    },
    saveFor(empNumbers) {
      this.isSaving = true;
      return this.post(empNumbers, false)
        .then((result) => {
          this.$toast.success({
            title: this.$t('general.success'),
            message: this.$t('wfo.saved_for_count', {
              count: result.saved.length,
            }),
          });
          this.preview = null;
          this.selected = [];
          return this.load();
        })
        .catch((error) => {
          this.showError(getErrorMessage(error));
        })
        .finally(() => {
          this.isSaving = false;
        });
    },
    onDownload() {
      window.open(
        `${window.appGlobal.baseUrl}/wfo/export/current-schedule.xlsx`,
      );
    },
  },
};
</script>

<style lang="scss" scoped>
.wfo-set-schedule {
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
.wfo-set-columns {
  display: flex;
  flex-wrap: wrap;
  gap: 1rem;
  align-items: flex-start;
}
.wfo-set-list {
  flex: 3 1 620px;
  min-width: 0;
}
.wfo-set-panel {
  flex: 2 1 380px;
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
.wfo-set-field {
  margin: 1rem 0;
}
.wfo-set-label {
  font-weight: 700;
  margin-bottom: 0.5rem;
}
.wfo-skipped-box {
  padding: 0.75rem 1rem;
  border-radius: 10px;
  background-color: $oxd-background-pastel-white-color;
  border-left: 4px solid $oxd-primary-one-color;
}
.wfo-set-actions {
  display: flex;
  justify-content: flex-end;
  margin-top: 1rem;
}
</style>
