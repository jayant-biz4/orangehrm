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
  <div class="wfo-uploads">
    <div class="orangehrm-paper-container">
      <oxd-text tag="h6" class="orangehrm-main-title">
        {{ $t('wfo.upload_schedules') }}
      </oxd-text>
      <oxd-divider />
      <oxd-grid :cols="4" class="orangehrm-full-width-grid">
        <oxd-grid-item>
          <oxd-input-field
            v-model="form.location"
            type="select"
            :label="$t('general.location')"
            :options="lookups.locations"
            required
          />
        </oxd-grid-item>
        <oxd-grid-item>
          <oxd-input-field
            v-model="form.subunit"
            type="select"
            :label="$t('general.sub_unit')"
            :options="lookups.subunits"
          />
        </oxd-grid-item>
        <oxd-grid-item class="wfo-upload-effective">
          <date-input
            v-model="form.effectiveFrom"
            :label="$t('wfo.effective_from')"
            :rules="rules.effectiveFrom"
            required
          />
        </oxd-grid-item>
        <oxd-grid-item>
          <oxd-input-field
            v-model="form.file"
            type="file"
            :rules="rules.file"
            :label="$t('general.select_file')"
            :button-label="$t('general.browse')"
            :placeholder="$t('general.no_file_selected')"
            required
          />
        </oxd-grid-item>
      </oxd-grid>
      <div class="wfo-upload-actions">
        <oxd-button
          class="wfo-template-link"
          display-type="text"
          :disabled="!scopeLabel"
          :label="
            scopeLabel
              ? $t('wfo.download_template_for', {scope: scopeLabel})
              : $t('wfo.download_template')
          "
          @click="onDownloadTemplate"
        />
        <oxd-text v-if="!scopeLabel" tag="p" class="wfo-hint wfo-template-hint">
          {{ $t('wfo.template_needs_scope') }}
        </oxd-text>
        <oxd-button
          class="wfo-upload-check"
          display-type="secondary"
          :disabled="!canCheck"
          :label="$t('wfo.check_file')"
          @click="onCheck"
        />
      </div>
      <ul class="wfo-upload-notes">
        <li v-for="note in notes" :key="note">
          <oxd-text class="orangehrm-information-card-text">
            {{ $t(note) }}
          </oxd-text>
        </li>
      </ul>

      <div v-if="result" class="wfo-upload-result">
        <oxd-text v-if="result.fileError" class="wfo-error" tag="p">
          {{ result.fileError }}
        </oxd-text>
        <template v-else>
          <oxd-text tag="p" class="wfo-note">{{ summary }}</oxd-text>
          <div class="orangehrm-container wfo-rule-table-wrap">
            <table class="wfo-rule-table">
              <thead>
                <tr>
                  <th>{{ $t('wfo.row') }}</th>
                  <th>{{ $t('general.employee_id') }}</th>
                  <th>{{ $t('general.employee_name') }}</th>
                  <th>{{ $t('wfo.office_days') }}</th>
                  <th>{{ $t('wfo.result') }}</th>
                </tr>
              </thead>
              <tbody>
                <tr v-for="item in items" :key="item.line">
                  <td>{{ item.line }}</td>
                  <td>{{ item.employeeId }}</td>
                  <td>{{ item.employeeName }}</td>
                  <td>{{ item.weekdays }}</td>
                  <td :class="{'wfo-row-error': item.errors.length > 0}">
                    {{ item.outcome }}
                  </td>
                </tr>
              </tbody>
            </table>
          </div>
        </template>
        <div class="wfo-upload-actions">
          <oxd-button
            class="wfo-upload-clear"
            display-type="ghost"
            :label="$t('wfo.clear_result')"
            @click="onClear"
          />
          <oxd-button
            v-if="canSave"
            class="wfo-upload-save"
            display-type="secondary"
            :label="saveLabel"
            :disabled="isLoading"
            @click="onSave"
          />
        </div>
      </div>
    </div>

    <div class="orangehrm-paper-container">
      <div class="wfo-list-head">
        <oxd-text tag="h6" class="orangehrm-main-title">
          {{ $t('wfo.tab_uploads') }}
        </oxd-text>
        <div class="wfo-chips">
          <button
            v-for="chip in chips"
            :key="chip.id"
            type="button"
            class="wfo-chip"
            :class="{'--active': chip.id === status}"
            :aria-pressed="chip.id === status ? 'true' : 'false'"
            @click="onChip(chip.id)"
          >
            {{ chip.label }}
          </button>
        </div>
        <oxd-button
          class="wfo-upload-export"
          display-type="ghost"
          :label="$t('wfo.download_current_schedule')"
          @click="onExport"
        />
      </div>
      <oxd-divider />
      <div class="orangehrm-container wfo-rule-table-wrap">
        <table class="wfo-rule-table">
          <thead>
            <tr>
              <th>{{ $t('general.location') }}</th>
              <th>{{ $t('general.sub_unit') }}</th>
              <th>{{ $t('wfo.effective_from') }}</th>
              <th>{{ $t('general.status') }}</th>
              <th>{{ $t('wfo.employees_in_file') }}</th>
              <th>{{ $t('wfo.rows_saved_failed') }}</th>
              <th>{{ $t('wfo.uploaded_by') }}</th>
              <th>{{ $t('wfo.uploaded_on') }}</th>
              <th>{{ $t('wfo.upload_file') }}</th>
            </tr>
          </thead>
          <tbody>
            <tr
              v-for="upload in uploads"
              :key="upload.id"
              class="wfo-upload-row"
              tabindex="0"
              role="link"
              @click="onOpen(upload.id)"
              @keyup.enter="onOpen(upload.id)"
            >
              <td>
                {{ upload.location.name ?? $t('wfo.deleted_scope_name') }}
              </td>
              <td>{{ scopeSubunitName(upload.subunit) }}</td>
              <td>{{ formatApiDate(upload.effectiveFrom) }}</td>
              <td>
                <span class="wfo-pill" :class="pillClass(upload.status)">
                  {{ statusText(upload) }}
                </span>
              </td>
              <td>{{ upload.rowCount }}</td>
              <td>{{ upload.savedCount }} / {{ upload.failedCount }}</td>
              <td>{{ upload.uploadedBy.name }}</td>
              <td>{{ uploadedOn(upload.uploadedAt) }}</td>
              <td>
                <a
                  class="wfo-upload-file"
                  :href="fileUrl(upload.id)"
                  :title="upload.fileName"
                  @click.stop
                >
                  {{ extensionOf(upload.fileName) }}
                </a>
              </td>
            </tr>
            <tr v-if="uploads.length === 0 && !isListLoading">
              <td colspan="9">{{ $t('wfo.no_uploads_yet') }}</td>
            </tr>
          </tbody>
        </table>
      </div>
      <oxd-text tag="p" class="wfo-hint">{{
        $t('wfo.uploads_list_hint')
      }}</oxd-text>
    </div>
  </div>
</template>

<script>
import {APIService} from '@/core/util/services/api.service';
import {navigate} from '@/core/util/helper/navigation';
import {
  maxFileSize,
  required,
  validFileTypes,
} from '@/core/util/validation/rules';
import {loadWfoLookups} from '@/orangehrmWfoPlugin/util/lookups';
import {countUploadRows} from '@/orangehrmWfoPlugin/util/scheduleUpload';
import useWfoDate from '@/orangehrmWfoPlugin/util/useWfoDate';
import useWfoError from '@/orangehrmWfoPlugin/util/useWfoError';
import {
  getErrorMessage,
  getErrorStatus,
  isMonday,
  toWfoDateTime,
  wfoToday,
} from '@/orangehrmWfoPlugin/util/wfo';
import {nextMonday} from '@/orangehrmWfoPlugin/util/weekDays';

const FILE_TYPES = [
  'text/csv',
  'application/csv',
  'text/plain',
  'application/vnd.ms-excel',
  'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
];

/**
 * Schedules › Uploads: a scoped upload form (location + sub-unit + effective Monday + file, checked then saved) and
 * the list of saved uploads. A row opens the upload's detail page.
 */
export default {
  name: 'WfoUploadsTab',

  setup() {
    const {formatApiDate} = useWfoDate();
    const http = new APIService(
      window.appGlobal.baseUrl,
      '/api/v2/wfo/schedule-uploads',
    );
    http.setIgnorePath('/wfo/schedule-uploads');
    const {showError} = useWfoError();
    return {http, showError, formatApiDate};
  },

  data() {
    return {
      isLoading: false,
      isListLoading: false,
      lookups: {locations: [], subunits: []},
      // the top sub-unit: no sub-unit chosen means the whole location
      rootSubunitId: null,
      form: {
        location: null,
        subunit: null,
        effectiveFrom: nextMonday(wfoToday()),
        file: null,
      },
      // The API's answer to the check: {uploadId, fileName, fileError, rows}
      result: null,
      saved: false,
      uploads: [],
      status: 'active',
      listToken: 0,
      notes: [
        'wfo.upload_scope_note',
        'wfo.upload_note_columns',
        'wfo.upload_note_dates',
        'wfo.upload_note_rows',
      ],
      rules: {
        effectiveFrom: [
          required,
          (value) =>
            !value || isMonday(value) || this.$t('wfo.date_must_be_a_monday'),
        ],
        file: [
          required,
          maxFileSize(2 * 1024 * 1024),
          validFileTypes(FILE_TYPES),
        ],
      },
    };
  },

  computed: {
    chips() {
      return [
        {id: 'active', label: this.$t('wfo.current_and_upcoming')},
        {id: 'all', label: this.$t('wfo.all_uploads')},
      ];
    },
    // "Pune · Engineering" once the template can be built, else ''
    scopeLabel() {
      const {location, subunit, effectiveFrom} = this.form;
      return location &&
        this.subunitId &&
        effectiveFrom &&
        isMonday(effectiveFrom)
        ? `${location.label} · ${
            subunit ? subunit.label : this.$t('wfo.all_subunits')
          }`
        : '';
    },
    // the chosen sub-unit, else the top one (the whole location)
    subunitId() {
      return this.form.subunit ? this.form.subunit.id : this.rootSubunitId;
    },
    canCheck() {
      return !this.isLoading && !!this.scopeLabel && !!this.form.file;
    },
    counts() {
      return countUploadRows(this.result?.rows ?? []);
    },
    items() {
      return (this.result?.rows ?? []).map((row) => ({
        ...row,
        employeeName: row.employeeName ?? '',
        outcome: row.errors.length
          ? row.errors.join('; ')
          : this.$t(row.saved ? 'wfo.saved' : 'wfo.ready_to_save'),
      }));
    },
    canSave() {
      return !this.saved && !this.result?.fileError && this.counts.valid > 0;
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

  watch: {
    // A new file or scope makes the checked rows (and their token) stale
    form: {
      deep: true,
      handler() {
        this.onClear();
      },
    },
  },

  created() {
    this.loadUploads();
    loadWfoLookups().then(({locations, subunits, rootSubunitId}) => {
      this.rootSubunitId = rootSubunitId;
      const options = (list) => list.map(({id, name}) => ({id, label: name}));
      this.lookups = {
        locations: options(locations),
        subunits: options(subunits),
      };
    });
  },

  methods: {
    loadUploads() {
      const token = ++this.listToken;
      this.isListLoading = true;
      return this.http
        .getAll({status: this.status, limit: 0})
        .then(({data}) => {
          if (token === this.listToken) this.uploads = data.data;
        })
        .finally(() => {
          if (token === this.listToken) this.isListLoading = false;
        });
    },
    onChip(status) {
      this.status = status;
      this.loadUploads();
    },
    onOpen(id) {
      navigate('/wfo/scheduleUpload/{id}', {id});
    },
    // The top sub-unit stands for the whole location; a deleted one has no name
    scopeSubunitName(subunit) {
      if (subunit.id !== null && subunit.id === this.rootSubunitId) {
        return this.$t('wfo.all_subunits');
      }
      return subunit.name ?? this.$t('wfo.deleted_scope_name');
    },
    onClear() {
      this.result = null;
      this.saved = false;
    },
    onDownloadTemplate() {
      const {location, effectiveFrom} = this.form;
      window.open(
        `${window.appGlobal.baseUrl}/wfo/export/schedule-template.xlsx` +
          `?locationId=${location.id}&subunitId=${this.subunitId}&effectiveFrom=${effectiveFrom}`,
        '_blank',
      );
    },
    onExport() {
      window.open(
        `${window.appGlobal.baseUrl}/wfo/export/current-schedule.xlsx`,
      );
    },
    fileUrl(id) {
      return `${window.appGlobal.baseUrl}/wfo/export/schedule-uploads/${id}/file`;
    },
    extensionOf(fileName) {
      const dot = fileName.lastIndexOf('.');
      return dot >= 0 ? fileName.slice(dot + 1) : fileName;
    },
    uploadedOn(uploadedAt) {
      // The API gives a UTC "yyyy-MM-dd HH:mm:ss"
      return this.formatApiDate(
        toWfoDateTime(`${uploadedAt.replace(' ', 'T')}Z`).date,
      );
    },
    pillClass(status) {
      return `--${status.toLowerCase()}`;
    },
    statusText(upload) {
      switch (upload.status) {
        case 'CURRENT':
          return this.$t('wfo.upload_status_current');
        case 'UPCOMING':
          return this.$t('wfo.upload_status_upcoming');
        default:
          return this.$t('wfo.upload_status_replaced', {
            date: this.formatApiDate(upload.replacedOn),
          });
      }
    },
    // 422 and 400 are not toasted by the API service: show the server's message
    onError(error) {
      if ([400, 422].includes(getErrorStatus(error))) {
        this.showError(getErrorMessage(error));
      }
    },
    onCheck() {
      this.isLoading = true;
      this.saved = false;
      this.http
        .create({
          file: this.form.file,
          locationId: this.form.location.id,
          subunitId: this.subunitId,
          effectiveFrom: this.form.effectiveFrom,
        })
        .then(({data}) => {
          this.result = data.data;
        })
        .catch((error) => this.onError(error))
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
          this.$toast.saveSuccess();
          return this.loadUploads();
        })
        .catch((error) => this.onError(error))
        .finally(() => {
          this.isLoading = false;
        });
    },
  },
};
</script>

<style src="../pages/wfo.scss" lang="scss" scoped></style>
<style lang="scss" scoped>
.wfo-uploads {
  display: flex;
  flex-direction: column;
  gap: 1rem;
}
.wfo-upload-actions {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  justify-content: space-between;
  gap: 0.75rem;
  margin-top: 1rem;
}
.wfo-upload-notes {
  margin-top: 1rem;
}
.wfo-upload-result {
  margin-top: 1rem;
}
.wfo-row-error {
  color: $oxd-feedback-danger-color;
}
.wfo-list-head {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 1rem;
  justify-content: space-between;
}
.wfo-chips {
  display: flex;
  gap: 0.375rem;
}
.wfo-chip {
  font: inherit;
  cursor: pointer;
  padding: 0.25rem 0.875rem;
  border-radius: 100px;
  border: 1px solid $oxd-interface-gray-lighten-2-color;
  background: $oxd-white-color;
  &.--active {
    font-weight: 700;
    color: $oxd-primary-one-color;
    border-color: $oxd-primary-one-color;
  }
}
.wfo-upload-row {
  cursor: pointer;
  &:hover {
    background-color: $oxd-background-pastel-white-color;
  }
}
.wfo-pill {
  display: inline-block;
  padding: 0.125rem 0.625rem;
  border-radius: 100px;
  font-size: 0.75rem;
  font-weight: 700;
  white-space: nowrap;
  background: #eceff3;
  color: #5b6573;
  &.--current {
    background: #e3f5ea;
    color: #1d6b3a;
  }
  &.--upcoming {
    background: #e6effc;
    color: #1f4e96;
  }
}
</style>
