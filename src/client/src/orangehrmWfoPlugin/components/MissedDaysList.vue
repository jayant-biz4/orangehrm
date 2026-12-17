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
  <section class="wfo-card">
    <h6 class="wfo-card-title">{{ $t('wfo.missed_office_days') }}</h6>
    <div v-if="rows.length" class="wfo-missed-table">
      <div class="wfo-missed-head">
        <span>{{ $t('general.date') }}</span>
        <span>{{ $t('general.status') }}</span>
        <span>{{ $t('wfo.exception_column') }}</span>
        <span></span>
      </div>
      <div
        v-for="row in rows"
        :key="row.date"
        class="wfo-missed-row"
        :class="row.modifier"
      >
        <span class="wfo-missed-date">{{ row.dateText }}</span>
        <span class="wfo-missed-status">
          <wfo-status-icon :kind="row.kind" small />
          <span>
            <b class="wfo-missed-label">{{ row.label }}</b>
            <template v-if="row.detail"> · {{ row.detail }}</template>
          </span>
        </span>
        <span>{{ row.exceptionText }}</span>
        <span class="wfo-missed-action">
          <a
            v-if="row.editUrl"
            :href="row.editUrl"
            class="wfo-missed-link"
            :aria-label="row.editLabel"
          >
            {{ $t('wfo.edit_exception_action') }}
          </a>
          <a
            v-else-if="row.applyUrl"
            :href="row.applyUrl"
            :aria-label="row.applyLabel"
            class="wfo-missed-link"
          >
            {{ $t('wfo.apply_exception_action') }}
          </a>
          <span v-else-if="row.tooLate" class="wfo-too-late">
            {{ $t('wfo.too_late_to_apply') }}
          </span>
        </span>
      </div>
    </div>
    <p v-else class="wfo-empty">{{ $t('wfo.no_missed_days') }}</p>
  </section>
</template>

<script>
import {urlFor} from '@/core/util/helper/url';
import useWfoDate from '@/orangehrmWfoPlugin/util/useWfoDate';
import {statusKind} from '@/orangehrmWfoPlugin/util/weekDays';
import WfoStatusIcon from '@/orangehrmWfoPlugin/components/WfoStatusIcon';

const APPLY_EXCEPTION_URL = '/wfo/applyException';

export default {
  name: 'WfoMissedDaysList',

  components: {'wfo-status-icon': WfoStatusIcon},

  props: {
    days: {
      type: Array,
      required: true,
    },
  },

  setup() {
    const {formatApiDate} = useWfoDate();
    return {formatApiDate};
  },

  computed: {
    rows() {
      return this.days.map((day) => ({
        dateText: this.formatApiDate(day.date),
        modifier: `--${day.status.toLowerCase().replace(/_/g, '-')}`,
        kind: statusKind(day.status),
        ...this.statusText(day),
        exceptionText: day.exception
          ? `${this.$t(
              `wfo.exception_status_${day.exception.status.toLowerCase()}`,
            )} · ${this.$t(
              `wfo.exception_category_${day.exception.category.toLowerCase()}`,
            )}`
          : this.$t('wfo.none'),
        editUrl: day.canEdit
          ? urlFor(APPLY_EXCEPTION_URL, {}, {id: day.exception.id})
          : null,
        applyUrl:
          !day.canEdit && day.canApply
            ? urlFor(APPLY_EXCEPTION_URL, {}, {date: day.date})
            : null,
        editLabel: this.$t('wfo.edit_exception_for_date', {
          date: this.formatApiDate(day.date),
        }),
        applyLabel: this.$t('wfo.apply_exception_for_date', {
          date: this.formatApiDate(day.date),
        }),
        tooLate:
          !day.canApply &&
          !day.exception &&
          ['MISSED_OPEN', 'VIOLATION'].includes(day.status),
      }));
    },
  },

  methods: {
    statusText(day) {
      switch (day.status) {
        case 'MADE_UP':
          return {
            label: day.makeupDay
              ? this.$t('wfo.made_up_on', {
                  date: this.formatApiDate(day.makeupDay),
                })
              : this.$t('wfo.status_made_up'),
            detail: day.flagNoApproval ? this.$t('wfo.no_approval') : '',
          };
        case 'VIOLATION':
          return {
            label: this.$t('wfo.status_violation'),
            detail: day.windowEnd
              ? this.$t('wfo.window_ended', {
                  date: this.formatApiDate(day.windowEnd),
                })
              : '',
          };
        case 'EXCUSED':
          return {
            label: this.$t('wfo.status_excused'),
            detail: this.$t('wfo.waived_by_hr'),
          };
        default:
          return {
            label: this.$t('wfo.missed'),
            detail: day.windowEnd
              ? this.$t('wfo.make_up_by', {
                  date: this.formatApiDate(day.windowEnd),
                })
              : '',
          };
      }
    },
  },
};
</script>

<style lang="scss" scoped>
@import './wfoDashboard';
.wfo-missed-row,
.wfo-missed-head {
  display: grid;
  grid-template-columns: 130px 1fr 240px 150px;
  align-items: center;
  gap: 12px;
  height: 40px;
  padding: 0 4px;
  border-top: 1px solid #eeeef2;
  font-size: 14px;
}
.wfo-missed-head {
  height: 26px;
  border-top: none;
  font-size: 12px;
  font-weight: 700;
  color: #6b6f79;
  text-transform: uppercase;
  letter-spacing: 0.04em;
}
.wfo-missed-date {
  font-weight: 700;
}
.wfo-missed-status {
  display: flex;
  align-items: center;
  gap: 8px;
  min-width: 0;
}
.wfo-missed-row.--missed-open .wfo-missed-label {
  color: #a12a22;
}
.wfo-missed-row.--made-up .wfo-missed-label {
  color: #8a5600;
}
.wfo-missed-row.--excused .wfo-missed-label {
  color: #1d4f86;
}
.wfo-missed-row.--violation .wfo-missed-label {
  color: #5b1e1a;
}
.wfo-missed-action {
  text-align: right;
}
.wfo-missed-link {
  display: inline-block;
  font-size: 13px;
  font-weight: 700;
  color: #c2570c;
  border: 1.5px solid #ff7b1d;
  border-radius: 18px;
  padding: 4px 12px;
  text-decoration: none;
  &:hover {
    background: #fff4eb;
  }
}
.wfo-too-late {
  font-size: 12px;
  color: #6b6f79;
}
.wfo-empty {
  margin: 0;
  color: #6b6f79;
}
</style>
