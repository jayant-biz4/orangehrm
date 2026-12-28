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
  <div class="orangehrm-paper-container">
    <div class="wfo-list-head">
      <oxd-text tag="h6" class="orangehrm-main-title">
        {{ $t('wfo.client_postings') }}
      </oxd-text>
      <div class="wfo-header-actions">
        <oxd-button
          class="wfo-posting-upload"
          display-type="ghost"
          :label="$t('wfo.upload_postings')"
          @click="uploading = true"
        />
        <oxd-button
          class="wfo-posting-add"
          display-type="secondary"
          :label="$t('wfo.add_posting')"
          @click="onClickAdd"
        />
      </div>
    </div>
    <oxd-text tag="p" class="wfo-hint">
      {{ $t('wfo.posting_exempt_hint') }}
    </oxd-text>
    <oxd-divider />
    <div class="wfo-posting-filters">
      <oxd-grid :cols="3" class="orangehrm-full-width-grid">
        <oxd-grid-item>
          <wfo-employee-autocomplete
            v-model="employee"
            :label="$t('general.employee_name')"
          />
        </oxd-grid-item>
      </oxd-grid>
      <div class="wfo-chips">
        <button
          v-for="chip in chips"
          :key="chip.id"
          type="button"
          class="wfo-chip"
          :class="{'--active': chip.id === filters.status}"
          :aria-pressed="chip.id === filters.status ? 'true' : 'false'"
          @click="onChip(chip.id)"
        >
          {{ chip.label }}
        </button>
      </div>
    </div>
    <div class="orangehrm-container wfo-rule-table-wrap">
      <table class="wfo-rule-table">
        <thead>
          <tr>
            <th>{{ $t('general.employee_name') }}</th>
            <th>{{ $t('wfo.client') }}</th>
            <th>{{ $t('general.from') }}</th>
            <th>{{ $t('general.to') }}</th>
            <th>{{ $t('general.note') }}</th>
            <th>{{ $t('general.status') }}</th>
            <th>{{ $t('general.actions') }}</th>
          </tr>
        </thead>
        <tbody>
          <tr v-for="item in postings" :key="item.id">
            <td>
              {{ item.name }}
              <span v-if="item.employeeId" class="wfo-hint">
                ({{ item.employeeId }})
              </span>
            </td>
            <td>{{ item.clientName }}</td>
            <td>{{ item.fromDate }}</td>
            <td>{{ item.toDate ?? $t('wfo.open_ended') }}</td>
            <td>{{ item.note }}</td>
            <td>
              <span class="wfo-pill" :class="`--${item.status}`">
                {{ statusText(item.status) }}
              </span>
            </td>
            <td class="wfo-posting-actions">
              <oxd-button
                v-if="item.canEnd"
                class="wfo-posting-end"
                display-type="text"
                :label="$t('wfo.end_posting')"
                @click="onClickEnd(item)"
              />
              <oxd-button
                class="wfo-posting-delete"
                display-type="text"
                :label="$t('general.delete')"
                @click="onClickDelete(item)"
              />
            </td>
          </tr>
          <tr v-if="postings.length === 0 && !isLoading">
            <td colspan="7">{{ $t('wfo.no_postings_yet') }}</td>
          </tr>
        </tbody>
      </table>
    </div>
    <div class="orangehrm-bottom-container">
      <oxd-pagination
        v-if="showPaginator"
        v-model:current="currentPage"
        :length="pages"
      />
    </div>

    <client-posting-upload
      v-if="uploading"
      @close="uploading = false"
      @saved="execQuery"
    />

    <oxd-dialog
      v-if="adding"
      class="orangehrm-dialog-modal wfo-root wfo-posting-add-dialog"
      @update:show="onCloseAdd"
    >
      <div class="orangehrm-modal-header">
        <oxd-text type="card-title">{{ $t('wfo.add_posting') }}</oxd-text>
      </div>
      <oxd-divider />
      <oxd-form :loading="isSaving" @submit-valid="onAdd">
        <oxd-form-row>
          <wfo-employee-autocomplete
            v-model="form.employee"
            :label="$t('general.employee_name')"
            :rules="rules.employee"
            required
          />
        </oxd-form-row>
        <oxd-form-row>
          <oxd-input-field
            v-model="form.clientName"
            :label="$t('wfo.client')"
            :rules="rules.clientName"
            required
          />
        </oxd-form-row>
        <oxd-form-row>
          <oxd-grid :cols="2" class="orangehrm-full-width-grid">
            <oxd-grid-item>
              <date-input
                v-model="form.fromDate"
                :label="$t('general.from')"
                :rules="rules.fromDate"
                required
              />
            </oxd-grid-item>
            <oxd-grid-item>
              <date-input
                v-model="form.toDate"
                :label="$t('general.to')"
                :rules="rules.toDate"
                required
              />
            </oxd-grid-item>
          </oxd-grid>
        </oxd-form-row>
        <oxd-form-row>
          <oxd-input-field
            v-model="form.note"
            :label="$t('general.note')"
            :rules="rules.note"
          />
        </oxd-form-row>
        <oxd-divider />
        <oxd-form-actions>
          <required-text />
          <oxd-button
            type="button"
            display-type="ghost"
            :label="$t('general.cancel')"
            @click="onCloseAdd"
          />
          <submit-button />
        </oxd-form-actions>
      </oxd-form>
    </oxd-dialog>

    <oxd-dialog
      v-if="ending"
      class="orangehrm-dialog-modal wfo-root wfo-posting-end-dialog"
      @update:show="onCloseEnd"
    >
      <div class="orangehrm-modal-header">
        <oxd-text type="card-title">
          {{ $t('wfo.end_posting_for', {client: ending.clientName}) }}
        </oxd-text>
      </div>
      <oxd-divider />
      <oxd-form :loading="isSaving" @submit-valid="onEnd">
        <oxd-form-row>
          <date-input
            v-model="endDate"
            :label="$t('general.to')"
            :rules="rules.endDate"
            required
          />
        </oxd-form-row>
        <oxd-divider />
        <oxd-form-actions>
          <required-text />
          <oxd-button
            type="button"
            display-type="ghost"
            :label="$t('general.cancel')"
            @click="onCloseEnd"
          />
          <submit-button />
        </oxd-form-actions>
      </oxd-form>
    </oxd-dialog>
    <delete-confirmation ref="deleteDialog"></delete-confirmation>
  </div>
</template>

<script>
import {OxdDialog} from '@ohrm/oxd';
import DeleteConfirmationDialog from '@/core/components/dialogs/DeleteConfirmationDialog';
import usePaginate from '@/core/util/composable/usePaginate';
import useDateFormat from '@/core/util/composable/useDateFormat';
import {APIService} from '@/core/util/services/api.service';
import {
  endDateShouldBeAfterStartDate,
  required,
  shouldNotExceedCharLength,
  validDateFormat,
} from '@/core/util/validation/rules';
import ClientPostingUpload from '@/orangehrmWfoPlugin/components/ClientPostingUpload';
import WfoEmployeeAutocomplete from '@/orangehrmWfoPlugin/components/WfoEmployeeAutocomplete';
import useWfoDate from '@/orangehrmWfoPlugin/util/useWfoDate';
import useWfoError from '@/orangehrmWfoPlugin/util/useWfoError';
import {
  getErrorMessage,
  getErrorStatus,
  wfoToday,
} from '@/orangehrmWfoPlugin/util/wfo';
import {reactive} from 'vue';

const STATUSES = ['current', 'upcoming', 'past', 'all'];

const emptyForm = () => ({
  employee: null,
  clientName: '',
  fromDate: null,
  toDate: null,
  note: '',
});

/**
 * Schedules › Client postings: postings across employees (filter by employee and status), add, end and delete.
 * An employee is exempt from office days for the dates of a posting.
 */
export default {
  name: 'WfoClientPostingsTab',
  components: {
    'oxd-dialog': OxdDialog,
    'wfo-employee-autocomplete': WfoEmployeeAutocomplete,
    'client-posting-upload': ClientPostingUpload,
    'delete-confirmation': DeleteConfirmationDialog,
  },

  setup() {
    const {userDateFormat} = useDateFormat();
    const {formatApiDate} = useWfoDate();
    const http = new APIService(
      window.appGlobal.baseUrl,
      '/api/v2/wfo/client-postings',
    );
    // 400/422 are not toasted by the API service: the tab shows the server's message
    http.setIgnorePath('/wfo/client-postings');
    const {showError} = useWfoError();
    const filters = reactive({status: 'current', empNumber: null});
    const today = wfoToday();
    const normalizer = (data) =>
      data.map((item) => {
        const status = postingStatus(item, today);
        return {
          id: item.id,
          name: `${item.employee.firstName} ${item.employee.lastName}`.trim(),
          employeeId: item.employee.employeeId,
          clientName: item.clientName,
          rawFrom: item.fromDate,
          fromDate: formatApiDate(item.fromDate),
          toDate: item.toDate ? formatApiDate(item.toDate) : null,
          note: item.note ?? '',
          status,
          // Only a posting still running or coming, with no end or an end ahead of today
          canEnd:
            (status === 'current' || status === 'upcoming') &&
            (!item.toDate || item.toDate > today),
        };
      });
    const {showPaginator, currentPage, pages, response, isLoading, execQuery} =
      usePaginate(http, {
        query: filters,
        normalizer,
        toastNoRecords: false,
      });
    return {
      http,
      userDateFormat,
      showError,
      filters,
      showPaginator,
      currentPage,
      pages,
      isLoading,
      execQuery,
      response,
    };
  },

  data() {
    return {
      isSaving: false,
      employee: null,
      adding: false,
      // The upload dialog is open
      uploading: false,
      form: emptyForm(),
      // The posting being given an end date
      ending: null,
      endDate: null,
      rules: {
        employee: [required],
        clientName: [required, shouldNotExceedCharLength(100)],
        fromDate: [required, validDateFormat(this.userDateFormat)],
        toDate: [
          required,
          validDateFormat(this.userDateFormat),
          endDateShouldBeAfterStartDate(
            () => this.form.fromDate,
            this.$t('general.to_date_should_be_after_from_date'),
            {allowSameDate: true},
          ),
        ],
        endDate: [
          required,
          validDateFormat(this.userDateFormat),
          endDateShouldBeAfterStartDate(
            () => this.ending?.rawFrom,
            this.$t('general.to_date_should_be_after_from_date'),
            {allowSameDate: true},
          ),
        ],
        note: [shouldNotExceedCharLength(255)],
      },
    };
  },

  computed: {
    postings() {
      return this.response?.data ?? [];
    },
    chips() {
      return STATUSES.map((id) => ({
        id,
        label: this.statusText(id),
      }));
    },
  },

  watch: {
    employee(value) {
      this.filters.empNumber = value ? value.id : null;
      this.reload();
    },
  },

  methods: {
    statusText(status) {
      switch (status) {
        case 'current':
          return this.$t('wfo.upload_status_current');
        case 'upcoming':
          return this.$t('wfo.upload_status_upcoming');
        case 'past':
          return this.$t('wfo.posting_status_past');
        default:
          return this.$t('wfo.all_postings');
      }
    },
    // A new filter starts from the first page
    reload() {
      if (this.currentPage === 1) {
        this.execQuery();
      } else {
        this.currentPage = 1;
      }
    },
    onChip(status) {
      this.filters.status = status;
      this.reload();
    },
    // 422 and 400 are not toasted by the API service: show the server's message
    onError(error) {
      if ([400, 422].includes(getErrorStatus(error))) {
        this.showError(getErrorMessage(error));
      }
    },
    onClickAdd() {
      this.form = emptyForm();
      this.adding = true;
    },
    onCloseAdd() {
      this.adding = false;
    },
    onAdd() {
      this.isSaving = true;
      return this.http
        .create({
          empNumber: this.form.employee.id,
          clientName: this.form.clientName.trim(),
          fromDate: this.form.fromDate,
          toDate: this.form.toDate,
          note: this.form.note?.trim() || null,
        })
        .then(() => {
          this.$toast.saveSuccess();
          this.adding = false;
          this.reload();
        })
        .catch((error) => this.onError(error))
        .finally(() => {
          this.isSaving = false;
        });
    },
    onClickEnd(item) {
      this.ending = item;
      this.endDate = null;
    },
    onCloseEnd() {
      this.ending = null;
    },
    onEnd() {
      this.isSaving = true;
      return this.http
        .update(this.ending.id, {toDate: this.endDate})
        .then(() => {
          this.$toast.updateSuccess();
          this.ending = null;
          this.execQuery();
        })
        .catch((error) => this.onError(error))
        .finally(() => {
          this.isSaving = false;
        });
    },
    onClickDelete(item) {
      return this.$refs.deleteDialog.showDialog().then((confirmation) => {
        if (confirmation !== 'ok') return;
        return this.http
          .deleteAll({ids: [item.id]})
          .then(() => {
            this.$toast.deleteSuccess();
            this.execQuery();
          })
          .catch((error) => this.onError(error));
      });
    },
  },
};

/**
 * current: started and not over, upcoming: not started, past: over (all by the WFO clock)
 */
function postingStatus(item, today) {
  if (item.fromDate > today) return 'upcoming';
  if (item.toDate && item.toDate < today) return 'past';
  return 'current';
}
</script>

<style src="../pages/wfo.scss" lang="scss" scoped></style>
<style lang="scss" scoped>
.wfo-list-head {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 1rem;
  justify-content: space-between;
}
.wfo-posting-filters {
  display: flex;
  flex-wrap: wrap;
  align-items: flex-end;
  justify-content: space-between;
  gap: 1rem;
  margin-bottom: 1rem;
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
.wfo-posting-actions {
  white-space: nowrap;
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
