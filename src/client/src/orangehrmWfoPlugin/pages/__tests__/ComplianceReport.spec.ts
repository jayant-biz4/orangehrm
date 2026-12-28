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
import ComplianceReport from '../ComplianceReport.vue';

const mockGetAll = jest.fn();

jest.mock('@ohrm/oxd', () => ({
  OxdDialog: {template: '<div class="dialog"><slot /></div>'},
}));
jest.mock('@/orangehrmWfoPlugin/util/useWfoDate', () => ({
  __esModule: true,
  default: () => ({formatApiDate: (date: string) => (date ? `d:${date}` : '')}),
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
  default: () => ({noRecordsFound: jest.fn()}),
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
  },
}));

const mockLangStrings: {[key: string]: string} = {
  'wfo.compliance_report': 'Compliance Report',
  'wfo.compliance_pct': 'Compliance %',
  'wfo.compliance_open': 'Open',
  'wfo.missed_without_approval': 'Missed without approval',
  'wfo.only_with_violations': 'Only with Violations',
  'wfo.summary_csv': 'Summary CSV',
  'wfo.day_by_day_csv': 'Day-by-day CSV',
  'wfo.days_of': 'Days of {name}',
  'wfo.date_range_too_long': 'The date range can be at most 366 days',
  'wfo.correction_present': 'Marked present',
  'wfo.correction_absent': 'Marked absent',
  'wfo.policy': 'Policy',
  'wfo.violations': 'Violations',
  'wfo.status_attended': 'Attended',
  'wfo.status_excused': 'Excused',
  'wfo.status_made_up': 'Made up',
  'wfo.status_missed_open': 'Missed, make-up pending',
  'wfo.exception_status_approved_makeup': 'Approved, make-up',
  'leave.include_past_employees': 'Include Past Employees',
  'general.required': 'Required',
  'general.from_date': 'From Date',
  'general.to_date': 'To Date',
  'general.location': 'Location',
  'general.sub_unit': 'Sub Unit',
  'general.job_title': 'Job Title',
  'general.employee_name': 'Employee Name',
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
  terminationId: null,
  policy: 'Standard',
  required: 0,
  attended: 0,
  excused: 2,
  madeUp: 0,
  open: 0,
  violations: 0,
  missedWithoutApproval: 0,
  compliance: null,
  ...data,
});
const ROWS = [
  row({}),
  row({
    empNumber: 4,
    employeeId: 'E4',
    name: 'Bob Roy',
    required: 10,
    attended: 8,
    madeUp: 1,
    violations: 1,
    compliance: 90,
  }),
];
const DAYS = [
  {
    empNumber: 4,
    date: '2027-01-05',
    status: 'MISSED_OPEN',
    statusReason: null,
    correction: null,
    exception: {
      id: 9,
      status: 'APPROVED_MAKEUP',
      category: 'PERSONAL',
      makeupDate: '2027-01-09',
    },
  },
  {
    empNumber: 4,
    date: '2027-01-07',
    status: 'ATTENDED',
    statusReason: null,
    correction: {id: 2, present: true, reason: 'Badge forgotten'},
    exception: null,
  },
];

const FieldStub = {
  name: 'FieldStub',
  props: ['label', 'type', 'options', 'modelValue', 'optionLabel', 'rules'],
  emits: ['update:modelValue'],
  template: '<div class="field"><slot /></div>',
};
const slot = {template: '<div><slot /></div>'};

const mountPage = async () => {
  const wrapper = mount(ComplianceReport, {
    // Every policy, from the controller (viewers can't read the policies API)
    props: {policies: [{id: 6, label: 'Standard'}]},
    global: {
      mocks: {$t: mockT},
      stubs: {
        'oxd-text': {
          props: ['tag'],
          template: '<component :is="tag || \'div\'"><slot /></component>',
        },
        'oxd-divider': true,
        'oxd-table-filter': slot,
        'oxd-form': {template: '<form><slot /></form>'},
        'oxd-form-row': slot,
        'oxd-form-actions': slot,
        'oxd-grid': slot,
        'oxd-grid-item': slot,
        'oxd-input-field': FieldStub,
        'date-input': FieldStub,
        'wfo-employee-autocomplete': FieldStub,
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
    .find(
      (item) =>
        item.props('label') === label || item.props('optionLabel') === label,
    );
  if (!found) throw new Error(`No field ${label}`);
  return found;
};

const reportCalls = () =>
  mockGetAll.mock.calls.filter(
    ([path]) => path === '/api/v2/wfo/reports/compliance',
  );

// eslint-disable-next-line @typescript-eslint/no-explicit-any
const setFilters = async (wrapper: VueWrapper<any>) => {
  field(wrapper, 'From Date').vm.$emit('update:modelValue', '2026-12-01');
  field(wrapper, 'To Date').vm.$emit('update:modelValue', '2026-12-31');
  field(wrapper, 'Location').vm.$emit('update:modelValue', {id: 1});
  field(wrapper, 'Sub Unit').vm.$emit('update:modelValue', {id: 2});
  field(wrapper, 'Job Title').vm.$emit('update:modelValue', {id: 5});
  field(wrapper, 'Policy').vm.$emit('update:modelValue', {id: 6});
  field(wrapper, 'Employee Name').vm.$emit('update:modelValue', {
    id: 4,
    label: 'Bob Roy',
  });
  field(wrapper, 'Include Past Employees').vm.$emit('update:modelValue', true);
  field(wrapper, 'Only with Violations').vm.$emit('update:modelValue', true);
  await flushPromises();
};

// The filter form's search (submit-valid)
// eslint-disable-next-line @typescript-eslint/no-explicit-any
const search = async (wrapper: VueWrapper<any>) => {
  (wrapper.vm as unknown as {onSearch: () => void}).onSearch();
  await flushPromises();
};

const FILTERS = {
  fromDate: '2026-12-01',
  toDate: '2026-12-31',
  locationId: 1,
  subunitId: 2,
  jobTitleId: 5,
  policyId: 6,
  empNumber: 4,
  includePastEmployees: true,
  onlyWithViolations: true,
};

describe('orangehrmWfoPlugin/pages/ComplianceReport.vue', () => {
  beforeEach(() => {
    Object.assign(window, {appGlobal: {baseUrl: '/web', publicPath: ''}});
    mockGetAll.mockReset();
    mockGetAll.mockImplementation((path: string) => {
      if (path === '/api/v2/wfo/reports/compliance') {
        return Promise.resolve({data: {data: ROWS, meta: {total: 2}}});
      }
      if (path === '/api/v2/wfo/reports/compliance/4/days') {
        return Promise.resolve({data: {data: DAYS, meta: {total: 2}}});
      }
      return Promise.resolve({data: {data: [], meta: {total: 0}}});
    });
  });

  test('runs for this month to date and lists the summary columns', async () => {
    const wrapper = await mountPage();
    expect(reportCalls()[0][1]).toEqual(
      expect.objectContaining({fromDate: '2027-01-01', toDate: '2027-01-12'}),
    );
    const rows = wrapper.findAll('.wfo-compliance-row');
    expect(rows).toHaveLength(2);
    const cells = rows[1].findAll('td').map((cell) => cell.text());
    expect(cells.slice(0, 11)).toEqual([
      'E4',
      'Bob Roy',
      'Standard',
      '10',
      '8',
      '2',
      '1',
      '0',
      '1',
      '0',
      '90%',
    ]);
  });

  test('compliance % shows – when nothing is required', async () => {
    const wrapper = await mountPage();
    const cells = wrapper
      .findAll('.wfo-compliance-row')[0]
      .findAll('td')
      .map((cell) => cell.text());
    expect(cells[3]).toBe('0');
    expect(cells[10]).toBe('–');
  });

  test('searches with every filter', async () => {
    const wrapper = await mountPage();
    await setFilters(wrapper);
    await (
      wrapper.vm as unknown as {execQuery: () => Promise<void>}
    ).execQuery();
    await flushPromises();
    expect(reportCalls().pop()?.[1]).toEqual(expect.objectContaining(FILTERS));
  });

  test('the CSV links carry the searched filters', async () => {
    const wrapper = await mountPage();
    await setFilters(wrapper);
    await search(wrapper);
    const query =
      'fromDate=2026-12-01&toDate=2026-12-31&locationId=1&subunitId=2&jobTitleId=5&policyId=6&empNumber=4' +
      '&includePastEmployees=true&onlyWithViolations=true';
    expect(wrapper.find('.wfo-csv-summary').attributes('href')).toBe(
      `/web/wfo/export/compliance.csv?${query}`,
    );
    expect(wrapper.find('.wfo-csv-days').attributes('href')).toBe(
      `/web/wfo/export/compliance-days.csv?${query}`,
    );
    // Links, not buttons inside links
    expect(wrapper.find('.wfo-csv-summary').element.tagName).toBe('A');
    expect(wrapper.find('.wfo-csv-summary button').exists()).toBe(false);
  });

  test('the CSV links ignore filters not searched yet', async () => {
    const wrapper = await mountPage();
    await setFilters(wrapper);
    expect(wrapper.find('.wfo-csv-summary').attributes('href')).toBe(
      '/web/wfo/export/compliance.csv?fromDate=2027-01-01&toDate=2027-01-12',
    );
  });

  test('the date range can be at most 366 days', async () => {
    const wrapper = await mountPage();
    field(wrapper, 'From Date').vm.$emit('update:modelValue', '2026-01-01');
    await flushPromises();
    const check = (toDate: string) =>
      field(wrapper, 'To Date')
        .props('rules')
        .map((rule: (value: string) => boolean | string) => rule(toDate))
        .find((result: boolean | string) => result !== true) ?? true;
    expect(check('2027-01-01')).toBe(true);
    expect(check('2027-01-02')).toBe('The date range can be at most 366 days');
  });

  test('the drill-down sends only the filters the days API takes', async () => {
    const wrapper = await mountPage();
    await setFilters(wrapper);
    await search(wrapper);
    await wrapper
      .findAll('.wfo-compliance-row')[1]
      .find('.wfo-days')
      .trigger('click');
    await flushPromises();
    const call = mockGetAll.mock.calls.find(
      ([path]) => path === '/api/v2/wfo/reports/compliance/4/days',
    );
    expect(call?.[1]).toEqual({
      fromDate: '2026-12-01',
      toDate: '2026-12-31',
      locationId: 1,
      subunitId: 2,
      jobTitleId: 5,
      policyId: 6,
      limit: 50,
      offset: 0,
    });
  });

  test('the drill-down loads the days with corrections and exceptions', async () => {
    const wrapper = await mountPage();
    await wrapper
      .findAll('.wfo-compliance-row')[1]
      .find('.wfo-days')
      .trigger('click');
    await flushPromises();
    expect(mockGetAll).toHaveBeenCalledWith(
      '/api/v2/wfo/reports/compliance/4/days',
      expect.objectContaining({fromDate: '2027-01-01', toDate: '2027-01-12'}),
    );
    expect(wrapper.text()).toContain('Days of Bob Roy');
    const days = wrapper.findAll('.wfo-compliance-day');
    expect(days).toHaveLength(2);
    expect(days[0].text()).toContain('d:2027-01-05');
    expect(days[0].text()).toContain('Missed, make-up pending');
    expect(days[0].text()).toContain('Approved, make-up');
    expect(days[0].text()).toContain('d:2027-01-09');
    expect(days[1].text()).toContain('Marked present');
    expect(days[1].text()).toContain('Badge forgotten');
  });
});
