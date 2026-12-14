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
  <div class="orangehrm-background-container">
    <div class="orangehrm-card-container">
      <oxd-text tag="h6" class="orangehrm-main-title">
        {{ $t('wfo.default_policy') }}
      </oxd-text>
      <oxd-divider />
      <div v-if="!isEditingDefault" class="wfo-default-view">
        <div>
          <oxd-text tag="p" class="wfo-default-label">
            {{ $t('wfo.current_default_policy') }}
          </oxd-text>
          <oxd-text tag="p" class="wfo-default-value">
            {{ defaultLabel }}
          </oxd-text>
          <oxd-text tag="p" class="wfo-hint">
            {{
              $t(
                defaultPolicy
                  ? 'wfo.default_policy_hint'
                  : 'wfo.default_policy_none_hint',
              )
            }}
          </oxd-text>
        </div>
        <oxd-button
          :label="$t('general.edit')"
          display-type="ghost"
          icon-name="pencil-fill"
          @click="onEditDefault"
        />
      </div>
      <oxd-form v-else :loading="isSavingDefault" @submit-valid="onSaveDefault">
        <oxd-form-row>
          <oxd-grid :cols="3" class="orangehrm-full-width-grid">
            <oxd-grid-item>
              <oxd-input-field
                v-model="defaultChoice"
                type="select"
                :label="$t('wfo.default_policy')"
                :options="defaultOptions"
              />
            </oxd-grid-item>
          </oxd-grid>
          <oxd-text tag="p" class="wfo-hint">
            {{
              $t(
                defaultChoice
                  ? 'wfo.default_policy_hint'
                  : 'wfo.default_policy_none_hint',
              )
            }}
          </oxd-text>
        </oxd-form-row>
        <oxd-divider />
        <oxd-form-actions>
          <oxd-button
            display-type="ghost"
            :label="$t('general.cancel')"
            @click="isEditingDefault = false"
          />
          <submit-button />
        </oxd-form-actions>
      </oxd-form>
    </div>
    <br />
    <div class="orangehrm-paper-container">
      <div class="orangehrm-header-container">
        <oxd-button
          :label="$t('general.add')"
          icon-name="plus"
          display-type="secondary"
          @click="onClickAdd"
        />
      </div>
      <table-header
        :selected="checkedItems.length"
        :total="items.length"
        :loading="isLoading"
        @delete="onClickDeleteSelected"
      ></table-header>
      <div class="orangehrm-container">
        <oxd-card-table
          v-model:selected="checkedItems"
          :headers="headers"
          :items="tableItems"
          :selectable="true"
          :clickable="false"
          :loading="isLoading"
          row-decorator="oxd-table-decorator-card"
        />
      </div>
    </div>
    <delete-confirmation ref="deleteDialog"></delete-confirmation>

    <template v-if="panel">
      <br />
      <div class="orangehrm-card-container">
        <oxd-text tag="h6" class="orangehrm-main-title">
          {{ panel.id ? $t('wfo.edit_policy') : $t('wfo.add_policy') }}
        </oxd-text>
        <oxd-divider />
        <oxd-form :loading="isSaving" @submit-valid="onSavePolicy">
          <oxd-form-row>
            <oxd-grid :cols="2" class="orangehrm-full-width-grid">
              <oxd-grid-item>
                <oxd-input-field
                  v-model="policy.name"
                  :label="$t('general.name')"
                  :rules="rules.name"
                  required
                />
              </oxd-grid-item>
              <oxd-grid-item v-if="panel.id" class="wfo-switch-item">
                <oxd-input-field
                  v-model="policy.isActive"
                  type="switch"
                  :label="$t('general.active')"
                />
              </oxd-grid-item>
            </oxd-grid>
          </oxd-form-row>
          <oxd-form-row>
            <oxd-input-field
              v-model="policy.description"
              type="textarea"
              :label="$t('general.description')"
              :rules="rules.description"
            />
          </oxd-form-row>
          <oxd-divider />
          <oxd-form-actions>
            <required-text />
            <oxd-button
              type="button"
              display-type="ghost"
              :label="$t('general.cancel')"
              @click="panel = null"
            />
            <submit-button />
          </oxd-form-actions>
        </oxd-form>
      </div>

      <template v-if="panel.id">
        <br />
        <div class="orangehrm-paper-container">
          <div class="orangehrm-header-container">
            <oxd-text tag="h6" class="orangehrm-main-title">
              {{ $t('wfo.versions') }}
            </oxd-text>
            <oxd-button
              v-if="!showVersionForm"
              :label="$t('general.add')"
              icon-name="plus"
              display-type="secondary"
              @click="onClickAddVersion"
            />
          </div>
          <oxd-text tag="p" class="wfo-hint">
            {{ $t('wfo.versions_hint') }}
          </oxd-text>
          <div class="orangehrm-container">
            <oxd-card-table
              :headers="versionHeaders"
              :items="versions"
              :clickable="false"
              :loading="isLoadingVersions"
              row-decorator="oxd-table-decorator-card"
            />
          </div>
          <template v-if="showVersionForm">
            <oxd-divider />
            <oxd-form :loading="isSavingVersion" @submit-valid="onSaveVersion">
              <oxd-form-row>
                <oxd-grid :cols="4" class="orangehrm-full-width-grid">
                  <oxd-grid-item>
                    <date-input
                      v-model="version.effectiveFrom"
                      :label="$t('wfo.effective_from')"
                      :rules="rules.effectiveFrom"
                      required
                    />
                  </oxd-grid-item>
                  <oxd-grid-item>
                    <oxd-input-field
                      v-model="version.scheduleType"
                      type="select"
                      :label="$t('wfo.schedule_type')"
                      :options="scheduleTypeOptions"
                      :rules="rules.required"
                      required
                    />
                  </oxd-grid-item>
                  <oxd-grid-item>
                    <oxd-input-field
                      v-model="version.period"
                      type="select"
                      :label="$t('wfo.period')"
                      :options="periodOptions"
                      :rules="rules.required"
                      required
                    />
                  </oxd-grid-item>
                  <oxd-grid-item>
                    <oxd-input-field
                      v-model="version.requiredDays"
                      :label="$t('wfo.required_days')"
                      :rules="rules.requiredDays"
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
                  @click="showVersionForm = false"
                />
                <oxd-button
                  class="orangehrm-left-space"
                  display-type="secondary"
                  :label="$t('wfo.add_version')"
                  type="submit"
                />
              </oxd-form-actions>
            </oxd-form>
          </template>
        </div>
      </template>
    </template>
  </div>
</template>

<script>
import DeleteConfirmationDialog from '@/core/components/dialogs/DeleteConfirmationDialog';
import {APIService} from '@/core/util/services/api.service';
import {
  digitsOnly,
  required,
  shouldNotExceedCharLength,
  validDateFormat,
} from '@/core/util/validation/rules';
import useDateFormat from '@/core/util/composable/useDateFormat';
import useWfoDate from '@/orangehrmWfoPlugin/util/useWfoDate';
import useWfoError from '@/orangehrmWfoPlugin/util/useWfoError';
import {
  EXEMPT,
  getErrorStatus,
  getInvalidParamKeys,
  isMonday,
  withExempt,
  wfoToday,
} from '@/orangehrmWfoPlugin/util/wfo';

const PERIODS = ['W', 'M', 'Q'];
const SCHEDULE_TYPES = ['FIXED', 'FLEX', 'BLOCK'];

// Same rule as the API: a version starts on the first day of a period
const startsPeriod = (date, period) => {
  const [, month, day] = date.split('-').map(Number);
  switch (period) {
    case 'W':
      return isMonday(date);
    case 'M':
      return day === 1;
    case 'Q':
      return day === 1 && [1, 4, 7, 10].includes(month);
  }
  return true;
};

export default {
  name: 'WfoPolicies',
  components: {
    'delete-confirmation': DeleteConfirmationDialog,
  },

  setup() {
    const {userDateFormat} = useDateFormat();
    const {formatApiDate} = useWfoDate();
    const http = new APIService(
      window.appGlobal.baseUrl,
      '/api/v2/wfo/policies',
    );
    // 422 is explained here (the API names only the invalid parameter)
    http.setIgnorePath('/wfo/policies');
    const defaultHttp = new APIService(
      window.appGlobal.baseUrl,
      '/api/v2/wfo/default-policy',
    );
    defaultHttp.setIgnorePath('/wfo/default-policy');
    const {showError, handleError} = useWfoError();
    return {
      http,
      defaultHttp,
      userDateFormat,
      formatApiDate,
      showError,
      handleError,
    };
  },

  data() {
    return {
      // The saved default: {id, label} (EXEMPT for Exempt), or null for none
      defaultPolicy: null,
      // The choice being edited
      defaultChoice: null,
      isEditingDefault: false,
      // Policy id of the saved default, to explain a refused deactivate or delete
      savedDefaultPolicyId: null,
      isSavingDefault: false,
      isLoading: false,
      isSaving: false,
      isLoadingVersions: false,
      isSavingVersion: false,
      items: [],
      checkedItems: [],
      // {id: null} to add, {id: n} to edit; null when closed
      panel: null,
      policy: {name: '', description: '', isActive: false},
      versions: [],
      versionsHttp: null,
      showVersionForm: false,
      version: {
        effectiveFrom: null,
        scheduleType: null,
        period: null,
        requiredDays: '',
      },
      rules: {
        required: [required],
        name: [required, shouldNotExceedCharLength(100)],
        description: [shouldNotExceedCharLength(1000)],
        effectiveFrom: [
          required,
          validDateFormat(this.userDateFormat),
          (value) =>
            !value ||
            value >= wfoToday() ||
            this.$t('wfo.date_cannot_be_in_the_past'),
          (value) =>
            !value ||
            !this.version.period ||
            startsPeriod(value, this.version.period.id) ||
            this.$t('wfo.date_must_start_a_period'),
        ],
        requiredDays: [
          required,
          digitsOnly,
          (value) => parseInt(value, 10) > 0 || this.$t('wfo.must_be_positive'),
        ],
      },
      headers: [
        {name: 'name', title: this.$t('general.name'), style: {flex: 2}},
        {
          name: 'description',
          title: this.$t('general.description'),
          style: {flex: 3},
        },
        {name: 'status', title: this.$t('general.status'), style: {flex: 1}},
        {
          name: 'actions',
          title: this.$t('general.actions'),
          slot: 'action',
          style: {flex: 1},
          cellType: 'oxd-table-cell-actions',
          cellConfig: {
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
      versionHeaders: [
        {
          name: 'effectiveFrom',
          title: this.$t('wfo.effective_from'),
          style: {flex: 2},
        },
        {
          name: 'scheduleType',
          title: this.$t('wfo.schedule_type'),
          style: {flex: 2},
        },
        {name: 'period', title: this.$t('wfo.period'), style: {flex: 2}},
        {
          name: 'requiredDays',
          title: this.$t('wfo.required_days'),
          style: {flex: 1},
        },
        {
          name: 'actions',
          title: this.$t('general.actions'),
          slot: 'action',
          style: {flex: 1},
          cellType: 'oxd-table-cell-actions',
          cellConfig: {
            delete: {
              onClick: this.onClickDeleteVersion,
              component: 'oxd-icon-button',
              props: {name: 'trash'},
            },
          },
        },
      ],
    };
  },

  computed: {
    defaultLabel() {
      return this.defaultPolicy?.label ?? this.$t('wfo.none');
    },
    // The list, with the default policy marked
    tableItems() {
      return this.items.map((item) => ({
        ...item,
        status:
          item.id === this.savedDefaultPolicyId
            ? `${item.status} · ${this.$t('wfo.default')}`
            : item.status,
      }));
    },
    defaultOptions() {
      return withExempt(
        this.items
          .filter((item) => item.isActive)
          .map((item) => ({id: item.id, label: item.name})),
        this.$t('wfo.exempt'),
      );
    },
    periodOptions() {
      return PERIODS.map((id) => ({
        id,
        label: this.$t(`wfo.period_${id.toLowerCase()}`),
      }));
    },
    scheduleTypeOptions() {
      return SCHEDULE_TYPES.map((id) => ({
        id,
        label: this.$t(`wfo.type_${id.toLowerCase()}`),
      }));
    },
  },

  created() {
    this.loadPolicies();
    this.loadDefault();
  },

  methods: {
    loadDefault() {
      return this.defaultHttp
        .getAll()
        .then(({data}) => this.setDefault(data.data));
    },
    setDefault(value) {
      this.savedDefaultPolicyId = value.policy ? value.policy.id : null;
      if (value.exempt) {
        this.defaultPolicy = {id: EXEMPT, label: this.$t('wfo.exempt')};
      } else {
        this.defaultPolicy = value.policy
          ? {id: value.policy.id, label: value.policy.name}
          : null;
      }
    },
    onEditDefault() {
      this.defaultChoice = this.defaultPolicy;
      this.isEditingDefault = true;
    },
    onSaveDefault() {
      const id = this.defaultChoice?.id ?? null;
      this.isSavingDefault = true;
      this.defaultHttp
        .request({
          method: 'PUT',
          data: {
            policyId: id === null || id === EXEMPT ? null : id,
            exempt: id === EXEMPT,
          },
        })
        .then(({data}) => {
          this.setDefault(data.data);
          this.isEditingDefault = false;
          this.$toast.saveSuccess();
        })
        .catch((error) => {
          this.handleError(error, {
            policyId: this.$t('wfo.policy_must_be_active'),
          });
        })
        .finally(() => {
          this.isSavingDefault = false;
        });
    },
    loadPolicies() {
      this.isLoading = true;
      return this.http
        .getAll()
        .then(({data}) => {
          this.items = data.data.map((item) => ({
            id: item.id,
            name: item.name,
            description: item.description ?? '',
            isActive: item.isActive,
            status: item.isActive
              ? this.$t('general.active')
              : this.$t('performance.inactive'),
          }));
          this.checkedItems = [];
        })
        .finally(() => {
          this.isLoading = false;
        });
    },
    onClickAdd() {
      this.panel = {id: null};
      this.policy = {name: '', description: '', isActive: false};
    },
    onClickEdit(item) {
      this.panel = {id: item.id};
      this.policy = {
        name: item.name,
        description: item.description,
        isActive: item.isActive,
      };
      this.versionsHttp = new APIService(
        window.appGlobal.baseUrl,
        `/api/v2/wfo/policies/${item.id}/versions`,
      );
      this.versionsHttp.setIgnorePath('/versions');
      this.showVersionForm = false;
      this.loadVersions();
    },
    onSavePolicy() {
      const data = {
        name: this.policy.name.trim(),
        description: this.policy.description?.trim() || null,
      };
      this.isSaving = true;
      const request = this.panel.id
        ? this.http.update(this.panel.id, {
            ...data,
            isActive: this.policy.isActive,
          })
        : this.http.create(data);
      request
        .then(({data: {data: saved}}) => {
          this.$toast.saveSuccess();
          // A new policy has no version yet: the versions section opens for it
          return this.loadPolicies().then(() =>
            this.onClickEdit(this.items.find((item) => item.id === saved.id)),
          );
        })
        .catch((error) => {
          if (getErrorStatus(error) !== 422) return this.handleError(error);
          const keys = getInvalidParamKeys(error);
          if (keys.includes('isActive')) {
            this.showError(
              this.$t(
                this.policy.isActive
                  ? 'wfo.policy_needs_a_version_to_activate'
                  : this.panel?.id === this.savedDefaultPolicyId
                  ? 'wfo.default_policy_locked'
                  : 'wfo.policy_is_a_job_title_default',
              ),
            );
          } else if (keys.includes('name')) {
            this.showError(this.$t('wfo.policy_name_is_taken'));
          } else {
            this.showError(this.$t('general.unexpected_error'));
          }
        })
        .finally(() => {
          this.isSaving = false;
        });
    },
    onClickDelete(item) {
      this.confirmDelete([item.id]);
    },
    onClickDeleteSelected() {
      this.confirmDelete(this.checkedItems.map((i) => this.items[i].id));
    },
    confirmDelete(ids) {
      this.$refs.deleteDialog.showDialog().then((confirmation) => {
        if (confirmation !== 'ok') return;
        this.isLoading = true;
        this.http
          .deleteAll({ids})
          .then(() => {
            this.$toast.deleteSuccess();
            if (this.panel && ids.includes(this.panel.id)) this.panel = null;
            return this.loadPolicies();
          })
          .catch((error) => {
            if (getErrorStatus(error) === 422) {
              this.showError(
                this.$t(
                  ids.includes(this.savedDefaultPolicyId)
                    ? 'wfo.default_policy_locked'
                    : 'wfo.policy_in_use_cannot_be_deleted',
                ),
              );
            } else {
              this.handleError(error);
            }
          })
          .finally(() => {
            this.isLoading = false;
          });
      });
    },
    loadVersions() {
      this.isLoadingVersions = true;
      this.versionsHttp
        .getAll()
        .then(({data}) => {
          this.versions = data.data.map((item) => ({
            id: item.id,
            rawDate: item.effectiveFrom,
            effectiveFrom: this.formatApiDate(item.effectiveFrom),
            scheduleType: this.$t(
              `wfo.type_${item.scheduleType.toLowerCase()}`,
            ),
            period: this.$t(`wfo.period_${item.period.toLowerCase()}`),
            requiredDays: item.requiredDays,
          }));
        })
        .finally(() => {
          this.isLoadingVersions = false;
        });
    },
    onClickAddVersion() {
      this.version = {
        effectiveFrom: null,
        scheduleType: null,
        period: null,
        requiredDays: '',
      };
      this.showVersionForm = true;
    },
    onSaveVersion() {
      this.isSavingVersion = true;
      this.versionsHttp
        .create({
          effectiveFrom: this.version.effectiveFrom,
          scheduleType: this.version.scheduleType.id,
          period: this.version.period.id,
          requiredDays: parseInt(this.version.requiredDays, 10),
        })
        .then(() => {
          this.$toast.addSuccess();
          // Closing the form drops its validation state with it
          this.showVersionForm = false;
          this.loadVersions();
        })
        .catch((error) => {
          if (getErrorStatus(error) !== 422) return this.handleError(error);
          const keys = getInvalidParamKeys(error);
          this.showError(
            this.$t(
              keys.includes('effectiveFrom')
                ? 'wfo.version_date_is_not_allowed'
                : 'wfo.version_rules_are_not_allowed',
            ),
          );
        })
        .finally(() => {
          this.isSavingVersion = false;
        });
    },
    onClickDeleteVersion(item) {
      // Versions are immutable; only one that starts in the future can go
      if (item.rawDate <= wfoToday()) {
        return this.showError(this.$t('wfo.started_version_cannot_be_deleted'));
      }
      this.$refs.deleteDialog.showDialog().then((confirmation) => {
        if (confirmation !== 'ok') return;
        this.isLoadingVersions = true;
        this.versionsHttp
          .deleteAll({ids: [item.id]})
          .then(() => {
            this.$toast.deleteSuccess();
            this.loadVersions();
          })
          .catch((error) => {
            if (getErrorStatus(error) === 422) {
              this.showError(this.$t('wfo.last_version_cannot_be_deleted'));
            } else {
              this.handleError(error);
            }
          })
          .finally(() => {
            this.isLoadingVersions = false;
          });
      });
    },
  },
};
</script>

<style src="./wfo.scss" lang="scss" scoped></style>
