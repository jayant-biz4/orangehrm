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
  <div class="orangehrm-background-container">
    <div class="orangehrm-card-container">
      <oxd-text tag="h6" class="orangehrm-main-title">
        {{ $t('wfo.apply_for_exception') }}
      </oxd-text>
      <oxd-divider />
      <oxd-text v-if="exempt" tag="p" class="wfo-my-wfo-text">
        {{ $t('wfo.exceptions_not_available_exempt') }}
      </oxd-text>
      <oxd-form v-else :loading="isLoading" @submit-valid="onSave">
        <oxd-form-row>
          <oxd-grid :cols="3" class="orangehrm-full-width-grid">
            <oxd-grid-item data-field="date">
              <oxd-input-field
                v-model="exception.date"
                type="select"
                :label="$t('general.date')"
                :options="dateOptions"
                :rules="rules.date"
                :disabled="saved"
                required
              />
              <oxd-text v-if="!dates.length" tag="p" class="wfo-hint">
                {{ $t('wfo.no_days_to_apply_for') }}
              </oxd-text>
              <oxd-text v-if="errors.date" tag="p" class="wfo-field-error">
                {{ errors.date }}
              </oxd-text>
            </oxd-grid-item>
            <oxd-grid-item data-field="category">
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
            </oxd-grid-item>
            <oxd-grid-item data-field="makeupDate">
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
            </oxd-grid-item>
          </oxd-grid>
        </oxd-form-row>
        <oxd-form-row>
          <oxd-grid :cols="2" class="orangehrm-full-width-grid">
            <oxd-grid-item data-field="reason">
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
            </oxd-grid-item>
            <oxd-grid-item data-field="attachment">
              <oxd-input-field
                v-if="files.length < maxFiles"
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
              <oxd-text tag="p" class="wfo-hint wfo-hr-told">
                {{ $t('wfo.hr_told_on_submit') }}
              </oxd-text>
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
            </oxd-grid-item>
          </oxd-grid>
        </oxd-form-row>
        <oxd-text v-if="saved" tag="p" class="wfo-note">
          {{ $t('wfo.application_saved_upload_remaining') }}
        </oxd-text>
        <oxd-divider />
        <oxd-form-actions>
          <required-text />
          <submit-button />
        </oxd-form-actions>
      </oxd-form>
    </div>
  </div>
</template>

<script>
import {APIService} from '@/core/util/services/api.service';
import {navigate} from '@/core/util/helper/navigation';
import {
  maxFileSize,
  required,
  shouldNotExceedCharLength,
  validDateFormat,
  validFileTypes,
} from '@/core/util/validation/rules';
import useDateFormat from '@/core/util/composable/useDateFormat';
import useWfoDate from '@/orangehrmWfoPlugin/util/useWfoDate';
import {
  getErrorMessage,
  getErrorStatus,
  getInvalidParamKeys,
} from '@/orangehrmWfoPlugin/util/wfo';

const EXCEPTIONS_PATH = '/api/v2/wfo/my/exceptions';
const MY_WFO_URL = '/wfo/viewMyWfo';
const CATEGORIES = ['PERSONAL', 'ILLNESS', 'OFFICIAL', 'OTHER'];
const FILE_TYPES = ['application/pdf', 'image/png', 'image/jpeg'];
const FIELDS = ['date', 'category', 'reason', 'makeupDate'];
// AttachmentService::MAX_FILES
const MAX_FILES = 5;

/**
 * Apply for an exception on an expected office day (FR-7.1–7.3). The exception is created first, then its
 * attachments are uploaded one per request; a failed upload keeps the exception, and submitting again uploads
 * the files still waiting
 */
export default {
  name: 'WfoApplyException',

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
  },

  setup() {
    const {userDateFormat} = useDateFormat();
    const {formatApiDate} = useWfoDate();
    const http = new APIService(window.appGlobal.baseUrl, EXCEPTIONS_PATH);
    http.setIgnorePath(EXCEPTIONS_PATH);
    return {http, userDateFormat, formatApiDate};
  },

  data() {
    return {
      isLoading: false,
      exception: {date: null, category: null, reason: '', makeupDate: null},
      // The file input's value; a chosen file moves to files at once
      file: null,
      files: [],
      // Set once the exception is created
      savedId: null,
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
    dateOptions() {
      return this.dates.map((date) => ({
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

  methods: {
    addFile(file) {
      const checks = [
        validFileTypes(FILE_TYPES),
        maxFileSize(this.maxFileSize),
      ].map((rule) => rule(file));
      const message = checks.find((result) => result !== true);
      this.errors.attachment = message ?? null;
      if (message === undefined && this.files.length < MAX_FILES) {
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
        if (!this.saved) {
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
        this.$toast.saveSuccess();
        navigate(MY_WFO_URL);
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
