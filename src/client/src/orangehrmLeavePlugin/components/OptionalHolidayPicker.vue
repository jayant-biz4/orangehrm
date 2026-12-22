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

<!-- Fork patch (optional holiday tiles): pick one optional holiday of a leave period -->
<template>
  <div class="orangehrm-optional-holiday-picker">
    <oxd-form-row>
      <oxd-grid :cols="4" class="orangehrm-full-width-grid">
        <oxd-grid-item>
          <leave-period-dropdown v-model="period" />
        </oxd-grid-item>
      </oxd-grid>
    </oxd-form-row>

    <div class="orangehrm-optional-holiday-header">
      <p class="orangehrm-optional-holiday-title">
        {{ $t('leave.choose_optional_holiday') }} *
      </p>
      <div class="orangehrm-optional-holiday-legend">
        <span v-for="item in legend" :key="item.state">
          <span :class="['--swatch', `--${item.state}`]"></span>
          {{ item.label }}
        </span>
      </div>
    </div>

    <div
      v-if="showBanner"
      class="orangehrm-optional-holiday-banner"
      role="status"
    >
      {{ $t('leave.optional_holiday_balance_used') }}
    </div>

    <div
      v-if="loadState === 'loading'"
      class="orangehrm-optional-holiday-loading"
    >
      <oxd-loading-spinner />
    </div>
    <div
      v-else-if="loadState === 'failed'"
      class="orangehrm-optional-holiday-error"
      role="alert"
    >
      {{ $t('leave.optional_holiday_load_failed') }}
    </div>
    <div
      v-else-if="tiles.length === 0"
      class="orangehrm-optional-holiday-empty"
    >
      {{ $t('leave.no_optional_holidays_in_period') }}
    </div>
    <div v-else class="orangehrm-optional-holiday-grid">
      <button
        v-for="tile in tiles"
        :key="tile.id"
        type="button"
        :class="['orangehrm-optional-holiday-tile', `--${tile.state}`]"
        :disabled="!tile.pickable"
        :aria-pressed="tile.state === 'selected' ? 'true' : 'false'"
        @click="onPick(tile)"
      >
        <span class="--head">
          <span class="--day">{{ tile.day }}</span>
          <svg
            v-if="tile.state === 'selected'"
            width="18"
            height="18"
            viewBox="0 0 24 24"
            fill="none"
            stroke="#B4500A"
            stroke-width="2.5"
            aria-hidden="true"
          >
            <path d="M5 12l5 5 9-10"></path>
          </svg>
        </span>
        <span class="--date">{{ tile.shortDate }}</span>
        <span class="--name">{{ tile.name }}</span>
        <span class="--note">{{ tile.note }}</span>
      </button>
    </div>
  </div>
</template>

<script>
import {OxdSpinner} from '@ohrm/oxd';
import {APIService} from '@/core/util/services/api.service';
import {formatDate, parseDate} from '@/core/util/helper/datefns';
import useLocale from '@/core/util/composable/useLocale';
import LeavePeriodDropdown from '@/orangehrmLeavePlugin/components/LeavePeriodDropdown';

const NOTE_KEYS = {
  available: 'leave.optional_holiday_available',
  selected: 'leave.optional_holiday_selected',
  pending: 'leave.pending_approval',
  scheduled: 'leave.scheduled',
  taken: 'leave.taken',
  past: 'leave.optional_holiday_past',
  blocked: 'leave.optional_holiday_no_balance',
};

export default {
  name: 'OptionalHolidayPicker',

  components: {
    'leave-period-dropdown': LeavePeriodDropdown,
    'oxd-loading-spinner': OxdSpinner,
  },

  props: {
    modelValue: {
      type: String,
      default: null,
    },
    empNumber: {
      type: Number,
      default: null,
    },
    allowExceed: {
      type: Boolean,
      default: false,
    },
  },

  emits: ['update:modelValue'],

  setup() {
    const http = new APIService(window.appGlobal.baseUrl, '');
    const {locale} = useLocale();
    return {http, locale};
  },

  data() {
    return {
      period: null,
      holidays: [],
      balance: null,
      loadState: 'loading',
      requestId: 0,
    };
  },

  computed: {
    isBlocked() {
      return !this.allowExceed && this.balance !== null && this.balance <= 0;
    },
    showBanner() {
      return this.isBlocked && this.holidays.length > 0;
    },
    tiles() {
      return this.holidays.map((holiday) => {
        let state = holiday.status;
        if (state === 'available' && this.isBlocked) {
          state = 'blocked';
        } else if (state === 'available' && holiday.date === this.modelValue) {
          state = 'selected';
        }
        const date = parseDate(holiday.date);
        return {
          id: holiday.id,
          date: holiday.date,
          name: holiday.name,
          state,
          pickable: state === 'available' || state === 'selected',
          day: formatDate(date, 'EEE', {locale: this.locale}),
          shortDate: formatDate(date, 'd MMM', {locale: this.locale}),
          note: this.$t(NOTE_KEYS[state]),
        };
      });
    },
    legend() {
      const states = ['available', 'selected', 'taken', 'pending', 'past'];
      if (this.showBanner) states.push('blocked');
      return states.map((state) => ({
        state,
        label:
          state === 'taken'
            ? `${this.$t('leave.scheduled')} / ${this.$t('leave.taken')}`
            : this.$t(NOTE_KEYS[state]),
      }));
    },
  },

  watch: {
    period(_, oldPeriod) {
      // The first period is the default one, not a change by the user
      if (oldPeriod) this.clearSelection();
      this.fetchPicks();
    },
    empNumber() {
      this.clearSelection();
      this.fetchPicks();
    },
  },

  beforeMount() {
    this.http
      .request({method: 'GET', url: '/api/v2/leave/leave-periods'})
      .then((response) => {
        const {data, meta} = response.data;
        const current = meta?.leavePeriodDefined
          ? meta.currentLeavePeriod
          : data[0];
        if (current) {
          this.period = {
            id: `${current.startDate}_${current.endDate}`,
            startDate: current.startDate,
            endDate: current.endDate,
          };
        } else {
          this.loadState = 'loaded';
        }
      })
      .catch(() => {
        this.loadState = 'failed';
      });
  },

  methods: {
    clearSelection() {
      if (this.modelValue !== null) {
        this.$emit('update:modelValue', null);
      }
    },
    fetchPicks() {
      if (!this.period) return;
      const requestId = ++this.requestId;
      const params = {
        fromDate: this.period.startDate,
        toDate: this.period.endDate,
      };
      if (this.empNumber) params.empNumber = this.empNumber;
      // Drop the old list so no tile of it can be picked while the new one loads
      this.holidays = [];
      this.balance = null;
      this.loadState = 'loading';
      this.http
        .request({
          method: 'GET',
          url: '/api/v2/leave/optional-holiday-picks',
          params,
        })
        .then((response) => {
          if (requestId !== this.requestId) return;
          const {data, meta} = response.data;
          this.holidays = data;
          this.balance = meta?.balance ?? null;
          this.loadState = 'loaded';
        })
        .catch(() => {
          if (requestId !== this.requestId) return;
          this.loadState = 'failed';
        });
    },
    onPick(tile) {
      if (!tile.pickable) return;
      this.$emit(
        'update:modelValue',
        tile.state === 'selected' ? null : tile.date,
      );
    },
  },
};
</script>

<style lang="scss" scoped>
.orangehrm-optional-holiday-header {
  display: flex;
  flex-wrap: wrap;
  justify-content: space-between;
  align-items: baseline;
  gap: 12px;
  margin-bottom: 14px;
}

.orangehrm-optional-holiday-title {
  margin: 0;
  font-size: 14px;
  font-weight: 700;
  color: #3b4559;
}

.orangehrm-optional-holiday-legend {
  display: flex;
  flex-wrap: wrap;
  gap: 16px;
  font-size: 12px;
  color: #4a5468;
  & > span {
    display: flex;
    align-items: center;
    gap: 6px;
  }
  .--swatch {
    width: 12px;
    height: 12px;
    border-radius: 3px;
    box-sizing: border-box;
  }
}

.orangehrm-optional-holiday-banner {
  background: #fff6e5;
  border: 1px solid #f2c46b;
  border-radius: 10px;
  padding: 12px 16px;
  font-size: 14px;
  color: #6b4a00;
  margin-bottom: 16px;
}

.orangehrm-optional-holiday-loading {
  display: flex;
  justify-content: center;
  padding: 32px;
}

.orangehrm-optional-holiday-error {
  border: 1px solid #f2b8b5;
  background: #fdecea;
  border-radius: 10px;
  padding: 12px 16px;
  font-size: 14px;
  color: #8a1c14;
}

.orangehrm-optional-holiday-empty {
  border: 1px dashed #b9c0cc;
  border-radius: 12px;
  padding: 32px;
  text-align: center;
  color: #4a5468;
  font-size: 14px;
}

.orangehrm-optional-holiday-grid {
  display: grid;
  grid-template-columns: repeat(auto-fill, minmax(190px, 1fr));
  gap: 14px;
}

.orangehrm-optional-holiday-tile {
  display: flex;
  flex-direction: column;
  align-items: flex-start;
  gap: 4px;
  text-align: left;
  padding: 14px 16px;
  border-radius: 12px;
  min-height: 118px;
  box-sizing: border-box;
  font-family: inherit;
  .--head {
    display: flex;
    justify-content: space-between;
    align-items: center;
    width: 100%;
  }
  .--day {
    font-size: 12px;
    font-weight: 700;
    letter-spacing: 0.04em;
    text-transform: uppercase;
  }
  .--date {
    font-size: 22px;
    font-weight: 800;
    line-height: 1.1;
  }
  .--name {
    font-size: 14px;
    font-weight: 600;
    line-height: 1.3;
  }
  .--note {
    font-size: 12px;
    line-height: 1.3;
    min-height: 16px;
  }
}

.orangehrm-optional-holiday-tile,
.--swatch {
  &.--available {
    background: #ffffff;
    border: 1px solid #b9c0cc;
    color: #2e3a4e;
    cursor: pointer;
  }
  &.--selected {
    background: #fff1e6;
    border: 2px solid #e8650a;
    color: #2e3a4e;
    cursor: pointer;
  }
  &.--taken,
  &.--scheduled {
    background: #ddf1e5;
    border: 1px solid #7fc29c;
    color: #1b5e3b;
    cursor: default;
  }
  &.--pending {
    background: #e3ecfb;
    border: 1px solid #4f7bc8;
    color: #1f4b87;
    cursor: default;
  }
  &.--past {
    background: #eceef2;
    border: 1px solid #d7dce5;
    color: #5f6673;
    cursor: default;
  }
  &.--blocked {
    background: #ffffff;
    border: 1px dashed #c9ced8;
    color: #5f6673;
    cursor: not-allowed;
  }
}

.orangehrm-optional-holiday-tile:focus-visible {
  outline: 2px solid #e8650a;
  outline-offset: 2px;
}

.orangehrm-optional-holiday-tile.--selected {
  box-shadow: 0 2px 8px rgba(232, 101, 10, 0.18);
}
</style>
