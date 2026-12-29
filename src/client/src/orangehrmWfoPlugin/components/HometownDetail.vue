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
      <oxd-text type="card-title">{{ $t('wfo.hometown_request') }}</oxd-text>
    </div>
    <oxd-divider />
    <div class="wfo-detail-grid">
      <template v-if="!mine">
        <oxd-text class="wfo-detail-label">
          {{ $t('general.employee_name') }}
        </oxd-text>
        <oxd-text>{{ employeeName }}</oxd-text>
      </template>
      <oxd-text class="wfo-detail-label">{{ $t('general.status') }}</oxd-text>
      <oxd-text>
        {{ $t(`wfo.hometown_status_${request.status.toLowerCase()}`) }}
      </oxd-text>
      <oxd-text class="wfo-detail-label">{{ $t('general.from') }}</oxd-text>
      <oxd-text>{{ formatApiDate(request.fromDate) }}</oxd-text>
      <oxd-text class="wfo-detail-label">{{ $t('general.to') }}</oxd-text>
      <oxd-text>{{ formatApiDate(request.toDate) }}</oxd-text>
      <template v-if="shortened">
        <oxd-text class="wfo-detail-label">
          {{ $t('wfo.requested_period') }}
        </oxd-text>
        <oxd-text>
          {{ formatApiDate(request.requestedFrom) }} –
          {{ formatApiDate(request.requestedTo) }}
        </oxd-text>
      </template>
      <oxd-text class="wfo-detail-label">{{ $t('wfo.work_days') }}</oxd-text>
      <oxd-text>{{ request.workDays }}</oxd-text>
      <oxd-text class="wfo-detail-label">{{ $t('wfo.home_town') }}</oxd-text>
      <oxd-text>{{ request.homeTown }}</oxd-text>
      <oxd-text class="wfo-detail-label">{{ $t('wfo.source') }}</oxd-text>
      <oxd-text>
        {{
          request.source === 'HR'
            ? $t('wfo.recorded_by_hr')
            : $t('wfo.applied_by_employee')
        }}
        · {{ formatApiDate(request.createdAt.slice(0, 10)) }}
      </oxd-text>
      <oxd-text class="wfo-detail-label">{{ $t('wfo.reason') }}</oxd-text>
      <oxd-text class="wfo-pre-line">{{ request.reason }}</oxd-text>
      <template v-if="consultedNames">
        <oxd-text class="wfo-detail-label">{{ $t('wfo.consulted') }}</oxd-text>
        <oxd-text>{{ consultedNames }}</oxd-text>
      </template>
      <template v-if="request.managerComments && !showReviewFields">
        <oxd-text class="wfo-detail-label">
          {{ $t('wfo.manager_comments') }}
        </oxd-text>
        <oxd-text class="wfo-pre-line">{{ request.managerComments }}</oxd-text>
      </template>
      <template v-if="request.decidedBy">
        <oxd-text class="wfo-detail-label">{{ $t('wfo.decided_by') }}</oxd-text>
        <oxd-text>{{ request.decidedBy.name }}</oxd-text>
      </template>
      <template v-if="request.decisionComment">
        <oxd-text class="wfo-detail-label">
          {{ $t('wfo.decision_comment') }}
        </oxd-text>
        <oxd-text>{{ request.decisionComment }}</oxd-text>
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
        <div v-for="file in attachments" :key="file.id" class="wfo-file">
          <a
            v-if="canOpenFiles"
            :href="attachmentUrl(file.id)"
            target="_blank"
            rel="noopener"
            class="wfo-attachment-link"
          >
            {{ file.fileName }}
          </a>
          <oxd-text v-else class="wfo-attachment-name">
            {{ file.fileName }}
          </oxd-text>
          <oxd-icon-button
            v-if="canEditFiles"
            name="trash"
            class="wfo-delete-uploaded"
            @click="onDeleteFile(file)"
          />
        </div>
        <template v-if="canEditFiles">
          <hometown-files
            v-model="newFiles"
            :max-file-size="maxFileSize"
            :error="errors.attachment"
          />
          <oxd-button
            v-if="newFiles.length"
            class="wfo-hometown-add-files"
            display-type="secondary"
            :label="$t('general.add')"
            @click="onAddFiles"
          />
        </template>
      </div>
    </div>
    <hometown-thread :notes="notes" />
    <oxd-form v-if="canDecide || canReview || canEnd" :loading="isLoading">
      <oxd-divider />
      <oxd-form-row v-if="canDecide">
        <oxd-grid :cols="2" class="orangehrm-full-width-grid">
          <oxd-grid-item>
            <date-input
              v-model="approveFrom"
              :label="$t('wfo.approve_from')"
              required
            />
            <oxd-text v-if="errors.fromDate" tag="p" class="wfo-field-error">
              {{ errors.fromDate }}
            </oxd-text>
          </oxd-grid-item>
          <oxd-grid-item>
            <date-input
              v-model="approveTo"
              :label="$t('wfo.approve_to')"
              required
            />
            <oxd-text v-if="errors.toDate" tag="p" class="wfo-field-error">
              {{ errors.toDate }}
            </oxd-text>
          </oxd-grid-item>
        </oxd-grid>
      </oxd-form-row>
      <oxd-form-row v-if="showReviewFields">
        <wfo-employee-autocomplete
          v-model="consulted"
          :label="$t('wfo.consulted')"
          :multiple="true"
        />
        <oxd-text v-if="errors.consulted" tag="p" class="wfo-field-error">
          {{ errors.consulted }}
        </oxd-text>
      </oxd-form-row>
      <oxd-form-row v-if="showReviewFields">
        <oxd-input-field
          v-model="managerComments"
          type="textarea"
          :label="$t('wfo.manager_comments')"
        />
        <oxd-text v-if="errors.managerComments" tag="p" class="wfo-field-error">
          {{ errors.managerComments }}
        </oxd-text>
      </oxd-form-row>
      <oxd-form-row v-if="canEnd">
        <date-input v-model="endDate" :label="$t('wfo.new_end_date')" />
        <oxd-text v-if="errors.endDate" tag="p" class="wfo-field-error">
          {{ errors.endDate }}
        </oxd-text>
      </oxd-form-row>
      <oxd-form-row>
        <oxd-input-field
          v-model="comment"
          type="textarea"
          :label="$t('general.comment')"
        />
        <oxd-text v-if="errors.comment" tag="p" class="wfo-field-error">
          {{ errors.comment }}
        </oxd-text>
        <oxd-text v-if="canDecide" tag="p" class="wfo-send-back-hint">
          {{ $t('wfo.send_back_comment_hint') }}
        </oxd-text>
      </oxd-form-row>
      <div v-if="warnings.length" class="wfo-note wfo-hometown-warning">
        <oxd-text v-for="line in warnings" :key="line" tag="p">
          {{ line }}
        </oxd-text>
      </div>
      <oxd-text v-if="errors.other" tag="p" class="wfo-field-error">
        {{ errors.other }}
      </oxd-text>
      <oxd-form-actions>
        <template v-if="canDecide || canReview">
          <oxd-button
            class="wfo-hometown-reject"
            display-type="label-danger"
            :label="$t('general.reject')"
            @click="onReject"
          />
        </template>
        <template v-if="canReview">
          <oxd-button
            class="wfo-hometown-cancel orangehrm-left-space"
            display-type="ghost"
            :label="$t('wfo.cancel_period')"
            @click="onCancel"
          />
        </template>
        <template v-if="canDecide">
          <oxd-button
            class="wfo-hometown-send-back orangehrm-left-space"
            display-type="ghost"
            :label="$t('wfo.send_back')"
            @click="onSendBack"
          />
          <oxd-button
            class="wfo-hometown-approve orangehrm-left-space"
            display-type="secondary"
            :label="$t('general.approve')"
            @click="onApprove"
          />
        </template>
        <template v-if="canEnd">
          <oxd-button
            class="wfo-hometown-cancel"
            display-type="label-danger"
            :label="$t('wfo.cancel_period')"
            @click="onCancel"
          />
          <oxd-button
            class="wfo-hometown-end orangehrm-left-space"
            display-type="secondary"
            :label="$t('wfo.end_early')"
            @click="onEnd"
          />
        </template>
      </oxd-form-actions>
    </oxd-form>
    <wfo-history-panel
      v-if="canSeeHistory"
      entity="hometown"
      :entity-id="request.id"
    />
    <oxd-divider />
    <oxd-form-actions>
      <oxd-button
        type="button"
        display-type="ghost"
        :label="$t('general.close')"
        @click="onClose"
      />
    </oxd-form-actions>
    <confirmation-dialog
      ref="cancelDialog"
      :title="$t('general.are_you_sure')"
      :subtitle="$t('wfo.cancel_hometown_confirmation')"
      :cancel-label="$t('general.no_cancel')"
      :confirm-label="$t('wfo.yes_cancel_application')"
    />
    <delete-confirmation ref="deleteDialog" />
  </oxd-dialog>
</template>

<script>
import {OxdDialog} from '@ohrm/oxd';
import {APIService} from '@/core/util/services/api.service';
import useWfoDate from '@/orangehrmWfoPlugin/util/useWfoDate';
import ConfirmationDialog from '@/core/components/dialogs/ConfirmationDialog';
import DeleteConfirmationDialog from '@/core/components/dialogs/DeleteConfirmationDialog';
import HometownFiles from '@/orangehrmWfoPlugin/components/HometownFiles';
import HometownThread from '@/orangehrmWfoPlugin/components/HometownThread';
import {uploadHometownFiles} from '@/orangehrmWfoPlugin/util/hometown';
import WfoEmployeeAutocomplete from '@/orangehrmWfoPlugin/components/WfoEmployeeAutocomplete';
import WfoHistoryPanel from '@/orangehrmWfoPlugin/components/WfoHistoryPanel';
import {
  getErrorMessage,
  getErrorStatus,
  getInvalidParamKeys,
} from '@/orangehrmWfoPlugin/util/wfo';

const MANAGER_COMMENTS_MAX = 2000;
const REQUESTS_PATH = '/api/v2/wfo/hometown-requests';
const MY_REQUESTS_PATH = '/api/v2/wfo/my/hometown-requests';
const FIELDS = [
  'fromDate',
  'toDate',
  'consulted',
  'managerComments',
  'comment',
  'reason',
];

/**
 * One home-town request (spec "Screens" 3). WFO HR, on someone else's pending request, approves (the range can be
 * shortened; consulted PM/DM, their comments and a comment are optional), rejects (comment required) or sends it
 * back (the comment is the note, required), and sees what approving would do: the long-range warning, the
 * exceptions it cancels and the make-up dates it releases. On a sent-back one ("needs information") HR can only
 * reject or cancel; on an approved one HR ends it early or cancels it. Everyone who sees the request sees the
 * notes thread (loaded from the single-request endpoint). Viewers, supervisors and the employee (mine) get the same dialog without
 * actions; documents open for the employee, HR and viewers only, supervisors see the file names
 */
export default {
  name: 'WfoHometownDetail',
  components: {
    'oxd-dialog': OxdDialog,
    'confirmation-dialog': ConfirmationDialog,
    'delete-confirmation': DeleteConfirmationDialog,
    'hometown-files': HometownFiles,
    'hometown-thread': HometownThread,
    'wfo-employee-autocomplete': WfoEmployeeAutocomplete,
    'wfo-history-panel': WfoHistoryPanel,
  },
  props: {
    request: {
      type: Object,
      required: true,
    },
    isHr: {
      type: Boolean,
      default: false,
    },
    isViewer: {
      type: Boolean,
      default: false,
    },
    // The logged-in user's employee: WFO HR does not act on their own request
    authEmpNumber: {
      type: Number,
      default: null,
    },
    // The employee's own request, from My WFO (the /my endpoints)
    mine: {
      type: Boolean,
      default: false,
    },
    // Bytes per document (wfo.attachment_max_mb); null: the API checks it
    maxFileSize: {
      type: Number,
      default: null,
    },
  },
  emits: ['close', 'saved'],

  setup() {
    const {formatApiDate} = useWfoDate();
    const http = new APIService(window.appGlobal.baseUrl, REQUESTS_PATH);
    http.setIgnorePath(REQUESTS_PATH);
    return {http, formatApiDate};
  },

  data() {
    return {
      isLoading: false,
      attachments: [],
      attachmentsFailed: false,
      notes: [],
      newFiles: [],
      approveFrom: this.request.fromDate,
      approveTo: this.request.toDate,
      consulted: (this.request.consulted ?? []).map((item) => ({
        id: item.empNumber,
        label: `${item.firstName} ${item.lastName}`,
      })),
      managerComments: this.request.managerComments ?? '',
      endDate: null,
      comment: '',
      preview: null,
      errors: {},
    };
  },

  computed: {
    employeeName() {
      const {firstName, lastName} = this.request.employee;
      return `${firstName} ${lastName}`;
    },
    shortened() {
      return (
        this.request.requestedFrom !== this.request.fromDate ||
        this.request.requestedTo !== this.request.toDate
      );
    },
    consultedNames() {
      return (this.request.consulted ?? [])
        .map((item) => `${item.firstName} ${item.lastName}`)
        .join(', ');
    },
    canAct() {
      return (
        !this.mine &&
        this.isHr &&
        this.request.employee.empNumber !== this.authEmpNumber
      );
    },
    canDecide() {
      return this.canAct && this.request.status === 'PENDING';
    },
    // A sent-back request: HR waits for the resubmit, and can only reject or cancel it
    canReview() {
      return this.canAct && this.request.status === 'INFO_REQUESTED';
    },
    showReviewFields() {
      return this.canDecide || this.canReview;
    },
    canEnd() {
      return this.canAct && this.request.status === 'APPROVED';
    },
    // The employee while pending or needs information; HR (not on their own request) while pending, needs
    // information or approved
    canEditFiles() {
      if (this.mine) {
        return ['PENDING', 'INFO_REQUESTED'].includes(this.request.status);
      }
      return (
        this.canAct &&
        ['PENDING', 'INFO_REQUESTED', 'APPROVED'].includes(this.request.status)
      );
    },
    attachmentsPath() {
      return `${this.mine ? MY_REQUESTS_PATH : REQUESTS_PATH}/${
        this.request.id
      }/attachments`;
    },
    canOpenFiles() {
      return this.mine || this.isHr || this.isViewer;
    },
    canSeeHistory() {
      return !this.mine && (this.isHr || this.isViewer);
    },
    warnings() {
      const preview = this.preview;
      if (!this.canDecide || !preview) return [];
      const dates = (list) => list.map(this.formatApiDate).join(', ');
      const lines = [];
      if (preview.warn) lines.push(this.$t('wfo.hometown_warn_long'));
      if (preview.exceptions.length) {
        lines.push(
          this.$t('wfo.hometown_cancels_exceptions', {
            dates: dates(preview.exceptions),
          }),
        );
      }
      if (preview.makeups.length) {
        lines.push(
          this.$t('wfo.hometown_releases_makeups', {
            dates: dates(preview.makeups),
          }),
        );
      }
      if (preview.exceptions.length || preview.makeups.length) {
        lines.push(this.$t('wfo.hometown_employee_told'));
      }
      return lines;
    },
  },

  watch: {
    approveFrom() {
      this.loadPreview();
    },
    approveTo() {
      this.loadPreview();
    },
  },

  created() {
    this.loadAttachments();
    this.loadNotes();
    this.loadPreview();
  },

  methods: {
    loadAttachments() {
      return new APIService(window.appGlobal.baseUrl, this.attachmentsPath)
        .getAll()
        .then(({data}) => {
          this.attachments = data.data;
          this.attachmentsFailed = false;
        })
        .catch(() => {
          // The API service shows the error toast
          this.attachments = [];
          this.attachmentsFailed = true;
        });
    },
    // Lists carry no notes: the single request does
    loadNotes() {
      return new APIService(
        window.appGlobal.baseUrl,
        this.mine ? MY_REQUESTS_PATH : REQUESTS_PATH,
      )
        .get(this.request.id)
        .then(({data}) => {
          this.notes = data.data.notes ?? [];
        })
        .catch(() => {
          // The API service shows the error toast
          this.notes = [];
        });
    },
    onDeleteFile(file) {
      this.$refs.deleteDialog.showDialog().then((confirmation) => {
        if (confirmation !== 'ok') return;
        new APIService(window.appGlobal.baseUrl, this.attachmentsPath)
          .deleteAll({ids: [file.id]})
          .then(() => {
            this.$toast.deleteSuccess();
            return this.loadAttachments();
          })
          .catch(() => {
            // The API service shows the error toast
          });
      });
    },
    async onAddFiles() {
      this.isLoading = true;
      this.errors = {};
      try {
        await uploadHometownFiles(this.attachmentsPath, this.newFiles);
        this.$toast.saveSuccess();
      } catch (error) {
        // Other statuses are toasted by the API service
        if (getErrorStatus(error) === 422) {
          this.errors = {
            attachment: getErrorMessage(error) ?? this.$t('general.invalid'),
          };
        }
      } finally {
        this.isLoading = false;
      }
      await this.loadAttachments();
    },
    loadPreview() {
      const fromDate = this.approveFrom;
      const toDate = this.approveTo;
      if (!this.canDecide || !fromDate || !toDate || toDate < fromDate) {
        this.preview = null;
        return;
      }
      new APIService(window.appGlobal.baseUrl, '/api/v2/wfo/hometown-preview')
        .getAll({
          empNumber: this.request.employee.empNumber,
          fromDate,
          toDate,
          excludeId: this.request.id,
        })
        .then(({data}) => {
          // A later change of the range may have answered first
          if (fromDate === this.approveFrom && toDate === this.approveTo) {
            this.preview = data.data;
          }
        })
        .catch(() => {
          // The API service shows the error toast
          this.preview = null;
        });
    },
    attachmentUrl(id) {
      return `${window.appGlobal.baseUrl}/wfo/attachments/${id}?view=1`;
    },
    // Client-side mirror of the API limit; an empty value is sent as '' and clears what is stored
    managerCommentsError() {
      return this.managerComments.trim().length > MANAGER_COMMENTS_MAX
        ? this.$t('general.should_be_less_n_characters', {
            amount: MANAGER_COMMENTS_MAX,
          })
        : null;
    },
    onApprove() {
      const required = this.$t('general.required');
      const errors = {};
      const tooLong = this.managerCommentsError();
      if (tooLong) errors.managerComments = tooLong;
      if (!this.approveFrom) errors.fromDate = required;
      if (!this.approveTo) errors.toDate = required;
      this.errors = errors;
      if (Object.keys(errors).length) return;
      this.save({
        action: 'APPROVE',
        fromDate: this.approveFrom,
        toDate: this.approveTo,
        consulted: this.consulted.map((item) => item.id),
        managerComments: this.managerComments.trim(),
        comment: this.comment.trim() || null,
      });
    },
    onSendBack() {
      const note = this.comment.trim();
      if (!note) {
        this.errors = {comment: this.$t('general.required')};
        return;
      }
      const tooLong = this.managerCommentsError();
      if (tooLong) {
        this.errors = {managerComments: tooLong};
        return;
      }
      this.save({
        action: 'SEND_BACK',
        note,
        consulted: this.consulted.map((item) => item.id),
        managerComments: this.managerComments.trim(),
      });
    },
    onReject() {
      const comment = this.comment.trim();
      if (!comment) {
        this.errors = {comment: this.$t('general.required')};
        return;
      }
      const tooLong = this.managerCommentsError();
      if (tooLong) {
        this.errors = {managerComments: tooLong};
        return;
      }
      this.save({
        action: 'REJECT',
        comment,
        consulted: this.consulted.map((item) => item.id),
        managerComments: this.managerComments.trim(),
      });
    },
    onEnd() {
      if (!this.endDate) {
        this.errors = {endDate: this.$t('general.required')};
        return;
      }
      this.save({
        action: 'END',
        toDate: this.endDate,
        comment: this.comment.trim() || null,
      });
    },
    async onCancel() {
      const confirmation = await this.$refs.cancelDialog.showDialog();
      if (confirmation !== 'ok') return;
      this.save({action: 'CANCEL', reason: this.comment.trim() || null});
    },
    save(body) {
      this.isLoading = true;
      this.errors = {};
      this.http
        .update(this.request.id, body)
        .then(() => {
          this.$toast.updateSuccess();
          this.$emit('saved');
        })
        .catch((error) => {
          // Other statuses are toasted by the API service
          if (getErrorStatus(error) !== 422) return;
          let key =
            getInvalidParamKeys(error).find((name) => FIELDS.includes(name)) ??
            'other';
          // End early's toDate is the new end date; cancel's reason is the comment box
          if (body.action === 'END' && key === 'toDate') key = 'endDate';
          if (key === 'reason' || key === 'note') key = 'comment';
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
<style lang="scss" scoped>
.wfo-pre-line {
  white-space: pre-line;
}
.wfo-hometown-warning {
  margin-bottom: 0.75rem;
}
.wfo-send-back-hint {
  margin-top: 0.25rem;
  font-size: 0.75rem;
}
</style>
