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
    <div class="wfo-weekday-tiles">
      <button
        v-for="day in weekdays"
        :key="day"
        type="button"
        class="wfo-weekday-tile"
        :class="{'--on': modelValue.includes(day)}"
        :aria-pressed="modelValue.includes(day) ? 'true' : 'false'"
        :disabled="disabled || disabledDays.includes(day)"
        @click="toggle(day)"
      >
        {{ day }}
      </button>
    </div>
    <oxd-text tag="p" class="wfo-hint">
      {{ $t('wfo.days_picked_hint', {count: modelValue.length}) }}
    </oxd-text>
  </div>
</template>

<script>
import {WEEKDAYS} from '@/orangehrmWfoPlugin/util/wfo';

/**
 * Seven Mon-Sun toggle tiles: v-model is the picked days (week order); days outside the work week are disabled
 */
export default {
  name: 'WfoWeekdayTiles',
  props: {
    modelValue: {
      type: Array,
      default: () => [],
    },
    // Locks every tile (a save in flight)
    disabled: {
      type: Boolean,
      default: false,
    },
    // Not in the work week
    disabledDays: {
      type: Array,
      default: () => ['Sat', 'Sun'],
    },
  },
  emits: ['update:modelValue'],

  data() {
    return {weekdays: WEEKDAYS};
  },

  methods: {
    toggle(day) {
      if (this.disabled || this.disabledDays.includes(day)) return;
      const picked = this.modelValue.includes(day)
        ? this.modelValue.filter((item) => item !== day)
        : [...this.modelValue, day];
      this.$emit(
        'update:modelValue',
        WEEKDAYS.filter((item) => picked.includes(item)),
      );
    },
  },
};
</script>

<style lang="scss" scoped>
.wfo-weekday-tiles {
  display: flex;
  flex-wrap: wrap;
  gap: 0.5rem;
}
.wfo-weekday-tile {
  font: inherit;
  font-weight: 700;
  width: 56px;
  height: 56px;
  border-radius: 12px;
  cursor: pointer;
  border: 1.5px solid $oxd-interface-gray-lighten-1-color;
  background-color: $oxd-white-color;
  color: $oxd-interface-gray-darken-1-color;
  &.--on {
    background-color: $oxd-primary-one-color;
    border-color: $oxd-primary-one-color;
    color: $oxd-white-color;
  }
  &:disabled {
    cursor: not-allowed;
    opacity: 0.45;
  }
}
</style>
