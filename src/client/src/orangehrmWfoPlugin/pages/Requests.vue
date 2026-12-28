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
    <wfo-tabs v-model="tab" :tabs="tabs" />
    <div class="orangehrm-background-container">
      <exceptions-tab
        v-if="tab === 'exceptions'"
        :is-hr="isHr"
        :auth-emp-number="authEmpNumber"
      />
      <hometown-tab
        v-else
        :is-hr="isHr"
        :is-viewer="isViewer"
        :auth-emp-number="authEmpNumber"
        :max-file-size="maxFileSize"
      />
    </div>
  </div>
</template>

<script>
import ExceptionsTab from '@/orangehrmWfoPlugin/components/ExceptionsTab';
import HometownTab from '@/orangehrmWfoPlugin/components/HometownTab';
import WfoTabs from '@/orangehrmWfoPlugin/components/WfoTabs';

/**
 * WFO › Requests: the Exceptions tab for WFO HR and viewers, and the Home town tab for them and for supervisors,
 * who see their direct reportees' home-town requests only (the API decides whose) and no Exceptions tab
 */
export default {
  name: 'WfoRequests',
  components: {
    'exceptions-tab': ExceptionsTab,
    'hometown-tab': HometownTab,
    'wfo-tabs': WfoTabs,
  },
  props: {
    // WfoHr decides, cancels, raises and records; WfoViewer only reads
    isHr: {
      type: Boolean,
      default: false,
    },
    isViewer: {
      type: Boolean,
      default: false,
    },
    // WfoHr or WfoViewer: a supervisor-only user has no Exceptions tab
    canSeeExceptions: {
      type: Boolean,
      default: false,
    },
    authEmpNumber: {
      type: Number,
      default: null,
    },
    // Bytes per document (wfo.attachment_max_mb)
    maxFileSize: {
      type: Number,
      default: null,
    },
  },

  data() {
    // ?tab=hometown (email links) opens the Home town tab
    const wantsHometown =
      new URLSearchParams(window.location.search).get('tab') === 'hometown';
    return {
      tab: this.canSeeExceptions && !wantsHometown ? 'exceptions' : 'hometown',
    };
  },

  computed: {
    tabs() {
      const hometown = {id: 'hometown', label: this.$t('wfo.home_town')};
      return this.canSeeExceptions
        ? [{id: 'exceptions', label: this.$t('wfo.exceptions')}, hometown]
        : [hometown];
    },
  },
};
</script>
