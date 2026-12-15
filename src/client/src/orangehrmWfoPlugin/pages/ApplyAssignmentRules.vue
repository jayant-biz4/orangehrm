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
  <div class="orangehrm-background-container">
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
        <oxd-form-actions>
          <required-text />
          <oxd-button
            class="orangehrm-left-space"
            display-type="secondary"
            :label="$t('general.preview')"
            type="submit"
          />
        </oxd-form-actions>
      </oxd-form>
      <template v-if="preview">
        <oxd-divider />
        <div class="wfo-tiles">
          <div class="wfo-tile">
            <oxd-text tag="p" class="wfo-tile-count">
              {{ counts.total }}
            </oxd-text>
            <oxd-text tag="p">{{ $t('wfo.current_employees') }}</oxd-text>
          </div>
          <div class="wfo-tile --highlight">
            <oxd-text tag="p" class="wfo-tile-count">
              {{ counts.changing }}
            </oxd-text>
            <oxd-text tag="p">{{ $t('wfo.will_change_policy') }}</oxd-text>
          </div>
          <div class="wfo-tile">
            <oxd-text tag="p" class="wfo-tile-count">
              {{ counts.unchanged }}
            </oxd-text>
            <oxd-text tag="p">
              {{ $t('wfo.already_on_the_right_policy') }}
            </oxd-text>
          </div>
          <div class="wfo-tile">
            <oxd-text tag="p" class="wfo-tile-count">
              {{ counts.skipped }}
            </oxd-text>
            <oxd-text tag="p">{{ $t('wfo.skipped') }}</oxd-text>
          </div>
        </div>
        <div class="orangehrm-container">
          <oxd-card-table
            :headers="headers"
            :items="rows"
            :clickable="false"
            row-decorator="oxd-table-decorator-card"
          />
        </div>
        <template v-if="skipped.length > 0">
          <oxd-text tag="p" class="wfo-skipped">
            {{ $t('wfo.bulk_skipped_count', {count: skipped.length}) }}
          </oxd-text>
          <div class="orangehrm-container">
            <oxd-card-table
              :headers="skippedHeaders"
              :items="skipped"
              :clickable="false"
              row-decorator="oxd-table-decorator-card"
            />
          </div>
        </template>
        <oxd-text tag="p" class="wfo-hint">
          {{ $t('wfo.apply_rules_note') }}
        </oxd-text>
      </template>
      <oxd-divider />
      <oxd-form-actions>
        <oxd-button
          type="button"
          display-type="ghost"
          :label="$t('general.cancel')"
          @click="onCancel"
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
    </div>
  </div>
</template>

<script>
import {APIService} from '@/core/util/services/api.service';
import {navigate} from '@/core/util/helper/navigation';
import {required, validDateFormat} from '@/core/util/validation/rules';
import useDateFormat from '@/core/util/composable/useDateFormat';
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
    return {previewHttp, runHttp, userDateFormat, handleError};
  },

  data() {
    return {
      isLoading: false,
      effectiveFrom: null,
      // The API's preview of effectiveFrom; null until previewed or after the date changes
      preview: null,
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
        {name: 'because', title: this.$t('wfo.because_of'), style: {flex: 1}},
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
    rows() {
      const policyName = (policy) =>
        policy.id === null ? this.$t('wfo.exempt') : policy.name;
      return (this.preview?.employees ?? []).map((item) => ({
        empNumber: item.empNumber,
        employee: item.employeeId
          ? `${item.name} (${item.employeeId})`
          : item.name,
        subunit: item.subunit ?? '',
        jobTitle: item.jobTitle ?? '',
        now: item.currentPolicy
          ? policyName(item.currentPolicy)
          : this.$t('wfo.reason_no_policy'),
        willBe: policyName(item.newPolicy),
        because: item.rule
          ? this.$t('wfo.rule_n', {n: item.rule.sortOrder})
          : this.$t('wfo.everyone_else'),
      }));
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
    onPreview() {
      this.isLoading = true;
      this.previewHttp
        .getAll({effectiveFrom: this.effectiveFrom})
        .then(({data}) => {
          this.preview = data.data;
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
