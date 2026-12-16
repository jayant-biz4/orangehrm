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
  <!-- Fork patch: no own punch in/out on phones (touch-only device with a small screen) -->
  <oxd-text
    v-if="isPhoneBlocked"
    tag="p"
    class="orangehrm-attendance-phone-blocked"
  >
    Punch in/out is not available on mobile phones. Please use a computer.
  </oxd-text>
  <oxd-form v-else ref="formRef" :loading="isLoading" @submit-valid="onSave">
    <!-- Fork patch (back-dated punch out) -->
    <oxd-text
      v-if="isBackDated"
      tag="p"
      role="status"
      class="orangehrm-attendance-open-punch-in"
    >
      {{
        $t('attendance.punch_in_still_open', {
          date: previousAttendanceRecordDate,
          time: previousAttendanceRecordTime,
        })
      }}
    </oxd-text>
    <oxd-form-row>
      <oxd-grid :cols="4" class="orangehrm-full-width-grid">
        <template v-if="attendanceRecord.previousRecord">
          <oxd-grid-item
            :class="
              !attendanceRecord.previousRecord.note ? '--span-column-2' : ''
            "
          >
            <oxd-input-group :label="$t('attendance.punched_in_time')">
              <oxd-text type="subtitle-2">
                {{ previousAttendanceRecordDate }} -
                {{ previousAttendanceRecordTime }}
                <oxd-text
                  tag="span"
                  class="orangehrm-attendance-punchedIn-timezone"
                >
                  {{ `(GMT ${previousRecordTimezone})` }}
                </oxd-text>
              </oxd-text>
            </oxd-input-group>
          </oxd-grid-item>

          <oxd-grid-item v-if="attendanceRecord.previousRecord.note">
            <oxd-input-group :label="$t('attendance.punched_in_note')">
              <oxd-text type="subtitle-2">
                {{ attendanceRecord.previousRecord.note }}
              </oxd-text>
            </oxd-input-group>
          </oxd-grid-item>
          <!-- Fork patch (attendance sources) -->
          <oxd-grid-item v-if="previousRecordSource">
            <oxd-input-group :label="$t('attendance.punched_in_source')">
              <oxd-text type="subtitle-2">
                {{ previousRecordSource }}
              </oxd-text>
            </oxd-input-group>
          </oxd-grid-item>
        </template>

        <!-- Date Selector -->
        <oxd-grid-item class="--offset-row-2">
          <date-input
            :key="attendanceRecord.time"
            v-model="attendanceRecord.date"
            :label="$t('general.date')"
            :rules="rules.date"
            :disabled="!canEditDateTime"
            required
          />
        </oxd-grid-item>

        <!-- Time  Selector -->
        <oxd-grid-item class="--offset-row-2">
          <oxd-input-field
            v-model="attendanceRecord.time"
            :label="$t('general.time')"
            :disabled="!canEditDateTime"
            :rules="rules.time"
            type="time"
            :placeholder="$t('attendance.hh_mm')"
            required
          />
        </oxd-grid-item>
      </oxd-grid>
    </oxd-form-row>

    <!-- select timezone -->

    <oxd-grid v-if="isTimezoneEditable" :cols="2">
      <oxd-grid-item>
        <timezone-dropdown v-model="attendanceRecord.timezone" required />
      </oxd-grid-item>
    </oxd-grid>

    <!-- Note input -->
    <oxd-form-row>
      <oxd-grid :cols="4" class="orangehrm-full-width-grid">
        <oxd-grid-item class="--span-column-2">
          <oxd-input-field
            v-model="attendanceRecord.note"
            :rules="rules.note"
            :label="$t('general.note')"
            :placeholder="$t('general.type_here')"
            type="textarea"
          />
        </oxd-grid-item>
      </oxd-grid>
    </oxd-form-row>
    <oxd-divider />
    <oxd-form-actions>
      <required-text />
      <submit-button
        :label="
          !attendanceRecordId ? $t('attendance.in') : $t('attendance.out')
        "
      />
    </oxd-form-actions>
  </oxd-form>
</template>

<script>
import {
  required,
  validDateFormat,
  shouldNotExceedCharLength,
} from '@/core/util/validation/rules';
import {
  parseTime,
  parseDate,
  formatTime,
  formatDate,
  guessTimezone,
  getStandardTimezone,
} from '@/core/util/helper/datefns';
import {promiseDebounce} from '@ohrm/oxd';
import useLocale from '@/core/util/composable/useLocale';
import {APIService} from '@ohrm/core/util/services/api.service';
import useDateFormat from '@/core/util/composable/useDateFormat';
import {reloadPage, navigate} from '@/core/util/helper/navigation';
import TimezoneDropdown from '@/orangehrmAttendancePlugin/components/TimezoneDropdown.vue';
import {sourceLabelKey} from '@/orangehrmAttendancePlugin/util/attendanceSource';

const attendanceRecordModal = {
  date: null,
  time: null,
  note: null,
  timezone: null,
  previousRecord: null,
};

export default {
  name: 'RecordAttendance',
  components: {
    'timezone-dropdown': TimezoneDropdown,
  },
  props: {
    isEditable: {
      type: Boolean,
      default: false,
    },
    isTimezoneEditable: {
      type: Boolean,
      default: false,
    },
    attendanceRecordId: {
      type: Number,
      default: null,
    },
    employeeId: {
      type: Number,
      default: null,
    },
    date: {
      type: String,
      default: null,
    },
  },
  setup(props) {
    const apiPath = props.employeeId
      ? `/api/v2/attendance/employees/${props.employeeId}/records`
      : '/api/v2/attendance/records';
    const http = new APIService(window.appGlobal.baseUrl, apiPath);
    const {jsDateFormat, userDateFormat, timeFormat, jsTimeFormat} =
      useDateFormat();
    const {locale} = useLocale();
    return {
      http,
      locale,
      timeFormat,
      jsTimeFormat,
      jsDateFormat,
      userDateFormat,
    };
  },
  data() {
    return {
      isLoading: false,
      attendanceRecord: {...attendanceRecordModal},
      rules: {
        date: [
          required,
          validDateFormat(this.userDateFormat),
          this.validateBackDatedPunchOut,
          promiseDebounce(this.validateDate, 500),
        ],
        time: [
          required,
          this.validateBackDatedPunchOut,
          promiseDebounce(this.validateDate, 500),
        ],
        note: [shouldNotExceedCharLength(250)],
      },
      previousRecordTimezone: null,
      previousRecordSource: null,
      // Fork patch (back-dated punch out): today in the browser's timezone, by the server clock
      today: null,
      clockOffset: 0,
      // Fork patch: decided once on load. Uses the physical screen and input type, which a
      // phone browser's "Desktop site" mode does not change (it only widens the layout viewport).
      isPhoneBlocked:
        !this.employeeId &&
        !window.matchMedia('(any-pointer: fine)').matches &&
        Math.min(window.screen.width, window.screen.height) < 768,
    };
  },
  computed: {
    // Fork patch: date/time shown follows the server clock (punch now, time not editable)
    followsClock() {
      return !this.date && !this.canEditDateTime;
    },
    // Fork patch (back-dated punch out): own punch out of a punch in left open on an earlier day. The punch in's
    // date is where it was punched in, today is where the punch out is sent from (the browser).
    isBackDated() {
      const previous = this.attendanceRecord.previousRecord;
      if (this.employeeId || !this.attendanceRecordId || !previous) {
        return false;
      }
      return !!this.today && previous.userDate < this.today;
    },
    canEditDateTime() {
      return this.isEditable || this.isBackDated;
    },
    previousAttendanceRecordDate() {
      if (!this.attendanceRecord?.previousRecord) return null;
      return formatDate(
        parseDate(this.attendanceRecord.previousRecord.userDate),
        this.jsDateFormat,
        {locale: this.locale},
      );
    },
    previousAttendanceRecordTime() {
      if (!this.attendanceRecord?.previousRecord) return null;
      return formatTime(
        parseTime(
          this.attendanceRecord.previousRecord.userTime,
          this.timeFormat,
        ),
        this.jsTimeFormat,
      );
    },
  },
  watch: {
    // Fork patch (back-dated punch out): the rule on each field reads the other one
    'attendanceRecord.date'() {
      this.revalidateField(this.$t('general.time'), this.attendanceRecord.time);
    },
    'attendanceRecord.time'() {
      this.revalidateField(this.$t('general.date'), this.attendanceRecord.date);
    },
  },
  beforeMount() {
    if (this.isPhoneBlocked) return;
    this.isLoading = true;
    // set default timezone
    if (this.isTimezoneEditable) {
      const tz = guessTimezone();
      this.attendanceRecord.timezone = {
        id: tz.name,
        label: tz.label,
        _name: tz.name,
        _offset: tz.offset,
      };
    }

    // fetch and set attendance record on initial load
    // Fork patch: no per-minute polling of the server time (it also re-ran the overlap check);
    // the time is refreshed when the tab is shown again and just before saving instead
    // Fork patch (back-dated punch out): date and time are filled in once the open punch in is known. Changing the
    // time to empty after showing the clock's would run the enabled field's Required rule on load.
    let currentDate = null;
    this.setCurrentDateTime(false)
      .then((now) => {
        currentDate = now;
        let url = '/api/v2/attendance/records/latest';
        if (this.employeeId) {
          url = `/api/v2/attendance/records/latest?empNumber=${this.employeeId}`;
        }
        return this.attendanceRecordId
          ? this.http.request({method: 'GET', url})
          : null;
      })

      .then((response) => {
        if (response) {
          const {data, meta} = response.data;
          this.attendanceRecord.previousRecord = data.punchIn;
          // Fork patch (attendance sources)
          const sourceKey = sourceLabelKey(meta?.sources?.punchIn);
          this.previousRecordSource = sourceKey ? this.$t(sourceKey) : null;
        }
        if (this.isBackDated) {
          this.attendanceRecord.date =
            this.attendanceRecord.previousRecord.userDate;
        } else {
          this.setDateTime(currentDate);
        }
      })
      .then(() => {
        this.previousRecordTimezone = getStandardTimezone(
          this.attendanceRecord.previousRecord?.offset,
        );
      })
      .finally(() => {
        this.isLoading = false;
      });
  },
  mounted() {
    if (this.followsClock && !this.isPhoneBlocked) {
      document.addEventListener('visibilitychange', this.onVisibilityChange);
    }
  },
  beforeUnmount() {
    document.removeEventListener('visibilitychange', this.onVisibilityChange);
  },
  methods: {
    onVisibilityChange() {
      // Fork patch (back-dated punch out): keep an entered time
      if (document.visibilityState === 'visible' && this.followsClock) {
        this.setCurrentDateTime();
      }
    },
    onSave() {
      this.isLoading = true;

      const timezone = guessTimezone();

      // The server rejects a time more than 3 minutes off when it is not editable
      (this.followsClock ? this.setCurrentDateTime() : Promise.resolve())
        .then(() =>
          this.http.request({
            method: this.attendanceRecordId ? 'PUT' : 'POST',
            data: {
              date: this.attendanceRecord.date,
              time: this.attendanceRecord.time,
              note: this.attendanceRecord.note,
              timezoneOffset:
                this.attendanceRecord.timezone?._offset ?? timezone.offset,
              timezoneName: this.attendanceRecord.timezone?.id ?? timezone.name,
            },
          }),
        )
        .then(() => {
          return this.$toast.saveSuccess();
        })
        .then(() => {
          this.employeeId
            ? navigate('/attendance/viewAttendanceRecord', undefined, {
                employeeId: this.employeeId,
                date: this.date,
              })
            : reloadPage();
        });
    },
    // Fork patch (back-dated punch out): `assign` false only reads the server clock
    setCurrentDateTime(assign = true) {
      return new Promise((resolve, reject) => {
        this.http
          .request({method: 'GET', url: '/api/v2/attendance/current-datetime'})
          .then((res) => {
            const {utcDate, utcTime} = res.data.data;
            const currentDate = parseDate(
              `${utcDate} ${utcTime} +00:00`,
              'yyyy-MM-dd HH:mm xxx',
            );
            this.today = formatDate(currentDate, 'yyyy-MM-dd');
            this.clockOffset = currentDate.getTime() - Date.now();
            if (assign) this.setDateTime(currentDate);
            resolve(currentDate);
          })
          .catch((error) => reject(error));
      });
    },
    setDateTime(currentDate) {
      this.attendanceRecord.date =
        this.date ?? formatDate(currentDate, 'yyyy-MM-dd');
      this.attendanceRecord.time = formatDate(currentDate, 'HH:mm');
    },
    // Fork patch (back-dated punch out): after the open punch in, not in the future. Compared as instants: the
    // punch in by its UTC time, the punch out in the browser's timezone, which is the one it is sent with.
    validateBackDatedPunchOut() {
      const {date, time, previousRecord} = this.attendanceRecord;
      if (!this.isBackDated || !date || !time) {
        return true;
      }
      const punchOut = parseDate(`${date} ${time}`, 'yyyy-MM-dd HH:mm');
      if (punchOut === null) {
        return true;
      }
      const punchIn = parseDate(
        `${previousRecord.utcDate} ${previousRecord.utcTime} +00:00`,
        'yyyy-MM-dd HH:mm xxx',
      );
      if (punchOut <= punchIn) {
        return this.$t(
          'time.punch_out_time_should_be_later_than_punch_in_time',
        );
      }
      if (punchOut.getTime() > Date.now() + this.clockOffset) {
        return this.$t('attendance.punch_out_cannot_be_in_the_future');
      }
      return true;
    },
    // Fork patch (back-dated punch out): re-runs a filled field's rules, so a stale error clears. After the next tick:
    // the date input is re-created when the time changes.
    revalidateField(label, value) {
      if (!this.isBackDated || !value) return;
      this.$nextTick(() => {
        const form = this.$refs.formRef;
        const field = form?.fieldset.find((item) => item.label === label);
        if (!field) return;
        field.validate().then((result) => {
          form.errorbag = [
            ...form.errorbag.filter((item) => item.cid !== result.cid),
            ...(result.errors.length > 0 ? [result] : []),
          ];
        });
      });
    },
    validateDate() {
      if (!this.attendanceRecord.date || !this.attendanceRecord.time) {
        return true;
      }
      if (parseDate(this.attendanceRecord.date) === null) {
        return true;
      }
      const tzOffset = (new Date().getTimezoneOffset() / 60) * -1;
      return new Promise((resolve) => {
        this.http
          .request({
            method: 'GET',
            url: `/api/v2/attendance/${
              this.attendanceRecordId ? 'punch-out' : 'punch-in'
            }/overlaps`,
            params: {
              date: this.attendanceRecord.date,
              time: this.attendanceRecord.time,
              timezoneOffset:
                this.attendanceRecord.timezone?._offset ?? tzOffset,
              empNumber: this.employeeId,
            },
            // Prevent triggering response interceptor on 400
            validateStatus: (status) => {
              return (status >= 200 && status < 300) || status == 400;
            },
          })
          .then((res) => {
            const {data, error} = res.data;
            if (error) {
              return resolve(error.message);
            }
            return data.valid === true
              ? resolve(true)
              : resolve(this.$t('attendance.overlapping_records_found'));
          });
      });
    },
  },
};
</script>

<style src="./record-attendance.scss" lang="scss" scoped></style>
