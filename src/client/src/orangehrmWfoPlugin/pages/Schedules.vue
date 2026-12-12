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
        {{ $t('wfo.schedules') }}
      </oxd-text>
      <oxd-divider />
      <oxd-grid :cols="3" class="orangehrm-full-width-grid">
        <oxd-grid-item>
          <wfo-employee-autocomplete
            v-model="employee"
            :label="$t('general.employee_name')"
          />
        </oxd-grid-item>
      </oxd-grid>
    </div>
    <template v-if="employee">
      <br />
      <employee-setup
        :key="employee.id"
        :emp-number="employee.id"
        :policy-options="policyOptions"
      />
      <br />
      <client-postings :key="`p${employee.id}`" :emp-number="employee.id" />
    </template>
    <br />
    <bulk-assign :policy-options="policyOptions" />
  </div>
</template>

<script>
import {APIService} from '@/core/util/services/api.service';
import BulkAssign from '@/orangehrmWfoPlugin/components/BulkAssign';
import ClientPostings from '@/orangehrmWfoPlugin/components/ClientPostings';
import EmployeeSetup from '@/orangehrmWfoPlugin/components/EmployeeSetup';
import WfoEmployeeAutocomplete from '@/orangehrmWfoPlugin/components/WfoEmployeeAutocomplete';

export default {
  name: 'WfoSchedules',
  components: {
    'wfo-employee-autocomplete': WfoEmployeeAutocomplete,
    'employee-setup': EmployeeSetup,
    'client-postings': ClientPostings,
    'bulk-assign': BulkAssign,
  },
  props: {
    // Set (name resolved by the server) when arriving from Needs Setup
    empNumber: {
      type: Number,
      default: null,
    },
    empName: {
      type: String,
      default: '',
    },
  },

  data() {
    return {
      employee: this.empNumber
        ? {id: this.empNumber, label: this.empName}
        : null,
      // {id, label} of the active policies
      policyOptions: [],
    };
  },

  created() {
    new APIService(window.appGlobal.baseUrl, '/api/v2/wfo/policies')
      .getAll()
      .then(({data}) => {
        this.policyOptions = data.data
          .filter((policy) => policy.isActive)
          .map((policy) => ({id: policy.id, label: policy.name}));
      });
  },
};
</script>
