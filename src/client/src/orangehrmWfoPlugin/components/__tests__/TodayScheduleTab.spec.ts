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
// Fork patch (WFO)
import {flushPromises, mount} from '@vue/test-utils';
import {$t} from '@/orangehrmWfoPlugin/util/__tests__/helpers/wfoLang';
import TodayScheduleTab from '../TodayScheduleTab.vue';

const mockGetAll = jest.fn();
const mockShowError = jest.fn();
const mockSetIgnorePath = jest.fn();

jest.mock('@ohrm/oxd', () => ({
  OxdDialog: {template: '<div />'},
}));
jest.mock('@/orangehrmWfoPlugin/util/useWfoError', () => ({
  __esModule: true,
  default: () => ({showError: mockShowError, handleError: jest.fn()}),
}));
jest.mock('@/orangehrmWfoPlugin/util/lookups', () => ({
  loadWfoLookups: () =>
    Promise.resolve({
      jobTitles: [{id: 5, name: 'Engineer', subunitIds: []}],
      subunits: [{id: 2, name: 'Engineering', level: 1}],
      employmentStatuses: [],
      locations: [{id: 1, name: 'Pune'}],
    }),
}));
jest.mock('@/core/util/services/api.service', () => ({
  APIService: class {
    private path: string;
    constructor(baseUrl: string, path: string) {
      this.path = path;
    }
    setIgnorePath(ignorePath: string) {
      mockSetIgnorePath(this.path, ignorePath);
    }
    getAll(params: object) {
      return mockGetAll(this.path, params);
    }
  },
}));

// eslint-disable-next-line @typescript-eslint/no-explicit-any
(window as any).appGlobal = {baseUrl: ''};

const row = (empNumber: number, name: string, extra: object = {}) => ({
  empNumber,
  employeeId: `E${empNumber}`,
  name,
  jobTitle: 'Engineer',
  subunit: 'Engineering',
  locations: ['Pune', 'Indore'],
  why: 'SCHEDULE',
  leavePending: false,
  clientName: null,
  weekdays: ['Tue', 'Thu'],
  ...extra,
});

const ROWS = [
  row(1, 'Aarav Mehta'),
  row(2, 'Neha Kulkarni', {why: 'LEAVE_PENDING', leavePending: true}),
  row(3, 'Rohan Joshi', {why: 'MAKEUP'}),
  row(4, 'Sana Shaikh', {why: 'MAKEUP', leavePending: true}),
  row(5, 'Dev Kapoor', {
    why: 'POSTING',
    clientName: 'Acme Corp',
    weekdays: [],
  }),
];

const InputStub = {
  props: ['modelValue'],
  template:
    '<input :value="modelValue" @input="$emit(\'update:modelValue\', $event.target.value)" />',
};

const mountTab = async (
  rows: object[] = ROWS,
  props: object = {canViewDailyReport: true},
) => {
  mockGetAll.mockImplementation(() =>
    Promise.resolve({
      data: {
        data: rows,
        meta: {
          total: rows.length,
          date: '2027-01-12',
          dueInOffice: 4,
          makeup: 2,
          atClient: 1,
        },
      },
    }),
  );
  const wrapper = mount(TodayScheduleTab, {
    props,
    global: {
      mocks: {$t},
      stubs: {
        'oxd-input-field': InputStub,
        'wfo-employee-autocomplete': true,
      },
    },
  });
  await flushPromises();
  return wrapper;
};

describe('orangehrmWfoPlugin/components/TodayScheduleTab.vue', () => {
  beforeEach(() => {
    jest.clearAllMocks();
  });

  test('asks the today endpoint, leaving 4xx toasts to the component', async () => {
    await mountTab();
    expect(mockGetAll).toHaveBeenCalledWith('/api/v2/wfo/schedule-today', {});
    expect(mockSetIgnorePath).toHaveBeenCalledWith(
      '/api/v2/wfo/schedule-today',
      expect.any(String),
    );
  });

  test('shows the hint with the date of the API', async () => {
    const wrapper = await mountTab();
    expect(wrapper.text()).toContain(
      'Employees due in the office today, Tuesday, 12 Jan 2027.',
    );
  });

  test('lists the rows in API order with the reason of each', async () => {
    const wrapper = await mountTab();
    const rows = wrapper.findAll('tbody tr');
    expect(rows).toHaveLength(5);
    expect(rows.map((tr) => tr.findAll('td')[1].text())).toEqual([
      'Aarav Mehta',
      'Neha Kulkarni',
      'Rohan Joshi',
      'Sana Shaikh',
      'Dev Kapoor',
    ]);
    const why = rows.map((tr) => tr.findAll('td')[5].text());
    expect(why).toEqual([
      'Schedule',
      'Schedule · leave pending',
      'Make-up day',
      'Make-up day · leave pending',
      'Client posting · Acme Corp',
    ]);
    const first = rows[0].findAll('td');
    expect(first[0].text()).toBe('E1');
    expect(first[2].text()).toBe('Engineer');
    expect(first[3].text()).toBe('Pune, Indore');
    expect(first[4].text()).toBe('Engineering');
    expect(first[6].text()).toBe('Tue, Thu');
    expect(rows[4].findAll('td')[6].text()).toBe('Client site');
  });

  test('shows the three counts from the meta', async () => {
    const wrapper = await mountTab();
    expect(wrapper.find('.wfo-count-due').text()).toContain('4');
    expect(wrapper.find('.wfo-count-due').text()).toContain('Due in office');
    expect(wrapper.find('.wfo-count-makeup').text()).toContain('2');
    expect(wrapper.find('.wfo-count-client').text()).toContain('1');
    expect(wrapper.text()).toContain(
      "Flexible and block policies don't fix a day, so they are not listed here unless the employee is on a client posting.",
    );
  });

  test('a filter change fetches again with the filter', async () => {
    const wrapper = await mountTab();
    mockGetAll.mockClear();
    await wrapper.setData({
      filters: {
        location: {id: 1},
        subunit: {id: 2},
        jobTitle: {id: 5},
        employee: {id: 9},
      },
    });
    await flushPromises();
    expect(mockGetAll).toHaveBeenLastCalledWith('/api/v2/wfo/schedule-today', {
      locationId: 1,
      subunitId: 2,
      jobTitleId: 5,
      empNumber: 9,
    });
  });

  test('the Excel link carries the filters', async () => {
    const wrapper = await mountTab();
    const link = () => wrapper.find('a.wfo-today-download');
    expect(link().attributes('href')).toBe('/wfo/export/today-schedule.xlsx');
    await wrapper.setData({
      filters: {
        location: {id: 1},
        subunit: null,
        jobTitle: {id: 5},
        employee: null,
      },
    });
    await flushPromises();
    expect(link().attributes('href')).toBe(
      '/wfo/export/today-schedule.xlsx?locationId=1&jobTitleId=5',
    );
  });

  test('says so when nobody is due', async () => {
    const wrapper = await mountTab([]);
    expect(wrapper.findAll('tbody tr')).toHaveLength(0);
    expect(wrapper.find('.wfo-empty').text()).toBe(
      'Nobody is due in the office today.',
    );
  });

  test('footer points to the Daily Report', async () => {
    const wrapper = await mountTab();
    const link = wrapper.find('a.wfo-daily-report-link');
    expect(link.attributes('href')).toBe('/wfo/dailyReport');
    expect(link.text()).toBe('Daily Report');
    expect(wrapper.text()).toContain(
      'Date is always today; to look at another day use',
    );
  });

  test('footer is plain text without a link for a user who cannot open the Daily Report', async () => {
    const wrapper = await mountTab(ROWS, {canViewDailyReport: false});
    expect(wrapper.find('a.wfo-daily-report-link').exists()).toBe(false);
    expect(wrapper.find('.wfo-today-footer').text()).toBe(
      'Date is always today.',
    );
  });

  test('the hint is not shown until the date is known', async () => {
    mockGetAll.mockReturnValue(new Promise(() => undefined));
    const wrapper = mount(TodayScheduleTab, {
      props: {canViewDailyReport: true},
      global: {
        mocks: {$t},
        stubs: {
          'oxd-input-field': InputStub,
          'wfo-employee-autocomplete': true,
        },
      },
    });
    await flushPromises();
    expect(wrapper.text()).not.toContain('Employees due in the office today');
  });

  test('a failed load toasts the error', async () => {
    mockGetAll.mockRejectedValueOnce({
      response: {status: 400, data: {error: {message: 'Bad filter'}}},
    });
    mount(TodayScheduleTab, {
      global: {
        mocks: {$t},
        stubs: {
          'oxd-input-field': InputStub,
          'wfo-employee-autocomplete': true,
        },
      },
    });
    await flushPromises();
    expect(mockShowError).toHaveBeenCalledWith('Bad filter');
  });
});
