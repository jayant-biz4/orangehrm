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
    class="orangehrm-dialog-modal wfo-root wfo-raise-dialog"
    @update:show="onClose"
  >
    <div class="orangehrm-modal-header">
      <oxd-text type="card-title">
        {{ $t('wfo.record_hometown_period') }}
      </oxd-text>
    </div>
    <oxd-divider />
    <oxd-form :loading="isLoading">
      <oxd-form-row>
        <oxd-grid :cols="2" class="orangehrm-full-width-grid">
          <oxd-grid-item>
            <wfo-employee-autocomplete
              v-model="form.employee"
              :label="$t('general.employee_name')"
              :disabled="saved"
              required
            />
            <oxd-text v-if="errors.empNumber" tag="p" class="wfo-field-error">
              {{ errors.empNumber }}
            </oxd-text>
          </oxd-grid-item>
          <oxd-grid-item>
            <oxd-input-field
              v-model="form.homeTown"
              :label="$t('wfo.home_town')"
              :disabled="saved"
              required
            />
            <oxd-text v-if="errors.homeTown" tag="p" class="wfo-field-error">
              {{ errors.homeTown }}
            </oxd-text>
          </oxd-grid-item>
          <oxd-grid-item>
            <date-input
              v-model="form.fromDate"
              :label="$t('general.from')"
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
              :disabled="saved"
              required
            />
            <oxd-text v-if="errors.toDate" tag="p" class="wfo-field-error">
              {{ errors.toDate }}
            </oxd-text>
          </oxd-grid-item>
        </oxd-grid>
      </oxd-form-row>
      <oxd-form-row>
        <oxd-input-field
          v-model="form.reason"
          type="textarea"
          :label="$t('wfo.reason')"
          :disabled="saved"
          required
        />
        <oxd-text v-if="errors.reason" tag="p" class="wfo-field-error">
          {{ errors.reason }}
        </oxd-text>
      </oxd-form-row>
      <oxd-form-row>
        <wfo-employee-autocomplete
          v-model="form.consulted"
          :label="$t('wfo.consulted')"
          :multiple="true"
          :disabled="saved"
        />
        <oxd-text v-if="errors.consulted" tag="p" class="wfo-field-error">
          {{ errors.consulted }}
        </oxd-text>
      </oxd-form-row>
      <oxd-form-row>
        <oxd-input-field
          v-model="form.managerComments"
          type="textarea"
          :label="$t('wfo.manager_comments')"
          :disabled="saved"
        />
        <oxd-text v-if="errors.managerComments" tag="p" class="wfo-field-error">
          {{ errors.managerComments }}
        </oxd-text>
      </oxd-form-row>
      <oxd-form-row>
        <hometown-files
          v-model="files"
          :max-file-size="maxFileSize"
          :error="errors.attachment"
        />
      </oxd-form-row>
      <oxd-text v-if="saved" tag="p" class="wfo-note">
        {{ $t('wfo.application_saved_upload_remaining') }}
      </oxd-text>
      <oxd-text v-if="errors.other" tag="p" class="wfo-field-error">
        {{ errors.other }}
      </oxd-text>
      <oxd-divider />
      <oxd-form-actions>
        <oxd-button
          type="button"
          display-type="ghost"
          :label="$t('general.cancel')"
          @click="onClose"
        />
        <oxd-button
          class="wfo-hometown-record-save orangehrm-left-space"
          display-type="secondary"
          :label="$t('wfo.save_as_approved')"
          @click="onSave"
        />
      </oxd-form-actions>
    </oxd-form>
  </oxd-dialog>
</template>

<script>
import {OxdDialog} from '@ohrm/oxd';
import {APIService} from '@/core/util/services/api.service';
import HometownFiles from '@/orangehrmWfoPlugin/components/HometownFiles';
import WfoEmployeeAutocomplete from '@/orangehrmWfoPlugin/components/WfoEmployeeAutocomplete';
import {
  getErrorMessage,
  getErrorStatus,
  getInvalidParamKeys,
} from '@/orangehrmWfoPlugin/util/wfo';
import {uploadHometownFiles} from '@/orangehrmWfoPlugin/util/hometown';

const MANAGER_COMMENTS_MAX = 2000;
const REQUESTS_PATH = '/api/v2/wfo/hometown-requests';
const FIELDS = [
  'empNumber',
  'fromDate',
  'toDate',
  'homeTown',
  'reason',
  'consulted',
  'managerComments',
];

/**
 * WFO HR records a home-town period (spec "Screens" 4), approved at once: the request is created, then its
 * documents are uploaded one per request. A failed upload keeps the period; saving again uploads the files left
 */
export default {
  name: 'WfoHometownRecord',
  components: {
    'oxd-dialog': OxdDialog,
    'hometown-files': HometownFiles,
    'wfo-employee-autocomplete': WfoEmployeeAutocomplete,
  },
  props: {
    maxFileSize: {
      type: Number,
      default: null,
    },
  },
  emits: ['close', 'saved'],

  setup() {
    const http = new APIService(window.appGlobal.baseUrl, REQUESTS_PATH);
    http.setIgnorePath(REQUESTS_PATH);
    return {http};
  },

  data() {
    return {
      isLoading: false,
      form: {
        employee: null,
        fromDate: null,
        toDate: null,
        homeTown: '',
        reason: '',
        consulted: [],
        managerComments: '',
      },
      files: [],
      // Set once the period is saved
      savedId: null,
      errors: {},
    };
  },

  computed: {
    saved() {
      return this.savedId !== null;
    },
  },

  methods: {
    validate() {
      const {form} = this;
      const required = this.$t('general.required');
      const errors = {};
      if (!form.employee?.id) errors.empNumber = required;
      if (!form.fromDate) errors.fromDate = required;
      if (!form.toDate) errors.toDate = required;
      if (!form.homeTown.trim()) errors.homeTown = required;
      if (!form.reason.trim()) errors.reason = required;
      if (form.managerComments.trim().length > MANAGER_COMMENTS_MAX) {
        errors.managerComments = this.$t(
          'general.should_be_less_n_characters',
          {amount: MANAGER_COMMENTS_MAX},
        );
      }
      return errors;
    },
    async onSave() {
      this.errors = this.saved ? {} : this.validate();
      if (Object.keys(this.errors).length) return;
      const {form} = this;
      this.isLoading = true;
      try {
        if (!this.saved) {
          const {data} = await this.http.create({
            empNumber: form.employee.id,
            fromDate: form.fromDate,
            toDate: form.toDate,
            homeTown: form.homeTown.trim(),
            reason: form.reason,
            consulted: form.consulted.map((item) => item.id),
            managerComments: form.managerComments.trim() || null,
          });
          this.savedId = data.data.id;
        }
        await uploadHometownFiles(
          `${REQUESTS_PATH}/${this.savedId}/attachments`,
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
    onClose() {
      // A period recorded but not fully uploaded stays: the list reloads
      this.$emit(this.saved ? 'saved' : 'close');
    },
  },
};
</script>

<style src="../pages/wfo.scss" lang="scss" scoped></style>
