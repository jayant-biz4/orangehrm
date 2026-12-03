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
    <div class="orangehrm-card-container">
      <oxd-text tag="h6" class="orangehrm-main-title">
        {{ id ? $t('admin.edit_webhook') : $t('admin.add_webhook') }}
      </oxd-text>

      <oxd-divider />

      <oxd-form :loading="isLoading" @submit-valid="onSave">
        <oxd-form-row>
          <oxd-grid :cols="2" class="orangehrm-full-width-grid">
            <oxd-grid-item>
              <oxd-input-field
                v-model="webhook.name"
                :label="$t('general.name')"
                :rules="rules.name"
                required
              />
            </oxd-grid-item>
            <oxd-grid-item class="--offset-row-2">
              <oxd-input-field
                v-model="webhook.url"
                :label="$t('admin.webhook_url')"
                :rules="rules.url"
                placeholder="https://"
                required
              />
              <oxd-alert
                v-if="isPlainHttp"
                type="warn"
                :show="true"
                :message="$t('admin.webhook_http_warning')"
              ></oxd-alert>
            </oxd-grid-item>
            <oxd-grid-item class="--offset-row-3">
              <oxd-input-field
                v-model="webhook.secretHeader"
                :label="$t('admin.webhook_secret_header')"
                :rules="rules.secretHeader"
                required
              />
            </oxd-grid-item>
            <oxd-grid-item class="--offset-row-4">
              <oxd-input-field
                v-model="webhook.secret"
                :label="$t('admin.webhook_secret')"
                :rules="rules.secret"
                :placeholder="id ? $t('admin.webhook_secret_keep') : ''"
                autocomplete="off"
                :required="!id"
              />
              <oxd-button
                class="orangehrm-webhook-generate"
                display-type="text"
                :label="$t('admin.webhook_generate_secret')"
                @click="generateSecret"
              />
            </oxd-grid-item>
          </oxd-grid>
        </oxd-form-row>

        <oxd-form-row>
          <oxd-text tag="p" class="orangehrm-field-label">
            {{ $t('admin.webhook_events') }} *
          </oxd-text>
          <oxd-input-field
            v-for="eventType in eventTypes"
            :key="eventType.name"
            v-model="selectedEvents[eventType.name]"
            type="checkbox"
            :true-value="true"
            :false-value="false"
            :option-label="`${eventType.label} (${eventType.name})`"
          />
          <oxd-text
            v-if="showEventsError"
            tag="p"
            class="oxd-input-field-error-message"
          >
            {{ $t('general.required') }}
          </oxd-text>
        </oxd-form-row>

        <oxd-form-row>
          <oxd-grid :cols="2" class="orangehrm-full-width-grid">
            <oxd-grid-item class="orangehrm-field-row">
              <oxd-text tag="p" class="orangehrm-field-label">
                {{ $t('admin.webhook_enable') }}
              </oxd-text>
              <oxd-switch-input v-model="webhook.enabled" />
            </oxd-grid-item>
          </oxd-grid>
        </oxd-form-row>

        <oxd-divider />

        <oxd-form-actions>
          <required-text />
          <oxd-button
            v-if="id"
            display-type="ghost"
            :label="$t('admin.webhook_send_test')"
            @click="onSendTest"
          />
          <oxd-button
            display-type="ghost"
            :label="$t('general.cancel')"
            @click="onCancel"
          />
          <submit-button />
        </oxd-form-actions>
      </oxd-form>
    </div>
  </div>
</template>

<script>
import {navigate} from '@ohrm/core/util/helper/navigation';
import {APIService} from '@/core/util/services/api.service';
import {
  required,
  shouldNotExceedCharLength,
} from '@ohrm/core/util/validation/rules';
import {OxdAlert, OxdSwitchInput} from '@ohrm/oxd';

export default {
  components: {
    'oxd-switch-input': OxdSwitchInput,
    'oxd-alert': OxdAlert,
  },
  props: {
    id: {
      type: Number,
      default: null,
    },
  },

  setup() {
    const http = new APIService(
      window.appGlobal.baseUrl,
      '/api/v2/admin/webhooks',
    );
    return {http};
  },

  data() {
    return {
      isLoading: false,
      submitted: false,
      eventTypes: [],
      selectedEvents: {},
      webhook: {
        name: '',
        url: '',
        secretHeader: 'X-Webhook-Secret',
        secret: '',
        enabled: true,
      },
      rules: {
        name: [required, shouldNotExceedCharLength(100)],
        url: [
          required,
          shouldNotExceedCharLength(2000),
          (v) =>
            /^https?:\/\/[^\s/@]+(\/\S*)?$/i.test(v) ||
            this.$t('general.invalid'),
        ],
        secretHeader: [
          required,
          (v) =>
            /^[A-Za-z0-9][A-Za-z0-9-]{0,63}$/.test(v) ||
            this.$t('admin.webhook_invalid_header'),
        ],
        secret: [
          (v) => (this.id && !v) || !!v || this.$t('general.required'),
          (v) =>
            !v ||
            (v.length >= 16 && v.length <= 255) ||
            this.$t('admin.webhook_secret_min_length'),
        ],
      },
    };
  },

  computed: {
    isPlainHttp() {
      return /^http:\/\//i.test(this.webhook.url);
    },
    events() {
      return Object.keys(this.selectedEvents).filter(
        (name) => this.selectedEvents[name],
      );
    },
    showEventsError() {
      return this.submitted && this.events.length === 0;
    },
  },

  created() {
    this.isLoading = true;
    const settings = new APIService(
      window.appGlobal.baseUrl,
      '/api/v2/admin/webhook-settings',
    );
    Promise.all([
      settings.getAll(),
      this.http.getAll({limit: 0}),
      this.id ? this.http.get(this.id) : Promise.resolve(null),
    ])
      .then(([settingsResponse, listResponse, webhookResponse]) => {
        this.eventTypes = settingsResponse.data.data.eventTypes;
        const current = webhookResponse ? webhookResponse.data.data : null;
        this.eventTypes.forEach((type) => {
          this.selectedEvents[type.name] = current
            ? current.events.includes(type.name)
            : false;
        });
        if (current) {
          this.webhook.name = current.name;
          this.webhook.url = current.url;
          this.webhook.secretHeader = current.secretHeader;
          this.webhook.enabled = current.enabled;
        }
        const names = listResponse.data.data;
        this.rules.name.push((v) => {
          const match = names.find((item) => item.name === v);
          return !match || match.id === this.id
            ? true
            : this.$t('general.already_exists');
        });
      })
      .finally(() => {
        this.isLoading = false;
      });
  },

  methods: {
    generateSecret() {
      const bytes = new Uint8Array(32);
      window.crypto.getRandomValues(bytes);
      this.webhook.secret = Array.from(bytes, (b) =>
        b.toString(16).padStart(2, '0'),
      ).join('');
    },
    onCancel() {
      navigate('/admin/viewWebhooks');
    },
    onSave() {
      this.submitted = true;
      if (this.events.length === 0) {
        return;
      }
      this.isLoading = true;
      const body = {
        name: this.webhook.name,
        url: this.webhook.url.trim(),
        secretHeader: this.webhook.secretHeader,
        secret: this.webhook.secret,
        events: this.events,
        enabled: this.webhook.enabled,
      };
      (this.id ? this.http.update(this.id, body) : this.http.create(body))
        .then(() =>
          this.id ? this.$toast.updateSuccess() : this.$toast.saveSuccess(),
        )
        .then(() => navigate('/admin/viewWebhooks'))
        .catch(() => {
          this.isLoading = false;
        });
    },
    onSendTest() {
      this.isLoading = true;
      this.http
        .request({
          method: 'POST',
          url: `/api/v2/admin/webhooks/${this.id}/test`,
        })
        .then((response) => {
          const delivery = response.data.data;
          if (delivery.status === 'success') {
            return this.$toast.success({
              title: this.$t('general.success'),
              message: `${this.$t('admin.webhook_test_sent')} (HTTP ${
                delivery.responseCode
              })`,
            });
          }
          return this.$toast.error({
            title: this.$t('general.error'),
            message: `${this.$t('admin.webhook_test_failed')}: ${
              delivery.error
            }`,
          });
        })
        .finally(() => {
          this.isLoading = false;
        });
    },
  },
};
</script>

<style scoped>
.orangehrm-webhook-generate {
  margin-top: 0.25rem;
}
</style>
