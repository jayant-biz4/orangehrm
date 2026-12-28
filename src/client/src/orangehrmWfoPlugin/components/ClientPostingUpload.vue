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
    class="orangehrm-dialog-modal wfo-root wfo-posting-upload-dialog"
    @update:show="onClose"
  >
    <div class="orangehrm-modal-header">
      <oxd-text type="card-title">{{ $t('wfo.upload_postings') }}</oxd-text>
    </div>
    <oxd-divider />
    <oxd-form :loading="isLoading" @submit-valid="onCheck">
      <oxd-text tag="p" class="wfo-hint">
        {{ $t('wfo.posting_upload_hint') }}
      </oxd-text>
      <oxd-form-row>
        <oxd-input-field
          v-model="file"
          type="file"
          :label="$t('general.select_file')"
          :button-label="$t('general.browse')"
          :placeholder="$t('general.no_file_selected')"
          :rules="rules.file"
          required
        />
      </oxd-form-row>
      <oxd-form-actions>
        <oxd-button
          type="button"
          display-type="text"
          class="wfo-template-link"
          :label="$t('wfo.download_template')"
          @click="onDownloadTemplate"
        />
        <oxd-button
          type="button"
          display-type="ghost"
          :label="$t('general.cancel')"
          @click="onClose"
        />
        <oxd-button
          type="submit"
          :display-type="result ? 'ghost' : 'secondary'"
          :label="$t('wfo.check_file')"
        />
        <oxd-button
          v-if="canSave"
          type="button"
          display-type="secondary"
          class="wfo-posting-upload-save"
          :label="saveLabel"
          @click="onSave"
        />
      </oxd-form-actions>
      <oxd-text v-if="result && result.retry" tag="p" class="wfo-error">
        {{ $t('wfo.posting_upload_retry') }}
      </oxd-text>
      <oxd-text v-if="fileError" tag="p" class="wfo-error">
        {{ fileError }}
      </oxd-text>
      <template v-if="result && !fileError">
        <oxd-text tag="p" class="wfo-hint">
          {{ $t('wfo.posting_upload_counts', counts) }}
        </oxd-text>
        <oxd-text v-if="counts.warnings" tag="p" class="wfo-error">
          {{ $t('wfo.posting_upload_overwrite_warning', counts) }}
        </oxd-text>
        <div class="wfo-rule-table-wrap">
          <table class="wfo-rule-table">
            <thead>
              <tr>
                <th scope="col">{{ $t('wfo.line') }}</th>
                <th scope="col">{{ $t('general.employee') }}</th>
                <th scope="col">{{ $t('wfo.client') }}</th>
                <th scope="col">{{ $t('general.from') }}</th>
                <th scope="col">{{ $t('general.to') }}</th>
                <th scope="col">{{ $t('general.status') }}</th>
                <th scope="col">{{ $t('wfo.what_happens') }}</th>
              </tr>
            </thead>
            <tbody>
              <tr v-for="row in rows" :key="row.line" :class="row.rowClass">
                <td>{{ row.line }}</td>
                <td>{{ row.employee }}</td>
                <td>{{ row.clientName }}</td>
                <td>{{ row.fromDate }}</td>
                <td>{{ row.toDate }}</td>
                <td>{{ row.status }}</td>
                <td>{{ row.details }}</td>
              </tr>
            </tbody>
          </table>
        </div>
      </template>
    </oxd-form>
  </oxd-dialog>
</template>

<script>
import {OxdDialog} from '@ohrm/oxd';
import {APIService} from '@/core/util/services/api.service';
import {required} from '@/core/util/validation/rules';
import useWfoDate from '@/orangehrmWfoPlugin/util/useWfoDate';
import useWfoError from '@/orangehrmWfoPlugin/util/useWfoError';
import {getErrorStatus} from '@/orangehrmWfoPlugin/util/wfo';

const OVERWRITE_KEYS = {
  DELETE: 'wfo.posting_overwrite_delete',
  END: 'wfo.posting_overwrite_end',
  START: 'wfo.posting_overwrite_start',
  SPLIT: 'wfo.posting_overwrite_split',
};

/**
 * Upload client postings: check a file (each row OK, a warning when it overwrites existing postings, or an
 * error), then save the valid rows. Emits saved after a save, close to close.
 */
export default {
  name: 'WfoClientPostingUpload',
  components: {
    'oxd-dialog': OxdDialog,
  },
  emits: ['close', 'saved'],

  setup() {
    const http = new APIService(
      window.appGlobal.baseUrl,
      '/api/v2/wfo/client-posting-uploads',
    );
    // 422 and 404 (expired) are shown here
    http.setIgnorePath('/wfo/client-posting-uploads');
    const {handleError} = useWfoError();
    const {formatApiDate} = useWfoDate();
    return {http, handleError, formatApiDate};
  },

  data() {
    return {
      isLoading: false,
      file: null,
      // The API's check of the file; null until checked or after the file changes
      result: null,
      rules: {file: [required]},
    };
  },

  computed: {
    fileError() {
      return this.result?.fileError ?? null;
    },
    counts() {
      return (
        this.result?.counts ?? {total: 0, valid: 0, warnings: 0, errors: 0}
      );
    },
    canSave() {
      return !!this.result?.uploadId && this.counts.valid > 0;
    },
    saveLabel() {
      return this.counts.errors
        ? this.$t('wfo.save_for_of', {
            saved: this.counts.valid,
            total: this.counts.total,
          })
        : this.$t('general.save');
    },
    rows() {
      return (this.result?.rows ?? []).map((row) => ({
        line: row.line,
        employee: row.name ? `${row.name} (${row.employeeId})` : row.employeeId,
        clientName: row.clientName,
        fromDate: this.date(row.fromDate),
        toDate: this.date(row.toDate),
        // After a save: whether the row was saved; before: its check
        status:
          row.saved === undefined
            ? this.$t(`wfo.posting_row_${row.status.toLowerCase()}`)
            : this.$t(row.saved ? 'wfo.saved' : 'wfo.rows_filter_not_saved'),
        rowClass: `--${row.status.toLowerCase()}`,
        details: row.errors.length
          ? row.errors.join(' ')
          : row.overwrites.map((step) => this.describe(step)).join(' '),
      }));
    },
  },

  watch: {
    file() {
      this.result = null;
    },
  },

  methods: {
    // A valid date in the user's format; anything else as typed
    date(value) {
      return /^\d{4}-\d{2}-\d{2}$/.test(value ?? '')
        ? this.formatApiDate(value)
        : value ?? '';
    },
    describe(step) {
      return this.$t(OVERWRITE_KEYS[step.action], {
        client: step.clientName,
        end: step.endDate ? this.formatApiDate(step.endDate) : '',
        start: step.startDate ? this.formatApiDate(step.startDate) : '',
      });
    },
    onDownloadTemplate() {
      window.open(
        `${window.appGlobal.baseUrl}/wfo/export/client-posting-template.xlsx`,
        '_blank',
      );
    },
    onCheck() {
      this.isLoading = true;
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
          const {counts, rows, retry} = data.data;
          // Rows come back as saved now; earlier rows (from a first try) keep their outcome
          const byLine = Object.fromEntries(rows.map((row) => [row.line, row]));
          this.result = {
            ...this.result,
            // After a database failure the rows not saved can be saved again
            uploadId: retry ? this.result.uploadId : null,
            rows: this.result.rows.map((row) => byLine[row.line] ?? row),
            retry,
          };
          if (counts.saved > 0) this.$emit('saved', counts);
          if (retry || counts.failed > 0) {
            this.$toast.warn({
              title: this.$t('general.warning'),
              message: this.$t('wfo.posting_upload_saved_some', counts),
            });
          } else {
            this.$toast.saveSuccess();
          }
        })
        .catch((error) => {
          if (getErrorStatus(error) === 404) {
            // Expired or already saved: check the file again
            this.result = null;
            this.$toast.warn({
              title: this.$t('general.warning'),
              message: this.$t('wfo.posting_upload_expired'),
            });
            return;
          }
          this.handleError(error);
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
