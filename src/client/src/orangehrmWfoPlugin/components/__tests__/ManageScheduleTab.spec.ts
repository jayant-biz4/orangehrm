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
import ManageScheduleTab from '../ManageScheduleTab.vue';
import SetScheduleDialog from '../SetScheduleDialog.vue';

const mockGetAll = jest.fn();
const mockShowError = jest.fn();
const mockSetIgnorePath = jest.fn();

jest.mock('@ohrm/oxd', () => ({
  OxdDialog: {template: '<div />'},
}));
jest.mock('@/core/util/validation/rules', () => ({
  required: () => true,
  shouldNotExceedCharLength: () => () => true,
}));
jest.mock('@/orangehrmWfoPlugin/util/useWfoDate', () => ({
  __esModule: true,
  default: () => ({formatApiDate: (date: string) => date}),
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

const upload = {
  type: 'UPLOAD',
  uploadId: 9,
  date: '2027-01-04',
  by: null,
  remark: null,
};
const fixedPolicy = {
  name: 'Standard 2 days',
  period: 'W',
  scheduleType: 'FIXED',
  requiredDays: 2,
  from: '2027-01-01',
};
const employee = (empNumber: number, name: string, extra: object = {}) => ({
  empNumber,
  employeeId: `E${empNumber}`,
  name,
  jobTitle: 'Engineer',
  subunit: 'Engineering',
  locations: ['Pune'],
  policy: {name: 'Standard 2 days', type: 'FIXED', requiredDays: 2},
  weekdays: ['Tue', 'Thu'],
  effectiveFrom: '2027-01-04',
  source: upload,
  shown: {
    policy: fixedPolicy,
    schedule: {weekdays: ['Tue', 'Thu'], from: '2027-01-04', source: upload},
  },
  next: {policy: null, schedule: null},
  ...extra,
});

const EMPLOYEES = [
  // 0 plain fixed
  employee(1, 'Aarav Mehta'),
  // 1 fixed with a later change of days and of policy
  employee(2, 'Neha Kulkarni', {
    next: {
      policy: {...fixedPolicy, name: 'Managers monthly', from: '2027-02-01'},
      schedule: {weekdays: ['Mon', 'Wed'], from: '2027-01-11'},
    },
  }),
  // 2 fixed, only an upcoming schedule
  employee(3, 'Rohan Joshi', {
    shown: {
      policy: fixedPolicy,
      schedule: {
        weekdays: ['Mon', 'Fri'],
        from: '2027-01-18',
        source: {...upload, type: 'EDIT', date: '2027-01-05'},
      },
    },
  }),
  // 3 fixed, no schedule at all
  employee(4, 'Sana Shaikh', {
    shown: {policy: fixedPolicy, schedule: null},
  }),
  // 4 flexible, monthly
  employee(5, 'Dev Kapoor', {
    shown: {
      policy: {
        name: 'Flex 8',
        period: 'M',
        scheduleType: 'FLEX',
        requiredDays: 8,
        from: '2027-01-01',
      },
      schedule: null,
    },
  }),
  // 5 block, quarterly
  employee(6, 'Isha Rao', {
    shown: {
      policy: {
        name: 'Quarter block',
        period: 'Q',
        scheduleType: 'BLOCK',
        requiredDays: null,
        from: '2027-01-01',
      },
      schedule: null,
    },
  }),
  // 6 exempt
  employee(7, 'Kabir Sen', {
    shown: {
      policy: {
        name: 'Exempt',
        period: null,
        scheduleType: 'EXEMPT',
        requiredDays: null,
        from: '2027-01-01',
      },
      schedule: null,
    },
  }),
];

const InputStub = {
  props: ['modelValue'],
  template:
    '<input :value="modelValue" @input="$emit(\'update:modelValue\', $event.target.value)" />',
};
const ButtonStub = {
  props: ['label', 'disabled'],
  template: '<button :disabled="disabled">{{ label }}</button>',
};

const mountTab = async (props: object = {}) => {
  mockGetAll.mockImplementation(() =>
    Promise.resolve({data: {data: EMPLOYEES, meta: {total: 7}}}),
  );
  const wrapper = mount(ManageScheduleTab, {
    props,
    global: {
      mocks: {$t},
      stubs: {
        'oxd-input-field': InputStub,
        'oxd-button': ButtonStub,
        'wfo-employee-autocomplete': true,
        'employee-schedule-history': true,
        'set-schedule-dialog': true,
      },
    },
  });
  await flushPromises();
  return wrapper;
};

const cells = (wrapper: Awaited<ReturnType<typeof mountTab>>, index: number) =>
  wrapper.findAll('tbody tr')[index].findAll('td');
// With ticks: [tick, Id, Name, Job Title, Location, Policy, Type, Office days, From, Set by, Actions]
const COL = {policy: 5, type: 6, days: 7, from: 8, setBy: 9};

describe('orangehrmWfoPlugin/components/ManageScheduleTab.vue', () => {
  beforeEach(() => {
    jest.clearAllMocks();
  });

  test('lists the columns of the screen', async () => {
    const wrapper = await mountTab();
    expect(wrapper.findAll('thead th').map((th) => th.text())).toEqual([
      '',
      'Id',
      'Employee Name',
      'Job Title',
      'Location',
      'Policy',
      'Type',
      'Office days',
      'From',
      'Set by',
      'Actions',
    ]);
    expect(wrapper.findAll('tbody tr')).toHaveLength(7);
  });

  test('shows the shown days, From and Set by of a plain fixed row', async () => {
    const wrapper = await mountTab();
    const row = cells(wrapper, 0);
    expect(row[COL.policy].text()).toBe('Standard 2 days');
    expect(row[COL.type].text()).toBe('Weekly · Fixed');
    expect(row[COL.days].text()).toBe('Tue, Thu');
    expect(row[COL.from].text()).toBe('2027-01-04');
    expect(row[COL.setBy].text()).toBe('Upload 2027-01-04');
  });

  test('shows the next changes as orange lines under days and policy', async () => {
    const wrapper = await mountTab();
    const row = cells(wrapper, 1);
    expect(row[COL.days].find('.wfo-next-change').text()).toBe(
      'From 11 Jan: Mon, Wed',
    );
    expect(row[COL.policy].find('.wfo-next-change').text()).toBe(
      'From 1 Feb: Managers monthly',
    );
    expect(cells(wrapper, 0)[COL.days].find('.wfo-next-change').exists()).toBe(
      false,
    );
  });

  test('a row with only an upcoming schedule shows its days and date, not Not set', async () => {
    const wrapper = await mountTab();
    const row = cells(wrapper, 2);
    expect(row[COL.days].text()).toBe('Mon, Fri');
    expect(row[COL.days].find('.wfo-chip').exists()).toBe(false);
    expect(row[COL.from].text()).toBe('2027-01-18');
    expect(row[COL.setBy].text()).toBe('Edit 2027-01-05');
  });

  test('a fixed row with no schedule shows a Not set chip', async () => {
    const wrapper = await mountTab();
    const row = cells(wrapper, 3);
    expect(row[COL.days].find('.wfo-chip').text()).toBe('Not set');
    expect(row[COL.from].text()).toBe('—');
    expect(row[COL.setBy].text()).toBe('—');
  });

  test('type and office days text per policy type', async () => {
    const wrapper = await mountTab();
    expect(cells(wrapper, 4)[COL.type].text()).toBe('Monthly · Flexible');
    expect(cells(wrapper, 4)[COL.days].text()).toBe('8 days a month, any days');
    expect(cells(wrapper, 4)[COL.from].text()).toBe('2027-01-01');
    expect(cells(wrapper, 4)[COL.setBy].text()).toBe('—');
    expect(cells(wrapper, 5)[COL.type].text()).toBe('Quarterly · Block');
    expect(cells(wrapper, 5)[COL.days].text()).toBe('Block');
    expect(cells(wrapper, 6)[COL.type].text()).toBe('Exempt');
    expect(cells(wrapper, 6)[COL.days].text()).toBe('—');
  });

  test('the Show employees filter sends show', async () => {
    const wrapper = await mountTab();
    expect(mockGetAll).toHaveBeenLastCalledWith(
      '/api/v2/wfo/schedule-employees',
      {show: 'all'},
    );
    await wrapper.setData({
      filters: {
        ...wrapper.vm.filters,
        show: {id: 'changesComing', label: 'Changes coming'},
      },
    });
    await flushPromises();
    expect(mockGetAll).toHaveBeenLastCalledWith(
      '/api/v2/wfo/schedule-employees',
      {show: 'changesComing'},
    );
    expect(
      wrapper.vm.showOptions.map((option: {id: string}) => option.id),
    ).toEqual(['all', 'notSet', 'changesComing']);
  });

  test('asks for the one employee when opened with an empNumber', async () => {
    await mountTab({empNumber: 3, empName: 'Rohan Joshi'});
    expect(mockGetAll).toHaveBeenCalledWith(
      '/api/v2/wfo/schedule-employees',
      expect.objectContaining({empNumber: 3}),
    );
  });

  test('the Set new schedule button counts the ticks and is disabled at none', async () => {
    const wrapper = await mountTab();
    const button = () =>
      wrapper.find('.wfo-set-new button, button.wfo-set-new');
    expect(button().text()).toBe('Set new schedule (0)');
    expect(button().attributes('disabled')).toBeDefined();
    expect(wrapper.find('.wfo-count-line').text()).toBe(
      'Employees (7) · 0 selected',
    );
    await wrapper.findAll('.wfo-select-row')[0].setValue(true);
    await wrapper.findAll('.wfo-select-row')[2].setValue(true);
    expect(button().text()).toBe('Set new schedule (2)');
    expect(button().attributes('disabled')).toBeUndefined();
    expect(wrapper.find('.wfo-count-line').text()).toBe(
      'Employees (7) · 2 selected',
    );
  });

  test('select-all ticks every visible row', async () => {
    const wrapper = await mountTab();
    await wrapper.find('.wfo-select-all').setValue(true);
    expect(wrapper.find('.wfo-count-line').text()).toContain('7 selected');
    await wrapper.find('.wfo-select-all').setValue(false);
    expect(wrapper.find('.wfo-count-line').text()).toContain('0 selected');
  });

  test('opens the dialog with the ticked employees; Done reloads and keeps the saved ticked', async () => {
    const wrapper = await mountTab();
    await wrapper.findAll('.wfo-select-row')[0].setValue(true);
    await wrapper.findAll('.wfo-select-row')[1].setValue(true);
    await wrapper.find('button.wfo-set-new').trigger('click');
    const dialog = wrapper.findComponent(SetScheduleDialog);
    expect(dialog.exists()).toBe(true);
    expect(
      dialog
        .props('employees')
        .map((item: {empNumber: number}) => item.empNumber),
    ).toEqual([1, 2]);
    mockGetAll.mockClear();
    dialog.vm.$emit('close', [2]);
    await flushPromises();
    expect(wrapper.findComponent(SetScheduleDialog).exists()).toBe(false);
    expect(mockGetAll).toHaveBeenCalled();
    expect(wrapper.find('.wfo-count-line').text()).toContain('1 selected');
    expect(
      (wrapper.findAll('.wfo-select-row')[1].element as HTMLInputElement)
        .checked,
    ).toBe(true);
  });

  test('closing the dialog with nothing saved keeps the ticks and does not reload', async () => {
    const wrapper = await mountTab();
    await wrapper.findAll('.wfo-select-row')[0].setValue(true);
    await wrapper.find('button.wfo-set-new').trigger('click');
    mockGetAll.mockClear();
    wrapper.findComponent(SetScheduleDialog).vm.$emit('close', []);
    await flushPromises();
    expect(mockGetAll).not.toHaveBeenCalled();
    expect(wrapper.find('.wfo-count-line').text()).toContain('1 selected');
  });

  test('read-only for a WFO Planner: no ticks, no button', async () => {
    const wrapper = await mountTab({canEdit: false});
    expect(wrapper.findAll('tbody tr')).toHaveLength(7);
    expect(wrapper.find('.wfo-select-all').exists()).toBe(false);
    expect(wrapper.find('.wfo-select-row').exists()).toBe(false);
    expect(wrapper.find('.wfo-set-new').exists()).toBe(false);
    expect(wrapper.findAll('thead th')).toHaveLength(10);
  });

  test('the Excel link is the current schedule', async () => {
    const wrapper = await mountTab();
    expect(wrapper.find('a.wfo-download-current').attributes('href')).toBe(
      '/wfo/export/current-schedule.xlsx',
    );
  });

  test('the over-1000 422 shows as an inline hint with no toast', async () => {
    const wrapper = await mountTab();
    mockGetAll.mockRejectedValueOnce({
      response: {status: 422, data: {error: {message: 'Narrow the filters'}}},
    });
    await wrapper.setData({
      filters: {...wrapper.vm.filters, location: {id: 1}},
    });
    await flushPromises();
    expect(mockShowError).not.toHaveBeenCalled();
    expect(wrapper.find('.wfo-cap-hint').text()).toBe('Narrow the filters');
    expect(wrapper.findAll('tbody tr')).toHaveLength(0);
    expect(
      wrapper.find('button.wfo-set-new').attributes('disabled'),
    ).toBeDefined();
  });

  test('other list errors still toast', async () => {
    const wrapper = await mountTab();
    mockGetAll.mockRejectedValueOnce({
      response: {status: 400, data: {error: {message: 'Bad filter'}}},
    });
    await wrapper.setData({
      filters: {...wrapper.vm.filters, location: {id: 1}},
    });
    await flushPromises();
    expect(mockShowError).toHaveBeenCalledWith('Bad filter');
  });

  test('the API calls leave 422/400 toasts to the component', async () => {
    await mountTab();
    expect(mockSetIgnorePath).toHaveBeenCalledWith(
      '/api/v2/wfo/schedule-employees',
      expect.any(String),
    );
  });
});
