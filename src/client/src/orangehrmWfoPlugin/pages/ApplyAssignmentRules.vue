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
    <div class="orangehrm-card-container">
      <oxd-text tag="h6" class="orangehrm-main-title">
        {{ $t('wfo.apply_rules_title') }}
      </oxd-text>
      <oxd-divider />
      <oxd-form :loading="isLoading" @submit-valid="onPreview">
        <oxd-form-row>
          <oxd-grid :cols="3" class="orangehrm-full-width-grid">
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
        <!-- All actions above the list, which can be long -->
        <oxd-form-actions>
          <required-text />
          <oxd-button
            type="button"
            display-type="ghost"
            :label="$t('general.cancel')"
            @click="onCancel"
          />
          <oxd-button
            class="orangehrm-left-space"
            :display-type="preview ? 'ghost' : 'secondary'"
            :label="$t('general.preview')"
            type="submit"
          />
          <oxd-button
            v-if="preview && counts.changing > 0"
            class="orangehrm-left-space"
            display-type="secondary"
            type="button"
            :label="assignLabel"
            @click="onAssign"
          />
        </oxd-form-actions>
      </oxd-form>
      <template v-if="preview">
        <oxd-divider />
        <div class="wfo-tiles">
          <button
            v-for="tile in tiles"
            :key="tile.key"
            type="button"
            class="wfo-tile"
            :class="{'--selected': selectedTile === tile.key}"
            :aria-pressed="selectedTile === tile.key ? 'true' : 'false'"
            @click="selectedTile = tile.key"
          >
            <oxd-text tag="p" class="wfo-tile-count">
              {{ counts[tile.key] }}
            </oxd-text>
            <oxd-text tag="p">{{ tile.label }}</oxd-text>
          </button>
        </div>
        <div class="orangehrm-container">
          <oxd-card-table
            :key="selectedTile"
            :headers="tableHeaders"
            :items="tableRows"
            :clickable="false"
            row-decorator="oxd-table-decorator-card"
          />
        </div>
        <oxd-text tag="p" class="wfo-hint">
          {{ $t('wfo.apply_rules_note') }}
        </oxd-text>
      </template>
    </div>
  </div>
</template>

<script>
import {APIService} from '@/core/util/services/api.service';
import {navigate} from '@/core/util/helper/navigation';
import {required, validDateFormat} from '@/core/util/validation/rules';
import useDateFormat from '@/core/util/composable/useDateFormat';
import useWfoDate from '@/orangehrmWfoPlugin/util/useWfoDate';
import useWfoError from '@/orangehrmWfoPlugin/util/useWfoError';

const BULK_ASSIGNMENTS_URL = '/wfo/viewBulkAssignments';

/**
 * Preview what the assignment rules would change from a date, then assign those employees in one bulk run
 */
export default {
  name: 'WfoApplyAssignmentRules',

  setup() {
    const {userDateFormat} = useDateFormat();
    const previewHttp = new APIService(
      window.appGlobal.baseUrl,
      '/api/v2/wfo/assignment-rule-preview',
    );
    previewHttp.setIgnorePath('/wfo/assignment-rule-preview');
    const runHttp = new APIService(
      window.appGlobal.baseUrl,
      '/api/v2/wfo/assignment-rule-runs',
    );
    runHttp.setIgnorePath('/wfo/assignment-rule-runs');
    const {handleError} = useWfoError();
    const {formatApiDate} = useWfoDate();
    return {previewHttp, runHttp, userDateFormat, handleError, formatApiDate};
  },

  data() {
    return {
      isLoading: false,
      effectiveFrom: null,
      // The API's preview of effectiveFrom; null until previewed or after the date changes
      preview: null,
      // The tile that filters the table: total, changing, unchanged or skipped
      selectedTile: 'changing',
      rules: {
        effectiveFrom: [required, validDateFormat(this.userDateFormat)],
      },
      headers: [
        {
          name: 'employee',
          title: this.$t('general.employee'),
          style: {flex: 2},
        },
        {name: 'subunit', title: this.$t('general.sub_unit'), style: {flex: 2}},
        {
          name: 'jobTitle',
          title: this.$t('general.job_title'),
          style: {flex: 2},
        },
        {name: 'now', title: this.$t('wfo.now'), style: {flex: 1}},
        {name: 'willBe', title: this.$t('wfo.will_be'), style: {flex: 1}},
        {name: 'starts', title: this.$t('wfo.starts'), style: {flex: 1}},
        {name: 'because', title: this.$t('wfo.because_of'), style: {flex: 1}},
      ],
      unchangedHeaders: [
        {
          name: 'employee',
          title: this.$t('general.employee'),
          style: {flex: 2},
        },
        {name: 'subunit', title: this.$t('general.sub_unit'), style: {flex: 2}},
        {
          name: 'jobTitle',
          title: this.$t('general.job_title'),
          style: {flex: 2},
        },
        {name: 'policy', title: this.$t('wfo.policy'), style: {flex: 1}},
        {name: 'because', title: this.$t('wfo.because_of'), style: {flex: 1}},
      ],
      totalHeaders: [
        {
          name: 'employee',
          title: this.$t('general.employee'),
          style: {flex: 2},
        },
        {name: 'subunit', title: this.$t('general.sub_unit'), style: {flex: 2}},
        {
          name: 'jobTitle',
          title: this.$t('general.job_title'),
          style: {flex: 2},
        },
        {name: 'status', title: this.$t('general.status'), style: {flex: 1}},
      ],
      skippedHeaders: [
        {name: 'name', title: this.$t('general.name'), style: {flex: 2}},
        {name: 'reason', title: this.$t('wfo.reason'), style: {flex: 4}},
      ],
    };
  },

  computed: {
    counts() {
      return this.preview?.counts ?? {};
    },
    skipped() {
      return this.preview?.skipped ?? [];
    },
    tiles() {
      return [
        {key: 'total', label: this.$t('wfo.current_employees')},
        {key: 'changing', label: this.$t('wfo.will_change_policy')},
        {key: 'unchanged', label: this.$t('wfo.already_on_the_right_policy')},
        {key: 'skipped', label: this.$t('wfo.skipped')},
      ];
    },
    rows() {
      return (this.preview?.employees ?? []).map((item) => ({
        ...this.employeeCells(item),
        now: item.currentPolicy
          ? this.policyName(item.currentPolicy)
          : this.$t('wfo.reason_no_policy'),
        willBe: this.policyName(item.newPolicy),
        // The chosen date, or the policy's first version when that is later
        starts: [
          item.effectiveFrom ? this.formatDate(item.effectiveFrom) : '',
          // Later assignments the rules made, which this run replaces
          ...(item.replaces ?? []).map((replaced) =>
            this.$t('wfo.replaces_from', {
              policy: this.policyName(replaced.policy),
              date: this.formatDate(replaced.date),
            }),
          ),
        ]
          .filter((part) => part !== '')
          .join(' · '),
        because: item.rule
          ? this.$t('wfo.rule_n', {n: item.rule.sortOrder})
          : this.$t('wfo.everyone_else'),
      }));
    },
    unchangedRows() {
      return (this.preview?.unchanged ?? []).map((item) => ({
        ...this.employeeCells(item),
        policy: item.currentPolicy
          ? this.policyName(item.currentPolicy)
          : this.$t('wfo.reason_no_policy'),
        because: item.rule
          ? this.$t('wfo.rule_n', {n: item.rule.sortOrder})
          : item.newPolicy === null
          ? this.$t('wfo.rules_decide_nothing')
          : this.$t('wfo.everyone_else'),
      }));
    },
    totalRows() {
      const withStatus = (rows, status) =>
        rows.map(({empNumber, employee, subunit, jobTitle}) => ({
          empNumber,
          employee,
          subunit,
          jobTitle,
          status,
        }));
      return [
        ...withStatus(this.rows, this.$t('wfo.will_change_policy')),
        ...withStatus(
          this.unchangedRows,
          this.$t('wfo.already_on_the_right_policy'),
        ),
        ...this.skipped.map((item) => ({
          empNumber: item.empNumber,
          employee: item.name,
          subunit: '',
          jobTitle: '',
          status: this.$t('wfo.skipped'),
        })),
      ];
    },
    tableHeaders() {
      return {
        total: this.totalHeaders,
        changing: this.headers,
        unchanged: this.unchangedHeaders,
        skipped: this.skippedHeaders,
      }[this.selectedTile];
    },
    tableRows() {
      return {
        total: this.totalRows,
        changing: this.rows,
        unchanged: this.unchangedRows,
        skipped: this.skipped,
      }[this.selectedTile];
    },
    assignLabel() {
      return this.$t('wfo.assign_n_employees', {count: this.counts.changing});
    },
  },

  watch: {
    effectiveFrom() {
      this.preview = null;
    },
  },

  methods: {
    formatDate(date) {
      return this.formatApiDate(date);
    },
    policyName(policy) {
      return policy.id === null ? this.$t('wfo.exempt') : policy.name;
    },
    employeeCells(item) {
      return {
        empNumber: item.empNumber,
        employee: item.employeeId
          ? `${item.name} (${item.employeeId})`
          : item.name,
        subunit: item.subunit ?? '',
        jobTitle: item.jobTitle ?? '',
      };
    },
    onPreview() {
      this.isLoading = true;
      this.previewHttp
        .getAll({effectiveFrom: this.effectiveFrom})
        .then(({data}) => {
          this.preview = data.data;
          this.selectedTile = 'changing';
        })
        .catch((error) => this.handleError(error))
        .finally(() => {
          this.isLoading = false;
        });
    },
    onAssign() {
      this.isLoading = true;
      this.runHttp
        .create({effectiveFrom: this.preview.effectiveFrom})
        .then(() => {
          this.$toast.saveSuccess();
          navigate(BULK_ASSIGNMENTS_URL);
        })
        .catch((error) => {
          this.handleError(error);
          this.isLoading = false;
        });
    },
    onCancel() {
      navigate(BULK_ASSIGNMENTS_URL);
    },
  },
};
</script>

<style src="./wfo.scss" lang="scss" scoped></style>
