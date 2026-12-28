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
      <oxd-text type="card-title">
        {{ $t('wfo.history') }}<template v-if="name"> · {{ name }}</template>
      </oxd-text>
    </div>
    <oxd-divider />
    <div class="orangehrm-container wfo-rule-table-wrap">
      <table class="wfo-rule-table">
        <thead>
          <tr>
            <th>{{ $t('wfo.effective_from') }}</th>
            <th>{{ $t('wfo.office_days') }}</th>
            <th>{{ $t('wfo.set_by') }}</th>
            <th>{{ $t('wfo.remark') }}</th>
          </tr>
        </thead>
        <tbody>
          <tr v-for="item in rows" :key="item.id">
            <td>{{ formatApiDate(item.effectiveFrom) }}</td>
            <td>{{ item.weekdays.join(', ') }}</td>
            <td>{{ $t(`wfo.source_by_${item.source.toLowerCase()}`) }}</td>
            <td>{{ item.remark ?? '' }}</td>
          </tr>
        </tbody>
      </table>
      <oxd-text
        v-if="!isLoading && !loadFailed && !rows.length"
        tag="p"
        class="wfo-hint"
      >
        {{ $t('wfo.source_not_set') }}
      </oxd-text>
    </div>
    <oxd-divider />
    <oxd-form-actions>
      <oxd-button
        type="button"
        display-type="ghost"
        :label="$t('general.close')"
        @click="onClose"
      />
    </oxd-form-actions>
  </oxd-dialog>
</template>

<script>
import {OxdDialog} from '@ohrm/oxd';
import {APIService} from '@/core/util/services/api.service';
import useWfoDate from '@/orangehrmWfoPlugin/util/useWfoDate';
import useWfoError from '@/orangehrmWfoPlugin/util/useWfoError';
import {getErrorMessage} from '@/orangehrmWfoPlugin/util/wfo';

/**
 * One employee's schedule rows, newest first, with where each came from
 */
export default {
  name: 'WfoEmployeeScheduleHistory',
  components: {
    'oxd-dialog': OxdDialog,
  },
  props: {
    empNumber: {
      type: Number,
      required: true,
    },
    name: {
      type: String,
      default: '',
    },
  },
  emits: ['close'],

  setup(props) {
    const {formatApiDate} = useWfoDate();
    const {showError} = useWfoError();
    const http = new APIService(
      window.appGlobal.baseUrl,
      `/api/v2/wfo/employees/${props.empNumber}/schedules`,
    );
    http.setIgnorePath('/schedules');
    return {http, formatApiDate, showError};
  },

  data() {
    return {isLoading: true, loadFailed: false, rows: []};
  },

  created() {
    this.http
      .getAll()
      .then(({data}) => {
        this.rows = data.data;
      })
      .catch((error) => {
        this.loadFailed = true;
        this.showError(getErrorMessage(error));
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

<style src="../pages/wfo.scss" lang="scss" scoped></style>
