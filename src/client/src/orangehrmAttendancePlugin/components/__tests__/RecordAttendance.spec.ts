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

// Fork patch (back-dated punch out): punch out of a punch in left open on an earlier day
/* eslint-disable vue/one-component-per-file, vue/require-prop-types */

import {defineComponent, h} from 'vue';
import {mount, flushPromises} from '@vue/test-utils';
import {format, subDays, addHours} from 'date-fns';

const mockRequest = jest.fn();

jest.mock('@ohrm/oxd', () => ({promiseDebounce: () => () => true}), {
  virtual: true,
});
jest.mock(
  '@ohrm/core/util/services/api.service',
  () => ({
    APIService: class {
      request(...args: unknown[]) {
        return mockRequest(...args);
      }
    },
  }),
  {virtual: true},
);
jest.mock('@/core/util/validation/rules', () => ({
  required: (value: unknown) => !!value || 'general.required',
  validDateFormat: () => () => true,
  shouldNotExceedCharLength: () => () => true,
}));
jest.mock('@/core/util/composable/useLocale', () => () => ({locale: null}));
jest.mock('@/core/util/composable/useDateFormat', () => () => ({
  jsDateFormat: 'yyyy-MM-dd',
  userDateFormat: 'yyyy-mm-dd',
  timeFormat: 'HH:mm',
  jsTimeFormat: 'HH:mm',
}));
jest.mock('@/core/util/helper/navigation', () => ({
  reloadPage: jest.fn(),
  navigate: jest.fn(),
}));
jest.mock(
  '@/orangehrmAttendancePlugin/components/TimezoneDropdown.vue',
  () => ({
    render: () => null,
  }),
);

// eslint-disable-next-line @typescript-eslint/no-var-requires
const RecordAttendance = require('../RecordAttendance.vue').default;

const container = defineComponent({
  render() {
    return h('div', this.$slots.default?.());
  },
});
// Mirrors the oxd form state the page reaches through its ref
const FormStub = defineComponent({
  data: () => ({fieldset: [] as unknown[], errorbag: [] as unknown[]}),
  render() {
    return h('form', this.$slots.default?.());
  },
});
// Like an oxd field: runs its rules when its value changes (not while disabled) and on submit
const field = (name: string) =>
  defineComponent({
    name,
    props: ['modelValue', 'disabled', 'rules', 'label'],
    data: () => ({error: null as unknown}),
    watch: {
      modelValue() {
        this.check();
      },
    },
    methods: {
      check() {
        this.error = null;
        if (this.disabled) return;
        for (const rule of this.rules as ((value: unknown) => unknown)[]) {
          const result = rule(this.modelValue);
          if (result !== true) {
            this.error = result;
            return;
          }
        }
      },
    },
    render: () => h('input'),
  });
const DateInput = field('DateInput');
const InputField = field('InputField');

const ymd = (date: Date) => format(date, 'yyyy-MM-dd');
const hm = (date: Date) => format(date, 'HH:mm');
const utc = (date: Date) => date.toISOString().slice(0, 16).split('T');

// A punch in at 09:00 browser time, `daysAgo` days before today
const punchIn = (daysAgo: number) => {
  const local = new Date();
  local.setHours(9, 0, 0, 0);
  const at = subDays(local, daysAgo);
  const [utcDate, utcTime] = utc(at);
  return {
    utcDate,
    utcTime,
    userDate: ymd(at),
    userTime: '09:00',
    offset: (at.getTimezoneOffset() / 60) * -1,
    note: null,
  };
};

const mountPage = async (previous: object, isEditable = false) => {
  mockRequest.mockImplementation(({url}: {url: string}) => {
    if (url === '/api/v2/attendance/current-datetime') {
      const [utcDate, utcTime] = utc(new Date());
      return Promise.resolve({data: {data: {utcDate, utcTime}}});
    }
    return Promise.resolve({
      data: {data: {punchIn: previous}, meta: {sources: {punchIn: 'web'}}},
    });
  });
  const wrapper = mount(RecordAttendance, {
    props: {attendanceRecordId: 5, isEditable},
    global: {
      mocks: {
        $t: (key: string, params?: object) =>
          params ? `${key} ${JSON.stringify(params)}` : key,
      },
      components: {
        'oxd-form': FormStub,
        'oxd-form-row': container,
        'oxd-grid': container,
        'oxd-grid-item': container,
        'oxd-input-group': container,
        'oxd-text': container,
        'oxd-divider': container,
        'oxd-form-actions': container,
        'required-text': container,
        'submit-button': container,
        'date-input': DateInput,
        'oxd-input-field': InputField,
      },
    },
  });
  await flushPromises();
  return wrapper;
};

// Runs the field's rules, returns the first message (true when all pass)
const validate = (wrapper: ReturnType<typeof mount>, ruleName: string) => {
  const rules = wrapper
    .findComponent(ruleName === 'date' ? DateInput : InputField)
    .props('rules') as ((value: unknown) => unknown)[];
  const value = (wrapper.vm as unknown as {attendanceRecord: never})
    .attendanceRecord[ruleName];
  for (const rule of rules) {
    const result = rule(value);
    if (result !== true) return result;
  }
  return true;
};

const setDateTime = async (
  wrapper: ReturnType<typeof mount>,
  date: string,
  time: string | null,
) => {
  // eslint-disable-next-line @typescript-eslint/no-explicit-any
  const data = (wrapper.vm as any).$.data;
  data.attendanceRecord.date = date;
  data.attendanceRecord.time = time;
  await flushPromises();
};

beforeAll(() => {
  // eslint-disable-next-line @typescript-eslint/no-explicit-any
  (window as any).appGlobal = {baseUrl: ''};
  // eslint-disable-next-line @typescript-eslint/no-explicit-any
  (window as any).matchMedia = () => ({matches: true});
});

describe('RecordAttendance punch out of a punch in from an earlier day', () => {
  it('makes date and time editable even when time is not editable', async () => {
    const wrapper = await mountPage(punchIn(1));
    expect(wrapper.findComponent(DateInput).props('disabled')).toBe(false);
    expect(wrapper.findComponent(InputField).props('disabled')).toBe(false);
  });

  it('defaults the date to the punch in date and leaves the time empty', async () => {
    const previous = punchIn(2);
    const wrapper = await mountPage(previous);
    // eslint-disable-next-line @typescript-eslint/no-explicit-any
    const record = (wrapper.vm as any).attendanceRecord;
    expect(record.date).toBe(previous.userDate);
    expect(record.time).toBeNull();
    expect(validate(wrapper, 'time')).toBe('general.required');
  });

  it('shows no error on first load, and Required on submit without a time', async () => {
    const wrapper = await mountPage(punchIn(1));
    const time = wrapper.findComponent(InputField);
    const date = wrapper.findComponent(DateInput);
    // eslint-disable-next-line @typescript-eslint/no-explicit-any
    expect((time.vm as any).error).toBeNull();
    // eslint-disable-next-line @typescript-eslint/no-explicit-any
    expect((date.vm as any).error).toBeNull();

    // eslint-disable-next-line @typescript-eslint/no-explicit-any
    (time.vm as any).check();
    // eslint-disable-next-line @typescript-eslint/no-explicit-any
    expect((time.vm as any).error).toBe('general.required');
  });

  it('defaults the date to the punch in date when time is editable too', async () => {
    const previous = punchIn(1);
    const wrapper = await mountPage(previous, true);
    // eslint-disable-next-line @typescript-eslint/no-explicit-any
    expect((wrapper.vm as any).attendanceRecord.date).toBe(previous.userDate);
  });

  it('says the punch in is still open', async () => {
    const previous = punchIn(1);
    const wrapper = await mountPage(previous);
    expect(wrapper.text()).toContain(
      `attendance.punch_in_still_open ${JSON.stringify({
        date: previous.userDate,
        time: '09:00',
      })}`,
    );
  });

  it('accepts a time after the punch in and not in the future', async () => {
    const previous = punchIn(1);
    const wrapper = await mountPage(previous);
    await setDateTime(wrapper, previous.userDate, '18:00');
    expect(validate(wrapper, 'date')).toBe(true);
    expect(validate(wrapper, 'time')).toBe(true);
  });

  it('refuses a time not after the punch in', async () => {
    const previous = punchIn(1);
    const wrapper = await mountPage(previous);
    const message = 'time.punch_out_time_should_be_later_than_punch_in_time';

    await setDateTime(wrapper, previous.userDate, '09:00');
    expect(validate(wrapper, 'time')).toBe(message);
    expect(validate(wrapper, 'date')).toBe(message);

    await setDateTime(wrapper, ymd(subDays(new Date(), 3)), '18:00');
    expect(validate(wrapper, 'date')).toBe(message);
  });

  it('refuses a time in the future', async () => {
    const previous = punchIn(1);
    const wrapper = await mountPage(previous);
    const later = addHours(new Date(), 1);
    await setDateTime(wrapper, ymd(later), hm(later));
    expect(validate(wrapper, 'time')).toBe(
      'attendance.punch_out_cannot_be_in_the_future',
    );

    await setDateTime(wrapper, ymd(addHours(new Date(), 48)), '00:01');
    expect(validate(wrapper, 'date')).toBe(
      'attendance.punch_out_cannot_be_in_the_future',
    );
  });

  it('announces the open punch in to assistive technology', async () => {
    const wrapper = await mountPage(punchIn(1));
    expect(
      wrapper.find('.orangehrm-attendance-open-punch-in').attributes('role'),
    ).toBe('status');
  });

  it('re-validates the other field when date or time changes', async () => {
    const previous = punchIn(1);
    const wrapper = await mountPage(previous);
    await setDateTime(wrapper, previous.userDate, '08:00');
    // eslint-disable-next-line @typescript-eslint/no-explicit-any
    const form = wrapper.findComponent(FormStub).vm as any;
    const check = (cid: number) =>
      jest.fn().mockResolvedValue({cid, errors: []});
    form.fieldset = [
      {cid: 1, label: 'general.date', validate: check(1)},
      {cid: 2, label: 'general.time', validate: check(2)},
    ];
    const stale = {cid: 2, errors: ['stale']};
    form.errorbag = [stale];

    // eslint-disable-next-line @typescript-eslint/no-explicit-any
    (wrapper.vm as any).$.data.attendanceRecord.date = ymd(new Date());
    await flushPromises();
    expect(form.fieldset[1].validate).toHaveBeenCalled();
    expect(form.errorbag).toEqual([]);

    form.errorbag = [{cid: 1, errors: ['stale']}];
    // eslint-disable-next-line @typescript-eslint/no-explicit-any
    (wrapper.vm as any).$.data.attendanceRecord.time = '08:30';
    await flushPromises();
    expect(form.fieldset[0].validate).toHaveBeenCalled();
    expect(form.errorbag).toEqual([]);
  });

  it('keeps the entered time instead of following the clock', async () => {
    const wrapper = await mountPage(punchIn(1));
    // eslint-disable-next-line @typescript-eslint/no-explicit-any
    expect((wrapper.vm as any).followsClock).toBe(false);
  });
});

describe('RecordAttendance punch out of a punch in from today', () => {
  it('keeps date and time following the clock', async () => {
    const wrapper = await mountPage(punchIn(0));
    // eslint-disable-next-line @typescript-eslint/no-explicit-any
    const vm = wrapper.vm as any;
    expect(wrapper.findComponent(DateInput).props('disabled')).toBe(true);
    expect(wrapper.findComponent(InputField).props('disabled')).toBe(true);
    expect(vm.attendanceRecord.date).toBe(ymd(new Date()));
    expect(vm.attendanceRecord.time).not.toBeNull();
    expect(vm.followsClock).toBe(true);
    expect(wrapper.text()).not.toContain('attendance.punch_in_still_open');
  });

  it('keeps the usual rules when time is editable', async () => {
    const previous = punchIn(0);
    const wrapper = await mountPage(previous, true);
    await setDateTime(wrapper, previous.userDate, '08:00');
    expect(validate(wrapper, 'time')).toBe(true);
  });
});
