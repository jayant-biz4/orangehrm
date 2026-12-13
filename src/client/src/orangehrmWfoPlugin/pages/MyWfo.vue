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
  </div>
</template>

<script>
import {ref} from 'vue';
import {APIService} from '@/core/util/services/api.service';
import useWfoDate from '@/orangehrmWfoPlugin/util/useWfoDate';

export default {
  name: 'WfoMyWfo',

  setup() {
    const summary = ref(null);
    const {formatApiDate} = useWfoDate();
    const http = new APIService(
      window.appGlobal.baseUrl,
      '/api/v2/wfo/my/summary',
    );
    http.getAll().then(({data}) => {
      summary.value = data.data;
    });

    return {
      summary,
      formatApiDate,
    };
  },
};
</script>

<style src="./wfo.scss" lang="scss" scoped></style>
