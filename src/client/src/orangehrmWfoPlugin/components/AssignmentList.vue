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
</template>

<script>
import usePaginate from '@/core/util/composable/usePaginate';
import usei18n from '@/core/util/composable/usei18n';
import {APIService} from '@/core/util/services/api.service';
import useWfoDate from '@/orangehrmWfoPlugin/util/useWfoDate';

/**
 * Every current employee's assignments, by name; the edit button picks the employee
 */
export default {
  name: 'WfoAssignmentList',
  emits: ['select'],

  setup() {
    const {$t} = usei18n();
    const {formatApiDate} = useWfoDate();
    const http = new APIService(
      window.appGlobal.baseUrl,
      '/api/v2/wfo/assignments',
    );
    const normalizer = (data) =>
      data.map((item) => ({
        empNumber: item.empNumber,
        employeeId: item.employeeId,
        name: item.employeeName,
        policy: item.policy ? item.policy.name : $t('wfo.exempt'),
        effectiveFrom: formatApiDate(item.effectiveFrom),
      }));
    const {
      showPaginator,
      currentPage,
      total,
      pages,
      response,
      isLoading,
      execQuery,
    } = usePaginate(http, {normalizer});
    return {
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
        {name: 'employeeId', title: this.$t('general.id'), style: {flex: 1}},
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
        {
          name: 'actions',
          title: this.$t('general.actions'),
          slot: 'action',
          style: {flex: 1},
          cellType: 'oxd-table-cell-actions',
          cellConfig: {
            edit: {
              onClick: (item) =>
                this.$emit('select', {id: item.empNumber, label: item.name}),
              props: {name: 'pencil-fill'},
            },
          },
        },
      ],
    };
  },
};
</script>
