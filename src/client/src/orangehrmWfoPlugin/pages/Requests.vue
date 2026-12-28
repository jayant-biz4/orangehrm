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
    <oxd-table-filter :filter-title="$t('wfo.requests')">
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
            <oxd-grid-item>
              <oxd-input-field
                v-model="filters.category"
                type="select"
                :label="$t('wfo.exception_category')"
                :options="categoryOptions"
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
            <oxd-grid-item>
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
          {{ $t('wfo.exceptions') }}
        </oxd-text>
        <oxd-button
          v-if="isHr"
          class="wfo-raise"
          display-type="secondary"
          icon-name="plus"
          :label="$t('wfo.raise_on_behalf')"
          @click="raising = true"
        />
      </div>
      <table-header :total="total" :loading="isLoading"></table-header>
      <div class="orangehrm-container wfo-rule-table-wrap">
        <table v-if="rows.length" class="wfo-rule-table">
          <thead>
            <tr>
              <th>{{ $t('general.employee_name') }}</th>
              <th>{{ $t('general.date') }}</th>
              <th>{{ $t('wfo.exception_category') }}</th>
              <th>{{ $t('general.status') }}</th>
              <th>{{ $t('wfo.makeup_date') }}</th>
              <th>{{ $t('general.actions') }}</th>
            </tr>
          </thead>
          <tbody>
            <tr v-for="item in rows" :key="item.id" class="wfo-exception-row">
              <td>
                {{ item.employee.firstName }} {{ item.employee.lastName }}
              </td>
              <td>{{ formatApiDate(item.date) }}</td>
              <td>
                {{
                  $t(`wfo.exception_category_${item.category.toLowerCase()}`)
                }}
              </td>
              <td>
                {{ $t(`wfo.exception_status_${item.status.toLowerCase()}`) }}
              </td>
              <td>{{ formatApiDate(item.makeupDate) }}</td>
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
    <exception-detail
      v-if="selected"
      :exception="selected"
      :is-hr="isHr"
      :auth-emp-number="authEmpNumber"
      @close="selected = null"
      @saved="onSaved"
    />
    <raise-exception v-if="raising" @close="raising = false" @saved="onSaved" />
  </div>
</template>

<script>
import {computed, ref} from 'vue';
import usePaginate from '@/core/util/composable/usePaginate';
import {APIService} from '@/core/util/services/api.service';
import useWfoDate from '@/orangehrmWfoPlugin/util/useWfoDate';
import {loadWfoLookups} from '@/orangehrmWfoPlugin/util/lookups';
import ExceptionDetail from '@/orangehrmWfoPlugin/components/ExceptionDetail';
import RaiseException from '@/orangehrmWfoPlugin/components/RaiseException';

const STATUSES = [
  'PENDING',
  'APPROVED_MAKEUP',
  'APPROVED_WAIVED',
  'REJECTED',
  'CANCELLED',
];
const CATEGORIES = ['PERSONAL', 'ILLNESS', 'OFFICIAL', 'OTHER'];

/**
 * WFO › Requests for WFO HR and viewers (FR-7.10): the exceptions of every employee, pending first. Home-town
 * requests and block plans get their own tabs in later steps
 */
export default {
  name: 'WfoRequests',
  components: {
    'exception-detail': ExceptionDetail,
    'raise-exception': RaiseException,
  },
  props: {
    // WfoHr decides, cancels and raises; WfoViewer only reads
    isHr: {
      type: Boolean,
      default: false,
    },
    authEmpNumber: {
      type: Number,
      default: null,
    },
  },

  setup() {
    const {formatApiDate} = useWfoDate();
    const filters = ref({
      status: null,
      category: null,
      fromDate: null,
      toDate: null,
      location: null,
    });
    const http = new APIService(
      window.appGlobal.baseUrl,
      '/api/v2/wfo/exceptions',
    );
    const query = computed(() => ({
      pendingFirst: true,
      status: filters.value.status?.id,
      category: filters.value.category?.id,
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
      raising: false,
    };
  },

  computed: {
    rows() {
      return this.items?.data ?? [];
    },
    statusOptions() {
      return STATUSES.map((id) => ({
        id,
        label: this.$t(`wfo.exception_status_${id.toLowerCase()}`),
      }));
    },
    categoryOptions() {
      return CATEGORIES.map((id) => ({
        id,
        label: this.$t(`wfo.exception_category_${id.toLowerCase()}`),
      }));
    },
  },

  created() {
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
      this.raising = false;
      this.execQuery();
    },
  },
};
</script>

<style src="./wfo.scss" lang="scss" scoped></style>
