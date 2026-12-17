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
      <h6 class="wfo-card-title">{{ $t('wfo.upcoming_office_days') }}</h6>
      <div class="wfo-legend">
        <span v-for="item in legend" :key="item.modifier">
          <i class="wfo-swatch" :class="item.modifier" />{{ $t(item.label) }}
        </span>
      </div>
    </div>
    <div class="wfo-upcoming-weeks">
      <div
        v-for="week in weeks"
        :key="week.monday"
        class="wfo-upcoming-week"
        :style="{flex: `${week.tiles.length} 1 0`}"
      >
        <div class="wfo-week-label">
          {{ $t('wfo.week_of', {date: formatApiDate(week.monday)}) }}
        </div>
        <div class="wfo-upcoming-grid">
          <div
            v-for="tile in week.tiles"
            :key="tile.date"
            class="wfo-upcoming-tile"
            :class="tile.modifier"
          >
            <span class="wfo-dow">{{ tile.weekday }}</span>
            <span class="wfo-dnum">{{ tile.dayNumber }}</span>
            <span v-if="tile.note" class="wfo-tile-note" :title="tile.note">
              {{ tile.note }}
            </span>
          </div>
        </div>
      </div>
    </div>
  </section>
</template>

<script>
import useWfoDate from '@/orangehrmWfoPlugin/util/useWfoDate';
import {
  dayOfMonth,
  mondayOf,
  weekdayShort,
} from '@/orangehrmWfoPlugin/util/weekDays';

const LEGEND = [
  {modifier: '', label: 'wfo.legend_office_day'},
  {modifier: '--holiday', label: 'wfo.legend_holiday'},
  {modifier: '--optional-holiday', label: 'wfo.legend_optional_holiday'},
  {modifier: '--exception', label: 'wfo.legend_exception_applied'},
  {modifier: '--makeup', label: 'wfo.legend_makeup_day'},
];

export default {
  name: 'WfoUpcomingOfficeDays',

  props: {
    days: {
      type: Array,
      required: true,
    },
  },

  setup() {
    const {formatApiDate} = useWfoDate();
    return {formatApiDate, legend: LEGEND};
  },

  computed: {
    weeks() {
      const weeks = [];
      this.days.forEach((day) => {
        const monday = mondayOf(day.date);
        let week = weeks.find((item) => item.monday === monday);
        if (!week) {
          week = {monday, tiles: []};
          weeks.push(week);
        }
        week.tiles.push({
          date: day.date,
          weekday: weekdayShort(day.date),
          dayNumber: dayOfMonth(day.date),
          ...this.tileStyle(day),
        });
      });
      return weeks;
    },
  },

  methods: {
    // One state wins: a holiday, then an applied exception, then an optional holiday, then a make-up
    tileStyle(day) {
      if (day.holiday) {
        return {
          modifier: '--holiday',
          note: day.holiday.half
            ? this.$t('wfo.half_holiday')
            : day.holiday.name,
        };
      }
      if (day.exception) {
        return {
          modifier: '--exception',
          note: this.$t(
            `wfo.exception_status_${day.exception.status.toLowerCase()}`,
          ),
        };
      }
      if (day.optionalHoliday) {
        return {
          modifier: '--optional-holiday',
          note: day.optionalHoliday.name,
        };
      }
      if (day.kind === 'MAKEUP') {
        return {modifier: '--makeup', note: this.$t('wfo.legend_makeup_day')};
      }
      return {modifier: '', note: ''};
    },
  },
};
</script>

<style lang="scss" scoped>
@import './wfoDashboard';
.wfo-legend {
  display: flex;
  gap: 14px;
  flex-wrap: wrap;
  font-size: 12px;
  color: #5d616b;
  span {
    display: flex;
    align-items: center;
    gap: 6px;
  }
}
.wfo-swatch {
  width: 12px;
  height: 12px;
  border-radius: 3px;
  background: #fff;
  border: 1.5px solid #c9ccd4;
  &.--holiday {
    background: #ece6fb;
    border-color: #7b61c9;
  }
  &.--optional-holiday {
    background: #fff7dd;
    border: 1.5px dashed #b08400;
  }
  &.--exception {
    background: #e5f0fb;
    border-color: #2f6fb5;
  }
  &.--makeup {
    border-color: #ff7b1d;
  }
}
.wfo-upcoming-weeks {
  display: flex;
  gap: 12px;
}
.wfo-upcoming-week {
  min-width: 0;
  border: 1px solid #e3e4ea;
  border-radius: 12px;
  padding: 6px 10px 10px;
  display: flex;
  flex-direction: column;
  gap: 5px;
}
.wfo-week-label {
  font-size: 12px;
  font-weight: 700;
  color: #5d616b;
}
.wfo-upcoming-grid {
  display: grid;
  grid-template-columns: repeat(auto-fit, minmax(54px, 1fr));
  gap: 8px;
}
.wfo-upcoming-tile {
  box-sizing: border-box;
  height: 72px;
  min-width: 0;
  border-radius: 12px;
  display: flex;
  flex-direction: column;
  align-items: center;
  justify-content: center;
  gap: 3px;
  background: #fff;
  border: 1.5px solid #c9ccd4;
  color: #30333a;
  &.--holiday {
    background: #ece6fb;
    border-color: #7b61c9;
    color: #4b3592;
  }
  &.--optional-holiday {
    background: #fff7dd;
    border: 1.5px dashed #b08400;
    color: #6e5300;
  }
  &.--exception {
    background: #e5f0fb;
    border-color: #2f6fb5;
    color: #1d4f86;
  }
  &.--makeup {
    border-color: #ff7b1d;
    color: #9a4508;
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
  max-width: 100%;
  padding: 0 4px;
  box-sizing: border-box;
  font-size: 11px;
  font-weight: 700;
  white-space: nowrap;
  overflow: hidden;
  text-overflow: ellipsis;
}
</style>
