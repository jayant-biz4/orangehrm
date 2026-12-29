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
  <div>
    <oxd-table-filter :filter-title="$t('wfo.hometown_requests')">
      <oxd-form @submit-valid="onSearch" @reset="onSearch">
        <oxd-form-row>
          <oxd-grid :cols="4" class="orangehrm-full-width-grid">
            <oxd-grid-item>
              <oxd-input-field
                v-model="filters.status"
                type="select"
                :label="$t('general.status')"
                :options="statusOptions"
              />
            </oxd-grid-item>
            <oxd-grid-item v-if="canLookUp">
              <wfo-employee-autocomplete
                v-model="filters.employee"
                :label="$t('general.employee_name')"
              />
            </oxd-grid-item>
            <oxd-grid-item>
              <date-input
                v-model="filters.fromDate"
                :label="$t('general.from_date')"
              />
            </oxd-grid-item>
            <oxd-grid-item>
              <date-input
                v-model="filters.toDate"
                :label="$t('general.to_date')"
              />
            </oxd-grid-item>
            <oxd-grid-item v-if="canLookUp">
              <oxd-input-field
                v-model="filters.location"
                type="select"
                :label="$t('general.location')"
                :options="locationOptions"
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
      <div class="orangehrm-header-container">
        <oxd-text tag="h6" class="orangehrm-main-title">
          {{ $t('wfo.hometown_requests') }}
        </oxd-text>
        <oxd-button
          v-if="isHr"
          class="wfo-hometown-record"
          display-type="secondary"
          icon-name="plus"
          :label="$t('wfo.record_period')"
          @click="recording = true"
        />
      </div>
      <table-header :total="total" :loading="isLoading"></table-header>
      <div class="orangehrm-container wfo-rule-table-wrap">
        <table v-if="rows.length" class="wfo-rule-table">
          <thead>
            <tr>
              <th>{{ $t('general.employee_name') }}</th>
              <th>{{ $t('general.from') }}</th>
              <th>{{ $t('general.to') }}</th>
              <th>{{ $t('wfo.work_days') }}</th>
              <th>{{ $t('wfo.home_town') }}</th>
              <th>{{ $t('general.status') }}</th>
              <th>{{ $t('general.actions') }}</th>
            </tr>
          </thead>
          <tbody>
            <tr v-for="item in rows" :key="item.id" class="wfo-hometown-row">
              <td>
                {{ item.employee.firstName }} {{ item.employee.lastName }}
              </td>
              <td>{{ formatApiDate(item.fromDate) }}</td>
              <td>{{ formatApiDate(item.toDate) }}</td>
              <td>{{ item.workDays }}</td>
              <td>{{ item.homeTown }}</td>
              <td>
                {{ $t(`wfo.hometown_status_${item.status.toLowerCase()}`) }}
              </td>
              <td>
                <oxd-button
                  class="wfo-view"
                  display-type="text"
                  size="medium"
                  :label="$t('general.view')"
                  @click="selected = item"
                />
              </td>
            </tr>
          </tbody>
        </table>
      </div>
      <div class="orangehrm-bottom-container">
        <oxd-pagination
          v-if="showPaginator"
          v-model:current="currentPage"
          :length="pages"
        />
      </div>
    </div>
    <hometown-detail
      v-if="selected"
      :request="selected"
      :is-hr="isHr"
      :is-viewer="isViewer"
      :auth-emp-number="authEmpNumber"
      :max-file-size="maxFileSize"
      @close="selected = null"
      @saved="onSaved"
    />
    <hometown-record
      v-if="recording"
      :max-file-size="maxFileSize"
      @close="recording = false"
      @saved="onSaved"
    />
  </div>
</template>

<script>
import {computed, ref} from 'vue';
import usePaginate from '@/core/util/composable/usePaginate';
import {APIService} from '@/core/util/services/api.service';
import useWfoDate from '@/orangehrmWfoPlugin/util/useWfoDate';
import {loadWfoLookups} from '@/orangehrmWfoPlugin/util/lookups';
import HometownDetail from '@/orangehrmWfoPlugin/components/HometownDetail';
import HometownRecord from '@/orangehrmWfoPlugin/components/HometownRecord';
import WfoEmployeeAutocomplete from '@/orangehrmWfoPlugin/components/WfoEmployeeAutocomplete';

const HOMETOWN_STATUSES = [
  'PENDING',
  'INFO_REQUESTED',
  'APPROVED',
  'REJECTED',
  'CANCELLED',
];

/**
 * The Home town tab of WFO › Requests: home-town requests, pending first. WFO HR and viewers see everyone's and
 * filter by employee and location; a supervisor gets their direct reportees' only (the API scopes it) and has no
 * employee or location filter, whose lookups they can't read. Only WFO HR records a period
 */
export default {
  name: 'WfoHometownTab',
  components: {
    'hometown-detail': HometownDetail,
    'hometown-record': HometownRecord,
    'wfo-employee-autocomplete': WfoEmployeeAutocomplete,
  },
  props: {
    isHr: {
      type: Boolean,
      default: false,
    },
    isViewer: {
      type: Boolean,
      default: false,
    },
    authEmpNumber: {
      type: Number,
      default: null,
    },
    maxFileSize: {
      type: Number,
      default: null,
    },
  },

  setup() {
    const {formatApiDate} = useWfoDate();
    const filters = ref({
      status: null,
      employee: null,
      fromDate: null,
      toDate: null,
      location: null,
    });
    const http = new APIService(
      window.appGlobal.baseUrl,
      '/api/v2/wfo/hometown-requests',
    );
    const query = computed(() => ({
      pendingFirst: true,
      status: filters.value.status?.id,
      empNumber: filters.value.employee?.id,
      fromDate: filters.value.fromDate,
      toDate: filters.value.toDate,
      locationId: filters.value.location?.id,
    }));
    const {
      showPaginator,
      currentPage,
      total,
      pages,
      response,
      isLoading,
      execQuery,
    } = usePaginate(http, {query});

    return {
      filters,
      formatApiDate,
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
      locationOptions: [],
      selected: null,
      recording: false,
    };
  },

  computed: {
    canLookUp() {
      return this.isHr || this.isViewer;
    },
    rows() {
      return this.items?.data ?? [];
    },
    statusOptions() {
      return HOMETOWN_STATUSES.map((id) => ({
        id,
        label: this.$t(`wfo.hometown_status_${id.toLowerCase()}`),
      }));
    },
  },

  created() {
    if (!this.canLookUp) return;
    loadWfoLookups().then(({locations}) => {
      this.locationOptions = locations.map(({id, name}) => ({id, label: name}));
    });
  },

  methods: {
    onSearch() {
      this.currentPage = 1;
      this.execQuery();
    },
    onSaved() {
      this.selected = null;
      this.recording = false;
      this.execQuery();
    },
  },
};
</script>

<style src="../pages/wfo.scss" lang="scss" scoped></style>
