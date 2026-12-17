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
  <oxd-dialog class="orangehrm-dialog-modal wfo-root" @update:show="onClose">
    <div class="orangehrm-modal-header">
      <oxd-text type="card-title">{{ $t('wfo.bulk_assign') }}</oxd-text>
    </div>
    <oxd-divider />
    <oxd-form :loading="isLoading">
      <template v-if="run">
        <oxd-text tag="p">
          {{ $t('wfo.run_on') }}: {{ run.runOn }} · {{ $t('wfo.run_by') }}:
          {{ run.runBy }}
        </oxd-text>
        <oxd-text tag="p">
          {{ $t('wfo.policy') }}: {{ run.policy }} ·
          {{ $t('wfo.effective_from') }}: {{ run.effectiveFrom }}
        </oxd-text>
        <oxd-text tag="p">{{ $t('wfo.filters') }}: {{ run.filters }}</oxd-text>
        <oxd-divider />
        <oxd-text tag="h6">
          {{ $t('wfo.employees_assigned') }} ({{ assigned.length }})
        </oxd-text>
        <oxd-text v-for="item in assigned" :key="`a${item.empNumber}`" tag="p">
          {{ item.name }}{{ item.employeeId ? ` (${item.employeeId})` : '' }}
        </oxd-text>
        <template v-if="skipped.length">
          <oxd-divider />
          <oxd-text tag="h6">
            {{ $t('wfo.employees_skipped') }} ({{ skipped.length }})
          </oxd-text>
          <oxd-text v-for="item in skipped" :key="`s${item.empNumber}`" tag="p">
            {{ item.name }}{{ item.employeeId ? ` (${item.employeeId})` : '' }}:
            {{ item.reason }}
          </oxd-text>
        </template>
      </template>
      <oxd-divider />
      <oxd-form-actions>
        <oxd-button
          type="button"
          display-type="ghost"
          :label="$t('general.close')"
          @click="onClose"
        />
      </oxd-form-actions>
    </oxd-form>
  </oxd-dialog>
</template>

<script>
import {OxdDialog} from '@ohrm/oxd';
import {APIService} from '@/core/util/services/api.service';
import useWfoDate from '@/orangehrmWfoPlugin/util/useWfoDate';
import {describeRun} from '@/orangehrmWfoPlugin/util/bulkRun';

/**
 * One bulk assign run: what it did, who it assigned and who it skipped
 */
export default {
  name: 'WfoBulkRunDetail',
  components: {
    'oxd-dialog': OxdDialog,
  },
  props: {
    id: {
      type: Number,
      required: true,
    },
  },
  emits: ['close'],

  setup() {
    const {formatApiDate} = useWfoDate();
    const http = new APIService(
      window.appGlobal.baseUrl,
      '/api/v2/wfo/bulk-assignments',
    );
    return {http, formatApiDate};
  },

  data() {
    return {isLoading: true, run: null, assigned: [], skipped: []};
  },

  created() {
    this.http
      .get(this.id)
      .then(({data}) => {
        this.run = describeRun(data.data, this.$t, this.formatApiDate);
        this.assigned = data.meta.assigned;
        this.skipped = data.meta.skipped;
      })
      .finally(() => {
        this.isLoading = false;
      });
  },

  methods: {
    onClose() {
      this.$emit('close');
    },
  },
};
</script>
