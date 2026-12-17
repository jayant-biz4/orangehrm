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
  <oxd-dialog
    class="orangehrm-dialog-modal wfo-root wfo-exception-dialog"
    @update:show="onClose"
  >
    <div class="orangehrm-modal-header">
      <oxd-text type="card-title">{{ $t('wfo.exception_details') }}</oxd-text>
    </div>
    <oxd-divider />
    <div class="wfo-detail-grid">
      <oxd-text class="wfo-detail-label">{{ $t('general.date') }}</oxd-text>
      <oxd-text>{{ formatApiDate(exception.date) }}</oxd-text>
      <oxd-text class="wfo-detail-label">
        {{ $t('wfo.exception_category') }}
      </oxd-text>
      <oxd-text>
        {{ $t(`wfo.exception_category_${exception.category.toLowerCase()}`) }}
      </oxd-text>
      <oxd-text class="wfo-detail-label">{{ $t('general.status') }}</oxd-text>
      <oxd-text>
        {{ $t(`wfo.exception_status_${exception.status.toLowerCase()}`) }}
      </oxd-text>
      <oxd-text class="wfo-detail-label">{{ $t('wfo.reason') }}</oxd-text>
      <oxd-text>{{ exception.reason }}</oxd-text>
      <template v-if="exception.makeupDate">
        <oxd-text class="wfo-detail-label">
          {{ $t('wfo.makeup_date') }}
        </oxd-text>
        <oxd-text>{{ formatApiDate(exception.makeupDate) }}</oxd-text>
      </template>
      <template v-if="exception.decidedBy">
        <oxd-text class="wfo-detail-label">{{ $t('wfo.decided_by') }}</oxd-text>
        <oxd-text>{{ exception.decidedBy.name }}</oxd-text>
      </template>
      <template v-if="exception.decisionComment">
        <oxd-text class="wfo-detail-label">
          {{ $t('wfo.decision_comment') }}
        </oxd-text>
        <oxd-text>{{ exception.decisionComment }}</oxd-text>
      </template>
      <template v-if="exception.cancelReason">
        <oxd-text class="wfo-detail-label">
          {{ $t('wfo.cancellation_reason') }}
        </oxd-text>
        <oxd-text>{{ exception.cancelReason }}</oxd-text>
      </template>
      <oxd-text class="wfo-detail-label">
        {{ $t('general.attachments') }}
      </oxd-text>
      <div>
        <oxd-text v-if="attachmentsFailed" class="wfo-attachments-error">
          {{ $t('general.unexpected_error') }}
        </oxd-text>
        <oxd-text v-else-if="!attachments.length" class="wfo-attachments-none">
          {{ $t('wfo.none') }}
        </oxd-text>
        <a
          v-for="file in attachments"
          :key="file.id"
          :href="attachmentUrl(file.id)"
          target="_blank"
          rel="noopener"
          class="wfo-attachment-link"
        >
          {{ file.fileName }}
        </a>
      </div>
    </div>
    <wfo-history-panel entity="exception" :entity-id="exception.id" />
    <oxd-divider />
    <oxd-form-actions>
      <oxd-button
        type="button"
        display-type="ghost"
        :label="$t('general.close')"
        @click="onClose"
      />
    </oxd-form-actions>
  </oxd-dialog>
</template>

<script>
import {OxdDialog} from '@ohrm/oxd';
import {APIService} from '@/core/util/services/api.service';
import useWfoDate from '@/orangehrmWfoPlugin/util/useWfoDate';
import WfoHistoryPanel from '@/orangehrmWfoPlugin/components/WfoHistoryPanel';

/**
 * One of the employee's own exceptions, read only: its details, attachments and history
 */
export default {
  name: 'WfoMyExceptionView',
  components: {
    'oxd-dialog': OxdDialog,
    'wfo-history-panel': WfoHistoryPanel,
  },
  props: {
    exception: {
      type: Object,
      required: true,
    },
  },
  emits: ['close'],

  setup() {
    const {formatApiDate} = useWfoDate();
    return {formatApiDate};
  },

  data() {
    return {attachments: [], attachmentsFailed: false};
  },

  created() {
    new APIService(
      window.appGlobal.baseUrl,
      `/api/v2/wfo/my/exceptions/${this.exception.id}/attachments`,
    )
      .getAll()
      .then(({data}) => {
        this.attachments = data.data;
      })
      .catch(() => {
        // The API service shows the error toast
        this.attachments = [];
        this.attachmentsFailed = true;
      });
  },

  methods: {
    attachmentUrl(id) {
      return `${window.appGlobal.baseUrl}/wfo/attachments/${id}?view=1`;
    },
    onClose() {
      this.$emit('close');
    },
  },
};
</script>

<style src="../pages/wfo.scss" lang="scss" scoped></style>
