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
  <div class="orangehrm-card-container">
    <div class="orangehrm-header-container">
      <oxd-text tag="h6" class="orangehrm-main-title">
        {{ $t('wfo.assignment_rules') }}
      </oxd-text>
      <oxd-button
        :label="$t('wfo.add_rule')"
        icon-name="plus"
        display-type="secondary"
        @click="onClickAdd"
      />
    </div>
    <oxd-text tag="p" class="wfo-hint">
      {{ $t('wfo.assignment_rules_hint') }}
    </oxd-text>
    <oxd-divider />
    <oxd-form :loading="isLoading">
      <div class="wfo-rule-table-wrap">
        <table class="wfo-rule-table">
          <thead>
            <tr>
              <th scope="col">#</th>
              <th scope="col">{{ $t('general.sub_unit') }}</th>
              <th scope="col">{{ $t('admin.job_titles') }}</th>
              <th scope="col">{{ $t('general.location') }}</th>
              <th scope="col">{{ $t('wfo.policy') }}</th>
              <th scope="col">{{ $t('wfo.matches') }}</th>
              <th scope="col">{{ $t('general.actions') }}</th>
            </tr>
          </thead>
          <tbody>
            <tr
              v-for="(row, index) in rows"
              :key="row.id"
              draggable="true"
              :class="{'--dragging': dragIndex === index}"
              @dragstart="onDragStart(index)"
              @dragover.prevent
              @drop.prevent="onDrop(index)"
              @dragend="dragIndex = null"
            >
              <td class="wfo-rule-number">
                <i
                  class="oxd-icon bi-grip-vertical wfo-rule-handle"
                  aria-hidden="true"
                ></i>
                {{ row.number }}
              </td>
              <td>{{ row.subunit }}</td>
              <td>{{ row.jobTitles }}</td>
              <td>{{ row.location }}</td>
              <td>
                <span class="wfo-chip">{{ row.policy }}</span>
              </td>
              <td>{{ row.matches }}</td>
              <td class="wfo-rule-actions">
                <oxd-icon-button
                  v-if="index > 0"
                  name="arrow-up"
                  :title="$t('wfo.move_up')"
                  @click="moveUp(index)"
                />
                <oxd-icon-button
                  v-if="index < rows.length - 1"
                  name="arrow-down"
                  :title="$t('wfo.move_down')"
                  @click="moveDown(index)"
                />
                <oxd-icon-button
                  name="pencil-fill"
                  @click="onClickEdit(index)"
                />
                <oxd-icon-button name="trash" @click="onClickDelete(row)" />
              </td>
            </tr>
            <tr class="wfo-rule-everyone-else">
              <td>—</td>
              <td>
                <b>{{ $t('wfo.everyone_else') }}</b>
              </td>
              <td class="wfo-rule-muted">
                {{ $t('wfo.fallback_always_last') }}
              </td>
              <td></td>
              <td>
                <span class="wfo-chip">{{ defaultLabel }}</span>
              </td>
              <td></td>
              <td class="wfo-rule-actions">
                <oxd-icon-button
                  name="pencil-fill"
                  @click="$emit('edit-default')"
                />
              </td>
            </tr>
          </tbody>
        </table>
      </div>
    </oxd-form>
    <!-- The "Everyone else" editor -->
    <slot></slot>
    <assignment-rule-dialog
      v-if="dialog"
      :rule="dialog.rule"
      :lookups="lookupOptions"
      :policy-options="policyOptions"
      @close="dialog = null"
      @saved="onSaved"
    />
    <delete-confirmation ref="deleteDialog"></delete-confirmation>
  </div>
</template>

<script>
import DeleteConfirmationDialog from '@/core/components/dialogs/DeleteConfirmationDialog';
import {APIService} from '@/core/util/services/api.service';
import AssignmentRuleDialog from '@/orangehrmWfoPlugin/components/AssignmentRuleDialog';
import {loadWfoLookups} from '@/orangehrmWfoPlugin/util/lookups';
import useWfoError from '@/orangehrmWfoPlugin/util/useWfoError';

const RULES_PATH = '/api/v2/wfo/assignment-rules';

/**
 * The assignment rules in order (first match wins), then the fixed "Everyone else" row of the default
 * policy, which the page edits
 */
export default {
  name: 'WfoAssignmentRuleList',
  components: {
    'assignment-rule-dialog': AssignmentRuleDialog,
    'delete-confirmation': DeleteConfirmationDialog,
  },
  props: {
    // {id, label} of the active policies
    policyOptions: {
      type: Array,
      default: () => [],
    },
    // The default policy's name, Exempt or None
    defaultLabel: {
      type: String,
      required: true,
    },
  },
  emits: ['edit-default'],

  setup() {
    const http = new APIService(window.appGlobal.baseUrl, RULES_PATH);
    const orderHttp = new APIService(
      window.appGlobal.baseUrl,
      `${RULES_PATH}/order`,
    );
    const {handleError} = useWfoError();
    return {http, orderHttp, handleError};
  },

  data() {
    return {
      isLoading: false,
      // As the API gives them, in order
      rules: [],
      // id => name, by kind
      names: {subunits: {}, jobTitles: {}, locations: {}},
      lookupOptions: {
        subunits: [],
        jobTitles: [],
        employmentStatuses: [],
        locations: [],
      },
      // {rule} while the dialog is open; rule is null to add
      dialog: null,
      dragIndex: null,
    };
  },

  computed: {
    rows() {
      return this.rules.map((rule) => ({
        id: rule.id,
        number: rule.sortOrder,
        subunit: this.describeSubunits(rule),
        jobTitles: this.describeJobTitles(rule),
        location: this.describeList(rule.locationIds, this.names.locations),
        policy: rule.policy ? rule.policy.name : this.$t('wfo.exempt'),
        matches: rule.matches,
      }));
    },
  },

  created() {
    this.loadRules();
    loadWfoLookups().then((lookups) => {
      const byId = (items) =>
        Object.fromEntries(items.map((item) => [item.id, item.name]));
      const options = (items) =>
        items.map((item) => ({id: item.id, label: item.name}));
      this.names = {
        subunits: byId(lookups.subunits),
        jobTitles: byId(lookups.jobTitles),
        locations: byId(lookups.locations),
      };
      this.lookupOptions = {
        subunits: lookups.subunits.map((item) => ({
          id: item.id,
          label: item.name,
          _indent: item.level + 1,
        })),
        jobTitles: options(lookups.jobTitles),
        employmentStatuses: options(lookups.employmentStatuses),
        locations: options(lookups.locations),
      };
    });
  },

  methods: {
    loadRules() {
      this.isLoading = true;
      return this.http
        .getAll()
        .then(({data}) => {
          this.rules = data.data;
        })
        .finally(() => {
          this.isLoading = false;
        });
    },
    describeList(ids, names) {
      if (!ids.length) return this.$t('wfo.any');
      return ids.map((id) => names[id] ?? `#${id}`).join(', ');
    },
    describeSubunits(rule) {
      const subunits = this.describeList(rule.subunitIds, this.names.subunits);
      return rule.subunitIds.length && rule.includeChildren
        ? `${subunits} ${this.$t('wfo.plus_sub_units')}`
        : subunits;
    },
    describeJobTitles(rule) {
      if (rule.jobTitleMode === 'ANY') return this.$t('wfo.any');
      const label =
        rule.jobTitleMode === 'ONLY'
          ? this.$t('wfo.only_these')
          : this.$t('wfo.all_except_these');
      return `${label}: ${this.describeList(
        rule.jobTitleIds,
        this.names.jobTitles,
      )}`;
    },
    moveUp(index) {
      if (index > 0) this.move(index, index - 1);
    },
    moveDown(index) {
      if (index < this.rules.length - 1) this.move(index, index + 1);
    },
    onDragStart(index) {
      this.dragIndex = index;
    },
    onDrop(index) {
      const from = this.dragIndex;
      this.dragIndex = null;
      if (from !== null && from !== index) this.move(from, index);
    },
    move(from, to) {
      const ids = this.rules.map((rule) => rule.id);
      const [id] = ids.splice(from, 1);
      ids.splice(to, 0, id);
      return this.reorder(ids);
    },
    reorder(ids) {
      this.isLoading = true;
      return this.orderHttp
        .request({method: 'PUT', data: {ids}})
        .then(({data}) => {
          this.rules = data.data;
        })
        .catch((error) => {
          this.handleError(error);
          return this.loadRules();
        })
        .finally(() => {
          this.isLoading = false;
        });
    },
    onClickAdd() {
      this.dialog = {rule: null};
    },
    onClickEdit(index) {
      this.dialog = {rule: this.rules[index]};
    },
    onSaved() {
      this.dialog = null;
      this.loadRules();
    },
    onClickDelete(row) {
      this.$refs.deleteDialog.showDialog().then((confirmation) => {
        if (confirmation !== 'ok') return;
        this.isLoading = true;
        this.http
          .deleteAll({ids: [row.id]})
          .then(() => {
            this.$toast.deleteSuccess();
            // Renumbered, so "Rule n" in Apply rules matches the # shown here
            const ids = this.rules
              .map((rule) => rule.id)
              .filter((id) => id !== row.id);
            if (ids.length) return this.reorder(ids);
            this.rules = [];
          })
          .catch((error) => {
            this.handleError(error);
            return this.loadRules();
          })
          .finally(() => {
            this.isLoading = false;
          });
      });
    },
  },
};
</script>

<style src="../pages/wfo.scss" lang="scss" scoped></style>
