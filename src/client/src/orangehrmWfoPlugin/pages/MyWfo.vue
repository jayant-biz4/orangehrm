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
        {{ $t('wfo.my_wfo') }}
      </oxd-text>
      <oxd-divider />
      <oxd-text v-if="loadFailed" tag="p" class="wfo-my-wfo-text">
        {{ $t('general.unexpected_error') }}
      </oxd-text>
      <template v-if="summary">
        <oxd-text v-if="!summary.started" tag="p" class="wfo-my-wfo-text">
          {{
            summary.goLiveDate
              ? $t('wfo.wfo_starts_on', {
                  date: formatApiDate(summary.goLiveDate),
                })
              : $t('wfo.wfo_start_date_not_set')
          }}
        </oxd-text>
        <oxd-text v-if="summary.exempt" tag="p" class="wfo-my-wfo-text">
          {{ $t('wfo.you_are_exempt') }}
        </oxd-text>
        <oxd-text v-else-if="!summary.policy" tag="p" class="wfo-my-wfo-text">
          {{ $t('wfo.no_policy_assigned') }}
        </oxd-text>
        <template v-else>
          <oxd-text tag="p" class="wfo-my-wfo-text">
            {{ $t('wfo.policy') }}: {{ summary.policy.name }}
          </oxd-text>
          <oxd-text tag="p" class="wfo-my-wfo-text">
            {{
              $t('wfo.policy_summary', {
                days: summary.policy.requiredDays,
                period: $t(`wfo.period_${summary.policy.period.toLowerCase()}`),
                type: $t(
                  `wfo.type_${summary.policy.scheduleType.toLowerCase()}`,
                ),
              })
            }}
          </oxd-text>
        </template>
        <oxd-text v-if="summary.upcoming" tag="p" class="wfo-my-wfo-text">
          {{
            $t('wfo.upcoming_policy', {
              date: formatApiDate(summary.upcoming.effectiveFrom),
              policy: summary.upcoming.exempt
                ? $t('wfo.exempt')
                : summary.upcoming.policyName,
            })
          }}
        </oxd-text>
        <oxd-text v-if="summary.schedule" tag="p" class="wfo-my-wfo-text">
          {{ $t('wfo.office_days') }}:
          {{ summary.schedule.weekdays.join(', ') }}
        </oxd-text>
        <oxd-text v-if="summary.clientPosting" tag="p" class="wfo-my-wfo-text">
          {{
            $t('wfo.client_posting_summary', {
              client: summary.clientPosting.clientName,
              from: formatApiDate(summary.clientPosting.fromDate),
              to: summary.clientPosting.toDate
                ? formatApiDate(summary.clientPosting.toDate)
                : $t('wfo.open_ended'),
            })
          }}
        </oxd-text>
      </template>
    </div>
    <template v-if="showResults">
      <br />
      <div class="orangehrm-card-container">
        <oxd-text tag="h6" class="orangehrm-main-title">
          {{ $t('wfo.period_results') }}
        </oxd-text>
        <oxd-divider />
        <oxd-text tag="p" class="wfo-my-wfo-text wfo-hint">
          {{ $t('wfo.results_update_nightly') }}
          {{
            $t('wfo.results_as_of', {
              date: formatApiDate(summary.resultsAsOf),
            })
          }}
        </oxd-text>
        <div v-if="periods.length" class="wfo-period-cards">
          <div
            v-for="period in periods"
            :key="period.periodStart"
            class="wfo-period-card"
          >
            <oxd-text tag="h6" class="wfo-period-card-title">
              {{
                $t('wfo.period_dates', {
                  from: formatApiDate(period.periodStart),
                  to: formatApiDate(period.periodEnd),
                })
              }}
            </oxd-text>
            <oxd-text tag="p" class="wfo-my-wfo-text">
              {{ $t(`wfo.status_${period.status.toLowerCase()}`) }}
            </oxd-text>
            <oxd-text tag="p">
              {{ $t('wfo.required_office_days') }}: {{ period.required }}
            </oxd-text>
            <oxd-text tag="p">
              {{ $t('wfo.days_in_office') }}: {{ period.achieved }}
            </oxd-text>
            <oxd-text tag="p">
              {{ $t('wfo.status_excused') }}: {{ period.excused }}
            </oxd-text>
            <oxd-text tag="p">
              {{ $t('wfo.status_made_up') }}: {{ period.madeUp }}
            </oxd-text>
            <oxd-text tag="p">
              {{ $t('wfo.open_misses') }}: {{ period.openMisses }}
            </oxd-text>
            <oxd-text tag="p">
              {{ $t('wfo.violations') }}: {{ period.violations }}
            </oxd-text>
          </div>
        </div>
        <oxd-text v-else tag="p" class="wfo-my-wfo-text">
          {{ $t('wfo.no_period_results') }}
        </oxd-text>
      </div>
      <br />
      <div class="orangehrm-card-container">
        <oxd-text tag="h6" class="orangehrm-main-title">
          {{ $t('wfo.upcoming_office_days') }}
        </oxd-text>
        <oxd-divider />
        <ul v-if="summary.upcomingDays.length" class="wfo-upcoming-days">
          <li v-for="date in summary.upcomingDays" :key="date">
            <oxd-text tag="span">{{ formatApiDate(date) }}</oxd-text>
          </li>
        </ul>
        <oxd-text v-else tag="p" class="wfo-my-wfo-text">
          {{ $t('wfo.no_upcoming_office_days') }}
        </oxd-text>
        <oxd-text tag="h6" class="orangehrm-main-title">
          {{ $t('wfo.open_makeups') }}
        </oxd-text>
        <oxd-divider />
        <template v-if="summary.openMakeUps.length">
          <oxd-text
            v-for="makeUp in summary.openMakeUps"
            :key="makeUp.date"
            tag="p"
            class="wfo-my-wfo-text"
          >
            {{ formatApiDate(makeUp.date)
            }}{{
              makeUp.windowEnd
                ? `: ${$t('wfo.make_up_by', {
                    date: formatApiDate(makeUp.windowEnd),
                  })}`
                : ''
            }}
          </oxd-text>
        </template>
        <oxd-text v-else tag="p" class="wfo-my-wfo-text">
          {{ $t('wfo.no_open_makeups') }}
        </oxd-text>
      </div>
      <br />
      <div class="orangehrm-paper-container">
        <div class="orangehrm-header-container">
          <oxd-text tag="h6" class="orangehrm-main-title">
            {{ $t('wfo.day_results') }}
          </oxd-text>
        </div>
        <div class="orangehrm-container">
          <oxd-card-table
            :headers="dayHeaders"
            :items="dayRows"
            :clickable="false"
            :loading="isLoading"
            row-decorator="oxd-table-decorator-card"
          />
          <oxd-text
            v-if="!isLoading && !dayRows.length"
            tag="p"
            class="wfo-my-wfo-text"
          >
            {{ $t('wfo.no_days_yet') }}
          </oxd-text>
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
    <template v-if="summary">
      <br />
      <div class="orangehrm-paper-container">
        <div class="orangehrm-header-container">
          <oxd-text tag="h6" class="orangehrm-main-title">
            {{ $t('wfo.my_applications') }}
          </oxd-text>
        </div>
        <div class="orangehrm-container wfo-rule-table-wrap">
          <table v-if="applicationRows.length" class="wfo-rule-table">
            <thead>
              <tr>
                <th>{{ $t('general.date') }}</th>
                <th>{{ $t('wfo.exception_category') }}</th>
                <th>{{ $t('general.status') }}</th>
                <th>{{ $t('wfo.makeup_date') }}</th>
                <th>{{ $t('wfo.decision_comment') }}</th>
                <th>{{ $t('general.attachments') }}</th>
                <th>{{ $t('general.actions') }}</th>
              </tr>
            </thead>
            <tbody>
              <tr
                v-for="item in applicationRows"
                :key="item.id"
                class="wfo-application"
              >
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
                <td>{{ item.decisionComment ?? '' }}</td>
                <td>
                  <a
                    v-for="file in attachments[item.id] ?? []"
                    :key="file.id"
                    :href="attachmentUrl(file.id)"
                    target="_blank"
                    rel="noopener"
                    class="wfo-attachment-link"
                  >
                    {{ file.fileName }}
                  </a>
                </td>
                <td>
                  <oxd-button
                    v-if="item.status === 'PENDING'"
                    class="wfo-cancel"
                    display-type="text"
                    size="medium"
                    :label="$t('general.cancel')"
                    @click="onCancelApplication(item.id)"
                  />
                </td>
              </tr>
            </tbody>
          </table>
          <oxd-text
            v-else-if="!applicationsLoading"
            tag="p"
            class="wfo-my-wfo-text"
          >
            {{ $t('wfo.no_applications') }}
          </oxd-text>
        </div>
        <div class="orangehrm-bottom-container">
          <oxd-pagination
            v-if="applicationsShowPaginator"
            v-model:current="applicationsCurrentPage"
            :length="applicationsPages"
          />
        </div>
      </div>
    </template>
  </div>
</template>

<script>
import {computed, ref} from 'vue';
import usePaginate from '@/core/util/composable/usePaginate';
import {APIService} from '@/core/util/services/api.service';
import useWfoDate from '@/orangehrmWfoPlugin/util/useWfoDate';

export default {
  name: 'WfoMyWfo',

  setup() {
    const summary = ref(null);
    const loadFailed = ref(false);
    const {formatApiDate} = useWfoDate();
    const http = new APIService(
      window.appGlobal.baseUrl,
      '/api/v2/wfo/my/summary',
    );
    // Results show once WFO has started, and not to an exempt employee
    const showResults = computed(
      () => !!summary.value?.started && !summary.value.exempt,
    );
    const periods = computed(() =>
      [summary.value?.currentPeriod, summary.value?.previousPeriod].filter(
        (period) => period,
      ),
    );
    // The caller's own days, newest first; the API takes no employee
    const {showPaginator, currentPage, pages, response, isLoading, execQuery} =
      usePaginate(
        new APIService(window.appGlobal.baseUrl, '/api/v2/wfo/my/days'),
        {prefetch: false, toastNoRecords: false},
      );
    // The caller's exception applications (FR-7.10), newest date first
    const applicationsHttp = new APIService(
      window.appGlobal.baseUrl,
      '/api/v2/wfo/my/exceptions',
    );
    const {
      showPaginator: applicationsShowPaginator,
      currentPage: applicationsCurrentPage,
      pages: applicationsPages,
      response: applications,
      isLoading: applicationsLoading,
      execQuery: execApplications,
    } = usePaginate(applicationsHttp, {
      prefetch: false,
      toastNoRecords: false,
      pageSize: 10,
    });
    // The API service already shows the error toast; the page says so too
    http
      .getAll()
      .then(({data}) => {
        summary.value = data.data;
        execApplications();
        if (showResults.value) {
          execQuery();
        }
      })
      .catch(() => {
        loadFailed.value = true;
      });

    return {
      summary,
      loadFailed,
      showResults,
      periods,
      formatApiDate,
      showPaginator,
      currentPage,
      pages,
      isLoading,
      days: response,
      applicationsHttp,
      applicationsShowPaginator,
      applicationsCurrentPage,
      applicationsPages,
      applications,
      applicationsLoading,
      execApplications,
    };
  },

  data() {
    return {
      // Attachment metadata by exception id, for the applications on the page
      attachments: {},
      dayHeaders: [
        {name: 'date', title: this.$t('general.date'), style: {flex: 1}},
        {name: 'status', title: this.$t('general.status'), style: {flex: 2}},
        {
          name: 'deviceIn',
          title: this.$t('wfo.first_device_punch'),
          style: {flex: 1},
        },
        {
          name: 'deviceOut',
          title: this.$t('wfo.last_device_punch'),
          style: {flex: 1},
        },
        {name: 'details', title: this.$t('wfo.details'), style: {flex: 2}},
      ],
    };
  },

  computed: {
    applicationRows() {
      return this.applications?.data ?? [];
    },
    dayRows() {
      return (this.days?.data ?? []).map((day) => ({
        date: this.formatApiDate(day.date),
        status: this.$t(`wfo.status_${day.status.toLowerCase()}`),
        deviceIn: day.deviceIn ?? '',
        deviceOut: day.deviceOut ?? '',
        details: this.dayDetails(day),
      }));
    },
  },

  watch: {
    applicationRows(rows) {
      // One small call per application on the page (at most 10); the list API carries no attachments
      rows.forEach((row) => {
        new APIService(
          window.appGlobal.baseUrl,
          `/api/v2/wfo/my/exceptions/${row.id}/attachments`,
        )
          .getAll()
          .then(({data}) => {
            this.attachments[row.id] = data.data;
          })
          .catch(() => {
            // The API service shows the error toast
            this.attachments[row.id] = [];
          });
      });
    },
  },

  methods: {
    attachmentUrl(id) {
      return `${window.appGlobal.baseUrl}/wfo/attachments/${id}?view=1`;
    },
    onCancelApplication(id) {
      this.applicationsHttp
        .update(id, {status: 'CANCELLED'})
        .then(() => {
          this.$toast.updateSuccess();
          return this.execApplications();
        })
        .catch(() => {
          // The API service shows the error toast
        });
    },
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
  },
};
</script>

<style src="./wfo.scss" lang="scss" scoped></style>
