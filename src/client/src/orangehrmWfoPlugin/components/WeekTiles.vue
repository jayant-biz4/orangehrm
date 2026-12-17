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
    <div class="wfo-card-head">
      <h6 class="wfo-card-title">
        {{ $t('wfo.this_week_office') }}
      </h6>
      <span class="wfo-week-count">
        {{ $t('wfo.office_days_done', {done: doneCount, total: officeCount}) }}
      </span>
    </div>
    <div class="wfo-week-grid" :style="{'--tiles': days.length}">
      <div
        v-for="day in tiles"
        :key="day.date"
        class="wfo-week-tile"
        :class="[day.modifier, {'--today': day.isToday}]"
        :title="day.title"
      >
        <span class="wfo-dow">{{
          day.isToday
            ? $t('wfo.weekday_today', {weekday: day.weekday})
            : day.weekday
        }}</span>
        <span class="wfo-dnum">{{ day.dayNumber }}</span>
        <wfo-status-icon v-if="day.kind" :kind="day.kind" />
        <span v-else-if="day.modifier === '--remote'" class="wfo-tile-note">
          {{ $t('wfo.remote_day') }}
        </span>
        <span v-if="day.title" class="wfo-sr-only">{{ day.title }}</span>
      </div>
    </div>
  </section>
</template>

<script>
import {
  dayOfMonth,
  statusKind,
  weekdayShort,
} from '@/orangehrmWfoPlugin/util/weekDays';
import WfoStatusIcon from '@/orangehrmWfoPlugin/components/WfoStatusIcon';

const DONE_STATUSES = [
  'ATTENDED',
  'ATTENDED_MANUAL',
  'MADE_UP',
  'EXCUSED',
  'EXCUSED_PENDING',
];

export default {
  name: 'WfoWeekTiles',

  components: {'wfo-status-icon': WfoStatusIcon},

  props: {
    days: {
      type: Array,
      required: true,
    },
  },

  computed: {
    officeCount() {
      return this.days.filter((day) => day.officeDay).length;
    },
    doneCount() {
      return this.days.filter(
        (day) => day.officeDay && DONE_STATUSES.includes(day.status),
      ).length;
    },
    tiles() {
      return this.days.map((day) => {
        const kind = day.officeDay ? statusKind(day.status) : null;
        let modifier = '--pending';
        if (!day.officeDay) {
          modifier = '--remote';
        } else if (kind) {
          modifier = `--${kind}`;
        }
        return {
          date: day.date,
          isToday: day.isToday,
          weekday: weekdayShort(day.date),
          dayNumber: dayOfMonth(day.date),
          kind,
          modifier,
          // Screen readers get the status the icon shows
          title: kind ? this.$t(`wfo.status_${day.status.toLowerCase()}`) : '',
        };
      });
    },
  },
};
</script>

<style lang="scss" scoped>
@import './wfoDashboard';
.wfo-week-count {
  font-size: 13px;
  font-weight: 700;
  color: #2f6f3e;
}
.wfo-week-grid {
  display: grid;
  grid-template-columns: repeat(var(--tiles, 5), minmax(0, 1fr));
  gap: 10px;
}
.wfo-week-tile {
  box-sizing: border-box;
  height: 84px;
  border-radius: 12px;
  display: flex;
  flex-direction: column;
  align-items: center;
  justify-content: center;
  gap: 3px;
  background: #fff;
  border: 1px solid #c9ccd4;
  color: #30333a;
  &.--remote {
    background: #f4f4f7;
    border-color: #f4f4f7;
    color: #8a8e98;
  }
  &.--attended {
    background: #e7f4ea;
    border-color: #b7dcc0;
    color: #1f5a2c;
  }
  &.--today {
    background: #fff4eb;
    color: #9a4508;
    border: 2px solid #ff7b1d;
  }
}
.wfo-dow {
  font-size: 12px;
  font-weight: 700;
  letter-spacing: 0.04em;
  text-transform: uppercase;
}
.wfo-dnum {
  font-size: 22px;
  font-weight: 800;
  line-height: 1;
}
.wfo-tile-note {
  font-size: 11px;
}
</style>
