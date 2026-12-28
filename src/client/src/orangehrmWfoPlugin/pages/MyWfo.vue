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
  <div class="orangehrm-background-container wfo-root wfo-my-wfo">
    <oxd-text v-if="loadFailed" tag="p" class="wfo-my-wfo-text">
      {{ $t('general.unexpected_error') }}
    </oxd-text>
    <template v-if="summary">
      <div v-if="banners.length" class="wfo-my-wfo-banner">
        <oxd-text v-for="banner in banners" :key="banner" tag="span">
          {{ banner }}
        </oxd-text>
      </div>
      <template v-if="showResults">
        <div class="wfo-dashboard-top">
          <week-tiles :days="summary.thisWeek ?? []" />
          <section class="wfo-card wfo-today">
            <h6 class="wfo-card-title">
              {{ $t('wfo.today_date', {date: formatApiDate(today.date)}) }}
            </h6>
            <div class="wfo-today-body">
              <wfo-status-icon
                v-if="todayKind"
                :kind="todayKind"
                class="wfo-today-icon"
              />
              <span v-else class="wfo-today-circle" />
              <div>
                <div class="wfo-today-state">{{ todayState }}</div>
                <div v-if="today.punchIn" class="wfo-today-sub">
                  {{ $t('wfo.punched_in_at', {time: today.punchIn}) }}
                </div>
              </div>
            </div>
            <div v-if="today.nextOfficeDay" class="wfo-today-next">
              {{ nextOfficeDayText }}
            </div>
          </section>
        </div>
        <upcoming-office-days :days="summary.upcomingOfficeDays ?? []" />
        <missed-days-list :days="summary.missedDays ?? []" />
        <oxd-text tag="p" class="wfo-hint">
          {{ $t('wfo.results_update_nightly') }}
          {{
            $t('wfo.results_as_of', {
              date: formatApiDate(summary.resultsAsOf),
            })
          }}
        </oxd-text>
      </template>
      <div v-if="summary.showOtherRequestsLink" class="wfo-other-requests-row">
        <a class="wfo-other-requests" href="#" @click.prevent="applying = true">
          {{ $t('wfo.other_requests') }}
        </a>
      </div>
      <hometown-apply
        v-if="applying"
        :max-file-size="maxFileSize"
        @close="applying = false"
        @saved="onHometownSaved"
      />
      <my-hometown-requests ref="hometownList" :max-file-size="maxFileSize" />
    </template>
  </div>
</template>

<script>
import {computed, ref} from 'vue';
import {APIService} from '@/core/util/services/api.service';
import useWfoDate from '@/orangehrmWfoPlugin/util/useWfoDate';
import {statusKind} from '@/orangehrmWfoPlugin/util/weekDays';
import MissedDaysList from '@/orangehrmWfoPlugin/components/MissedDaysList';
import UpcomingOfficeDays from '@/orangehrmWfoPlugin/components/UpcomingOfficeDays';
import WeekTiles from '@/orangehrmWfoPlugin/components/WeekTiles';
import WfoStatusIcon from '@/orangehrmWfoPlugin/components/WfoStatusIcon';
import HometownApply from '@/orangehrmWfoPlugin/components/HometownApply';
import MyHometownRequests from '@/orangehrmWfoPlugin/components/MyHometownRequests';

const NO_TODAY = {
  date: null,
  officeDay: false,
  status: null,
  punchIn: null,
  holiday: null,
  leave: null,
  exception: null,
  nextOfficeDay: null,
};

export default {
  name: 'WfoMyWfo',

  components: {
    'week-tiles': WeekTiles,
    'upcoming-office-days': UpcomingOfficeDays,
    'missed-days-list': MissedDaysList,
    'wfo-status-icon': WfoStatusIcon,
    'hometown-apply': HometownApply,
    'my-hometown-requests': MyHometownRequests,
  },

  props: {
    // Bytes per home-town document (wfo.attachment_max_mb)
    maxFileSize: {
      type: Number,
      default: null,
    },
  },

  setup() {
    const summary = ref(null);
    const loadFailed = ref(false);
    const {formatApiDate} = useWfoDate();
    // Results show once WFO has started, and not to an exempt employee
    const showResults = computed(
      () => !!summary.value?.started && !summary.value.exempt,
    );
    // The API service already shows the error toast; the page says so too
    new APIService(window.appGlobal.baseUrl, '/api/v2/wfo/my/summary')
      .getAll()
      .then(({data}) => {
        summary.value = data.data;
      })
      .catch(() => {
        loadFailed.value = true;
      });

    return {summary, loadFailed, showResults, formatApiDate};
  },

  data() {
    return {
      // The home-town form, opened from "Other requests"
      applying: false,
    };
  },

  computed: {
    banners() {
      const summary = this.summary;
      const banners = [];
      if (!summary.started) {
        banners.push(
          summary.goLiveDate
            ? this.$t('wfo.wfo_starts_on', {
                date: this.formatApiDate(summary.goLiveDate),
              })
            : this.$t('wfo.wfo_start_date_not_set'),
        );
      }
      if (summary.exempt) {
        banners.push(this.$t('wfo.you_are_exempt'));
      } else if (!summary.policy) {
        banners.push(this.$t('wfo.no_policy_assigned'));
      }
      if (summary.clientPosting) {
        banners.push(
          this.$t('wfo.client_posting_summary', {
            client: summary.clientPosting.clientName,
            from: this.formatApiDate(summary.clientPosting.fromDate),
            to: summary.clientPosting.toDate
              ? this.formatApiDate(summary.clientPosting.toDate)
              : this.$t('wfo.open_ended'),
          }),
        );
      }
      return banners;
    },
    today() {
      return this.summary.today ?? NO_TODAY;
    },
    todayKind() {
      return this.today.officeDay ? statusKind(this.today.status) : null;
    },
    todayState() {
      if (!this.today.officeDay) {
        return this.$t('wfo.not_an_office_day');
      }
      if (this.todayKind === 'attended') {
        return this.$t('wfo.you_are_in');
      }
      if (this.today.status === 'NOT_YET') {
        return this.pendingTodayState() ?? this.$t('wfo.not_in_yet');
      }
      return this.$t(`wfo.status_${this.today.status.toLowerCase()}`);
    },
    nextOfficeDayText() {
      const next = this.today.nextOfficeDay;
      const date = this.formatApiDate(next.date);
      return this.$t('wfo.next_office_day', {
        date: next.holidayName ? `${date} (${next.holidayName})` : date,
      });
    },
  },

  methods: {
    onHometownSaved() {
      this.applying = false;
      this.$refs.hometownList.reload();
    },
    // Holiday, leave and an applied exception are only in the stored results after the night
    pendingTodayState() {
      const today = this.today;
      if (today.holiday && !today.holiday.half) {
        return this.$t('wfo.holiday_named', {name: today.holiday.name});
      }
      if (today.leave === 'FULL') {
        return this.$t('wfo.on_leave');
      }
      if (today.exception) {
        return this.$t(
          `wfo.exception_status_${today.exception.status.toLowerCase()}`,
        );
      }
      return null;
    },
  },
};
</script>

<style lang="scss" scoped>
@import '../components/wfoDashboard';
.wfo-my-wfo {
  display: flex;
  flex-direction: column;
  gap: 12px;
  padding-top: 12px;
  padding-bottom: 12px;
}
.wfo-my-wfo-banner {
  display: flex;
  flex-wrap: wrap;
  gap: 4px 16px;
  font-size: 13px;
}
.wfo-dashboard-top {
  display: flex;
  flex-wrap: wrap;
  gap: 12px;
  > .wfo-card {
    min-width: 0;
  }
  > .wfo-card:first-child {
    flex: 3 1 480px;
  }
  > .wfo-today {
    flex: 2 1 320px;
  }
}
.wfo-today-body {
  display: flex;
  align-items: center;
  gap: 14px;
}
.wfo-today-icon {
  width: 44px;
  height: 44px;
}
.wfo-today-circle {
  width: 44px;
  height: 44px;
  flex: none;
  border-radius: 50%;
  border: 3px solid #c9ccd4;
  box-sizing: border-box;
}
.wfo-today-state {
  font-size: 18px;
  font-weight: 800;
}
.wfo-today-sub {
  font-size: 14px;
  color: #5d616b;
}
.wfo-today-next {
  font-size: 13px;
  color: #5d616b;
  background: #f6f6f9;
  border-radius: 10px;
  padding: 8px 12px;
}
.wfo-other-requests-row {
  text-align: right;
}
.wfo-other-requests {
  font-size: 13px;
  font-weight: 700;
  color: #c2570c;
}
.wfo-hint {
  margin: 0;
  font-size: 12px;
  opacity: 0.75;
}
</style>
