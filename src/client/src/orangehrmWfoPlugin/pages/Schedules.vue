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
      <today-schedule-tab
        v-if="tab === 'today'"
        :can-view-daily-report="canViewDailyReport"
      />
      <manage-schedule-tab
        v-else-if="tab === 'manage'"
        :emp-number="empNumber"
        :emp-name="empName"
        :can-edit="canEdit"
      />
      <uploads-tab v-else-if="tab === 'uploads'" />
      <client-postings-tab v-else-if="canEdit" />
    </div>
  </div>
</template>

<script>
import ClientPostingsTab from '@/orangehrmWfoPlugin/components/ClientPostingsTab';
import ManageScheduleTab from '@/orangehrmWfoPlugin/components/ManageScheduleTab';
import TodayScheduleTab from '@/orangehrmWfoPlugin/components/TodayScheduleTab';
import UploadsTab from '@/orangehrmWfoPlugin/components/UploadsTab';
import WfoTabs from '@/orangehrmWfoPlugin/components/WfoTabs';

const TABS = ['today', 'manage', 'uploads', 'postings'];

export default {
  name: 'WfoSchedules',
  components: {
    'wfo-tabs': WfoTabs,
    'today-schedule-tab': TodayScheduleTab,
    'manage-schedule-tab': ManageScheduleTab,
    'client-postings-tab': ClientPostingsTab,
    'uploads-tab': UploadsTab,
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
    // False for a WFO Planner: schedules read-only, no client postings
    canEdit: {
      type: Boolean,
      default: true,
    },
    // False for a WFO Planner: the Daily Report screen is not granted to the role
    canViewDailyReport: {
      type: Boolean,
      default: false,
    },
  },

  data() {
    const requested = new URLSearchParams(window.location.search).get('tab');
    return {
      // An employee from Needs Setup always opens Manage Schedule; ?tab=set is the old name of it
      tab: this.empNumber
        ? 'manage'
        : requested === 'set'
        ? 'manage'
        : TABS.includes(requested) && (this.canEdit || requested !== 'postings')
        ? requested
        : 'today',
    };
  },

  computed: {
    tabs() {
      const tabs = [
        {id: 'today', label: this.$t('wfo.tab_today_schedule')},
        {id: 'manage', label: this.$t('wfo.tab_set_schedule')},
        {id: 'uploads', label: this.$t('wfo.tab_uploads')},
      ];
      if (this.canEdit) {
        tabs.push({id: 'postings', label: this.$t('wfo.client_postings')});
      }
      return tabs;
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
