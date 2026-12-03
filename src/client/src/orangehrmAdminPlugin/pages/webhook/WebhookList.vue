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
      <oxd-form
        class="orangehrm-webhook-allowlist"
        :loading="isSavingHosts"
        @submit-valid="onSaveHosts"
      >
        <oxd-alert
          v-if="!savedHostCount"
          type="warn"
          :show="true"
          :message="$t('admin.webhook_allowlist_empty')"
        ></oxd-alert>
        <oxd-form-row>
          <oxd-input-field
            v-model="allowedHostsText"
            type="textarea"
            :label="$t('admin.webhook_allowed_hosts')"
            :rules="rules.allowedHosts"
            placeholder="hooks.example.com"
          />
          <oxd-text tag="p" class="orangehrm-input-hint">
            {{ $t('admin.webhook_allowlist_help') }}
          </oxd-text>
        </oxd-form-row>
        <oxd-form-actions>
          <submit-button />
        </oxd-form-actions>
      </oxd-form>
      <oxd-divider />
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
      allowedHostsText: '',
      savedHostCount: 1,
      isSavingHosts: false,
      rules: {
        allowedHosts: [
          (v) => {
            const invalid = this.splitHosts(v).filter(
              (entry) => !this.isValidHostEntry(entry),
            );
            return invalid.length === 0
              ? true
              : `${this.$t('admin.webhook_allowlist_invalid')}: ${invalid.join(
                  ', ',
                )}`;
          },
        ],
      },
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

  created() {
    this.settingsHttp = new APIService(
      window.appGlobal.baseUrl,
      '/api/v2/admin/webhook-settings',
    );
    this.settingsHttp.getAll().then((response) => {
      this.setHosts(response.data.data.allowedHosts);
    });
  },

  methods: {
    splitHosts(value) {
      return (value || '')
        .split(/[\s,]+/)
        .map((entry) => entry.trim().toLowerCase())
        .filter((entry) => entry !== '');
    },
    // Close to HostAllowlist::isValidEntry() for form feedback; the server decides
    isValidHostEntry(entry) {
      const hostname =
        /^(?=.*[a-z])([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?)(\.[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?)*$/;
      const ipv4 =
        /^((25[0-5]|2[0-4]\d|1?\d?\d)\.){3}(25[0-5]|2[0-4]\d|1?\d?\d)(\/(3[0-2]|[12]?\d))?$/;
      const ipv6 = /^[0-9a-f:.]*:[0-9a-f:.]*(\/(12[0-8]|1[01]\d|[1-9]?\d))?$/;
      return (
        (entry.length <= 253 && hostname.test(entry)) ||
        ipv4.test(entry) ||
        ipv6.test(entry)
      );
    },
    setHosts(hosts) {
      this.allowedHostsText = hosts.join('\n');
      this.savedHostCount = hosts.length;
    },
    onSaveHosts() {
      this.isSavingHosts = true;
      this.settingsHttp
        .request({
          method: 'PUT',
          data: {allowedHosts: this.splitHosts(this.allowedHostsText)},
        })
        .then((response) => {
          this.setHosts(response.data.data.allowedHosts);
          return this.$toast.updateSuccess();
        })
        .finally(() => {
          this.isSavingHosts = false;
        });
    },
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
  padding: 1rem 1.5rem 0;
}
.orangehrm-input-hint {
  font-size: 0.75rem;
  margin-top: 0.25rem;
}
</style>
