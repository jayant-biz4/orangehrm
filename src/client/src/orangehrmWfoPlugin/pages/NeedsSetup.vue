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
    <oxd-table-filter :filter-title="$t('wfo.needs_setup')">
      <oxd-form @submit-valid="execQuery" @reset="execQuery">
        <oxd-form-row>
          <oxd-grid :cols="3" class="orangehrm-full-width-grid">
            <oxd-grid-item>
              <oxd-input-field
                v-model="filters.reason"
                type="select"
                :label="$t('wfo.reason')"
                :options="reasonOptions"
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
      <oxd-text
        v-if="items?.meta?.presenceSourceActive === false"
        tag="p"
        class="wfo-note"
      >
        {{ $t('wfo.no_presence_source_banner') }}
      </oxd-text>
      <table-header :total="total" :loading="isLoading"></table-header>
      <div class="orangehrm-container">
        <oxd-card-table
          :headers="headers"
          :items="items?.data"
          :clickable="false"
          :loading="isLoading"
          row-decorator="oxd-table-decorator-card"
        />
      </div>
      <div class="orangehrm-bottom-container">
        <oxd-pagination
          v-if="showPaginator"
          v-model:current="currentPage"
          :length="pages"
        />
      </div>
    </div>
  </div>
</template>

<script>
import {describeRulesGive} from '@/orangehrmWfoPlugin/util/rulesGive';
import {computed, ref} from 'vue';
import usePaginate from '@/core/util/composable/usePaginate';
import {navigate} from '@/core/util/helper/navigation';
import usei18n from '@/core/util/composable/usei18n';
import {APIService} from '@/core/util/services/api.service';
import useWfoDate from '@/orangehrmWfoPlugin/util/useWfoDate';

const POLICY_REASONS = ['NO_POLICY', 'INACTIVE_POLICY', 'DIFFERS_FROM_RULES'];
const REASONS = [
  'NO_POLICY',
  'NO_VALID_SCHEDULE',
  'INACTIVE_POLICY',
  'DIFFERS_FROM_RULES',
  'NO_LOCATION',
  'NOT_SEEN_ON_DEVICE',
];

export default {
  name: 'WfoNeedsSetup',
  props: {
    // Only WfoHr can open an employee's setup (WfoViewer only reads this list)
    canSetUp: {
      type: Boolean,
      default: false,
    },
  },

  setup() {
    const {$t} = usei18n();
    const {formatApiDate} = useWfoDate();
    const filters = ref({reason: null});
    const reasonOptions = REASONS.map((id) => ({
      id,
      label: $t(`wfo.reason_${id.toLowerCase()}`),
    }));

    const http = new APIService(
      window.appGlobal.baseUrl,
      '/api/v2/wfo/needs-setup',
    );
    const normalizer = (data) =>
      data.map((item) => ({
        empNumber: item.empNumber,
        employeeId: item.employeeId,
        name: item.name,
        rawReasons: item.reasons,
        policy: item.exempt ? $t('wfo.exempt') : item.policyName ?? '',
        effectiveFrom: item.effectiveFrom
          ? formatApiDate(item.effectiveFrom)
          : '',
        reasons: item.reasons
          .map((reason) => $t(`wfo.reason_${reason.toLowerCase()}`))
          .join(', '),
        rulesGive: describeRulesGive(item.rulesGive ?? null, $t),
      }));
    const {
      showPaginator,
      currentPage,
      total,
      pages,
      response,
      isLoading,
      execQuery,
    } = usePaginate(http, {
      query: computed(() => ({reason: filters.value.reason?.id})),
      normalizer,
    });

    return {
      filters,
      reasonOptions,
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
      headers: [
        {
          name: 'employeeId',
          title: this.$t('general.id'),
          style: {flex: 1},
        },
        {
          name: 'name',
          title: this.$t('general.employee_name'),
          style: {flex: 2},
        },
        {name: 'policy', title: this.$t('wfo.policy'), style: {flex: 2}},
        {
          name: 'effectiveFrom',
          title: this.$t('wfo.effective_from'),
          style: {flex: 1},
        },
        {name: 'reasons', title: this.$t('wfo.reason'), style: {flex: 3}},
        {
          name: 'rulesGive',
          title: this.$t('wfo.rules_give'),
          style: {flex: 2},
        },
        ...(this.canSetUp
          ? [
              {
                name: 'actions',
                title: this.$t('general.actions'),
                slot: 'action',
                style: {flex: 1},
                cellType: 'oxd-table-cell-actions',
                cellConfig: {
                  edit: {
                    onClick: this.onClickSetUp,
                    props: {name: 'pencil-fill'},
                  },
                },
              },
            ]
          : []),
      ],
    };
  },

  methods: {
    onClickSetUp(item) {
      // Policy problems are fixed on Policy Assignments, the rest on Schedules
      const page = item.rawReasons.some((reason) =>
        POLICY_REASONS.includes(reason),
      )
        ? '/wfo/viewPolicyAssignments'
        : '/wfo/viewSchedules';
      navigate(page, {}, {empNumber: item.empNumber});
    },
  },
};
</script>
