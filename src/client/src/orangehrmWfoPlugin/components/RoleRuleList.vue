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
      <oxd-text tag="h6" class="orangehrm-main-title">{{ title }}</oxd-text>
    </div>
    <oxd-divider />
    <oxd-form :loading="isSaving" @submit-valid="onAdd">
      <oxd-form-row>
        <oxd-grid :cols="3" class="orangehrm-full-width-grid">
          <oxd-grid-item>
            <oxd-input-field
              v-model="form.ruleType"
              type="select"
              :label="$t('wfo.rule_type')"
              :options="ruleTypeOptions"
              :rules="rules.required"
              required
            />
          </oxd-grid-item>
          <oxd-grid-item v-if="form.ruleType?.id === 'SUBUNIT'">
            <oxd-input-field
              v-model="form.subunit"
              type="select"
              :label="$t('general.sub_unit')"
              :options="subunitOptions"
              :rules="rules.required"
              required
            />
          </oxd-grid-item>
          <oxd-grid-item v-if="form.ruleType?.id === 'JOB_TITLE'">
            <oxd-input-field
              v-model="form.jobTitle"
              type="select"
              :label="$t('general.job_title')"
              :options="jobTitleOptions"
              :rules="rules.required"
              required
            />
          </oxd-grid-item>
          <oxd-grid-item v-if="form.ruleType?.id === 'USER'">
            <oxd-input-field
              v-model="form.user"
              type="autocomplete"
              :label="$t('wfo.user')"
              :clear="false"
              :create-options="loadUsers"
              :rules="rules.required"
              required
            />
          </oxd-grid-item>
        </oxd-grid>
      </oxd-form-row>
      <oxd-form-actions>
        <required-text />
        <oxd-button
          class="orangehrm-left-space"
          display-type="secondary"
          :label="$t('general.add')"
          type="submit"
        />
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
    <delete-confirmation ref="deleteDialog"></delete-confirmation>
  </div>
</template>

<script>
import {computed} from 'vue';
import DeleteConfirmationDialog from '@/core/components/dialogs/DeleteConfirmationDialog';
import usePaginate from '@/core/util/composable/usePaginate';
import usei18n from '@/core/util/composable/usei18n';
import {APIService} from '@/core/util/services/api.service';
import {required} from '@/core/util/validation/rules';
import {getErrorStatus} from '@/orangehrmWfoPlugin/util/wfo';

const REF_TYPES = {
  SUBUNIT: 'general.sub_unit',
  JOB_TITLE: 'general.job_title',
  USER: 'wfo.user',
};

/**
 * The rules of one WFO role (HR or VIEWER): list, add, delete
 */
export default {
  name: 'WfoRoleRuleList',
  components: {
    'delete-confirmation': DeleteConfirmationDialog,
  },
  props: {
    role: {
      type: String,
      required: true,
    },
    title: {
      type: String,
      required: true,
    },
  },
  emits: ['changed'],

  setup(props) {
    const {$t} = usei18n();
    const http = new APIService(
      window.appGlobal.baseUrl,
      '/api/v2/wfo/role-rules',
    );
    // 422 is explained here (the API names only the invalid parameter)
    http.setIgnorePath('role-rules');
    const usersHttp = new APIService(
      window.appGlobal.baseUrl,
      '/api/v2/admin/users',
    );

    const normalizer = (data) =>
      data.map((item) => ({
        id: item.id,
        ruleType: $t(REF_TYPES[item.ruleType]),
        name: item.employeeName
          ? `${item.refName} (${item.employeeName})`
          : item.refName,
      }));

    const {
      showPaginator,
      currentPage,
      total,
      pages,
      response,
      isLoading,
      execQuery,
    } = usePaginate(http, {
      query: computed(() => ({role: props.role})),
      normalizer,
    });

    return {
      http,
      usersHttp,
      showPaginator,
      currentPage,
      total,
      pages,
      isLoading,
      execQuery,
      items: response,
    };
  },

  data() {
    return {
      isSaving: false,
      checkedItems: [],
      subunitOptions: [],
      jobTitleOptions: [],
      form: {ruleType: null, subunit: null, jobTitle: null, user: null},
      rules: {required: [required]},
      headers: [
        {
          name: 'ruleType',
          title: this.$t('wfo.rule_type'),
          style: {flex: 1},
        },
        {name: 'name', title: this.$t('general.name'), style: {flex: 3}},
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
          },
        },
      ],
    };
  },

  computed: {
    ruleTypeOptions() {
      return Object.keys(REF_TYPES).map((id) => ({
        id,
        label: this.$t(REF_TYPES[id]),
      }));
    },
  },

  watch: {
    'form.ruleType'(ruleType) {
      this.form.subunit = null;
      this.form.jobTitle = null;
      this.form.user = null;
      if (ruleType?.id === 'SUBUNIT' && this.subunitOptions.length === 0) {
        this.loadSubunits();
      } else if (
        ruleType?.id === 'JOB_TITLE' &&
        this.jobTitleOptions.length === 0
      ) {
        this.loadJobTitles();
      }
    },
  },

  methods: {
    loadSubunits() {
      new APIService(window.appGlobal.baseUrl, '/api/v2/admin/subunits')
        .getAll()
        .then(({data}) => {
          this.subunitOptions = data.data.map((item) => ({
            id: item.id,
            label: item.name,
            _indent: item.level ? item.level + 1 : 1,
          }));
        });
    },
    loadJobTitles() {
      new APIService(window.appGlobal.baseUrl, '/api/v2/admin/job-titles')
        .getAll({limit: 0})
        .then(({data}) => {
          this.jobTitleOptions = data.data.map((item) => ({
            id: item.id,
            label: item.title,
          }));
        });
    },
    loadUsers(searchParam) {
      return new Promise((resolve) => {
        const username = searchParam.trim();
        if (username && username.length < 100) {
          this.usersHttp.getAll({username, limit: 10}).then(({data}) => {
            resolve(
              data.data.map((user) => ({id: user.id, label: user.userName})),
            );
          });
        } else {
          resolve([]);
        }
      });
    },
    onAdd() {
      const refId = {
        SUBUNIT: this.form.subunit,
        JOB_TITLE: this.form.jobTitle,
        USER: this.form.user,
      }[this.form.ruleType.id]?.id;
      this.isSaving = true;
      this.http
        .create({
          role: this.role,
          ruleType: this.form.ruleType.id,
          refId,
        })
        .then(() => {
          this.$toast.addSuccess();
          this.form.ruleType = null;
          return this.refresh();
        })
        .catch((error) => {
          if (getErrorStatus(error) === 422) {
            this.$toast.error({
              title: this.$t('general.error'),
              message: this.$t('wfo.rule_not_added'),
            });
          } else if (getErrorStatus(error) === 403) {
            // Admin may add HR rules only until an HR user exists
            this.$emit('changed');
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
      this.confirmDelete(this.checkedItems.map((i) => this.items?.data[i].id));
    },
    confirmDelete(ids) {
      this.$refs.deleteDialog.showDialog().then((confirmation) => {
        if (confirmation !== 'ok') return;
        this.isLoading = true;
        this.http
          .deleteAll({ids})
          .then(() => {
            this.$toast.deleteSuccess();
            return this.refresh();
          })
          .catch((error) => {
            if (getErrorStatus(error) === 422) {
              this.$toast.error({
                title: this.$t('general.error'),
                message: this.$t('wfo.last_hr_rule_cannot_be_deleted'),
              });
            }
          })
          .finally(() => {
            this.isLoading = false;
          });
      });
    },
    async refresh() {
      this.checkedItems = [];
      await this.execQuery();
      this.$emit('changed');
    },
  },
};
</script>
