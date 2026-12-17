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
      <oxd-text class="wfo-detail-label">
        {{ $t('general.employee_name') }}
      </oxd-text>
      <oxd-text>{{ employeeName }}</oxd-text>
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
        {{ exception.raisedByHr ? `(${$t('wfo.raised_by_hr')})` : '' }}
      </oxd-text>
      <oxd-text class="wfo-detail-label">{{ $t('wfo.reason') }}</oxd-text>
      <oxd-text>{{ exception.reason }}</oxd-text>
      <template v-if="!canDecide && exception.makeupDate">
        <oxd-text class="wfo-detail-label">{{
          $t('wfo.makeup_date')
        }}</oxd-text>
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
    <oxd-form v-if="canDecide || canCancel" :loading="isLoading">
      <oxd-divider />
      <oxd-form-row v-if="canDecide">
        <oxd-grid :cols="2" class="orangehrm-full-width-grid">
          <oxd-grid-item>
            <date-input v-model="makeupDate" :label="$t('wfo.makeup_date')" />
            <oxd-text v-if="errors.makeupDate" tag="p" class="wfo-field-error">
              {{ errors.makeupDate }}
            </oxd-text>
          </oxd-grid-item>
          <oxd-grid-item>
            <oxd-input-field
              v-model="comment"
              type="textarea"
              :label="$t('general.comment')"
            />
            <oxd-text v-if="errors.comment" tag="p" class="wfo-field-error">
              {{ errors.comment }}
            </oxd-text>
          </oxd-grid-item>
        </oxd-grid>
      </oxd-form-row>
      <oxd-form-row v-if="canCancel">
        <oxd-input-field
          v-model="reason"
          type="textarea"
          :label="$t('wfo.cancellation_reason')"
        />
        <oxd-text v-if="errors.reason" tag="p" class="wfo-field-error">
          {{ errors.reason }}
        </oxd-text>
      </oxd-form-row>
      <oxd-text v-if="errors.other" tag="p" class="wfo-field-error">
        {{ errors.other }}
      </oxd-text>
      <oxd-form-actions>
        <template v-if="canDecide">
          <oxd-button
            class="wfo-approve-makeup"
            display-type="secondary"
            :label="$t('wfo.approve_makeup')"
            @click="onDecide('APPROVED_MAKEUP')"
          />
          <oxd-button
            class="wfo-approve-waived orangehrm-left-space"
            display-type="secondary"
            :label="$t('wfo.approve_waived')"
            @click="onDecide('APPROVED_WAIVED')"
          />
          <oxd-button
            class="wfo-reject orangehrm-left-space"
            display-type="label-danger"
            :label="$t('general.reject')"
            @click="onDecide('REJECTED')"
          />
        </template>
        <oxd-button
          v-if="canCancel"
          class="wfo-cancel-exception"
          display-type="label-danger"
          :label="$t('wfo.cancel_exception')"
          @click="onCancel"
        />
      </oxd-form-actions>
    </oxd-form>
    <wfo-history-panel entity="exception" :entity-id="exception.id" />
    <div class="wfo-recent">
      <oxd-text tag="h6" class="wfo-recent-title">
        {{ $t('wfo.recent_exceptions') }}
      </oxd-text>
      <table v-if="recent.length" class="wfo-recent-table">
        <thead>
          <tr>
            <th>{{ $t('general.date') }}</th>
            <th>{{ $t('wfo.exception_category') }}</th>
            <th>{{ $t('general.status') }}</th>
            <th>{{ $t('wfo.makeup_date') }}</th>
            <th>{{ $t('wfo.decided_by') }}</th>
          </tr>
        </thead>
        <tbody>
          <tr v-for="item in recent" :key="item.id" class="wfo-recent-row">
            <td>{{ formatApiDate(item.date) }}</td>
            <td>
              {{ $t(`wfo.exception_category_${item.category.toLowerCase()}`) }}
            </td>
            <td>
              {{ $t(`wfo.exception_status_${item.status.toLowerCase()}`) }}
            </td>
            <td>{{ item.makeupDate ? formatApiDate(item.makeupDate) : '' }}</td>
            <td>{{ item.decidedBy ? item.decidedBy.name : '' }}</td>
          </tr>
        </tbody>
      </table>
      <oxd-text
        v-else-if="recentFailed"
        tag="p"
        class="wfo-hint wfo-recent-error"
      >
        {{ $t('general.unexpected_error') }}
      </oxd-text>
      <oxd-text
        v-else-if="recentLoaded"
        tag="p"
        class="wfo-hint wfo-recent-empty"
      >
        {{ $t('wfo.no_other_exceptions') }}
      </oxd-text>
    </div>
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
import {
  getErrorMessage,
  getErrorStatus,
  getInvalidParamKeys,
} from '@/orangehrmWfoPlugin/util/wfo';

const EXCEPTIONS_PATH = '/api/v2/wfo/exceptions';
const APPROVED = ['APPROVED_MAKEUP', 'APPROVED_WAIVED'];
// Nine are fetched so that eight remain once the open exception is dropped
const RECENT_LIMIT = 9;
const FIELDS = ['makeupDate', 'comment', 'reason'];

/**
 * One exception for WFO HR and viewers (FR-7.4–7.8): its attachments and history. WFO HR decides a pending one
 * (the make-up date can change; rejecting needs a comment) or cancels an approved one (with a reason)
 */
export default {
  name: 'WfoExceptionDetail',
  components: {
    'oxd-dialog': OxdDialog,
    'wfo-history-panel': WfoHistoryPanel,
  },
  props: {
    exception: {
      type: Object,
      required: true,
    },
    isHr: {
      type: Boolean,
      default: false,
    },
    // The logged-in user's employee: WFO HR does not act on their own exception (T-R25)
    authEmpNumber: {
      type: Number,
      default: null,
    },
  },
  emits: ['close', 'saved'],

  setup() {
    const {formatApiDate} = useWfoDate();
    const http = new APIService(window.appGlobal.baseUrl, EXCEPTIONS_PATH);
    http.setIgnorePath(EXCEPTIONS_PATH);
    return {http, formatApiDate};
  },

  data() {
    return {
      isLoading: false,
      attachments: [],
      attachmentsFailed: false,
      recent: [],
      recentLoaded: false,
      recentFailed: false,
      makeupDate: this.exception.makeupDate,
      comment: '',
      reason: '',
      errors: {},
    };
  },

  computed: {
    employeeName() {
      const {firstName, lastName} = this.exception.employee;
      return `${firstName} ${lastName}`;
    },
    canAct() {
      return (
        this.isHr && this.exception.employee.empNumber !== this.authEmpNumber
      );
    },
    canDecide() {
      return this.canAct && this.exception.status === 'PENDING';
    },
    canCancel() {
      return this.canAct && APPROVED.includes(this.exception.status);
    },
  },

  created() {
    new APIService(
      window.appGlobal.baseUrl,
      `${EXCEPTIONS_PATH}/${this.exception.id}/attachments`,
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
    this.loadRecent();
  },

  methods: {
    loadRecent() {
      this.http
        .getAll({
          empNumber: this.exception.employee.empNumber,
          limit: RECENT_LIMIT,
        })
        .then(({data}) => {
          this.recent = data.data
            .filter((item) => item.id !== this.exception.id)
            .slice(0, RECENT_LIMIT - 1);
        })
        .catch(() => {
          // The API service shows the error toast
          this.recent = [];
          this.recentFailed = true;
        })
        .finally(() => {
          this.recentLoaded = true;
        });
    },
    attachmentUrl(id) {
      return `${window.appGlobal.baseUrl}/wfo/attachments/${id}?view=1`;
    },
    onDecide(status) {
      const comment = this.comment.trim() || null;
      if (status === 'REJECTED' && comment === null) {
        this.errors = {comment: this.$t('general.required')};
        return;
      }
      const body = {status, comment};
      if (status === 'APPROVED_MAKEUP') {
        body.makeupDate = this.makeupDate || null;
      }
      this.save(body);
    },
    onCancel() {
      const reason = this.reason.trim();
      if (!reason) {
        this.errors = {reason: this.$t('general.required')};
        return;
      }
      this.save({status: 'CANCELLED', reason});
    },
    save(body) {
      this.isLoading = true;
      this.errors = {};
      this.http
        .update(this.exception.id, body)
        .then(() => {
          this.$toast.updateSuccess();
          this.$emit('saved');
        })
        .catch((error) => {
          // Other statuses are toasted by the API service
          if (getErrorStatus(error) !== 422) return;
          const key =
            getInvalidParamKeys(error).find((name) => FIELDS.includes(name)) ??
            'other';
          this.errors = {
            [key]: getErrorMessage(error) ?? this.$t('general.invalid'),
          };
        })
        .finally(() => {
          this.isLoading = false;
        });
    },
    onClose() {
      this.$emit('close');
    },
  },
};
</script>

<style src="../pages/wfo.scss" lang="scss" scoped></style>
