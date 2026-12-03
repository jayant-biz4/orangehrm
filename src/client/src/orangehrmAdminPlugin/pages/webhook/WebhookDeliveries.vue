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
    <div class="orangehrm-paper-container">
      <div class="orangehrm-header-container">
        <oxd-text tag="h6" class="orangehrm-main-title">
          {{ $t('admin.webhook_delivery_log') }}: {{ webhookName }}
        </oxd-text>
        <oxd-button
          display-type="ghost"
          :label="$t('general.back')"
          @click="onBack"
        />
      </div>
      <table-header
        :selected="0"
        :total="total"
        :loading="isLoading"
      ></table-header>
      <div class="orangehrm-container">
        <oxd-card-table
          :headers="headers"
          :items="items?.data"
          :selectable="false"
          :clickable="false"
          :loading="isLoading"
          row-decorator="oxd-table-decorator-card"
        />
      </div>
      <div class="orangehrm-bottom-container">
        <oxd-pagination
          v-if="showPaginator"
          v-model:current="currentPage"
          :length="pages"
        />
      </div>
    </div>
  </div>
</template>

<script>
import usePaginate from '@ohrm/core/util/composable/usePaginate';
import {navigate} from '@ohrm/core/util/helper/navigation';
import {APIService} from '@/core/util/services/api.service';
import usei18n from '@/core/util/composable/usei18n';

export default {
  props: {
    webhookId: {
      type: Number,
      required: true,
    },
  },

  setup(props) {
    const {$t} = usei18n();
    const formatTime = (value) =>
      value ? value.replace('T', ' ').replace('Z', ' UTC') : '';
    const statusLabels = {
      pending: $t('admin.webhook_status_pending'),
      success: $t('admin.webhook_status_success'),
      failed: $t('admin.webhook_status_failed'),
    };
    const normalizer = (data) =>
      data.map((item) => ({
        id: item.id,
        createdAt: formatTime(item.createdAt),
        eventType: item.eventType,
        status: statusLabels[item.status] ?? item.status,
        attempts: item.attempts,
        response:
          item.status === 'pending' && item.nextAttemptAt
            ? `${item.error ?? ''} (${$t(
                'admin.webhook_next_attempt',
              )}: ${formatTime(item.nextAttemptAt)})`
            : item.error ??
              (item.responseCode ? `HTTP ${item.responseCode}` : ''),
        isPending: item.status === 'pending',
      }));
    const http = new APIService(
      window.appGlobal.baseUrl,
      `/api/v2/admin/webhooks/${props.webhookId}/deliveries`,
    );
    const {
      showPaginator,
      currentPage,
      total,
      pages,
      pageSize,
      response,
      isLoading,
      execQuery,
    } = usePaginate(http, {normalizer});
    return {
      showPaginator,
      currentPage,
      isLoading,
      total,
      pages,
      pageSize,
      execQuery,
      items: response,
    };
  },

  data() {
    return {
      webhookName: '',
      headers: [
        {name: 'createdAt', title: this.$t('general.date'), style: {flex: 2}},
        {
          name: 'eventType',
          title: this.$t('admin.webhook_event'),
          style: {flex: 2},
        },
        {name: 'status', title: this.$t('general.status'), style: {flex: 1}},
        {
          name: 'attempts',
          title: this.$t('admin.webhook_attempts'),
          style: {flex: 1},
        },
        {
          name: 'response',
          title: this.$t('admin.webhook_response'),
          style: {flex: 4},
        },
        {
          name: 'actions',
          title: this.$t('general.actions'),
          slot: 'action',
          style: {flex: 1},
          cellType: 'oxd-table-cell-actions',
          cellRenderer: this.actionRenderer,
        },
      ],
    };
  },

  created() {
    new APIService(window.appGlobal.baseUrl, '/api/v2/admin/webhooks')
      .get(this.webhookId)
      .then((response) => {
        this.webhookName = response.data.data.name;
      });
  },

  methods: {
    actionRenderer(...[, , , row]) {
      return {
        props: {
          header: {
            cellConfig: row.isPending
              ? {}
              : {
                  resend: {
                    onClick: this.onClickResend,
                    component: 'oxd-icon-button',
                    props: {
                      name: 'arrow-repeat',
                      title: this.$t('admin.webhook_resend'),
                    },
                  },
                },
          },
        },
      };
    },
    onClickResend(item) {
      this.isLoading = true;
      new APIService(
        window.appGlobal.baseUrl,
        '/api/v2/admin/webhook-deliveries',
      )
        .update(item.id, {action: 'resend'})
        .then(() => this.execQuery())
        .finally(() => {
          this.isLoading = false;
        });
    },
    onBack() {
      navigate('/admin/viewWebhooks');
    },
  },
};
</script>
