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
    <div class="orangehrm-header-container">
      <oxd-text tag="h6" class="orangehrm-main-title">
        {{ $t('wfo.client_postings') }}
      </oxd-text>
    </div>
    <div class="orangehrm-container">
      <oxd-card-table
        :headers="headers"
        :items="items"
        :clickable="false"
        :loading="isLoading"
        row-decorator="oxd-table-decorator-card"
      />
    </div>
    <oxd-divider />
    <oxd-form v-if="ending" :loading="isSaving" @submit-valid="onEnd">
      <oxd-text tag="p" class="wfo-hint">
        {{ $t('wfo.end_posting_for', {client: ending.clientName}) }}
      </oxd-text>
      <oxd-form-row>
        <oxd-grid :cols="3" class="orangehrm-full-width-grid">
          <oxd-grid-item>
            <date-input
              v-model="endDate"
              :label="$t('general.to')"
              :rules="rules.required"
              required
            />
          </oxd-grid-item>
        </oxd-grid>
      </oxd-form-row>
      <oxd-form-actions>
        <required-text />
        <oxd-button
          type="button"
          display-type="ghost"
          :label="$t('general.cancel')"
          @click="ending = null"
        />
        <submit-button />
      </oxd-form-actions>
    </oxd-form>
    <oxd-form v-else :loading="isSaving" @submit-valid="onAdd">
      <oxd-form-row>
        <oxd-grid :cols="4" class="orangehrm-full-width-grid">
          <oxd-grid-item>
            <oxd-input-field
              v-model="posting.clientName"
              :label="$t('wfo.client')"
              :rules="rules.clientName"
              required
            />
          </oxd-grid-item>
          <oxd-grid-item>
            <date-input
              v-model="posting.fromDate"
              :label="$t('general.from')"
              :rules="rules.fromDate"
              required
            />
          </oxd-grid-item>
          <oxd-grid-item>
            <date-input
              v-model="posting.toDate"
              :label="$t('general.to')"
              :rules="rules.toDate"
            />
          </oxd-grid-item>
          <oxd-grid-item>
            <oxd-input-field
              v-model="posting.note"
              :label="$t('general.note')"
              :rules="rules.note"
            />
          </oxd-grid-item>
        </oxd-grid>
      </oxd-form-row>
      <oxd-form-actions>
        <required-text />
        <oxd-button
          class="orangehrm-left-space"
          display-type="secondary"
          :label="$t('wfo.add_posting')"
          type="submit"
        />
      </oxd-form-actions>
    </oxd-form>
    <delete-confirmation ref="deleteDialog"></delete-confirmation>
  </div>
</template>

<script>
import DeleteConfirmationDialog from '@/core/components/dialogs/DeleteConfirmationDialog';
import {APIService} from '@/core/util/services/api.service';
import {
  endDateShouldBeAfterStartDate,
  required,
  shouldNotExceedCharLength,
  validDateFormat,
} from '@/core/util/validation/rules';
import useDateFormat from '@/core/util/composable/useDateFormat';
import useWfoDate from '@/orangehrmWfoPlugin/util/useWfoDate';
import useWfoError from '@/orangehrmWfoPlugin/util/useWfoError';

/**
 * One employee's client postings: list, add, end, delete
 */
export default {
  name: 'WfoClientPostings',
  components: {
    'delete-confirmation': DeleteConfirmationDialog,
  },
  props: {
    empNumber: {
      type: Number,
      required: true,
    },
  },

  setup() {
    const {userDateFormat} = useDateFormat();
    const {formatApiDate} = useWfoDate();
    const http = new APIService(
      window.appGlobal.baseUrl,
      '/api/v2/wfo/client-postings',
    );
    http.setIgnorePath('/client-postings');
    const {handleError} = useWfoError();
    return {http, userDateFormat, formatApiDate, handleError};
  },

  data() {
    return {
      isLoading: false,
      isSaving: false,
      items: [],
      posting: {clientName: '', fromDate: null, toDate: null, note: ''},
      // the open-ended posting being given an end date
      ending: null,
      endDate: null,
      rules: {
        required: [required, validDateFormat(this.userDateFormat)],
        clientName: [required, shouldNotExceedCharLength(100)],
        fromDate: [required, validDateFormat(this.userDateFormat)],
        toDate: [
          validDateFormat(this.userDateFormat),
          endDateShouldBeAfterStartDate(
            () => this.posting.fromDate,
            this.$t('general.to_date_should_be_after_from_date'),
            {allowSameDate: true},
          ),
        ],
        note: [shouldNotExceedCharLength(255)],
      },
      headers: [
        {name: 'clientName', title: this.$t('wfo.client'), style: {flex: 2}},
        {name: 'fromDate', title: this.$t('general.from'), style: {flex: 1}},
        {name: 'toDate', title: this.$t('general.to'), style: {flex: 1}},
        {name: 'note', title: this.$t('general.note'), style: {flex: 2}},
        {
          name: 'actions',
          title: this.$t('general.actions'),
          slot: 'action',
          style: {flex: 1},
          cellType: 'oxd-table-cell-actions',
          cellRenderer: this.actionCellRenderer,
        },
      ],
    };
  },

  created() {
    this.load();
  },

  methods: {
    // Only an open-ended posting is given an end date
    actionCellRenderer(...[, , , row]) {
      const cellConfig = {
        delete: {
          onClick: this.onClickDelete,
          component: 'oxd-icon-button',
          props: {name: 'trash'},
        },
      };
      if (!row.rawToDate) {
        cellConfig.end = {
          onClick: this.onClickEnd,
          component: 'oxd-icon-button',
          props: {name: 'calendar-x', title: this.$t('wfo.end_posting')},
        };
      }
      return {props: {header: {cellConfig}}};
    },
    load() {
      this.isLoading = true;
      this.http
        .getAll({empNumber: this.empNumber})
        .then(({data}) => {
          this.items = data.data.map((item) => ({
            id: item.id,
            clientName: item.clientName,
            rawToDate: item.toDate,
            fromDate: this.formatApiDate(item.fromDate),
            toDate: item.toDate
              ? this.formatApiDate(item.toDate)
              : this.$t('wfo.open_ended'),
            note: item.note ?? '',
          }));
        })
        .finally(() => {
          this.isLoading = false;
        });
    },
    onAdd() {
      this.isSaving = true;
      this.http
        .create({
          empNumber: this.empNumber,
          clientName: this.posting.clientName.trim(),
          fromDate: this.posting.fromDate,
          toDate: this.posting.toDate || null,
          note: this.posting.note?.trim() || null,
        })
        .then(() => {
          this.$toast.addSuccess();
          this.posting = {
            clientName: '',
            fromDate: null,
            toDate: null,
            note: '',
          };
          this.load();
        })
        .catch((error) =>
          this.handleError(error, {
            fromDate: this.$t('wfo.posting_dates_not_allowed'),
            toDate: this.$t('wfo.posting_dates_not_allowed'),
          }),
        )
        .finally(() => {
          this.isSaving = false;
        });
    },
    onClickEnd(item) {
      this.ending = item;
      this.endDate = null;
    },
    onEnd() {
      this.isSaving = true;
      this.http
        .update(this.ending.id, {toDate: this.endDate})
        .then(() => {
          this.$toast.updateSuccess();
          this.ending = null;
          this.load();
        })
        .catch((error) =>
          this.handleError(error, {
            fromDate: this.$t('wfo.posting_dates_not_allowed'),
            toDate: this.$t('wfo.posting_dates_not_allowed'),
          }),
        )
        .finally(() => {
          this.isSaving = false;
        });
    },
    onClickDelete(item) {
      this.$refs.deleteDialog.showDialog().then((confirmation) => {
        if (confirmation !== 'ok') return;
        this.isLoading = true;
        this.http
          .deleteAll({ids: [item.id]})
          .then(() => {
            this.$toast.deleteSuccess();
            this.load();
          })
          .catch((error) => this.handleError(error))
          .finally(() => {
            this.isLoading = false;
          });
      });
    },
  },
};
</script>

<style src="../pages/wfo.scss" lang="scss" scoped></style>
