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
  <div class="orangehrm-background-container wfo-root">
    <div class="orangehrm-card-container">
      <oxd-text tag="h6" class="orangehrm-main-title">
        {{ $t('wfo.wfo_settings') }}
      </oxd-text>
      <oxd-divider />
      <oxd-text
        v-if="presenceSourceActive === false"
        tag="p"
        class="wfo-note wfo-no-presence-source"
      >
        {{ $t('wfo.no_presence_source_banner') }}
      </oxd-text>
      <oxd-text
        v-if="!mailConfigured"
        tag="p"
        class="wfo-note wfo-mail-not-configured"
      >
        {{ $t('wfo.mail_not_configured') }}
      </oxd-text>
      <oxd-form :loading="isLoading" @submit-valid="onSave">
        <oxd-form-row>
          <oxd-grid :cols="3" class="orangehrm-full-width-grid">
            <oxd-grid-item>
              <date-input
                v-model="settings.goLiveDate"
                :label="$t('wfo.go_live_date')"
                :rules="rules.goLiveDate"
              />
            </oxd-grid-item>
            <oxd-grid-item>
              <date-input
                v-model="settings.effectiveFrom"
                :label="$t('wfo.effective_from')"
                :rules="rules.effectiveFrom"
                required
              />
            </oxd-grid-item>
          </oxd-grid>
          <oxd-text tag="p" class="wfo-hint">
            {{ $t('wfo.settings_effective_hint') }}
          </oxd-text>
        </oxd-form-row>
        <oxd-form-row>
          <oxd-grid :cols="3" class="orangehrm-full-width-grid">
            <oxd-grid-item>
              <oxd-input-field
                v-model="settings.makeupWeeks"
                :label="$t('wfo.makeup_weeks')"
                :rules="rules.makeupWeeks"
                required
              />
            </oxd-grid-item>
            <oxd-grid-item>
              <oxd-input-field
                v-model="settings.settlingWorkDays"
                :label="$t('wfo.settling_work_days')"
                :rules="rules.settlingWorkDays"
                required
              />
            </oxd-grid-item>
            <oxd-grid-item>
              <oxd-input-field
                v-model="settings.exceptionBackdateDays"
                :label="$t('wfo.exception_backdate_days')"
                :rules="rules.exceptionBackdateDays"
                required
              />
            </oxd-grid-item>
            <oxd-grid-item>
              <oxd-input-field
                v-model="settings.attachmentMaxMb"
                :label="$t('wfo.attachment_max_mb')"
                :rules="rules.attachmentMaxMb"
                required
              />
            </oxd-grid-item>
            <oxd-grid-item>
              <oxd-input-field
                v-model="settings.blockMinDays"
                :label="$t('wfo.block_min_days')"
                :rules="rules.blockMinDays"
                required
              />
            </oxd-grid-item>
            <oxd-grid-item>
              <oxd-input-field
                v-model="settings.blockPlanDeadlineDays"
                :label="$t('wfo.block_plan_deadline_days')"
                :rules="rules.blockPlanDeadlineDays"
                required
              />
            </oxd-grid-item>
            <oxd-grid-item>
              <oxd-input-field
                v-model="settings.hometownVisibility"
                type="select"
                :label="$t('wfo.hometown_visibility')"
                :options="hometownVisibilityOptions"
                :rules="rules.required"
                required
              />
            </oxd-grid-item>
            <oxd-grid-item>
              <oxd-input-field
                v-model="settings.hometownWarnDays"
                :label="$t('wfo.hometown_warn_days')"
                :rules="rules.hometownWarnDays"
                required
              />
            </oxd-grid-item>
          </oxd-grid>
        </oxd-form-row>
        <oxd-form-row>
          <oxd-grid :cols="3" class="orangehrm-full-width-grid">
            <oxd-grid-item>
              <oxd-input-field
                v-model="settings.allowMakeupBefore"
                type="switch"
                :label="$t('wfo.allow_makeup_before')"
              />
            </oxd-grid-item>
            <oxd-grid-item>
              <oxd-input-field
                v-model="settings.halfDayExcuses"
                type="switch"
                :label="$t('wfo.half_day_excuses')"
              />
            </oxd-grid-item>
          </oxd-grid>
        </oxd-form-row>
        <oxd-form-row v-if="availableSources.length > 0">
          <oxd-text tag="p" class="oxd-input-field-label">
            {{ $t('wfo.presence_sources') }}
          </oxd-text>
          <div class="wfo-weekdays">
            <oxd-input-field
              v-for="source in availableSources"
              :key="source.key"
              v-model="presenceSources[source.key]"
              class="wfo-presence-source"
              type="checkbox"
              :true-value="true"
              :false-value="false"
              :option-label="sourceLabel(source)"
            />
          </div>
          <oxd-text
            v-if="noPresenceSourceChosen"
            tag="p"
            class="oxd-input-field-error-message"
          >
            {{ $t('wfo.choose_presence_source') }}
          </oxd-text>
        </oxd-form-row>
        <oxd-divider />
        <oxd-form-actions>
          <required-text />
          <submit-button />
        </oxd-form-actions>
      </oxd-form>
    </div>
    <br />
    <role-rule-list
      v-if="hrBootstrapOpen"
      role="HR"
      :title="$t('wfo.hr_rules')"
      @changed="loadHrBootstrap"
    />
    <div
      v-else-if="hrBootstrapOpen === false"
      class="orangehrm-paper-container"
    >
      <oxd-text tag="h6" class="orangehrm-main-title">
        {{ $t('wfo.hr_rules') }}
      </oxd-text>
      <oxd-text tag="p" class="wfo-hint">
        {{ $t('wfo.hr_rules_managed_in_hr_team') }}
      </oxd-text>
    </div>
    <br />
    <role-rule-list role="VIEWER" :title="$t('wfo.viewer_rules')" />
    <br />
    <role-rule-list role="PLANNER" :title="$t('wfo.planner_rules')" />
  </div>
</template>

<script>
import {APIService} from '@/core/util/services/api.service';
import {
  numberShouldBeBetweenMinAndMaxValue,
  required,
  validDateFormat,
} from '@/core/util/validation/rules';
import useDateFormat from '@/core/util/composable/useDateFormat';
import RoleRuleList from '@/orangehrmWfoPlugin/components/RoleRuleList';
import {isMonday, wfoToday} from '@/orangehrmWfoPlugin/util/wfo';
import {sourceLabelKey} from '@/orangehrmAttendancePlugin/util/attendanceSource';

const INT_FIELDS = {
  makeupWeeks: [1, 8],
  settlingWorkDays: [0, 10],
  exceptionBackdateDays: [0, 365],
  attachmentMaxMb: [1, 10],
  hometownWarnDays: [1, 365],
  blockMinDays: [1, 20],
  blockPlanDeadlineDays: [0, 60],
};

export default {
  name: 'WfoSettings',
  components: {
    'role-rule-list': RoleRuleList,
  },
  props: {
    // WFO emails are not sent while email is not configured (spec §10)
    mailConfigured: {
      type: Boolean,
      default: true,
    },
  },

  setup() {
    const {userDateFormat} = useDateFormat();
    const http = new APIService(
      window.appGlobal.baseUrl,
      '/api/v2/wfo/settings',
    );
    const roleRuleHttp = new APIService(
      window.appGlobal.baseUrl,
      '/api/v2/wfo/role-rules',
    );
    return {http, roleRuleHttp, userDateFormat};
  },

  data() {
    const intRules = {};
    Object.keys(INT_FIELDS).forEach((name) => {
      const [min, max] = INT_FIELDS[name];
      intRules[name] = [
        required,
        numberShouldBeBetweenMinAndMaxValue(min, max),
      ];
    });
    return {
      isLoading: false,
      // null until loaded; the backend says whether the Admin may still add HR rules (nobody active is WFO HR)
      hrBootstrapOpen: null,
      // Office presence sources ({key, active}) and which of them WFO uses, by key
      availableSources: [],
      presenceSources: {},
      presenceSourceActive: null,
      settings: {
        goLiveDate: null,
        effectiveFrom: wfoToday(),
        allowMakeupBefore: false,
        halfDayExcuses: false,
        hometownVisibility: null,
      },
      rules: {
        required: [required],
        ...intRules,
        effectiveFrom: [
          required,
          validDateFormat(this.userDateFormat),
          (value) =>
            !value ||
            value >= wfoToday() ||
            this.$t('wfo.date_cannot_be_in_the_past'),
        ],
        goLiveDate: [
          validDateFormat(this.userDateFormat),
          (value) =>
            !value || isMonday(value) || this.$t('wfo.date_must_be_a_monday'),
        ],
      },
    };
  },

  computed: {
    chosenPresenceSources() {
      return this.availableSources
        .map((source) => source.key)
        .filter((key) => this.presenceSources[key]);
    },
    noPresenceSourceChosen() {
      return (
        this.availableSources.length > 0 &&
        this.chosenPresenceSources.length === 0
      );
    },
    hometownVisibilityOptions() {
      return [
        {id: 'link', label: this.$t('wfo.hometown_visibility_link')},
        {
          id: 'approvers_only',
          label: this.$t('wfo.hometown_visibility_approvers_only'),
        },
      ];
    },
  },

  created() {
    this.isLoading = true;
    this.http
      .getAll()
      .then(({data}) => {
        const {data: loaded} = data;
        Object.keys(INT_FIELDS).forEach((name) => {
          this.settings[name] = String(loaded[name]);
        });
        this.settings.goLiveDate = loaded.goLiveDate;
        this.settings.allowMakeupBefore = loaded.allowMakeupBefore;
        this.settings.halfDayExcuses = loaded.halfDayExcuses;
        this.settings.hometownVisibility = this.hometownVisibilityOptions.find(
          (option) => option.id === loaded.hometownVisibility,
        );
        this.availableSources = loaded.availableSources;
        this.presenceSources = Object.fromEntries(
          loaded.availableSources.map((source) => [
            source.key,
            loaded.presenceSources.includes(source.key),
          ]),
        );
        this.presenceSourceActive = loaded.presenceSourceActive;
      })
      .finally(() => {
        this.isLoading = false;
      });
    this.loadHrBootstrap();
  },

  methods: {
    loadHrBootstrap() {
      this.roleRuleHttp.getAll({role: 'HR', limit: 1}).then(({data}) => {
        this.hrBootstrapOpen = data.meta.hrBootstrapOpen;
      });
    },
    sourceLabel(source) {
      const label = this.$t(sourceLabelKey(source.key));
      return source.active ? label : `${label} ${this.$t('wfo.source_off')}`;
    },
    onSave() {
      if (this.noPresenceSourceChosen) return;
      const data = {
        effectiveFrom: this.settings.effectiveFrom,
        goLiveDate: this.settings.goLiveDate || null,
        allowMakeupBefore: this.settings.allowMakeupBefore,
        halfDayExcuses: this.settings.halfDayExcuses,
        hometownVisibility: this.settings.hometownVisibility.id,
      };
      Object.keys(INT_FIELDS).forEach((name) => {
        data[name] = parseInt(this.settings[name], 10);
      });
      if (this.availableSources.length > 0) {
        data.presenceSources = this.chosenPresenceSources;
      }
      this.isLoading = true;
      this.http
        .request({method: 'PUT', data})
        .then(({data: saved}) => {
          this.presenceSourceActive = saved.data.presenceSourceActive;
          this.$toast.saveSuccess();
        })
        .finally(() => {
          this.isLoading = false;
        });
    },
  },
};
</script>

<style src="./wfo.scss" lang="scss" scoped></style>
