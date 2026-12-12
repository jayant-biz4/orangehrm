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
        {{ $t('wfo.policy_assignments') }}
      </oxd-text>
    </div>
    <div class="orangehrm-container">
      <oxd-card-table
        :headers="assignmentHeaders"
        :items="assignments"
        :clickable="false"
        :loading="isLoading"
        row-decorator="oxd-table-decorator-card"
      />
    </div>
    <oxd-divider />
    <oxd-form :loading="isAssigning" @submit-valid="onAssign">
      <oxd-form-row>
        <oxd-grid :cols="3" class="orangehrm-full-width-grid">
          <oxd-grid-item>
            <oxd-input-field
              v-model="assignment.policy"
              type="select"
              :label="$t('wfo.policy')"
              :options="assignOptions"
              :rules="rules.required"
              required
            />
          </oxd-grid-item>
          <oxd-grid-item>
            <date-input
              v-model="assignment.effectiveFrom"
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
  </div>

  <br />

  <div class="orangehrm-paper-container">
    <div class="orangehrm-header-container">
      <oxd-text tag="h6" class="orangehrm-main-title">
        {{ $t('wfo.office_days') }}
      </oxd-text>
    </div>
    <div class="orangehrm-container">
      <oxd-card-table
        :headers="scheduleHeaders"
        :items="schedules"
        :clickable="false"
        :loading="isLoading"
        row-decorator="oxd-table-decorator-card"
      />
    </div>
    <oxd-divider />
    <oxd-form :loading="isSavingSchedule" @submit-valid="onSaveSchedule">
      <oxd-form-row>
        <oxd-grid :cols="3" class="orangehrm-full-width-grid">
          <oxd-grid-item>
            <date-input
              v-model="schedule.effectiveFrom"
              :label="$t('wfo.effective_from')"
              :rules="rules.scheduleFrom"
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
import {
  EXEMPT,
  isMonday,
  WEEKDAYS,
  withExempt,
} from '@/orangehrmWfoPlugin/util/wfo';

/**
 * One employee's policy assignments and fixed office weekdays (history, newest first, and add)
 */
export default {
  name: 'WfoEmployeeSetup',
  props: {
    empNumber: {
      type: Number,
      required: true,
    },
    // {id, label} of the active policies
    policyOptions: {
      type: Array,
      default: () => [],
    },
  },

  setup(props) {
    const {userDateFormat} = useDateFormat();
    const {formatApiDate} = useWfoDate();
    const assignmentsHttp = new APIService(
      window.appGlobal.baseUrl,
      '/api/v2/wfo/assignments',
    );
    assignmentsHttp.setIgnorePath('/wfo/assignments');
    const schedulesHttp = new APIService(
      window.appGlobal.baseUrl,
      `/api/v2/wfo/employees/${props.empNumber}/schedules`,
    );
    schedulesHttp.setIgnorePath('/schedules');
    const {handleError} = useWfoError();
    return {
      userDateFormat,
      formatApiDate,
      assignmentsHttp,
      schedulesHttp,
      handleError,
    };
  },

  data() {
    const dateRules = [required, validDateFormat(this.userDateFormat)];
    return {
      isLoading: false,
      isAssigning: false,
      isSavingSchedule: false,
      assignments: [],
      schedules: [],
      weekdays: WEEKDAYS,
      assignment: {policy: null, effectiveFrom: null},
      schedule: {
        effectiveFrom: null,
        days: Object.fromEntries(WEEKDAYS.map((day) => [day, false])),
      },
      noWeekdayChosen: false,
      rules: {
        required: [required],
        effectiveFrom: dateRules,
        scheduleFrom: [
          ...dateRules,
          (value) =>
            !value || isMonday(value) || this.$t('wfo.date_must_be_a_monday'),
        ],
      },
      assignmentHeaders: [
        {
          name: 'effectiveFrom',
          title: this.$t('wfo.effective_from'),
          style: {flex: 1},
        },
        {name: 'policy', title: this.$t('wfo.policy'), style: {flex: 2}},
      ],
      scheduleHeaders: [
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
    assignOptions() {
      return withExempt(this.policyOptions, this.$t('wfo.exempt'));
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
        this.schedulesHttp.getAll(),
      ])
        .then(([assignments, schedules]) => {
          this.assignments = assignments.data.data.map((item) => ({
            effectiveFrom: this.formatApiDate(item.effectiveFrom),
            policy: item.policy ? item.policy.name : this.$t('wfo.exempt'),
          }));
          this.schedules = schedules.data.data.map((item) => ({
            effectiveFrom: this.formatApiDate(item.effectiveFrom),
            weekdays: item.weekdays.join(', '),
          }));
        })
        .finally(() => {
          this.isLoading = false;
        });
    },
    onAssign() {
      this.isAssigning = true;
      this.assignmentsHttp
        .create({
          empNumber: this.empNumber,
          policyId:
            this.assignment.policy.id === EXEMPT
              ? null
              : this.assignment.policy.id,
          effectiveFrom: this.assignment.effectiveFrom,
        })
        .then(() => {
          this.$toast.saveSuccess();
          this.assignment = {policy: null, effectiveFrom: null};
          this.load();
        })
        .catch((error) => {
          this.handleError(error, {
            policyId: this.$t('wfo.policy_must_be_active'),
            effectiveFrom: this.$t('wfo.assignment_date_not_allowed'),
          });
        })
        .finally(() => {
          this.isAssigning = false;
        });
    },
    onSaveSchedule() {
      const weekdays = this.weekdays.filter((day) => this.schedule.days[day]);
      this.noWeekdayChosen = weekdays.length === 0;
      if (this.noWeekdayChosen) return;
      this.isSavingSchedule = true;
      this.schedulesHttp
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
          this.isSavingSchedule = false;
        });
    },
  },
};
</script>

<style src="../pages/wfo.scss" lang="scss" scoped></style>
