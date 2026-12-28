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
        {{ $t('wfo.assignment_history') }}
      </oxd-text>
    </div>
    <div class="orangehrm-container">
      <oxd-card-table
        :headers="headers"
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
</template>

<script>
import {APIService} from '@/core/util/services/api.service';
import {required, validDateFormat} from '@/core/util/validation/rules';
import useDateFormat from '@/core/util/composable/useDateFormat';
import useWfoDate from '@/orangehrmWfoPlugin/util/useWfoDate';
import useWfoError from '@/orangehrmWfoPlugin/util/useWfoError';
import {EXEMPT, withExempt} from '@/orangehrmWfoPlugin/util/wfo';

/**
 * One employee's policy assignments (history, newest first, and add)
 */
export default {
  name: 'WfoEmployeeAssignments',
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
  emits: ['saved'],

  setup() {
    const {userDateFormat} = useDateFormat();
    const {formatApiDate} = useWfoDate();
    const http = new APIService(
      window.appGlobal.baseUrl,
      '/api/v2/wfo/assignments',
    );
    http.setIgnorePath('/wfo/assignments');
    const {handleError} = useWfoError();
    return {userDateFormat, formatApiDate, http, handleError};
  },

  data() {
    return {
      isLoading: false,
      isAssigning: false,
      assignments: [],
      assignment: {policy: null, effectiveFrom: null},
      rules: {
        required: [required],
        effectiveFrom: [required, validDateFormat(this.userDateFormat)],
      },
      headers: [
        {
          name: 'effectiveFrom',
          title: this.$t('wfo.effective_from'),
          style: {flex: 1},
        },
        {name: 'policy', title: this.$t('wfo.policy'), style: {flex: 2}},
      ],
    };
  },

  computed: {
    assignOptions() {
      return withExempt(this.policyOptions, this.$t('wfo.exempt'));
    },
  },

  created() {
    this.load();
  },

  methods: {
    load() {
      this.isLoading = true;
      this.http
        .getAll({empNumber: this.empNumber})
        .then(({data}) => {
          this.assignments = data.data.map((item) => ({
            effectiveFrom: this.formatApiDate(item.effectiveFrom),
            policy: item.policy ? item.policy.name : this.$t('wfo.exempt'),
          }));
        })
        .finally(() => {
          this.isLoading = false;
        });
    },
    onAssign() {
      this.isAssigning = true;
      this.http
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
          this.$emit('saved');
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
  },
};
</script>

<style src="../pages/wfo.scss" lang="scss" scoped></style>
