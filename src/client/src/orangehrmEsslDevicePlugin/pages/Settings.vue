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

<!-- Fork patch (eSSL device), see docs/fork-essl-device.md -->
<template>
  <div class="orangehrm-background-container">
    <div class="orangehrm-card-container">
      <oxd-text tag="h6" class="orangehrm-main-title">
        {{ $t('attendance.essl_settings') }}
      </oxd-text>
      <oxd-divider />
      <oxd-text
        v-if="syncStale"
        tag="p"
        class="oxd-input-field-error-message essl-sync-stale"
      >
        {{ $t('attendance.essl_sync_stale') }}
      </oxd-text>
      <oxd-form :loading="isLoading" @submit-valid="onSave">
        <oxd-form-row>
          <oxd-grid :cols="3" class="orangehrm-full-width-grid">
            <oxd-grid-item>
              <time-input
                v-model="settings.dayStart"
                :label="$t('attendance.essl_day_start')"
                :rules="rules.time"
                required
              />
            </oxd-grid-item>
            <oxd-grid-item>
              <time-input
                v-model="settings.punchOutFrom"
                :label="$t('attendance.essl_punch_out_from')"
                :rules="rules.time"
                required
              />
            </oxd-grid-item>
          </oxd-grid>
          <oxd-text tag="p">
            {{ $t('attendance.essl_settings_hint') }}
          </oxd-text>
        </oxd-form-row>
        <oxd-divider />
        <oxd-form-row>
          <oxd-text tag="p" class="oxd-input-field-label">
            {{ $t('attendance.essl_sync_clients') }}
          </oxd-text>
          <oxd-text v-if="clients.length === 0" tag="p" class="essl-no-clients">
            {{ $t('attendance.essl_no_sync_clients') }}
          </oxd-text>
          <ul v-else class="essl-clients">
            <li v-for="client in clients" :key="client">{{ client }}</li>
          </ul>
        </oxd-form-row>
        <oxd-form-row>
          <oxd-text tag="p" class="oxd-input-field-label">
            {{ $t('attendance.essl_last_sync') }}
          </oxd-text>
          <oxd-text tag="p" class="essl-last-sync">
            {{ lastSyncText }}
          </oxd-text>
        </oxd-form-row>
        <oxd-form-row>
          <oxd-text tag="p" class="oxd-input-field-label">
            {{ $t('attendance.essl_module_state') }}
          </oxd-text>
          <oxd-text tag="p" class="essl-module-state">
            {{
              moduleEnabled
                ? $t('attendance.essl_module_on')
                : $t('attendance.essl_module_off')
            }}
          </oxd-text>
        </oxd-form-row>
        <oxd-divider />
        <oxd-form-actions>
          <required-text />
          <submit-button />
        </oxd-form-actions>
      </oxd-form>
    </div>
  </div>
</template>

<script>
import {APIService} from '@/core/util/services/api.service';
import {required, validTimeFormat} from '@/core/util/validation/rules';
import TimeInput from '@/core/components/inputs/TimeInput';

export default {
  name: 'EsslDeviceSettings',
  components: {
    'time-input': TimeInput,
  },

  setup() {
    const http = new APIService(
      window.appGlobal.baseUrl,
      '/api/v2/essl-device/settings',
    );
    return {http};
  },

  data() {
    return {
      isLoading: false,
      settings: {dayStart: null, punchOutFrom: null},
      clients: [],
      lastImportAt: null,
      syncStale: false,
      moduleEnabled: false,
      rules: {time: [required, validTimeFormat]},
    };
  },

  computed: {
    lastSyncText() {
      if (!this.lastImportAt) return this.$t('attendance.essl_never_synced');
      // The office works on India time, as do the warning hours
      return `${new Date(this.lastImportAt).toLocaleString('en-GB', {
        timeZone: 'Asia/Kolkata',
      })} IST`;
    },
  },

  created() {
    this.isLoading = true;
    this.http
      .getAll()
      .then(({data}) => this.apply(data.data))
      .finally(() => {
        this.isLoading = false;
      });
  },

  methods: {
    apply(loaded) {
      this.settings.dayStart = loaded.dayStart;
      this.settings.punchOutFrom = loaded.punchOutFrom;
      this.clients = loaded.clients;
      this.lastImportAt = loaded.lastImportAt;
      this.syncStale = loaded.syncStale;
      this.moduleEnabled = loaded.moduleEnabled;
    },
    onSave() {
      this.isLoading = true;
      this.http
        .request({
          method: 'PUT',
          data: {
            dayStart: this.settings.dayStart,
            punchOutFrom: this.settings.punchOutFrom,
          },
        })
        .then(({data}) => {
          this.apply(data.data);
          this.$toast.saveSuccess();
        })
        .finally(() => {
          this.isLoading = false;
        });
    },
  },
};
</script>
