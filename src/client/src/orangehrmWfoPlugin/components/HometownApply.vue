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
  <section class="orangehrm-card-container wfo-hometown-apply">
    <oxd-text tag="h6" class="orangehrm-main-title">
      {{ $t('wfo.work_from_home_town') }}
    </oxd-text>
    <oxd-divider />
    <hometown-thread :notes="notes" />
    <oxd-form :loading="isLoading" @submit-valid="onSave">
      <oxd-form-row>
        <oxd-grid :cols="3" class="orangehrm-full-width-grid">
          <oxd-grid-item>
            <date-input
              v-model="form.fromDate"
              :label="$t('general.from')"
              :rules="rules.date"
              :disabled="saved"
              required
            />
            <oxd-text v-if="errors.fromDate" tag="p" class="wfo-field-error">
              {{ errors.fromDate }}
            </oxd-text>
          </oxd-grid-item>
          <oxd-grid-item>
            <date-input
              v-model="form.toDate"
              :label="$t('general.to')"
              :rules="rules.date"
              :disabled="saved"
              required
            />
            <oxd-text v-if="errors.toDate" tag="p" class="wfo-field-error">
              {{ errors.toDate }}
            </oxd-text>
          </oxd-grid-item>
          <oxd-grid-item>
            <oxd-input-field
              v-model="form.homeTown"
              :label="$t('wfo.home_town')"
              :rules="rules.homeTown"
              :disabled="saved"
              required
            />
            <oxd-text v-if="errors.homeTown" tag="p" class="wfo-field-error">
              {{ errors.homeTown }}
            </oxd-text>
          </oxd-grid-item>
        </oxd-grid>
      </oxd-form-row>
      <oxd-form-row>
        <oxd-input-field
          v-model="form.reason"
          type="textarea"
          :label="$t('wfo.reason')"
          :rules="rules.reason"
          :disabled="saved"
          required
        />
        <oxd-text v-if="errors.reason" tag="p" class="wfo-field-error">
          {{ errors.reason }}
        </oxd-text>
      </oxd-form-row>
      <oxd-form-row v-if="editing">
        <oxd-input-field
          v-model="form.reply"
          type="textarea"
          :label="$t('wfo.reply')"
          :rules="rules.reply"
          :disabled="saved"
          required
        />
        <oxd-text v-if="errors.reply" tag="p" class="wfo-field-error">
          {{ errors.reply }}
        </oxd-text>
      </oxd-form-row>
      <oxd-form-row>
        <hometown-files
          v-model="files"
          :max-file-size="maxFileSize"
          :error="errors.attachment"
        />
      </oxd-form-row>
      <oxd-text
        v-if="exceptionDates.length"
        tag="p"
        class="wfo-note wfo-hometown-warning"
      >
        {{
          $t('wfo.hometown_apply_exceptions', {
            dates: exceptionDates.map(formatApiDate).join(', '),
          })
        }}
      </oxd-text>
      <oxd-text v-if="saved" tag="p" class="wfo-note">
        {{ $t('wfo.application_saved_upload_remaining') }}
      </oxd-text>
      <oxd-text v-if="errors.other" tag="p" class="wfo-field-error">
        {{ errors.other }}
      </oxd-text>
      <oxd-divider />
      <oxd-form-actions>
        <required-text />
        <oxd-button
          type="button"
          display-type="ghost"
          :label="$t('general.cancel')"
          @click="onClose"
        />
        <oxd-button
          class="orangehrm-left-space wfo-hometown-submit"
          display-type="secondary"
          type="submit"
          :label="editing ? $t('wfo.resubmit') : $t('general.submit')"
        />
      </oxd-form-actions>
    </oxd-form>
  </section>
</template>

<script>
import {APIService} from '@/core/util/services/api.service';
import {
  required,
  shouldNotExceedCharLength,
  validDateFormat,
} from '@/core/util/validation/rules';
import useDateFormat from '@/core/util/composable/useDateFormat';
import useWfoDate from '@/orangehrmWfoPlugin/util/useWfoDate';
import HometownFiles from '@/orangehrmWfoPlugin/components/HometownFiles';
import HometownThread from '@/orangehrmWfoPlugin/components/HometownThread';
import {uploadHometownFiles} from '@/orangehrmWfoPlugin/util/hometown';
import {
  getErrorMessage,
  getErrorStatus,
  getInvalidParamKeys,
} from '@/orangehrmWfoPlugin/util/wfo';

const MY_REQUESTS_PATH = '/api/v2/wfo/my/hometown-requests';
const FIELDS = ['fromDate', 'toDate', 'homeTown', 'reason', 'reply'];

/**
 * The employee applies to work from their home town (spec "Screens" 1): from, to, home town, reason and
 * documents. Once both dates are set, the form warns about the employee's exceptions in the range, which approval
 * would cancel. The request is created first, then the documents are uploaded one per request; a failed upload
 * keeps the request and submitting again uploads the files left.
 * Given a sent-back request ("needs information"), the form is prefilled and the applicant changes it, writes a
 * reply (required) and resubmits it (PUT RESUBMIT), under the notes thread; documents are uploaded as on apply
 */
export default {
  name: 'WfoHometownApply',
  components: {
    'hometown-files': HometownFiles,
    'hometown-thread': HometownThread,
  },
  props: {
    // The sent-back request to resubmit; none: a new application
    request: {
      type: Object,
      default: null,
    },
    // Bytes per file (wfo.attachment_max_mb)
    maxFileSize: {
      type: Number,
      default: null,
    },
  },
  emits: ['close', 'saved'],

  setup() {
    const {userDateFormat} = useDateFormat();
    const {formatApiDate} = useWfoDate();
    const http = new APIService(window.appGlobal.baseUrl, MY_REQUESTS_PATH);
    http.setIgnorePath(MY_REQUESTS_PATH);
    return {http, userDateFormat, formatApiDate};
  },

  data() {
    return {
      isLoading: false,
      form: {
        fromDate: this.request?.fromDate ?? null,
        toDate: this.request?.toDate ?? null,
        homeTown: this.request?.homeTown ?? '',
        reason: this.request?.reason ?? '',
        reply: '',
      },
      files: [],
      notes: [],
      exceptionDates: [],
      savedId: null,
      errors: {},
      rules: {
        date: [required, validDateFormat(this.userDateFormat)],
        homeTown: [required, shouldNotExceedCharLength(100)],
        reason: [required, shouldNotExceedCharLength(5000)],
        reply: [required, shouldNotExceedCharLength(1000)],
      },
    };
  },

  computed: {
    saved() {
      return this.savedId !== null;
    },
    editing() {
      return this.request !== null;
    },
  },

  watch: {
    'form.fromDate'() {
      this.loadPreview();
    },
    'form.toDate'() {
      this.loadPreview();
    },
  },

  created() {
    if (!this.editing) return;
    this.loadPreview();
    // Lists carry no notes: the single request does
    new APIService(window.appGlobal.baseUrl, MY_REQUESTS_PATH)
      .get(this.request.id)
      .then(({data}) => {
        this.notes = data.data.notes ?? [];
      })
      .catch(() => {
        // The API service shows the error toast
        this.notes = [];
      });
  },

  methods: {
    // A request created but not fully uploaded stays: the list reloads
    onClose() {
      this.$emit(this.saved ? 'saved' : 'close');
    },
    loadPreview() {
      const {fromDate, toDate} = this.form;
      if (!fromDate || !toDate || toDate < fromDate) {
        this.exceptionDates = [];
        return;
      }
      new APIService(
        window.appGlobal.baseUrl,
        '/api/v2/wfo/my/hometown-preview',
      )
        .getAll({fromDate, toDate})
        .then(({data}) => {
          // A later change of the range may have answered first
          if (fromDate === this.form.fromDate && toDate === this.form.toDate) {
            this.exceptionDates = data.data.exceptions;
          }
        })
        .catch(() => {
          // The API service shows the error toast
          this.exceptionDates = [];
        });
    },
    async onSave() {
      this.isLoading = true;
      this.errors = {};
      try {
        if (!this.saved) {
          const body = {
            fromDate: this.form.fromDate,
            toDate: this.form.toDate,
            homeTown: this.form.homeTown.trim(),
            reason: this.form.reason,
          };
          if (this.editing) {
            await this.http.update(this.request.id, {
              action: 'RESUBMIT',
              ...body,
              reply: this.form.reply.trim(),
            });
            this.savedId = this.request.id;
          } else {
            const {data} = await this.http.create(body);
            this.savedId = data.data.id;
          }
        }
        await uploadHometownFiles(
          `${MY_REQUESTS_PATH}/${this.savedId}/attachments`,
          this.files,
        );
        this.$toast.saveSuccess();
        this.$emit('saved');
      } catch (error) {
        // Other statuses are toasted by the API service
        if (getErrorStatus(error) !== 422) return;
        const fields = this.saved ? ['attachment'] : FIELDS;
        const key =
          getInvalidParamKeys(error).find((name) => fields.includes(name)) ??
          (this.saved ? 'attachment' : 'other');
        this.errors = {
          [key]: getErrorMessage(error) ?? this.$t('general.invalid'),
        };
      } finally {
        this.isLoading = false;
      }
    },
  },
};
</script>

<style src="../pages/wfo.scss" lang="scss" scoped></style>
