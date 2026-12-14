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
  <div class="orangehrm-card-container">
    <oxd-text tag="h6" class="orangehrm-main-title">
      {{ $t('wfo.upload_schedules') }}
    </oxd-text>
    <oxd-divider />
    <div class="orangehrm-information-card-container">
      <oxd-text class="orangehrm-sub-title">{{ $t('general.note') }}:</oxd-text>
      <ul>
        <li v-for="note in notes" :key="note">
          <oxd-text class="orangehrm-information-card-text">
            {{ $t(note) }}
          </oxd-text>
        </li>
        <li>
          <oxd-text class="orangehrm-information-card-text">
            <a href="#" @click.prevent="onDownloadTemplate">
              {{ $t('wfo.download_template') }}
            </a>
          </oxd-text>
        </li>
      </ul>
    </div>
    <br />
    <oxd-form :loading="isLoading" @submit-valid="onCheck">
      <oxd-form-row>
        <oxd-grid :cols="3" class="orangehrm-full-width-grid">
          <oxd-grid-item>
            <oxd-input-field
              v-model="file"
              type="file"
              :rules="rules.file"
              :label="$t('general.select_file')"
              :button-label="$t('general.browse')"
              :placeholder="$t('general.no_file_selected')"
              required
            />
          </oxd-grid-item>
        </oxd-grid>
      </oxd-form-row>
      <oxd-divider />
      <oxd-form-actions>
        <required-text />
        <submit-button :label="$t('wfo.check_file')" />
      </oxd-form-actions>
    </oxd-form>

    <template v-if="result">
      <br />
      <oxd-text v-if="result.fileError" class="wfo-error" tag="p">
        {{ result.fileError }}
      </oxd-text>
      <template v-else>
        <oxd-text tag="p" class="wfo-note">{{ summary }}</oxd-text>
        <div class="orangehrm-container">
          <oxd-card-table
            :headers="headers"
            :items="items"
            :clickable="false"
            :loading="isLoading"
            row-decorator="oxd-table-decorator-card"
          />
        </div>
        <oxd-form-actions v-if="canSave">
          <oxd-button
            :label="saveLabel"
            display-type="secondary"
            :disabled="isLoading"
            @click="onSave"
          />
        </oxd-form-actions>
      </template>
    </template>
  </div>
</template>

<script>
import {APIService} from '@/core/util/services/api.service';
import {
  maxFileSize,
  required,
  validFileTypes,
} from '@/core/util/validation/rules';
import useWfoError from '@/orangehrmWfoPlugin/util/useWfoError';
import {
  TEMPLATE_HEADERS,
  countUploadRows,
  templateCsv,
} from '@/orangehrmWfoPlugin/util/scheduleUpload';

const FILE_TYPES = [
  'text/csv',
  'application/csv',
  'text/plain',
  'application/vnd.ms-excel',
];

export default {
  name: 'WfoScheduleUpload',
  emits: ['saved'],

  setup() {
    const http = new APIService(
      window.appGlobal.baseUrl,
      '/api/v2/wfo/schedule-uploads',
    );
    http.setIgnorePath('/wfo/schedule-uploads');
    const {handleError} = useWfoError();
    return {http, handleError};
  },

  data() {
    return {
      isLoading: false,
      file: null,
      // The API's answer: {uploadId, fileName, fileError, rows}
      result: null,
      saved: false,
      notes: [
        'wfo.upload_note_columns',
        'wfo.upload_note_dates',
        'wfo.upload_note_rows',
      ],
      rules: {
        file: [
          required,
          maxFileSize(2 * 1024 * 1024),
          validFileTypes(FILE_TYPES),
        ],
      },
      headers: [
        {name: 'line', title: this.$t('wfo.row'), style: {flex: 0.5}},
        {
          name: 'employeeId',
          title: this.$t('general.employee_id'),
          style: {flex: 1},
        },
        {
          name: 'employeeName',
          title: this.$t('general.employee_name'),
          style: {flex: 1.5},
        },
        {name: 'policy', title: this.$t('wfo.policy'), style: {flex: 1}},
        {name: 'weekdays', title: this.$t('wfo.office_days'), style: {flex: 1}},
        {name: 'client', title: this.$t('wfo.client'), style: {flex: 1.5}},
        {
          name: 'effectiveFrom',
          title: this.$t('wfo.effective_from'),
          style: {flex: 1},
        },
        {name: 'outcome', title: this.$t('wfo.result'), style: {flex: 2}},
      ],
    };
  },

  computed: {
    counts() {
      return countUploadRows(this.result?.rows ?? []);
    },
    items() {
      return (this.result?.rows ?? []).map((row) => ({
        ...row,
        employeeName: row.employeeName ?? '',
        client: row.client
          ? `${row.client} (${row.clientFrom} – ${row.clientTo || '…'})`
          : '',
        outcome: row.errors.length
          ? row.errors.join('; ')
          : this.$t(row.saved ? 'wfo.saved' : 'wfo.ready_to_save'),
      }));
    },
    canSave() {
      return !this.saved && this.counts.valid > 0;
    },
    saveLabel() {
      const {valid, errors} = this.counts;
      return errors
        ? this.$t('wfo.upload_save_valid', {errors, valid})
        : this.$t('wfo.upload_save_all', {count: valid});
    },
    summary() {
      if (this.saved) {
        return this.$t('wfo.upload_saved_summary', this.counts.saved);
      }
      return this.counts.valid > 0
        ? this.saveLabel
        : this.$t('wfo.upload_nothing_to_save');
    },
  },

  methods: {
    onDownloadTemplate() {
      const url = URL.createObjectURL(
        new Blob([templateCsv(TEMPLATE_HEADERS)], {type: 'text/csv'}),
      );
      const link = document.createElement('a');
      link.href = url;
      link.download = 'wfo-schedule-template.csv';
      link.click();
      URL.revokeObjectURL(url);
    },
    onCheck() {
      this.isLoading = true;
      this.saved = false;
      this.http
        .create({file: this.file})
        .then(({data}) => {
          this.result = data.data;
        })
        .catch((error) => this.handleError(error))
        .finally(() => {
          this.isLoading = false;
        });
    },
    onSave() {
      this.isLoading = true;
      this.http
        .request({
          method: 'PUT',
          data: {uploadId: this.result.uploadId, saveValidRows: true},
        })
        .then(({data}) => {
          this.result = {...this.result, rows: data.data.rows};
          this.saved = true;
          this.file = null;
          this.$toast.saveSuccess();
          this.$emit('saved');
        })
        .catch((error) => this.handleError(error))
        .finally(() => {
          this.isLoading = false;
        });
    },
  },
};
</script>

<style src="../pages/wfo.scss" lang="scss" scoped></style>
