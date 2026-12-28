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
  <span class="wfo-status-badge" :class="[`--${kind}`, {'--small': small}]">
    <svg
      :width="small ? 12 : 16"
      :height="small ? 12 : 16"
      viewBox="0 0 24 24"
      fill="none"
      stroke="#fff"
      stroke-width="3.2"
      stroke-linecap="round"
      stroke-linejoin="round"
      aria-hidden="true"
    >
      <polyline v-if="kind === 'attended'" points="5 12 10 17 19 7" />
      <template v-else-if="kind === 'missed'">
        <line x1="6" y1="6" x2="18" y2="18" />
        <line x1="18" y1="6" x2="6" y2="18" />
      </template>
      <template v-else-if="kind === 'made-up'">
        <path d="M20 12a8 8 0 1 1-3-6.2" />
        <polyline points="20 4 20 9 15 9" />
      </template>
      <line v-else-if="kind === 'excused'" x1="6" y1="12" x2="18" y2="12" />
      <template v-else-if="kind === 'violation'">
        <line x1="12" y1="6" x2="12" y2="13" />
        <line x1="12" y1="18" x2="12" y2="18.5" />
      </template>
    </svg>
  </span>
</template>

<script>
export default {
  name: 'WfoStatusIcon',

  props: {
    // attended | missed | made-up | excused | violation
    kind: {
      type: String,
      required: true,
    },
    small: {
      type: Boolean,
      default: false,
    },
  },
};
</script>

<style lang="scss" scoped>
.wfo-status-badge {
  width: 26px;
  height: 26px;
  flex: none;
  border-radius: 50%;
  display: inline-flex;
  align-items: center;
  justify-content: center;
  &.--small {
    width: 22px;
    height: 22px;
  }
  &.--attended {
    background: #2f8a46;
  }
  &.--missed {
    background: #c8372d;
  }
  &.--made-up {
    background: #c27a00;
  }
  &.--excused {
    background: #2f6fb5;
  }
  &.--violation {
    background: #5b1e1a;
  }
}
</style>
