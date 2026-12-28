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
import {flushPromises, mount, VueWrapper} from '@vue/test-utils';
import DailyReport from '../DailyReport.vue';

const mockGetAll = jest.fn();
const mockCreate = jest.fn();
const mockDeleteAll = jest.fn();
const mockSaveSuccess = jest.fn();

jest.mock('@ohrm/oxd', () => ({
  OxdDialog: {template: '<div class="dialog"><slot /></div>'},
}));
jest.mock('@/orangehrmWfoPlugin/util/wfo', () => ({
  ...jest.requireActual('@/orangehrmWfoPlugin/util/wfo'),
  wfoToday: () => '2027-01-12',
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
jest.mock('@/core/util/composable/useToast', () => ({
  __esModule: true,
  default: () => ({noRecordsFound: jest.fn(), error: jest.fn()}),
}));
jest.mock('@/core/util/services/api.service', () => ({
  APIService: class {
    private path: string;
    constructor(baseUrl: string, path: string) {
      this.path = path;
    }
    setIgnorePath() {
      return undefined;
    }
    getAll(params: object) {
      return mockGetAll(this.path, params);
    }
    create(data: object) {
      return mockCreate(this.path, data);
    }
    deleteAll(data: object) {
      return mockDeleteAll(this.path, data);
    }
  },
}));

const mockLangStrings: {[key: string]: string} = {
  'wfo.daily_report': 'Daily Report',
  'wfo.expected': 'Expected',
  'wfo.present_not_expected': 'Present, not expected',
  'wfo.expected_not_in': 'Expected, not in',
  'wfo.provisional_not_final': 'Provisional: not final yet',
  'wfo.results_update_nightly': 'Results update nightly',
  'wfo.missed': 'Missed',
  'wfo.missed_web_punch_only': 'Missed – web punch only',
  'wfo.correct_day': 'Correct day',
  'wfo.remove_correction': 'Remove correction',
  'wfo.in_office': 'In office',
  'wfo.not_in_office': 'Not in office',
  'wfo.correction_present': 'Marked present',
  'wfo.correction_absent': 'Marked absent',
  'wfo.expected_scheduled': 'Scheduled office day',
  'wfo.status_attended': 'Attended',
  'wfo.status_excused': 'Excused',
  'wfo.status_missed_open': 'Missed, make-up pending',
  'wfo.status_violation': 'Violation',
  'wfo.status_extra': 'Extra office day',
  'wfo.day_reason_holiday': 'Excused: holiday',
  'wfo.policy': 'Policy',
  'wfo.reason': 'Reason',
  'general.date': 'Date',
  'general.status': 'Status',
  'general.location': 'Location',
  'general.sub_unit': 'Sub Unit',
  'general.job_title': 'Job Title',
};
const mockT = (key: string, params: {[key: string]: string} = {}): string =>
  (mockLangStrings[key] ?? key).replace(
    /{(\w+)}/g,
    (_, name) => params[name] ?? '',
  );

const row = (data: object) => ({
  empNumber: 3,
  employeeId: 'E3',
  name: 'Ann Lee',
  location: 'Pune',
  subunit: 'Engineering',
  jobTitle: 'Engineer',
  policy: 'Standard',
  reason: 'SCHEDULED',
  status: 'ATTENDED',
  statusReason: null,
  webPunchOnly: false,
  deviceIn: '09:05',
  deviceOut: '18:10',
  final: true,
  correction: null,
  ...data,
});
const EXPECTED_ROWS = [
  row({}),
  row({
    empNumber: 4,
    employeeId: 'E4',
    name: 'Bob Roy',
    status: 'MISSED_OPEN',
    webPunchOnly: true,
    deviceIn: null,
    deviceOut: null,
    correction: {id: 11, present: false, reason: 'Was on site visit'},
  }),
  row({
    empNumber: 5,
    employeeId: 'E5',
    name: 'Cy Fox',
    status: 'EXCUSED',
    statusReason: 'HOLIDAY',
  }),
];
const EXTRA_ROWS = [
  row({
    empNumber: 6,
    employeeId: 'E6',
    name: 'Di Ray',
    reason: 'NONE',
    status: 'EXTRA',
  }),
];
const TOTALS = {expected: 3, attended: 1, excused: 1, missed: 1};

const FieldStub = {
  name: 'FieldStub',
  props: ['label', 'type', 'options', 'modelValue', 'rules'],
  emits: ['update:modelValue'],
  template: '<div class="field"><slot /></div>',
};
const slot = {template: '<div><slot /></div>'};

const mountPage = async (isHr = true) => {
  const wrapper = mount(DailyReport, {
    props: {isHr, policies: [{id: 6, label: 'Standard'}]},
    global: {
      mocks: {
        $t: mockT,
        $toast: {
          saveSuccess: mockSaveSuccess,
          deleteSuccess: jest.fn(),
        },
      },
      stubs: {
        'oxd-text': {
          props: ['tag'],
          template: '<component :is="tag || \'div\'"><slot /></component>',
        },
        'oxd-divider': true,
        'oxd-table-filter': slot,
        'oxd-form': {
          template: '<form><slot /></form>',
        },
        'oxd-form-row': slot,
        'oxd-form-actions': slot,
        'oxd-grid': slot,
        'oxd-grid-item': slot,
        'oxd-input-field': FieldStub,
        'date-input': FieldStub,
        'required-text': true,
        'submit-button': true,
        'delete-confirmation': {
          template: '<div />',
          methods: {showDialog: () => Promise.resolve('ok')},
        },
        'oxd-button': {
          props: ['label'],
          emits: ['click'],
          template: '<button @click="$emit(\'click\')">{{ label }}</button>',
        },
        'oxd-pagination': true,
        'table-header': true,
      },
    },
  });
  await flushPromises();
  return wrapper;
};

// eslint-disable-next-line @typescript-eslint/no-explicit-any
const field = (wrapper: VueWrapper<any>, label: string) => {
  const found = wrapper
    .findAllComponents(FieldStub)
    .find((item) => item.props('label') === label);
  if (!found) throw new Error(`No field ${label}`);
  return found;
};

const reportCalls = () =>
  mockGetAll.mock.calls.filter(
    ([path]) => path === '/api/v2/wfo/reports/daily',
  );

// The filter form's search (submit-valid)
// eslint-disable-next-line @typescript-eslint/no-explicit-any
const search = async (wrapper: VueWrapper<any>) => {
  (wrapper.vm as unknown as {onSearch: () => void}).onSearch();
  await flushPromises();
};

describe('orangehrmWfoPlugin/pages/DailyReport.vue', () => {
  let provisional = false;
  beforeEach(() => {
    provisional = false;
    Object.assign(window, {appGlobal: {baseUrl: '/web', publicPath: ''}});
    mockGetAll.mockReset();
    mockCreate.mockReset();
    mockCreate.mockResolvedValue({data: {data: {}}});
    mockDeleteAll.mockReset();
    mockDeleteAll.mockResolvedValue({});
    mockSaveSuccess.mockReset();
    mockGetAll.mockImplementation((path: string, params: {tab?: string}) => {
      if (path === '/api/v2/wfo/reports/daily') {
        const data = params.tab === 'extra' ? EXTRA_ROWS : EXPECTED_ROWS;
        return Promise.resolve({
          data: {
            data,
            meta: {
              total: data.length,
              totals: TOTALS,
              asOf: '2027-01-11',
              provisional,
            },
          },
        });
      }
      return Promise.resolve({data: {data: [], meta: {total: 0}}});
    });
  });

  test('the date defaults to today on the Expected tab', async () => {
    const wrapper = await mountPage();
    expect(field(wrapper, 'Date').props('modelValue')).toBe('2027-01-12');
    expect(reportCalls()[0][1]).toEqual(
      expect.objectContaining({date: '2027-01-12', tab: 'expected'}),
    );
    expect(wrapper.findAll('.wfo-daily-row')).toHaveLength(3);
    expect(wrapper.text()).toContain('Results update nightly');
  });

  test('a date that is not final is marked provisional', async () => {
    const wrapper = await mountPage();
    expect(wrapper.find('.wfo-provisional').exists()).toBe(false);
    provisional = true;
    await search(wrapper);
    expect(wrapper.find('.wfo-provisional').text()).toBe(
      'Provisional: not final yet',
    );
  });

  test('two tabs: Expected and Present, not expected', async () => {
    const wrapper = await mountPage();
    expect(wrapper.find('.wfo-tab-expected').text()).toBe('Expected');
    expect(wrapper.find('.wfo-tab-extra').text()).toBe('Present, not expected');
    await wrapper.find('.wfo-tab-extra').trigger('click');
    await flushPromises();
    expect(reportCalls().pop()?.[1]).toEqual(
      expect.objectContaining({tab: 'extra'}),
    );
    const rows = wrapper.findAll('.wfo-daily-row');
    expect(rows).toHaveLength(1);
    // No reason (NONE) on an Extra row
    expect(rows[0].text()).toContain('Extra office day');
    expect(rows[0].text()).not.toContain('NONE');
    expect(rows[0].text()).not.toContain('Scheduled office day');
  });

  test('third tab: Expected, not in', async () => {
    const wrapper = await mountPage();
    expect(wrapper.find('.wfo-tab-not-in').text()).toBe('Expected, not in');
    await wrapper.find('.wfo-tab-not-in').trigger('click');
    await flushPromises();
    expect(reportCalls().pop()?.[1]).toEqual(
      expect.objectContaining({tab: 'not_in'}),
    );
  });

  test('renders the totals of the Expected tab', async () => {
    const wrapper = await mountPage();
    const totals = wrapper.find('.wfo-totals').text();
    expect(totals).toContain('Expected 3');
    expect(totals).toContain('Attended 1');
    expect(totals).toContain('Excused 1');
    expect(totals).toContain('Missed 1');
  });

  test('rows show status, the reason of the status and a web-punch-only miss', async () => {
    const wrapper = await mountPage();
    const rows = wrapper.findAll('.wfo-daily-row');
    expect(rows[0].text()).toContain('Attended');
    expect(rows[0].text()).toContain('Scheduled office day');
    expect(rows[1].text()).toContain('Missed – web punch only');
    expect(rows[2].text()).toContain('Excused');
    expect(rows[2].text()).toContain('Excused: holiday');
  });

  test('the Correct action shows only for WFO HR', async () => {
    const hr = await mountPage(true);
    expect(hr.findAll('.wfo-correct')).toHaveLength(3);
    const viewer = await mountPage(false);
    expect(viewer.findAll('.wfo-correct')).toHaveLength(0);
    expect(viewer.findAll('.wfo-remove-correction')).toHaveLength(0);
    // The correction itself is still shown
    expect(viewer.text()).toContain('Marked absent: Was on site visit');
  });

  test('saving a correction posts it and reloads', async () => {
    const wrapper = await mountPage();
    const calls = reportCalls().length;
    await wrapper.findAll('.wfo-correct')[0].trigger('click');
    await flushPromises();
    const dialog = wrapper.findComponent({name: 'WfoCorrectionDialog'});
    expect(dialog.exists()).toBe(true);
    field(wrapper, 'Reason').vm.$emit('update:modelValue', 'Badge forgotten');
    // The select of In office / Not in office
    const choice = dialog
      .findAllComponents(FieldStub)
      .find((item) => item.props('type') === 'select' && item.props('options'));
    const inOffice = (
      choice?.props('options') as {id: string; label: string}[]
    ).find((option) => option.label === 'In office');
    choice?.vm.$emit('update:modelValue', inOffice);
    await flushPromises();
    (dialog.vm as unknown as {onSave: () => void}).onSave();
    await flushPromises();
    expect(mockCreate).toHaveBeenCalledWith('/api/v2/wfo/corrections', {
      empNumber: 3,
      date: '2027-01-12',
      present: true,
      reason: 'Badge forgotten',
    });
    expect(mockSaveSuccess).toHaveBeenCalled();
    expect(reportCalls().length).toBeGreaterThan(calls);
    expect(wrapper.findComponent({name: 'WfoCorrectionDialog'}).exists()).toBe(
      false,
    );
  });

  test('a correction can be removed', async () => {
    const wrapper = await mountPage();
    expect(wrapper.findAll('.wfo-remove-correction')).toHaveLength(1);
    await wrapper.find('.wfo-remove-correction').trigger('click');
    await flushPromises();
    expect(mockDeleteAll).toHaveBeenCalledWith('/api/v2/wfo/corrections', {
      ids: [11],
    });
  });

  test('the CSV link carries the searched date, tab and filters', async () => {
    const wrapper = await mountPage();
    expect(wrapper.find('.wfo-csv-daily').attributes('href')).toBe(
      '/web/wfo/export/daily.csv?date=2027-01-12&tab=expected',
    );
    field(wrapper, 'Date').vm.$emit('update:modelValue', '2027-01-08');
    field(wrapper, 'Location').vm.$emit('update:modelValue', {id: 1});
    field(wrapper, 'Sub Unit').vm.$emit('update:modelValue', {id: 2});
    field(wrapper, 'Job Title').vm.$emit('update:modelValue', {id: 5});
    field(wrapper, 'Policy').vm.$emit('update:modelValue', {id: 6});
    field(wrapper, 'Status').vm.$emit('update:modelValue', {id: 'VIOLATION'});
    await flushPromises();
    // Not searched yet
    expect(wrapper.find('.wfo-csv-daily').attributes('href')).toBe(
      '/web/wfo/export/daily.csv?date=2027-01-12&tab=expected',
    );
    await search(wrapper);
    expect(wrapper.find('.wfo-csv-daily').attributes('href')).toBe(
      '/web/wfo/export/daily.csv?date=2027-01-08&tab=expected' +
        '&locationId=1&subunitId=2&jobTitleId=5&policyId=6&status=VIOLATION',
    );
    expect(wrapper.find('.wfo-csv-daily').element.tagName).toBe('A');
  });
});
