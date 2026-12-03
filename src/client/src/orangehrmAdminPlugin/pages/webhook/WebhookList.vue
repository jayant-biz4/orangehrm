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
          {{ $t('admin.webhooks') }}
        </oxd-text>
        <div>
          <oxd-button
            :label="$t('general.add')"
            icon-name="plus"
            display-type="secondary"
            @click="onClickAdd"
          />
        </div>
      </div>
      <div class="orangehrm-container orangehrm-webhook-allowlist">
        <oxd-alert
          :show="true"
          :type="allowedHosts.length ? 'info' : 'warn'"
          :message="allowlistMessage"
        ></oxd-alert>
      </div>
      <table-header
        :selected="checkedItems.length"
        :total="total"
        :loading="isLoading"
        @delete="onClickDeleteSelected"
      ></table-header>
      <div class="orangehrm-container">
        <oxd-card-table
          v-model:selected="checkedItems"
          :headers="headers"
          :items="items?.data"
          :selectable="true"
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

    <delete-confirmation ref="deleteDialog"></delete-confirmation>
  </div>
</template>

<script>
import usePaginate from '@ohrm/core/util/composable/usePaginate';
import {navigate} from '@ohrm/core/util/helper/navigation';
import {APIService} from '@/core/util/services/api.service';
import DeleteConfirmationDialog from '@ohrm/components/dialogs/DeleteConfirmationDialog.vue';
import usei18n from '@/core/util/composable/usei18n';
import {OxdAlert} from '@ohrm/oxd';

export default {
  components: {
    'delete-confirmation': DeleteConfirmationDialog,
    'oxd-alert': OxdAlert,
  },

  setup() {
    const {$t} = usei18n();
    const normalizer = (data) =>
      data.map((item) => ({
        id: item.id,
        name: item.name,
        url: item.url,
        events: item.events.join(', '),
        enabled: item.enabled ? $t('general.enabled') : $t('general.disabled'),
      }));
    const http = new APIService(
      window.appGlobal.baseUrl,
      '/api/v2/admin/webhooks',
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
      http,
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
      allowedHosts: [],
      headers: [
        {
          name: 'name',
          slot: 'title',
          title: this.$t('general.name'),
          style: {flex: 2},
        },
        {name: 'url', title: this.$t('admin.webhook_url'), style: {flex: 3}},
        {
          name: 'events',
          title: this.$t('admin.webhook_events'),
          style: {flex: 3},
        },
        {name: 'enabled', title: this.$t('general.status'), style: {flex: 1}},
        {
          name: 'actions',
          title: this.$t('general.actions'),
          slot: 'action',
          style: {flex: 1},
          cellType: 'oxd-table-cell-actions',
          cellConfig: {
            deliveries: {
              onClick: this.onClickDeliveries,
              component: 'oxd-icon-button',
              props: {
                name: 'list-ul',
                title: this.$t('admin.webhook_deliveries'),
              },
            },
            delete: {
              onClick: this.onClickDelete,
              component: 'oxd-icon-button',
              props: {name: 'trash'},
            },
            edit: {
              onClick: this.onClickEdit,
              props: {name: 'pencil-fill'},
            },
          },
        },
      ],
      checkedItems: [],
    };
  },

  computed: {
    allowlistMessage() {
      return this.allowedHosts.length
        ? `${this.$t('admin.webhook_allowed_hosts')}: ${this.allowedHosts.join(
            ', ',
          )}. ${this.$t('admin.webhook_allowlist_help')}`
        : this.$t('admin.webhook_allowlist_empty');
    },
  },

  created() {
    new APIService(window.appGlobal.baseUrl, '/api/v2/admin/webhook-settings')
      .getAll()
      .then((response) => {
        this.allowedHosts = response.data.data.allowedHosts;
      });
  },

  methods: {
    onClickAdd() {
      navigate('/admin/saveWebhook');
    },
    onClickEdit(item) {
      navigate('/admin/saveWebhook', {}, {id: item.id});
    },
    onClickDeliveries(item) {
      navigate('/admin/viewWebhookDeliveries', {}, {id: item.id});
    },
    onClickDeleteSelected() {
      const ids = this.checkedItems.map((index) => this.items?.data[index].id);
      this.$refs.deleteDialog.showDialog().then((confirmation) => {
        if (confirmation === 'ok') {
          this.deleteItems(ids);
        }
      });
    },
    onClickDelete(item) {
      this.$refs.deleteDialog.showDialog().then((confirmation) => {
        if (confirmation === 'ok') {
          this.deleteItems([item.id]);
        }
      });
    },
    deleteItems(ids) {
      this.isLoading = true;
      this.http
        .deleteAll({ids})
        .then(() => this.$toast.deleteSuccess())
        .then(() => {
          this.isLoading = false;
          this.checkedItems = [];
          return this.execQuery();
        });
    },
  },
};
</script>

<style scoped>
.orangehrm-webhook-allowlist {
  margin-bottom: 1rem;
}
</style>
