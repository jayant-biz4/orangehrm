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
  <oxd-dialog class="orangehrm-dialog-modal wfo-root" @update:show="onCancel">
    <template v-if="result">
      <div class="orangehrm-modal-header">
        <oxd-text type="card-title">
          {{
            $t('wfo.schedule_saved_for', {
              saved: result.saved.length,
              total: total,
            })
          }}
        </oxd-text>
      </div>
      <oxd-divider />
      <div class="orangehrm-container wfo-rule-table-wrap wfo-set-result">
        <table class="wfo-rule-table">
          <thead>
            <tr>
              <th>{{ $t('general.id') }}</th>
              <th>{{ $t('general.employee_name') }}</th>
              <th>{{ $t('wfo.result') }}</th>
              <th>{{ $t('wfo.detail_column') }}</th>
            </tr>
          </thead>
          <tbody>
            <tr v-for="item in resultRows" :key="item.empNumber">
              <td>{{ item.employeeId ?? '' }}</td>
              <td>{{ item.name }}</td>
              <td>
                <span class="wfo-chip">{{ item.label }}</span>
              </td>
              <td>{{ item.detail }}</td>
            </tr>
          </tbody>
        </table>
      </div>
      <oxd-divider />
      <oxd-form-actions>
        <oxd-button
          v-if="result.skipped.length"
          class="wfo-set-skipped"
          type="button"
          display-type="ghost"
          :label="
            $t('wfo.set_schedule_for_skipped', {count: result.skipped.length})
          "
          @click="onSetSkipped"
        />
        <oxd-button
          class="wfo-set-done"
          type="button"
          display-type="secondary"
          :label="$t('wfo.done_button')"
          @click="onDone"
        />
      </oxd-form-actions>
    </template>
    <template v-else>
      <div class="orangehrm-modal-header">
        <oxd-text type="card-title">
          {{ $t('wfo.set_new_schedule_title', {count: rows.length}) }}
        </oxd-text>
      </div>
      <oxd-divider />
      <div class="orangehrm-container wfo-rule-table-wrap wfo-set-chosen">
        <table class="wfo-rule-table">
          <thead>
            <tr>
              <th>{{ $t('general.id') }}</th>
              <th>{{ $t('general.employee_name') }}</th>
              <th>{{ $t('wfo.policy') }}</th>
              <th>{{ $t('wfo.office_days_now') }}</th>
            </tr>
          </thead>
          <tbody>
            <tr v-for="item in rows" :key="item.empNumber">
              <td>{{ item.employeeId ?? '' }}</td>
              <td>{{ item.name }}</td>
              <td>{{ item.shown.policy?.name ?? '' }}</td>
              <td>
                {{ daysNow(item) }}
                <div v-if="nextSchedule(item)" class="wfo-next-change">
                  {{ nextSchedule(item) }}
                </div>
              </td>
            </tr>
          </tbody>
        </table>
      </div>
      <div class="wfo-set-field">
        <oxd-text tag="p" class="wfo-set-label">
          {{ $t('wfo.office_days') }}
        </oxd-text>
        <weekday-tiles v-model="form.weekdays" :disabled="isSaving" />
      </div>
      <div class="wfo-set-field wfo-effective">
        <date-input
          v-model="form.effectiveFrom"
          :label="$t('wfo.effective_from')"
          :rules="rules.effectiveFrom"
          :disabled="isSaving"
          required
        />
      </div>
      <div class="wfo-set-field wfo-remark">
        <oxd-input-field
          v-model="form.remark"
          type="textarea"
          :label="$t('wfo.remark')"
          :rules="rules.remark"
          :disabled="isSaving"
          required
        />
      </div>
      <div v-if="preview" class="wfo-skipped-box">
        <oxd-text tag="p" class="wfo-set-label">
          {{
            $t('wfo.preview_counts', {
              saved: preview.saved.length,
              skipped: preview.skipped.length,
            })
          }}
        </oxd-text>
        <oxd-text
          v-for="item in preview.skipped"
          :key="item.empNumber"
          tag="p"
          class="wfo-skipped-line"
        >
          {{ item.name }}: {{ item.reason }}
        </oxd-text>
      </div>
      <div class="wfo-note">
        <oxd-text tag="p">{{ $t('wfo.set_schedule_save_note') }}</oxd-text>
      </div>
      <oxd-divider />
      <oxd-form-actions>
        <oxd-button
          class="wfo-set-cancel"
          type="button"
          display-type="ghost"
          :label="$t('general.cancel')"
          :disabled="isSaving"
          @click="onCancel"
        />
        <oxd-button
          class="wfo-set-save"
          type="button"
          display-type="secondary"
          :label="$t('general.save')"
          :disabled="!canSave"
          @click="onSave"
        />
      </oxd-form-actions>
    </template>
  </oxd-dialog>
</template>

<script>
import {OxdDialog} from '@ohrm/oxd';
import {APIService} from '@/core/util/services/api.service';
import {
  required,
  shouldNotExceedCharLength,
} from '@/core/util/validation/rules';
import {
  nextScheduleText,
  officeDaysText,
} from '@/orangehrmWfoPlugin/util/scheduleView';
import useWfoError from '@/orangehrmWfoPlugin/util/useWfoError';
import {
  getErrorMessage,
  isMonday,
  WEEKDAYS,
  wfoToday,
} from '@/orangehrmWfoPlugin/util/wfo';
import {nextMonday} from '@/orangehrmWfoPlugin/util/weekDays';
import WeekdayTiles from '@/orangehrmWfoPlugin/components/WeekdayTiles';

// Wait for typing to stop before the check (dry run) runs
const PREVIEW_DELAY = 300;

/**
 * Set new schedule popup: office days, an effective Monday and a remark for the ticked employees. The form is
 * checked (dry run) as it is filled in and shows who would be skipped; Save saves the rest and the popup then shows
 * the result per employee. Closes with the empNumbers saved so far.
 */
export default {
  name: 'WfoSetScheduleDialog',
  components: {
    'oxd-dialog': OxdDialog,
    'weekday-tiles': WeekdayTiles,
  },
  props: {
    // Rows of /wfo/schedule-employees
    employees: {
      type: Array,
      required: true,
    },
  },
  emits: ['close'],

  setup() {
    const {showError} = useWfoError();
    const bulkHttp = new APIService(
      window.appGlobal.baseUrl,
      '/api/v2/wfo/schedules/bulk',
    );
    // 422 and 400 are shown here, with the server's message
    bulkHttp.setIgnorePath('/wfo/schedules/bulk');
    return {showError, bulkHttp};
  },

  data() {
    return {
      // Who the form is for: all that were ticked, then only the skipped ones
      rows: this.employees,
      form: {
        weekdays: [],
        effectiveFrom: nextMonday(wfoToday()),
        remark: '',
      },
      // The dry run of the current form: {saved, skipped} or null
      preview: null,
      // The save: {saved, skipped, days} of the latest round, or null while on the form
      result: null,
      // Everyone saved in earlier rounds of this popup
      savedBefore: [],
      isSaving: false,
      isChecking: false,
      previewTimer: null,
      previewToken: 0,
      rules: {
        effectiveFrom: [
          required,
          (value) =>
            !value || isMonday(value) || this.$t('wfo.date_must_be_a_monday'),
        ],
        remark: [required, shouldNotExceedCharLength(255)],
      },
    };
  },

  computed: {
    formValid() {
      return (
        this.form.weekdays.length > 0 &&
        this.form.remark.trim() !== '' &&
        !!this.form.effectiveFrom &&
        isMonday(this.form.effectiveFrom)
      );
    },
    canSave() {
      return (
        !this.isSaving &&
        !this.isChecking &&
        this.formValid &&
        !!this.preview &&
        this.preview.saved.length > 0
      );
    },
    // Of the latest round: saved employees, then the skipped ones
    resultRows() {
      const days = this.result.days.join(', ');
      const info = new Map(this.rows.map((item) => [item.empNumber, item]));
      const line = (item, label, detail) => ({
        empNumber: item.empNumber,
        employeeId: info.get(item.empNumber)?.employeeId,
        name: item.name,
        label,
        detail,
      });
      return [
        ...this.result.saved.map((item) =>
          line(item, this.$t('wfo.saved'), days),
        ),
        ...this.result.skipped.map((item) =>
          line(item, this.$t('wfo.skipped'), item.reason),
        ),
      ];
    },
    total() {
      return this.rows.length;
    },
  },

  watch: {
    form: {
      deep: true,
      handler() {
        this.preview = null;
        this.schedulePreview();
      },
    },
  },

  beforeUnmount() {
    clearTimeout(this.previewTimer);
  },

  methods: {
    daysNow(item) {
      return officeDaysText(item, this.$t) ?? this.$t('wfo.source_not_set');
    },
    nextSchedule(item) {
      return nextScheduleText(item, this.$t);
    },
    post(empNumbers, dryRun) {
      return this.bulkHttp
        .create({
          empNumbers,
          weekdays: this.form.weekdays,
          effectiveFrom: this.form.effectiveFrom,
          remark: this.form.remark.trim(),
          dryRun,
        })
        .then(({data}) => data.data);
    },
    schedulePreview() {
      clearTimeout(this.previewTimer);
      const token = ++this.previewToken;
      this.isChecking = false;
      if (!this.formValid || this.result) return;
      this.isChecking = true;
      this.previewTimer = setTimeout(() => {
        this.post(
          this.rows.map((item) => item.empNumber),
          true,
        )
          .then((preview) => {
            if (token === this.previewToken) this.preview = preview;
          })
          .catch((error) => {
            if (token === this.previewToken) {
              this.showError(getErrorMessage(error));
            }
          })
          .finally(() => {
            if (token === this.previewToken) this.isChecking = false;
          });
      }, PREVIEW_DELAY);
    },
    onSave() {
      // Copied now: the result must not depend on the preview or the form as they are when the save returns
      const checkedSkipped = [...this.preview.skipped];
      const days = WEEKDAYS.filter((day) => this.form.weekdays.includes(day));
      this.isSaving = true;
      return this.post(
        this.preview.saved.map((item) => item.empNumber),
        false,
      )
        .then((result) => {
          this.result = {
            saved: result.saved,
            // Skipped by the check, and by the save itself
            skipped: [...checkedSkipped, ...result.skipped],
            days,
          };
        })
        .catch((error) => {
          this.showError(getErrorMessage(error));
        })
        .finally(() => {
          this.isSaving = false;
        });
    },
    // Back to the form for the skipped ones; the days and remark stay
    onSetSkipped() {
      const skipped = new Set(
        this.result.skipped.map((item) => item.empNumber),
      );
      this.savedBefore = [
        ...this.savedBefore,
        ...this.result.saved.map((item) => item.empNumber),
      ];
      this.rows = this.rows.filter((item) => skipped.has(item.empNumber));
      this.result = null;
      this.preview = null;
      this.schedulePreview();
    },
    savedIds() {
      return [
        ...this.savedBefore,
        ...(this.result?.saved ?? []).map((item) => item.empNumber),
      ];
    },
    onDone() {
      this.$emit('close', this.savedIds());
    },
    // Esc, the overlay and Cancel do nothing while a save is in flight
    onCancel() {
      if (this.isSaving) return;
      this.$emit('close', this.savedIds());
    },
  },
};
</script>

<style src="../pages/wfo.scss" lang="scss" scoped></style>
<style lang="scss" scoped>
.wfo-set-field {
  margin: 1rem 0;
}
.wfo-set-label {
  font-weight: 700;
  margin-bottom: 0.5rem;
}
.wfo-skipped-box {
  padding: 0.75rem 1rem;
  border-radius: 10px;
  background-color: $oxd-background-pastel-white-color;
  border-left: 4px solid $oxd-primary-one-color;
}
.wfo-next-change {
  color: #c05a00;
  font-size: 0.8125rem;
  font-weight: 600;
}
</style>
