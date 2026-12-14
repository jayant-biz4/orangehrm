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
<!-- Fork patch (job title sub-units), see docs/fork-job-title-subunits.md -->
<template>
  <div>
    <oxd-input-field
      :model-value="modelValue"
      type="multiselect"
      :label="$t('admin.sub_units')"
      :options="options"
      @update:model-value="$emit('update:modelValue', $event)"
    />
    <oxd-text class="orangehrm-input-hint" tag="p">
      {{ $t('admin.job_title_sub_units_hint') }}
    </oxd-text>
  </div>
</template>

<script>
import {APIService} from '@/core/util/services/api.service';

export default {
  name: 'JobTitleSubunitsInput',
  props: {
    modelValue: {
      type: Array,
      default: () => [],
    },
  },
  emits: ['update:modelValue'],
  setup() {
    const http = new APIService(
      window.appGlobal.baseUrl,
      '/api/v2/admin/subunits',
    );
    return {http};
  },
  data() {
    return {options: []};
  },
  created() {
    this.http.getAll().then(({data}) => {
      this.options = data.data.map((item) => ({id: item.id, label: item.name}));
    });
  },
};
</script>
