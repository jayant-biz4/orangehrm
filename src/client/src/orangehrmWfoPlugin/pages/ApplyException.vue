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

<template>
  <div class="orangehrm-background-container wfo-root">
    <oxd-text tag="h6" class="orangehrm-main-title wfo-page-title">
      {{ $t('wfo.wfo_exceptions') }}
    </oxd-text>
    <div class="wfo-exceptions">
      <section class="orangehrm-card-container wfo-exceptions-form">
        <oxd-text tag="h6" class="orangehrm-main-title">
          {{
            editing
              ? $t('wfo.edit_exception_action')
              : $t('wfo.apply_for_exception')
          }}
        </oxd-text>
        <oxd-divider />
        <oxd-text v-if="exempt && !editing" tag="p" class="wfo-my-wfo-text">
          {{ $t('wfo.exceptions_not_available_exempt') }}
        </oxd-text>
        <oxd-form v-else :loading="isLoading" @submit-valid="onSave">
          <oxd-form-row>
            <div data-field="date">
              <oxd-input-field
                v-model="exception.date"
                type="select"
                :label="$t('general.date')"
                :options="dateOptions"
                :rules="rules.date"
                :disabled="saved || editing"
                required
              />
              <oxd-text
                v-if="!offeredDates.length && !editing"
                tag="p"
                class="wfo-hint"
              >
                {{ $t('wfo.no_days_to_apply_for') }}
              </oxd-text>
              <oxd-text v-if="errors.date" tag="p" class="wfo-field-error">
                {{ errors.date }}
              </oxd-text>
            </div>
          </oxd-form-row>
          <oxd-form-row>
            <div data-field="category">
              <oxd-input-field
                v-model="exception.category"
                type="select"
                :label="$t('wfo.exception_category')"
                :options="categoryOptions"
                :rules="rules.category"
                :disabled="saved"
                required
              />
              <oxd-text v-if="errors.category" tag="p" class="wfo-field-error">
                {{ errors.category }}
              </oxd-text>
            </div>
          </oxd-form-row>
          <oxd-form-row>
            <div data-field="reason">
              <oxd-input-field
                v-model="exception.reason"
                type="textarea"
                :label="$t('wfo.reason')"
                :rules="rules.reason"
                :disabled="saved"
                required
              />
              <oxd-text v-if="errors.reason" tag="p" class="wfo-field-error">
                {{ errors.reason }}
              </oxd-text>
            </div>
          </oxd-form-row>
          <oxd-form-row>
            <div data-field="makeupDate">
              <date-input
                v-model="exception.makeupDate"
                :label="$t('wfo.makeup_date')"
                :rules="rules.makeupDate"
                :disabled="saved"
              />
              <oxd-text
                v-if="errors.makeupDate"
                tag="p"
                class="wfo-field-error"
              >
                {{ errors.makeupDate }}
              </oxd-text>
            </div>
          </oxd-form-row>
          <oxd-form-row>
            <div data-field="attachment">
              <oxd-input-field
                v-if="files.length + uploaded.length < maxFiles"
                v-model="file"
                type="file"
                :label="$t('general.attachments')"
                :button-label="$t('general.browse')"
                :placeholder="$t('general.no_file_selected')"
              />
              <oxd-text tag="p" class="wfo-hint">
                {{ $t('wfo.attachments_hint', {count: maxFiles}) }}
                {{ $t('general.accepts_up_to_n_mb', {count: maxFileSizeMb}) }}
              </oxd-text>
              <oxd-text v-if="!editing" tag="p" class="wfo-hint wfo-hr-told">
                {{ $t('wfo.hr_told_on_submit') }}
              </oxd-text>
              <div
                v-for="item in uploaded"
                :key="`uploaded-${item.id}`"
                class="wfo-file wfo-uploaded"
              >
                <oxd-text tag="span">{{ item.fileName }}</oxd-text>
                <oxd-icon-button
                  v-if="!saved"
                  name="trash"
                  class="wfo-delete-uploaded"
                  @click="onDeleteUploaded(item)"
                />
              </div>
              <div v-for="(item, index) in files" :key="index" class="wfo-file">
                <oxd-text tag="span">{{ item.name }}</oxd-text>
                <oxd-icon-button name="trash" @click="removeFile(index)" />
              </div>
              <oxd-text
                v-if="errors.attachment"
                tag="p"
                class="wfo-field-error"
              >
                {{ errors.attachment }}
              </oxd-text>
            </div>
          </oxd-form-row>
          <oxd-text v-if="saved" tag="p" class="wfo-note">
            {{ $t('wfo.application_saved_upload_remaining') }}
          </oxd-text>
          <oxd-divider />
          <oxd-form-actions>
            <required-text />
            <oxd-button
              v-if="editing"
              class="wfo-cancel-edit"
              type="button"
              display-type="ghost"
              :label="$t('general.cancel')"
              @click="resetForm"
            />
            <oxd-button
              class="orangehrm-left-space wfo-submit"
              display-type="secondary"
              type="submit"
              :label="editing ? $t('general.save') : $t('general.submit')"
            />
          </oxd-form-actions>
        </oxd-form>
      </section>
      <section class="orangehrm-card-container wfo-exceptions-list">
        <div class="wfo-list-header">
          <oxd-text tag="h6" class="orangehrm-main-title">
            {{ $t('wfo.my_exceptions') }}
          </oxd-text>
          <div class="wfo-chips">
            <button
              v-for="chip in chips"
              :key="chip.id"
              type="button"
              :class="['wfo-chip', {'--active': filter === chip.id}]"
              :data-chip="chip.id"
              @click="filter = chip.id"
            >
              {{ chip.label }}
            </button>
          </div>
        </div>
        <div class="wfo-rule-table-wrap">
          <table v-if="rows.length" class="wfo-rule-table">
            <thead>
              <tr>
                <th>{{ $t('general.date') }}</th>
                <th>{{ $t('wfo.exception_category') }}</th>
                <th>{{ $t('wfo.makeup_date') }}</th>
                <th>{{ $t('general.status') }}</th>
                <th></th>
              </tr>
            </thead>
            <tbody>
              <tr v-for="item in rows" :key="item.id" class="wfo-my-exception">
                <td class="wfo-date-cell">{{ formatApiDate(item.date) }}</td>
                <td>
                  {{
                    $t(`wfo.exception_category_${item.category.toLowerCase()}`)
                  }}
                </td>
                <td>
                  {{ item.makeupDate ? formatApiDate(item.makeupDate) : '–' }}
                </td>
                <td>
                  <span :class="['wfo-pill', `--${item.status.toLowerCase()}`]">
                    {{
                      $t(`wfo.exception_status_${item.status.toLowerCase()}`)
                    }}
                  </span>
                </td>
                <td class="wfo-row-actions">
                  <template v-if="item.status === 'PENDING'">
                    <a
                      v-if="!item.raisedByHr"
                      class="wfo-edit"
                      href="#"
                      @click.prevent="onEdit(item.id)"
                    >
                      {{ $t('general.edit') }}
                    </a>
                    <template v-if="!item.raisedByHr"> · </template>
                    <a
                      class="wfo-cancel"
                      href="#"
                      @click.prevent="onCancelException(item.id)"
                    >
                      {{ $t('general.cancel') }}
                    </a>
                    ·
                  </template>
                  <a class="wfo-view" href="#" @click.prevent="viewing = item">
                    {{ $t('general.view') }}
                  </a>
                </td>
              </tr>
            </tbody>
          </table>
          <oxd-text v-else-if="!isListLoading" tag="p" class="wfo-my-wfo-text">
            {{ $t('wfo.no_applications') }}
          </oxd-text>
        </div>
        <div class="orangehrm-bottom-container">
          <oxd-pagination
            v-if="showPaginator"
            v-model:current="currentPage"
            :length="pages"
          />
        </div>
      </section>
    </div>
    <confirmation-dialog
      ref="cancelDialog"
      :title="$t('general.are_you_sure')"
      :subtitle="$t('wfo.cancel_application_confirmation')"
      :cancel-label="$t('general.no_cancel')"
      :confirm-label="$t('wfo.yes_cancel_application')"
    />
    <confirmation-dialog
      ref="discardDialog"
      :title="$t('general.are_you_sure')"
      :subtitle="$t('wfo.discard_changes_confirmation')"
      :cancel-label="$t('general.no_cancel')"
      :confirm-label="$t('wfo.yes_discard_changes')"
    />
    <delete-confirmation ref="deleteDialog" />
    <my-exception-view
      v-if="viewing"
      :exception="viewing"
      @close="viewing = null"
    />
  </div>
</template>

<script>
import {computed, ref} from 'vue';
import usePaginate from '@/core/util/composable/usePaginate';
import {APIService} from '@/core/util/services/api.service';
import {
  maxFileSize,
  required,
  shouldNotExceedCharLength,
  validDateFormat,
  validFileTypes,
} from '@/core/util/validation/rules';
import useDateFormat from '@/core/util/composable/useDateFormat';
import useWfoDate from '@/orangehrmWfoPlugin/util/useWfoDate';
import ConfirmationDialog from '@/core/components/dialogs/ConfirmationDialog';
import DeleteConfirmationDialog from '@/core/components/dialogs/DeleteConfirmationDialog';
import MyExceptionView from '@/orangehrmWfoPlugin/components/MyExceptionView';
import {
  getErrorMessage,
  getErrorStatus,
  getInvalidParamKeys,
} from '@/orangehrmWfoPlugin/util/wfo';

const EXCEPTIONS_PATH = '/api/v2/wfo/my/exceptions';
const CATEGORIES = ['PERSONAL', 'ILLNESS', 'OFFICIAL', 'OTHER'];
const FILE_TYPES = ['application/pdf', 'image/png', 'image/jpeg'];
const FIELDS = ['date', 'category', 'reason', 'makeupDate'];
// AttachmentService::MAX_FILES
const MAX_FILES = 5;

/**
 * The WFO Exceptions page: apply for an exception on an expected office day (FR-7.1–7.3) and list the employee's
 * own exceptions. The exception is created first, then its attachments are uploaded one per request; a failed
 * upload keeps the exception, and submitting again uploads the files still waiting. A pending exception can be
 * edited (not its date) or cancelled from the list; a decided one can be viewed
 */
export default {
  name: 'WfoApplyException',

  components: {
    'confirmation-dialog': ConfirmationDialog,
    'delete-confirmation': DeleteConfirmationDialog,
    'my-exception-view': MyExceptionView,
  },

  props: {
    // Exempt today (the API refuses to apply)
    exempt: {
      type: Boolean,
      default: false,
    },
    // The expected days the employee can apply for, yyyy-MM-dd oldest first
    dates: {
      type: Array,
      default: () => [],
    },
    // Bytes per file (wfo.attachment_max_mb)
    maxFileSize: {
      type: Number,
      required: true,
    },
    // yyyy-MM-dd to preselect (a link from My WFO)
    date: {
      type: String,
      default: null,
    },
    // A pending exception to edit (a link from My WFO)
    id: {
      type: Number,
      default: null,
    },
  },

  setup() {
    const {userDateFormat} = useDateFormat();
    const {formatApiDate} = useWfoDate();
    const http = new APIService(window.appGlobal.baseUrl, EXCEPTIONS_PATH);
    http.setIgnorePath(EXCEPTIONS_PATH);
    // The list, get and cancel keep the API service's own error toasts
    const listHttp = new APIService(window.appGlobal.baseUrl, EXCEPTIONS_PATH);
    // The list: all, pending only, or decided
    const filter = ref('ALL');
    const query = computed(() => ({
      status: filter.value === 'ALL' ? undefined : filter.value,
    }));
    const {
      showPaginator,
      currentPage,
      pages,
      response,
      isLoading: isListLoading,
      execQuery,
    } = usePaginate(listHttp, {query, pageSize: 10, toastNoRecords: false});
    return {
      http,
      listHttp,
      userDateFormat,
      formatApiDate,
      filter,
      showPaginator,
      currentPage,
      pages,
      isListLoading,
      execQuery,
      list: response,
    };
  },

  data() {
    return {
      isLoading: false,
      exception: {date: null, category: null, reason: '', makeupDate: null},
      // The file input's value; a chosen file moves to files at once
      file: null,
      files: [],
      // The dates offered: the prop, kept current as exceptions are applied for and cancelled
      offeredDates: [...this.dates],
      // Pending exceptions in all, for the chip
      pendingCount: 0,
      // The files already uploaded to the exception being edited
      uploaded: [],
      // The form as loaded, to tell whether the user changed it
      baseline: '',
      // The pending exception being edited
      editId: null,
      // Set once the exception is created or updated
      savedId: null,
      // The decided exception shown read only
      viewing: null,
      // The API's message by field
      errors: {},
      maxFiles: MAX_FILES,
      rules: {
        date: [required],
        category: [required],
        reason: [required, shouldNotExceedCharLength(1000)],
        makeupDate: [validDateFormat(this.userDateFormat)],
      },
    };
  },

  computed: {
    saved() {
      return this.savedId !== null;
    },
    editing() {
      return this.editId !== null;
    },
    rows() {
      return this.list?.data ?? [];
    },
    chips() {
      return [
        {id: 'ALL', label: this.$t('wfo.filter_all_exceptions')},
        {
          id: 'PENDING',
          label:
            this.pendingCount > 0
              ? `${this.$t('wfo.filter_pending_exceptions')} · ${
                  this.pendingCount
                }`
              : this.$t('wfo.filter_pending_exceptions'),
        },
        {id: 'DECIDED', label: this.$t('wfo.filter_decided_exceptions')},
      ];
    },
    dateOptions() {
      // The date of an exception being edited can't change; it may be past the apply window
      const dates =
        this.editing && this.exception.date
          ? [this.exception.date.id]
          : this.offeredDates;
      return dates.map((date) => ({
        id: date,
        label: this.formatApiDate(date),
      }));
    },
    categoryOptions() {
      return CATEGORIES.map((category) => ({
        id: category,
        label: this.$t(`wfo.exception_category_${category.toLowerCase()}`),
      }));
    },
    maxFileSizeMb() {
      return Math.round((this.maxFileSize / (1024 * 1024)) * 100) / 100;
    },
  },

  watch: {
    filter() {
      // usePaginate reloads on a page change only
      if (this.currentPage === 1) {
        this.execQuery();
      } else {
        this.currentPage = 1;
      }
    },
    'exception.date'() {
      this.errors.date = null;
    },
    'exception.category'() {
      this.errors.category = null;
    },
    'exception.reason'() {
      this.errors.reason = null;
    },
    'exception.makeupDate'() {
      this.errors.makeupDate = null;
    },
    file(file) {
      if (file) {
        this.addFile(file);
        this.file = null;
      }
    },
  },

  created() {
    if (this.id !== null) {
      this.loadForEdit(this.id);
    } else if (this.date !== null && this.dates.includes(this.date)) {
      this.exception.date = {
        id: this.date,
        label: this.formatApiDate(this.date),
      };
    }
    this.baseline = this.snapshot();
    this.loadPendingCount();
  },

  methods: {
    loadForEdit(id) {
      this.listHttp
        .get(id)
        .then(({data}) => {
          const item = data.data;
          // Only a pending exception, not one raised by HR, can be changed
          if (item.status !== 'PENDING' || item.raisedByHr) return;
          this.resetForm();
          this.editId = item.id;
          this.exception = {
            date: {id: item.date, label: this.formatApiDate(item.date)},
            category: this.categoryOptions.find(
              (option) => option.id === item.category,
            ),
            reason: item.reason,
            makeupDate: item.makeupDate,
          };
          this.baseline = this.snapshot();
          return this.loadUploaded(item.id);
        })
        .catch(() => {
          // The API service shows the error toast
        });
    },
    snapshot() {
      return JSON.stringify([
        this.exception.date?.id,
        this.exception.category?.id,
        this.exception.reason,
        this.exception.makeupDate,
        this.files.length,
      ]);
    },
    loadUploaded(id) {
      return new APIService(
        window.appGlobal.baseUrl,
        `${EXCEPTIONS_PATH}/${id}/attachments`,
      )
        .getAll()
        .then(({data}) => {
          this.uploaded = data.data;
        })
        .catch(() => {
          // The API service shows the error toast
          this.uploaded = [];
        });
    },
    loadPendingCount() {
      return this.listHttp
        .getAll({status: 'PENDING', limit: 1})
        .then(({data}) => {
          this.pendingCount = data.meta?.total ?? 0;
        })
        .catch(() => {
          this.pendingCount = 0;
        });
    },
    onDeleteUploaded(item) {
      this.$refs.deleteDialog.showDialog().then((confirmation) => {
        if (confirmation !== 'ok') return;
        new APIService(
          window.appGlobal.baseUrl,
          `${EXCEPTIONS_PATH}/${this.editId}/attachments`,
        )
          .deleteAll({ids: [item.id]})
          .then(() => {
            this.$toast.deleteSuccess();
            return this.loadUploaded(this.editId);
          })
          .catch(() => {
            // The API service shows the error toast
          });
      });
    },
    async onEdit(id) {
      // Changes in the form are not thrown away unasked
      if (!this.saved && this.snapshot() !== this.baseline) {
        const confirmation = await this.$refs.discardDialog.showDialog();
        if (confirmation !== 'ok') return;
      }
      this.loadForEdit(id);
    },
    async onCancelException(id) {
      const confirmation = await this.$refs.cancelDialog.showDialog();
      if (confirmation !== 'ok') return;
      try {
        await this.listHttp.update(id, {status: 'CANCELLED'});
      } catch (error) {
        // The API service shows the error toast
        return;
      }
      this.$toast.updateSuccess();
      const date = this.rows.find((item) => item.id === id)?.date;
      if (date && !this.offeredDates.includes(date)) {
        this.offeredDates = [...this.offeredDates, date].sort();
      }
      if (this.editId === id) this.resetForm();
      // The last row of a page after the first: the page is gone
      if (this.rows.length === 1 && this.currentPage > 1) {
        this.currentPage -= 1;
      } else {
        await this.execQuery();
      }
      this.loadPendingCount();
    },
    resetForm() {
      this.editId = null;
      this.savedId = null;
      this.errors = {};
      this.files = [];
      this.uploaded = [];
      this.exception = {
        date: null,
        category: null,
        reason: '',
        makeupDate: null,
      };
      this.baseline = this.snapshot();
    },
    addFile(file) {
      const checks = [
        validFileTypes(FILE_TYPES),
        maxFileSize(this.maxFileSize),
      ].map((rule) => rule(file));
      const message = checks.find((result) => result !== true);
      this.errors.attachment = message ?? null;
      if (
        message === undefined &&
        this.files.length + this.uploaded.length < MAX_FILES
      ) {
        this.files.push(file);
      }
    },
    removeFile(index) {
      this.files.splice(index, 1);
      this.errors.attachment = null;
    },
    async onSave() {
      this.isLoading = true;
      this.errors = {};
      try {
        if (!this.saved && this.editing) {
          await this.http.update(this.editId, {
            action: 'update',
            category: this.exception.category?.id,
            reason: this.exception.reason,
            makeupDate: this.exception.makeupDate || null,
          });
          this.savedId = this.editId;
        } else if (!this.saved) {
          const {data} = await this.http.create({
            date: this.exception.date?.id,
            category: this.exception.category?.id,
            reason: this.exception.reason,
            makeupDate: this.exception.makeupDate || null,
          });
          this.savedId = data.data.id;
        }
        const attachmentHttp = new APIService(
          window.appGlobal.baseUrl,
          `${EXCEPTIONS_PATH}/${this.savedId}/attachments`,
        );
        attachmentHttp.setIgnorePath(`${EXCEPTIONS_PATH}/[0-9]+/attachments`);
        // One file per request, in order; an uploaded file leaves the list
        while (this.files.length) {
          await attachmentHttp.create({attachment: this.files[0]});
          this.files.shift();
        }
        if (this.editing) {
          this.$toast.updateSuccess();
        } else {
          this.$toast.saveSuccess();
          // The date now has an active exception
          const applied = this.exception.date?.id;
          this.offeredDates = this.offeredDates.filter(
            (date) => date !== applied,
          );
        }
        this.resetForm();
        await this.execQuery();
        this.loadPendingCount();
      } catch (error) {
        this.showErrors(error);
      } finally {
        this.isLoading = false;
      }
    },
    showErrors(error) {
      // Other statuses are toasted by the API service
      if (getErrorStatus(error) !== 422) return;
      const fields = this.saved ? ['attachment'] : FIELDS;
      const message = getErrorMessage(error) ?? this.$t('general.invalid');
      const keys = getInvalidParamKeys(error).filter((key) =>
        fields.includes(key),
      );
      // A key without a field of its own shows on the date, or on the attachments once saved
      (keys.length ? keys : [this.saved ? 'attachment' : 'date']).forEach(
        (key) => {
          this.errors[key] = message;
        },
      );
    },
  },
};
</script>

<style src="./wfo.scss" lang="scss" scoped></style>
<style lang="scss" scoped>
.wfo-page-title {
  margin-bottom: 0.75rem;
}
.wfo-exceptions {
  display: flex;
  flex-wrap: wrap;
  gap: 1rem;
  align-items: flex-start;
}
.wfo-exceptions-form {
  flex: 1 1 340px;
  max-width: 400px;
}
.wfo-exceptions-list {
  flex: 2 1 560px;
  min-width: 0;
}
.wfo-list-header {
  display: flex;
  flex-wrap: wrap;
  justify-content: space-between;
  align-items: center;
  gap: 0.75rem;
  margin-bottom: 0.5rem;
}
.wfo-chips {
  display: flex;
  gap: 0.375rem;
}
.wfo-chip {
  font: inherit;
  font-size: 0.8125rem;
  font-weight: 700;
  padding: 0.25rem 0.875rem;
  border: 1.5px solid #e3e4ea;
  border-radius: 1.125rem;
  background: #fff;
  color: #50545e;
  cursor: pointer;
  &.--active {
    border-color: #ff7b1d;
    background: #fff4eb;
    color: #9a4508;
  }
}
.wfo-date-cell {
  font-weight: 700;
  white-space: nowrap;
}
.wfo-row-actions {
  text-align: right;
  white-space: nowrap;
  a {
    font-size: 0.8125rem;
    font-weight: 700;
    color: #c2570c;
  }
}
.wfo-pill {
  display: inline-block;
  padding: 0.1875rem 0.625rem;
  border-radius: 0.75rem;
  font-size: 0.8125rem;
  font-weight: 700;
  &.--pending {
    color: #1d4f86;
    background: #e5f0fb;
  }
  &.--approved_waived {
    color: #2f6f3e;
    background: #e7f4ea;
  }
  &.--approved_makeup {
    color: #8a5600;
    background: #fdf0d9;
  }
  &.--rejected {
    color: #a12a22;
    background: #fbe7e5;
  }
  &.--cancelled {
    color: #50545e;
    background: #f0f0f3;
  }
}
</style>
