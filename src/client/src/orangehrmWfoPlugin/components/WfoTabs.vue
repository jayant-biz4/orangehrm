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
  <div class="wfo-tabs" role="tablist">
    <button
      v-for="tab in tabs"
      :key="tab.id"
      type="button"
      role="tab"
      class="wfo-tab"
      :class="{'--active': tab.id === modelValue}"
      :aria-selected="tab.id === modelValue ? 'true' : 'false'"
      @click="$emit('update:modelValue', tab.id)"
    >
      {{ tab.label }}
    </button>
  </div>
</template>

<script>
/**
 * A tab bar: tabs are {id, label}, v-model is the id of the open one
 */
export default {
  name: 'WfoTabs',
  props: {
    modelValue: {
      type: String,
      required: true,
    },
    tabs: {
      type: Array,
      required: true,
    },
  },
  emits: ['update:modelValue'],
};
</script>

<style lang="scss" scoped>
.wfo-tabs {
  display: flex;
  flex-wrap: wrap;
  gap: 0.375rem;
  background-color: $oxd-white-color;
  padding: 0 1.5rem;
  border-bottom: 1px solid $oxd-interface-gray-lighten-2-color;
}
.wfo-tab {
  font: inherit;
  font-weight: 600;
  padding: 0.75rem 1rem;
  cursor: pointer;
  background: none;
  border: none;
  border-bottom: 3px solid transparent;
  color: $oxd-interface-gray-darken-1-color;
  &.--active {
    font-weight: 800;
    color: $oxd-primary-one-color;
    border-bottom-color: $oxd-primary-one-color;
  }
}
</style>
