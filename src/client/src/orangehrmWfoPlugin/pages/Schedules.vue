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
  <div class="wfo-root">
    <wfo-tabs :model-value="tab" :tabs="tabs" @update:model-value="onTab" />
    <div class="orangehrm-background-container">
      <set-schedule-tab
        v-if="tab === 'set'"
        :emp-number="empNumber"
        :emp-name="empName"
      />
      <schedule-upload v-else-if="tab === 'uploads'" />
      <template v-else>
        <div class="orangehrm-card-container">
          <oxd-text tag="h6" class="orangehrm-main-title">
            {{ $t('wfo.client_postings') }}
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
          <client-postings :key="employee.id" :emp-number="employee.id" />
        </template>
      </template>
    </div>
  </div>
</template>

<script>
import ClientPostings from '@/orangehrmWfoPlugin/components/ClientPostings';
import ScheduleUpload from '@/orangehrmWfoPlugin/components/ScheduleUpload';
import SetScheduleTab from '@/orangehrmWfoPlugin/components/SetScheduleTab';
import WfoEmployeeAutocomplete from '@/orangehrmWfoPlugin/components/WfoEmployeeAutocomplete';
import WfoTabs from '@/orangehrmWfoPlugin/components/WfoTabs';

const TABS = ['set', 'uploads', 'postings'];

export default {
  name: 'WfoSchedules',
  components: {
    'wfo-tabs': WfoTabs,
    'set-schedule-tab': SetScheduleTab,
    'wfo-employee-autocomplete': WfoEmployeeAutocomplete,
    'client-postings': ClientPostings,
    'schedule-upload': ScheduleUpload,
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
    const requested = new URLSearchParams(window.location.search).get('tab');
    return {
      // An employee from Needs Setup always opens Set schedule
      tab: this.empNumber
        ? 'set'
        : TABS.includes(requested)
        ? requested
        : 'set',
      // Client postings tab (until its own list replaces it)
      employee: null,
    };
  },

  computed: {
    tabs() {
      return [
        {id: 'set', label: this.$t('wfo.tab_set_schedule')},
        {id: 'uploads', label: this.$t('wfo.tab_uploads')},
        {id: 'postings', label: this.$t('wfo.client_postings')},
      ];
    },
  },

  methods: {
    onTab(tab) {
      this.tab = tab;
      const url = new URL(window.location.href);
      url.searchParams.set('tab', tab);
      window.history.replaceState({}, '', url);
    },
  },
};
</script>
