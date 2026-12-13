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
        {{ $t('wfo.previous_runs') }}
      </oxd-text>
    </div>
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
import {describeRun} from '@/orangehrmWfoPlugin/util/bulkRun';

/**
 * Bulk assign runs, newest first; the view button opens one
 */
export default {
  name: 'WfoBulkRunList',
  emits: ['view'],

  setup() {
    const {$t} = usei18n();
    const {formatApiDate} = useWfoDate();
    const http = new APIService(
      window.appGlobal.baseUrl,
      '/api/v2/wfo/bulk-assignments',
    );
    const normalizer = (data) =>
      data.map((run) => describeRun(run, $t, formatApiDate));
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
        {name: 'runOn', title: this.$t('wfo.run_on'), style: {flex: 1}},
        {name: 'runBy', title: this.$t('wfo.run_by'), style: {flex: 1}},
        {name: 'policy', title: this.$t('wfo.policy'), style: {flex: 1}},
        {
          name: 'effectiveFrom',
          title: this.$t('wfo.effective_from'),
          style: {flex: 1},
        },
        {name: 'filters', title: this.$t('wfo.filters'), style: {flex: 2}},
        {name: 'assigned', title: this.$t('wfo.assigned'), style: {flex: 1}},
        {name: 'skipped', title: this.$t('wfo.skipped'), style: {flex: 1}},
        {
          name: 'actions',
          title: this.$t('general.actions'),
          slot: 'action',
          style: {flex: 1},
          cellType: 'oxd-table-cell-actions',
          cellConfig: {
            view: {
              onClick: (item) => this.$emit('view', item.id),
              props: {name: 'eye-fill'},
            },
          },
        },
      ],
    };
  },
};
</script>
