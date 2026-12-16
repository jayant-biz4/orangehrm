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
        {{ $t('wfo.bulk_assignments') }}
      </oxd-text>
      <oxd-divider />
      <oxd-text tag="p" class="wfo-note">
        {{ $t('wfo.bulk_one_time_note') }}
      </oxd-text>
    </div>
    <br />
    <assignment-rule-list :policy-options="policyOptions">
      <template #actions>
        <oxd-button
          :label="$t('wfo.apply_rules')"
          display-type="secondary"
          @click="onClickApplyRules"
        />
      </template>
    </assignment-rule-list>
    <br />
    <bulk-assign :policy-options="policyOptions" @saved="runsKey++" />
    <br />
    <bulk-run-list :key="runsKey" @view="viewRunId = $event" />
    <bulk-run-detail
      v-if="viewRunId"
      :id="viewRunId"
      @close="viewRunId = null"
    />
  </div>
</template>

<script>
import {APIService} from '@/core/util/services/api.service';
import {navigate} from '@/core/util/helper/navigation';
import AssignmentRuleList from '@/orangehrmWfoPlugin/components/AssignmentRuleList';
import BulkAssign from '@/orangehrmWfoPlugin/components/BulkAssign';
import BulkRunDetail from '@/orangehrmWfoPlugin/components/BulkRunDetail';
import BulkRunList from '@/orangehrmWfoPlugin/components/BulkRunList';

export default {
  name: 'WfoBulkAssignments',
  components: {
    'assignment-rule-list': AssignmentRuleList,
    'bulk-assign': BulkAssign,
    'bulk-run-list': BulkRunList,
    'bulk-run-detail': BulkRunDetail,
  },

  data() {
    return {
      // {id, label} of the active policies
      policyOptions: [],
      // Bumped to reload the runs after a bulk assign
      runsKey: 0,
      viewRunId: null,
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

  methods: {
    onClickApplyRules() {
      navigate('/wfo/applyAssignmentRules');
    },
  },
};
</script>

<style src="./wfo.scss" lang="scss" scoped></style>
