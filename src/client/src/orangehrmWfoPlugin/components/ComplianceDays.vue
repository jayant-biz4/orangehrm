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
        {{ $t('wfo.days_of', {name: employee.name}) }}
      </oxd-text>
    </div>
    <oxd-divider />
    <div class="wfo-rule-table-wrap">
      <table v-if="days.length" class="wfo-rule-table">
        <thead>
          <tr>
            <th>{{ $t('general.date') }}</th>
            <th>{{ $t('general.status') }}</th>
            <th>{{ $t('wfo.details') }}</th>
            <th>{{ $t('wfo.correction') }}</th>
            <th>{{ $t('wfo.exceptions') }}</th>
          </tr>
        </thead>
        <tbody>
          <tr v-for="day in days" :key="day.date" class="wfo-compliance-day">
            <td>{{ formatApiDate(day.date) }}</td>
            <td>{{ $t(`wfo.status_${day.status.toLowerCase()}`) }}</td>
            <td>{{ dayDetails(day) }}</td>
            <td>
              <template v-if="day.correction">
                {{
                  day.correction.present
                    ? $t('wfo.correction_present')
                    : $t('wfo.correction_absent')
                }}: {{ day.correction.reason }}
              </template>
            </td>
            <td>
              <template v-if="day.exception">
                {{
                  $t(
                    `wfo.exception_status_${day.exception.status.toLowerCase()}`,
                  )
                }}
                {{
                  day.exception.makeupDate
                    ? `(${formatApiDate(day.exception.makeupDate)})`
                    : ''
                }}
              </template>
            </td>
          </tr>
        </tbody>
      </table>
      <oxd-text v-else-if="!isLoading" tag="p" class="wfo-hint">
        {{ $t('wfo.no_days_yet') }}
      </oxd-text>
    </div>
    <oxd-pagination
      v-if="showPaginator"
      v-model:current="currentPage"
      :length="pages"
    />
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
import usePaginate from '@/core/util/composable/usePaginate';
import {APIService} from '@/core/util/services/api.service';
import useWfoDate from '@/orangehrmWfoPlugin/util/useWfoDate';

/**
 * The compliance report's drill-down (FR-9.5): the employee's stored days in the report's range and filters,
 * with the day's correction and exception
 */
export default {
  name: 'WfoComplianceDays',
  components: {
    'oxd-dialog': OxdDialog,
  },
  props: {
    // A report row: {empNumber, name, ...}
    employee: {
      type: Object,
      required: true,
    },
    // The report's query (fromDate, toDate and the other filters)
    filters: {
      type: Object,
      required: true,
    },
  },
  emits: ['close'],

  setup(props) {
    const {formatApiDate} = useWfoDate();
    const http = new APIService(
      window.appGlobal.baseUrl,
      `/api/v2/wfo/reports/compliance/${props.employee.empNumber}/days`,
    );
    const {showPaginator, currentPage, pages, response, isLoading} =
      usePaginate(http, {query: props.filters, toastNoRecords: false});
    return {
      formatApiDate,
      showPaginator,
      currentPage,
      pages,
      isLoading,
      response,
    };
  },

  computed: {
    days() {
      return this.response?.data ?? [];
    },
  },

  methods: {
    dayDetails(day) {
      if (day.makeupFor) {
        return this.$t('wfo.makes_up_for', {
          date: this.formatApiDate(day.makeupFor),
        });
      }
      if (day.makeupDay) {
        return this.$t('wfo.made_up_on', {
          date: this.formatApiDate(day.makeupDay),
        });
      }
      if (day.status === 'MISSED_OPEN' && day.windowEnd) {
        return this.$t('wfo.make_up_by', {
          date: this.formatApiDate(day.windowEnd),
        });
      }
      return day.statusReason
        ? this.$t(`wfo.day_reason_${day.statusReason.toLowerCase()}`)
        : '';
    },
    onClose() {
      this.$emit('close');
    },
  },
};
</script>

<style src="../pages/wfo.scss" lang="scss" scoped></style>
