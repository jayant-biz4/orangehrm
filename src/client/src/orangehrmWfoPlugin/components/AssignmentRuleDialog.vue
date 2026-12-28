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
  <oxd-dialog class="orangehrm-dialog-modal wfo-root" @update:show="onClose">
    <div class="orangehrm-modal-header">
      <oxd-text type="card-title">
        {{
          rule ? $t('wfo.edit_rule_n', {n: rule.sortOrder}) : $t('wfo.add_rule')
        }}
      </oxd-text>
    </div>
    <oxd-divider />
    <oxd-form :loading="isSaving" @submit-valid="onSave">
      <oxd-form-row class="wfo-rule-match-by">
        <div class="wfo-rule-job-title-head">
          <oxd-text tag="p" class="oxd-input-field-label">
            {{ $t('wfo.match_by') }}
          </oxd-text>
          <div class="wfo-segmented" role="group">
            <oxd-button
              v-for="option in matchByOptions"
              :key="option.id"
              type="button"
              :display-type="form.matchBy === option.id ? 'secondary' : 'ghost'"
              :label="option.label"
              @click="setMatchBy(option.id)"
            />
          </div>
        </div>
      </oxd-form-row>
      <oxd-form-row v-if="form.matchBy === 'NAMED'" class="wfo-rule-named">
        <wfo-employee-autocomplete
          v-model="form.employees"
          :label="$t('wfo.match_named')"
          :multiple="true"
          :rules="rules.required"
          required
        />
        <oxd-text tag="p" class="wfo-hint">
          {{ $t('wfo.named_rule_hint') }}
        </oxd-text>
      </oxd-form-row>
      <template v-else>
        <oxd-form-row>
          <oxd-input-field
            v-model="form.subunits"
            type="multiselect"
            :label="$t('admin.sub_units')"
            :options="lookups.subunits"
          />
          <oxd-input-field
            v-model="form.includeChildren"
            class="wfo-rule-include-children"
            type="checkbox"
            :true-value="true"
            :false-value="false"
            :option-label="$t('wfo.include_sub_units')"
          />
        </oxd-form-row>
        <oxd-form-row class="wfo-rule-job-title-box">
          <div class="wfo-rule-job-title-head">
            <oxd-text tag="p" class="oxd-input-field-label">
              {{ $t('admin.job_titles') }}
            </oxd-text>
            <div class="wfo-segmented" role="group">
              <oxd-button
                v-for="mode in jobTitleModes"
                :key="mode.id"
                type="button"
                :display-type="
                  form.jobTitleMode === mode.id ? 'secondary' : 'ghost'
                "
                :label="mode.label"
                @click="setJobTitleMode(mode.id)"
              />
            </div>
          </div>
          <div v-if="form.jobTitleMode !== 'ANY'" class="wfo-rule-job-titles">
            <oxd-input-field
              v-model="jobTitleSearch"
              class="wfo-rule-job-title-search"
              :placeholder="$t('wfo.search_job_titles')"
            />
            <oxd-input-field
              v-model="form.jobTitles"
              type="multiselect"
              :options="jobTitleChoices"
              :rules="rules.required"
              required
            />
            <oxd-text
              v-if="form.jobTitleMode === 'EXCEPT'"
              tag="p"
              class="wfo-hint"
            >
              {{ $t('wfo.new_job_titles_are_covered') }}
            </oxd-text>
          </div>
        </oxd-form-row>
        <oxd-form-row>
          <oxd-input-field
            v-model="form.locations"
            type="multiselect"
            :label="$t('admin.locations')"
            :options="lookups.locations"
          />
        </oxd-form-row>
      </template>
      <oxd-form-row>
        <oxd-input-field
          v-model="form.policy"
          type="select"
          :label="$t('wfo.policy')"
          :options="policySelectOptions"
          :rules="rules.required"
          required
        />
      </oxd-form-row>
      <div class="wfo-note">
        <oxd-text v-if="rule" tag="p">
          <b>{{ $t('wfo.rule_matches_count', {count: rule.matches}) }}</b>
        </oxd-text>
        <oxd-text tag="p">{{ $t('wfo.rule_save_note') }}</oxd-text>
      </div>
      <oxd-divider />
      <oxd-form-actions>
        <required-text />
        <oxd-button
          type="button"
          display-type="ghost"
          :label="$t('general.cancel')"
          @click="onClose"
        />
        <submit-button />
      </oxd-form-actions>
    </oxd-form>
  </oxd-dialog>
</template>

<script>
import {OxdDialog} from '@ohrm/oxd';
import {APIService} from '@/core/util/services/api.service';
import {required} from '@/core/util/validation/rules';
import useWfoError from '@/orangehrmWfoPlugin/util/useWfoError';
import {EXEMPT, withExempt} from '@/orangehrmWfoPlugin/util/wfo';
import WfoEmployeeAutocomplete from '@/orangehrmWfoPlugin/components/WfoEmployeeAutocomplete';

/**
 * Add or edit one assignment rule. It matches on organisation criteria (an empty list means any; job titles are
 * any, only these, or all except these) or names employees; never both. Rules match current employees whatever
 * their employment status.
 */
export default {
  name: 'WfoAssignmentRuleDialog',
  components: {
    'oxd-dialog': OxdDialog,
    'wfo-employee-autocomplete': WfoEmployeeAutocomplete,
  },
  props: {
    // The rule as the API gives it; null to add one
    rule: {
      type: Object,
      default: null,
    },
    // {subunits, jobTitles, locations} select options. Sub-units are in tree order with
    // their level; each job title has the subunitIds it is used in (none: every sub-unit)
    lookups: {
      type: Object,
      required: true,
    },
    // {id, label} of the active policies
    policyOptions: {
      type: Array,
      default: () => [],
    },
  },
  emits: ['close', 'saved'],

  setup() {
    const http = new APIService(
      window.appGlobal.baseUrl,
      '/api/v2/wfo/assignment-rules',
    );
    // 422 is explained here (the API names only the invalid parameter)
    http.setIgnorePath('/wfo/assignment-rules');
    const {handleError} = useWfoError();
    return {http, handleError};
  },

  data() {
    const rule = this.rule;
    // An id with no option (such as a deleted job title) is kept, so saving does not drop it
    const pick = (options, ids) =>
      (ids ?? []).map(
        (id) =>
          options.find((option) => option.id === id) ?? {id, label: `#${id}`},
      );
    return {
      isSaving: false,
      // Narrows the job title options; plain text, not a pattern
      jobTitleSearch: '',
      form: {
        matchBy: rule?.empNumbers ? 'NAMED' : 'ORGANISATION',
        // {id: empNumber, label}; a past employee keeps their chip, marked
        employees: (rule?.employees ?? []).map((employee) => ({
          id: employee.empNumber,
          label: employee.isPastEmployee
            ? `${employee.name} ${this.$t('general.past_employee')}`
            : employee.name,
        })),
        subunits: pick(this.lookups.subunits, rule?.subunitIds),
        includeChildren: rule ? rule.includeChildren : true,
        jobTitleMode: rule ? rule.jobTitleMode : 'ANY',
        jobTitles: pick(this.lookups.jobTitles, rule?.jobTitleIds),
        locations: pick(this.lookups.locations, rule?.locationIds),
        policy: !rule
          ? null
          : rule.policy
          ? {id: rule.policy.id, label: rule.policy.name}
          : {id: EXEMPT, label: this.$t('wfo.exempt')},
      },
      rules: {required: [required]},
      matchByOptions: [
        {id: 'ORGANISATION', label: this.$t('wfo.match_organisation')},
        {id: 'NAMED', label: this.$t('wfo.match_named')},
      ],
      jobTitleModes: [
        {id: 'ANY', label: this.$t('wfo.any')},
        {id: 'ONLY', label: this.$t('wfo.only_these')},
        {id: 'EXCEPT', label: this.$t('wfo.all_except_these')},
      ],
    };
  },

  computed: {
    // The job titles used in any chosen sub-unit (and those under it when included), and those used
    // everywhere; all of them while no sub-unit is chosen. The rule's own job titles stay listed.
    jobTitleOptions() {
      const chosen = this.subunitIdsInScope();
      if (chosen.size === 0) return this.lookups.jobTitles;
      const own = this.rule?.jobTitleIds ?? [];
      return this.lookups.jobTitles.filter(
        (option) =>
          own.includes(option.id) ||
          !option.subunitIds?.length ||
          option.subunitIds.some((id) => chosen.has(id)),
      );
    },
    // The listed job titles whose name contains the search text; the chosen ones always stay, so
    // their chips do
    jobTitleChoices() {
      const term = this.jobTitleSearch.trim().toLowerCase();
      if (term === '') return this.jobTitleOptions;
      const chosen = new Set(this.form.jobTitles.map((option) => option.id));
      return this.jobTitleOptions.filter(
        (option) =>
          chosen.has(option.id) || option.label.toLowerCase().includes(term),
      );
    },
    // Exempt, the active policies, and an inactive policy the rule already has (it may stay)
    policySelectOptions() {
      const options = withExempt(this.policyOptions, this.$t('wfo.exempt'));
      const current = this.rule?.policy;
      if (current && !options.some((option) => option.id === current.id)) {
        options.push({id: current.id, label: current.name});
      }
      return options;
    },
  },

  methods: {
    // The chosen sub-units, with the ones under them when they are included
    subunitIdsInScope() {
      const chosen = new Set(this.form.subunits.map((option) => option.id));
      if (!this.form.includeChildren) return chosen;
      // In tree order, a sub-unit's descendants are the entries after it with a deeper level
      const inScope = new Set(chosen);
      let parentLevel = null;
      for (const option of this.lookups.subunits) {
        if (parentLevel !== null && option.level > parentLevel) {
          inScope.add(option.id);
        } else {
          parentLevel = chosen.has(option.id) ? option.level : null;
        }
      }
      return inScope;
    },
    setMatchBy(matchBy) {
      this.form.matchBy = matchBy;
    },
    setJobTitleMode(mode) {
      this.form.jobTitleMode = mode;
    },
    onSave() {
      const ids = (items) => items.map((item) => item.id);
      const policyId = this.form.policy.id;
      // A named rule sends no organisation criteria; an organisation rule sends no names
      const named = this.form.matchBy === 'NAMED';
      const data = named
        ? {
            policyId: policyId === EXEMPT ? null : policyId,
            subunitIds: [],
            includeChildren: true,
            jobTitleMode: 'ANY',
            jobTitleIds: [],
            locationIds: [],
            empNumbers: ids(this.form.employees),
          }
        : {
            policyId: policyId === EXEMPT ? null : policyId,
            subunitIds: ids(this.form.subunits),
            includeChildren: this.form.includeChildren,
            jobTitleMode: this.form.jobTitleMode,
            jobTitleIds:
              this.form.jobTitleMode === 'ANY' ? [] : ids(this.form.jobTitles),
            locationIds: ids(this.form.locations),
            empNumbers: null,
          };
      this.isSaving = true;
      const request = this.rule
        ? this.http.update(this.rule.id, data)
        : this.http.create(data);
      request
        .then(() => {
          this.$toast.saveSuccess();
          this.$emit('saved');
        })
        .catch((error) => {
          this.handleError(error, {
            policyId: this.$t('wfo.policy_must_be_active'),
            jobTitleIds: this.$t('wfo.choose_job_titles'),
            empNumbers: this.$t('wfo.choose_named_employees'),
          });
        })
        .finally(() => {
          this.isSaving = false;
        });
    },
    onClose() {
      this.$emit('close');
    },
  },
};
</script>

<style src="../pages/wfo.scss" lang="scss" scoped></style>
