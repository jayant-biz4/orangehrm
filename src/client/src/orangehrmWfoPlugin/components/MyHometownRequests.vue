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
  <section class="wfo-card wfo-my-hometown">
    <h6 class="wfo-card-title">{{ $t('wfo.my_hometown_requests') }}</h6>
    <div class="wfo-rule-table-wrap">
      <table v-if="rows.length" class="wfo-rule-table">
        <thead>
          <tr>
            <th>{{ $t('general.from') }}</th>
            <th>{{ $t('general.to') }}</th>
            <th>{{ $t('wfo.home_town') }}</th>
            <th>{{ $t('general.status') }}</th>
            <th>{{ $t('general.actions') }}</th>
          </tr>
        </thead>
        <tbody>
          <tr v-for="item in rows" :key="item.id" class="wfo-my-hometown-row">
            <td>{{ formatApiDate(item.fromDate) }}</td>
            <td>{{ formatApiDate(item.toDate) }}</td>
            <td>{{ item.homeTown }}</td>
            <td>
              <span :class="['wfo-pill', `--${item.status.toLowerCase()}`]">
                {{ $t(`wfo.hometown_status_${item.status.toLowerCase()}`) }}
              </span>
            </td>
            <td class="wfo-row-actions">
              <a class="wfo-view" href="#" @click.prevent="viewing = item">
                {{ $t('general.view') }}
              </a>
              <template v-if="item.status === 'INFO_REQUESTED'">
                ·
                <a
                  class="wfo-resubmit"
                  href="#"
                  @click.prevent="resubmitting = item"
                >
                  {{ $t('wfo.resubmit') }}
                </a>
              </template>
              <template v-if="canCancel(item)">
                ·
                <a class="wfo-cancel" href="#" @click.prevent="onCancel(item)">
                  {{ $t('general.cancel') }}
                </a>
              </template>
            </td>
          </tr>
        </tbody>
      </table>
      <oxd-text v-else-if="!isLoading" tag="p" class="wfo-my-wfo-text">
        {{ $t('wfo.no_hometown_requests') }}
      </oxd-text>
    </div>
    <oxd-pagination
      v-if="showPaginator"
      v-model:current="currentPage"
      :length="pages"
    />
    <confirmation-dialog
      ref="cancelDialog"
      :title="$t('general.are_you_sure')"
      :subtitle="$t('wfo.cancel_hometown_confirmation')"
      :cancel-label="$t('general.no_cancel')"
      :confirm-label="$t('wfo.yes_cancel_application')"
    />
    <hometown-apply
      v-if="resubmitting"
      :request="resubmitting"
      :max-file-size="maxFileSize"
      @close="resubmitting = null"
      @saved="onResubmitted"
    />
    <hometown-detail
      v-if="viewing"
      :request="viewing"
      mine
      :max-file-size="maxFileSize"
      @close="viewing = null"
    />
  </section>
</template>

<script>
import usePaginate from '@/core/util/composable/usePaginate';
import {APIService} from '@/core/util/services/api.service';
import ConfirmationDialog from '@/core/components/dialogs/ConfirmationDialog';
import useWfoDate from '@/orangehrmWfoPlugin/util/useWfoDate';
import {wfoToday} from '@/orangehrmWfoPlugin/util/wfo';
import HometownDetail from '@/orangehrmWfoPlugin/components/HometownDetail';
import HometownApply from '@/orangehrmWfoPlugin/components/HometownApply';

/**
 * My WFO › My home-town requests: the employee's own requests, those HR recorded included, with View and Cancel
 * (a pending or sent-back one, or an approved one before it starts; the API has the last word). A sent-back
 * ("needs information") request also has Resubmit, which opens the apply form prefilled with a required reply
 */
export default {
  name: 'WfoMyHometownRequests',
  components: {
    'confirmation-dialog': ConfirmationDialog,
    'hometown-detail': HometownDetail,
    'hometown-apply': HometownApply,
  },
  props: {
    // Bytes per home-town document (wfo.attachment_max_mb)
    maxFileSize: {
      type: Number,
      default: null,
    },
  },

  setup() {
    const {formatApiDate} = useWfoDate();
    const http = new APIService(
      window.appGlobal.baseUrl,
      '/api/v2/wfo/my/hometown-requests',
    );
    const {showPaginator, currentPage, pages, response, isLoading, execQuery} =
      usePaginate(http, {pageSize: 10, toastNoRecords: false});
    return {
      http,
      formatApiDate,
      showPaginator,
      currentPage,
      pages,
      isLoading,
      execQuery,
      list: response,
    };
  },

  data() {
    return {
      viewing: null,
      resubmitting: null,
    };
  },

  computed: {
    rows() {
      return this.list?.data ?? [];
    },
  },

  methods: {
    canCancel(item) {
      return (
        ['PENDING', 'INFO_REQUESTED'].includes(item.status) ||
        (item.status === 'APPROVED' && item.fromDate > wfoToday())
      );
    },
    async onCancel(item) {
      const confirmation = await this.$refs.cancelDialog.showDialog();
      if (confirmation !== 'ok') return;
      try {
        await this.http.update(item.id, {action: 'CANCEL'});
      } catch (error) {
        // The API service shows the error toast
        return;
      }
      this.$toast.updateSuccess();
      await this.reload();
    },
    onResubmitted() {
      this.resubmitting = null;
      return this.reload();
    },
    reload() {
      return this.execQuery();
    },
  },
};
</script>

<style src="../pages/wfo.scss" lang="scss" scoped></style>
<style lang="scss" scoped>
@import './wfoDashboard';
.wfo-row-actions {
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
  &.--info_requested {
    color: #8a5a00;
    background: #fff3d6;
  }
  &.--approved {
    color: #2f6f3e;
    background: #e7f4ea;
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
