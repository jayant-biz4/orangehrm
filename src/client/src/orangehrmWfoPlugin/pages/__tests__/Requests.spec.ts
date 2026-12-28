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
import Requests from '../Requests.vue';
import ExceptionsTab from '../../components/ExceptionsTab.vue';

const mockGetAll = jest.fn();
const mockUpdate = jest.fn();
const mockCreate = jest.fn();

jest.mock('@ohrm/oxd', () => ({
  OxdDialog: {template: '<div class="dialog"><slot /></div>'},
}));
jest.mock('@/orangehrmWfoPlugin/util/useWfoDate', () => ({
  __esModule: true,
  default: () => ({formatApiDate: (date: string) => (date ? `d:${date}` : '')}),
}));
jest.mock('@/orangehrmWfoPlugin/util/lookups', () => ({
  loadWfoLookups: () =>
    Promise.resolve({
      jobTitles: [],
      subunits: [],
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
    update(id: number, data: object) {
      return mockUpdate(this.path, id, data);
    }
    create(data: object) {
      return mockCreate(this.path, data);
    }
  },
}));

const mockLangStrings: {[key: string]: string} = {
  'wfo.requests': 'Requests',
  'wfo.exceptions': 'Exceptions',
  'wfo.home_town': 'Home Town',
  'wfo.raise_on_behalf': 'Raise on Behalf',
  'wfo.approve_makeup': 'Approve as Make-up',
  'wfo.approve_waived': 'Approve as Waived',
  'wfo.cancel_exception': 'Cancel Exception',
  'wfo.cancellation_reason': 'Cancellation Reason',
  'wfo.exception_details': 'Exception Details',
  'wfo.decision': 'Decision',
  'wfo.no_history': 'No history yet',
  'wfo.exception_category': 'Category',
  'wfo.exception_category_personal': 'Personal reason',
  'wfo.exception_category_illness': 'Illness',
  'wfo.exception_status_pending': 'Exception pending',
  'wfo.exception_status_approved_makeup': 'Approved, make-up',
  'wfo.exception_status_approved_waived': 'Approved, waived',
  'wfo.makeup_date': 'Make-up Date',
  'wfo.reason': 'Reason',
  'wfo.history': 'History',
  'wfo.recent_exceptions': 'Recent exceptions for this employee',
  'wfo.no_other_exceptions': 'No other exceptions',
  'wfo.decided_by': 'Decided By',
  'wfo.none': 'None',
  'general.reject': 'Reject',
  'general.comment': 'Comment',
  'general.required': 'Required',
  'general.status': 'Status',
  'general.date': 'Date',
  'general.from_date': 'From Date',
  'general.to_date': 'To Date',
  'general.location': 'Location',
  'general.employee_name': 'Employee Name',
  'general.attachments': 'Attachments',
  'general.view': 'View',
  'general.save': 'Save',
  'general.unexpected_error': 'Unexpected Error!',
};
const mockT = (key: string, params: {[key: string]: string} = {}): string =>
  (mockLangStrings[key] ?? key).replace(
    /{(\w+)}/g,
    (_, name) => params[name] ?? '',
  );

const exception = (data: object) => ({
  id: 1,
  employee: {empNumber: 3, firstName: 'Ann', lastName: 'Lee'},
  date: '2027-01-07',
  category: 'PERSONAL',
  reason: 'Doctor visit',
  makeupDate: '2027-01-09',
  status: 'PENDING',
  raisedByHr: false,
  decisionComment: null,
  cancelReason: null,
  createdAt: '2027-01-06T04:30:00Z',
  decidedAt: null,
  decidedBy: null,
  ...data,
});
// As the API sends them with pendingFirst: pending first
const EXCEPTIONS = [
  exception({}),
  exception({
    id: 2,
    employee: {empNumber: 4, firstName: 'Bob', lastName: 'Roy'},
    date: '2027-01-12',
    status: 'APPROVED_WAIVED',
    makeupDate: null,
  }),
];

const FieldStub = {
  name: 'FieldStub',
  props: ['label', 'type', 'options', 'modelValue', 'optionLabel'],
  emits: ['update:modelValue'],
  template: '<div class="field" :data-label="label"><slot /></div>',
};
const ButtonStub = {
  props: ['label'],
  emits: ['click'],
  template: '<button @click="$emit(\'click\')">{{ label }}</button>',
};
const slot = {template: '<div><slot /></div>'};

const mountPage = async (
  isHr: boolean,
  authEmpNumber: number | null = 6,
  props: object = {},
) => {
  const wrapper = mount(Requests, {
    props: {
      isHr,
      isViewer: !isHr,
      canSeeExceptions: true,
      authEmpNumber,
      ...props,
    },
    global: {
      mocks: {
        $t: mockT,
        $toast: {updateSuccess: jest.fn(), saveSuccess: jest.fn()},
      },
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
        'oxd-button': ButtonStub,
        'oxd-pagination': true,
        'table-header': true,
        'hometown-tab': {
          props: ['isHr', 'isViewer'],
          template: '<div class="hometown-tab-stub" />',
        },
      },
    },
  });
  await flushPromises();
  return wrapper;
};

// eslint-disable-next-line @typescript-eslint/no-explicit-any
const field = (wrapper: VueWrapper<any>, label: string) => {
  // The last match: a dialog renders after the filters
  const found = wrapper
    .findAllComponents(FieldStub)
    .filter((item) => item.props('label') === label)
    .pop();
  if (!found) throw new Error(`No field ${label}`);
  return found;
};

// eslint-disable-next-line @typescript-eslint/no-explicit-any
const open = async (wrapper: VueWrapper<any>, row: number) => {
  await wrapper
    .findAll('.wfo-exception-row')
    [row].find('.wfo-view')
    .trigger('click');
  await flushPromises();
};

const listCalls = () =>
  mockGetAll.mock.calls.filter(([path]) => path === '/api/v2/wfo/exceptions');

describe('orangehrmWfoPlugin/pages/Requests.vue', () => {
  beforeEach(() => {
    Object.assign(window, {appGlobal: {baseUrl: '', publicPath: ''}});
    mockGetAll.mockReset();
    mockUpdate.mockReset();
    mockCreate.mockReset();
    mockUpdate.mockResolvedValue({data: {data: {}}});
    mockCreate.mockResolvedValue({data: {data: {}}});
    mockGetAll.mockImplementation((path: string) => {
      if (path === '/api/v2/wfo/exceptions') {
        return Promise.resolve({data: {data: EXCEPTIONS, meta: {total: 2}}});
      }
      if (path === '/api/v2/wfo/exceptions/1/attachments') {
        return Promise.resolve({data: {data: [{id: 7, fileName: 'note.pdf'}]}});
      }
      if (path === '/api/v2/wfo/history') {
        return Promise.resolve({
          data: {
            data: [
              {
                id: 5,
                action: 'CREATE',
                newValue: {status: 'PENDING'},
                createdAt: '2027-01-06T04:30:00Z',
                user: {id: 2, name: 'Ann Lee'},
              },
            ],
          },
        });
      }
      return Promise.resolve({data: {data: [], meta: {total: 0}}});
    });
  });

  test('HR and viewers get the Exceptions and Home town tabs, Exceptions open', async () => {
    const wrapper = await mountPage(true);
    const tabs = wrapper.findAll('.wfo-tab').map((tab) => tab.text());
    expect(tabs).toEqual(['Exceptions', 'Home Town']);
    expect(wrapper.find('.hometown-tab-stub').exists()).toBe(false);
    await wrapper.findAll('.wfo-tab')[1].trigger('click');
    expect(wrapper.find('.hometown-tab-stub').exists()).toBe(true);
    expect(wrapper.find('.wfo-exception-row').exists()).toBe(false);
  });

  test('?tab=hometown opens the Home town tab', async () => {
    window.history.pushState({}, '', '/wfo/viewRequests?tab=hometown');
    try {
      const wrapper = await mountPage(true);
      expect(wrapper.find('.hometown-tab-stub').exists()).toBe(true);
      expect(wrapper.find('.wfo-exception-row').exists()).toBe(false);
    } finally {
      window.history.pushState({}, '', '/');
    }
  });

  test('a supervisor-only user sees only the Home town tab and never loads exceptions', async () => {
    const wrapper = await mountPage(false, 6, {
      isViewer: false,
      canSeeExceptions: false,
    });
    expect(wrapper.findAll('.wfo-tab').map((tab) => tab.text())).toEqual([
      'Home Town',
    ]);
    expect(wrapper.find('.hometown-tab-stub').exists()).toBe(true);
    expect(wrapper.find('.wfo-exception-row').exists()).toBe(false);
    expect(listCalls()).toHaveLength(0);
  });

  test('asks for pending first and lists in that order', async () => {
    const wrapper = await mountPage(true);
    expect(listCalls()[0][1]).toEqual(
      expect.objectContaining({pendingFirst: true, limit: 50, offset: 0}),
    );
    const rows = wrapper.findAll('.wfo-exception-row');
    expect(rows).toHaveLength(2);
    expect(rows[0].text()).toContain('Ann Lee');
    expect(rows[0].text()).toContain('Exception pending');
    expect(rows[1].text()).toContain('Approved, waived');
  });

  test('filters by status, category, date range and location', async () => {
    const wrapper = await mountPage(true);
    field(wrapper, 'Status').vm.$emit('update:modelValue', {id: 'PENDING'});
    field(wrapper, 'Category').vm.$emit('update:modelValue', {id: 'ILLNESS'});
    field(wrapper, 'From Date').vm.$emit('update:modelValue', '2027-01-01');
    field(wrapper, 'To Date').vm.$emit('update:modelValue', '2027-01-31');
    field(wrapper, 'Location').vm.$emit('update:modelValue', {id: 1});
    // The filter form's search (submit-valid) runs the query
    await (
      wrapper.findComponent(ExceptionsTab).vm as unknown as {
        execQuery: () => Promise<void>;
      }
    ).execQuery();
    await flushPromises();
    expect(listCalls().pop()?.[1]).toEqual(
      expect.objectContaining({
        pendingFirst: true,
        status: 'PENDING',
        category: 'ILLNESS',
        fromDate: '2027-01-01',
        toDate: '2027-01-31',
        locationId: 1,
      }),
    );
  });

  test('the detail shows attachments and history; viewers see no action buttons', async () => {
    const wrapper = await mountPage(false);
    expect(wrapper.find('.wfo-raise').exists()).toBe(false);
    await open(wrapper, 0);
    const link = wrapper.find('.wfo-attachment-link');
    expect(link.text()).toBe('note.pdf');
    expect(link.attributes('href')).toBe('/wfo/attachments/7?view=1');
    expect(mockGetAll).toHaveBeenCalledWith('/api/v2/wfo/history', {
      entity: 'exception',
      entityId: 1,
      limit: 50,
    });
    expect(wrapper.find('.wfo-history').text()).toContain('Ann Lee');
    expect(wrapper.find('.wfo-history').text()).toContain('Exception pending');
    ['.wfo-approve-makeup', '.wfo-approve-waived', '.wfo-reject'].forEach(
      (selector) => expect(wrapper.find(selector).exists()).toBe(false),
    );
  });

  test('the detail dialog is wide, labelled, says None without attachments and uses the wfo history key', async () => {
    const defaultGetAll = mockGetAll.getMockImplementation();
    mockGetAll.mockImplementation((path: string, params: object) =>
      path === '/api/v2/wfo/exceptions/1/attachments'
        ? Promise.resolve({data: {data: []}})
        : defaultGetAll?.(path, params),
    );
    const wrapper = await mountPage(false);
    await open(wrapper, 0);
    expect(wrapper.find('.dialog').classes()).toContain('wfo-exception-dialog');
    expect(wrapper.findAll('.wfo-detail-label').length).toBeGreaterThan(5);
    const labels = wrapper.findAll('.wfo-detail-label').map((l) => l.text());
    expect(labels).toContain('Attachments');
    expect(wrapper.find('.wfo-attachments-none').text()).toBe('None');
    const heading = wrapper.find('.wfo-history-title').text();
    expect(heading).toBe('History');
    expect(wrapper.text()).not.toContain('recruitment.');
  });

  test('recent exceptions of the employee: limit 9, current one removed, at most 8', async () => {
    const others = Array.from({length: 9}, (_, i) =>
      exception({
        id: 10 + i,
        date: `2026-12-${String(i + 1).padStart(2, '0')}`,
        status: 'APPROVED_WAIVED',
        makeupDate: null,
        decidedBy: {id: 1, name: 'Hr Person'},
      }),
    );
    const defaultGetAll = mockGetAll.getMockImplementation();
    mockGetAll.mockImplementation((path: string, params: {limit?: number}) =>
      path === '/api/v2/wfo/exceptions' && params.limit === 9
        ? Promise.resolve({
            data: {data: [exception({}), ...others], meta: {total: 10}},
          })
        : defaultGetAll?.(path, params),
    );
    const wrapper = await mountPage(false);
    await open(wrapper, 0);
    expect(
      listCalls().some(
        ([, params]) => params.empNumber === 3 && params.limit === 9,
      ),
    ).toBe(true);
    expect(wrapper.find('.wfo-recent-title').text()).toBe(
      'Recent exceptions for this employee',
    );
    const rows = wrapper.findAll('.wfo-recent-row');
    expect(rows).toHaveLength(8);
    expect(rows.map((r) => r.text()).join()).not.toContain('d:2027-01-07');
    expect(rows[0].text()).toContain('d:2026-12-01');
    expect(rows[0].text()).toContain('Hr Person');
  });

  test('no other exceptions: says so', async () => {
    const defaultGetAll = mockGetAll.getMockImplementation();
    mockGetAll.mockImplementation((path: string, params: {limit?: number}) =>
      path === '/api/v2/wfo/exceptions' && params.limit === 9
        ? Promise.resolve({data: {data: [exception({})], meta: {total: 1}}})
        : defaultGetAll?.(path, params),
    );
    const wrapper = await mountPage(false);
    await open(wrapper, 0);
    expect(wrapper.find('.wfo-recent-row').exists()).toBe(false);
    expect(wrapper.find('.wfo-recent-empty').text()).toBe(
      'No other exceptions',
    );
  });

  test('recent exceptions failing to load: an error line, not "No other exceptions"', async () => {
    const defaultGetAll = mockGetAll.getMockImplementation();
    mockGetAll.mockImplementation((path: string, params: {limit?: number}) =>
      path === '/api/v2/wfo/exceptions' && params.limit === 9
        ? Promise.reject(new Error('500'))
        : defaultGetAll?.(path, params),
    );
    const wrapper = await mountPage(false);
    await open(wrapper, 0);
    expect(wrapper.find('.wfo-recent-empty').exists()).toBe(false);
    expect(wrapper.find('.wfo-recent-error').text()).toBe('Unexpected Error!');
  });

  test('attachments failing to load: an error line, not "None"', async () => {
    const defaultGetAll = mockGetAll.getMockImplementation();
    mockGetAll.mockImplementation((path: string, params: object) =>
      path === '/api/v2/wfo/exceptions/1/attachments'
        ? Promise.reject(new Error('500'))
        : defaultGetAll?.(path, params),
    );
    const wrapper = await mountPage(false);
    await open(wrapper, 0);
    await new Promise((resolve) => setTimeout(resolve, 0));
    expect(wrapper.find('.wfo-attachments-none').exists()).toBe(false);
    expect(wrapper.find('.wfo-attachments-error').text()).toBe(
      'Unexpected Error!',
    );
  });

  test('HR sees no action buttons on their own exception', async () => {
    const wrapper = await mountPage(true, 3);
    await open(wrapper, 0);
    [
      '.wfo-approve-makeup',
      '.wfo-approve-waived',
      '.wfo-reject',
      '.wfo-cancel-exception',
    ].forEach((selector) =>
      expect(wrapper.find(selector).exists()).toBe(false),
    );
    await wrapper.find('.dialog button').trigger('click');
    await flushPromises();
    // Someone else's approved one can still be cancelled
    await open(wrapper, 1);
    expect(wrapper.find('.wfo-cancel-exception').exists()).toBe(true);
  });

  test('attachments failing to load: an empty list, no unhandled rejection', async () => {
    const unhandled = jest.fn();
    // eslint-disable-next-line @typescript-eslint/no-explicit-any
    const nodeProcess = (globalThis as any).process;
    nodeProcess.on('unhandledRejection', unhandled);
    const defaultGetAll = mockGetAll.getMockImplementation();
    mockGetAll.mockImplementation((path: string, params: object) =>
      path === '/api/v2/wfo/exceptions/1/attachments'
        ? Promise.reject(new Error('500'))
        : defaultGetAll?.(path, params),
    );
    try {
      const wrapper = await mountPage(false);
      await open(wrapper, 0);
      await new Promise((resolve) => setTimeout(resolve, 0));
      expect(wrapper.find('.wfo-attachment-link').exists()).toBe(false);
      expect(wrapper.find('.wfo-history').text()).toContain('Ann Lee');
      expect(unhandled).not.toHaveBeenCalled();
    } finally {
      nodeProcess.off('unhandledRejection', unhandled);
    }
  });

  test('HR approves as make-up with a changed make-up date', async () => {
    const wrapper = await mountPage(true);
    await open(wrapper, 0);
    expect(field(wrapper, 'Make-up Date').props('modelValue')).toBe(
      '2027-01-09',
    );
    field(wrapper, 'Make-up Date').vm.$emit('update:modelValue', '2027-01-14');
    field(wrapper, 'Comment').vm.$emit('update:modelValue', 'Fine');
    await flushPromises();
    const before = listCalls().length;
    await wrapper.find('.wfo-approve-makeup').trigger('click');
    await flushPromises();
    expect(mockUpdate).toHaveBeenCalledWith('/api/v2/wfo/exceptions', 1, {
      status: 'APPROVED_MAKEUP',
      comment: 'Fine',
      makeupDate: '2027-01-14',
    });
    // The list reloads and the detail closes
    expect(listCalls().length).toBe(before + 1);
    expect(wrapper.find('.wfo-approve-makeup').exists()).toBe(false);
  });

  test('HR approves as waived', async () => {
    const wrapper = await mountPage(true);
    await open(wrapper, 0);
    await wrapper.find('.wfo-approve-waived').trigger('click');
    await flushPromises();
    expect(mockUpdate).toHaveBeenCalledWith('/api/v2/wfo/exceptions', 1, {
      status: 'APPROVED_WAIVED',
      comment: null,
    });
  });

  test('reject requires a comment', async () => {
    const wrapper = await mountPage(true);
    await open(wrapper, 0);
    await wrapper.find('.wfo-reject').trigger('click');
    await flushPromises();
    expect(mockUpdate).not.toHaveBeenCalled();
    expect(wrapper.find('.wfo-field-error').text()).toBe('Required');

    field(wrapper, 'Comment').vm.$emit('update:modelValue', 'Not a reason');
    await flushPromises();
    await wrapper.find('.wfo-reject').trigger('click');
    await flushPromises();
    expect(mockUpdate).toHaveBeenCalledWith('/api/v2/wfo/exceptions', 1, {
      status: 'REJECTED',
      comment: 'Not a reason',
    });
  });

  test('cancelling an approved exception requires a reason', async () => {
    const wrapper = await mountPage(true);
    await open(wrapper, 1);
    expect(wrapper.find('.wfo-approve-makeup').exists()).toBe(false);
    await wrapper.find('.wfo-cancel-exception').trigger('click');
    await flushPromises();
    expect(mockUpdate).not.toHaveBeenCalled();
    expect(wrapper.find('.wfo-field-error').text()).toBe('Required');

    field(wrapper, 'Cancellation Reason').vm.$emit(
      'update:modelValue',
      'Raised by mistake',
    );
    await flushPromises();
    await wrapper.find('.wfo-cancel-exception').trigger('click');
    await flushPromises();
    expect(mockUpdate).toHaveBeenCalledWith('/api/v2/wfo/exceptions', 2, {
      status: 'CANCELLED',
      reason: 'Raised by mistake',
    });
  });

  test("shows the API's message when the decision is refused", async () => {
    mockUpdate.mockRejectedValue({
      status: 422,
      data: {
        error: {
          message: 'The make-up date must be a work day',
          data: {invalidParamKeys: ['makeupDate']},
        },
      },
    });
    const wrapper = await mountPage(true);
    await open(wrapper, 0);
    await wrapper.find('.wfo-approve-makeup').trigger('click');
    await flushPromises();
    expect(wrapper.find('.wfo-field-error').text()).toBe(
      'The make-up date must be a work day',
    );
  });

  test('HR raises an exception on behalf of an employee and decides it at once', async () => {
    const wrapper = await mountPage(true);
    await wrapper.find('.wfo-raise').trigger('click');
    await flushPromises();
    const raise = wrapper.find('.wfo-raise-dialog');
    expect(raise.exists()).toBe(true);
    field(wrapper, 'Employee Name').vm.$emit('update:modelValue', {
      id: 3,
      label: 'Ann Lee',
    });
    field(wrapper, 'Date').vm.$emit('update:modelValue', '2027-01-07');
    field(wrapper, 'Category').vm.$emit('update:modelValue', {id: 'OFFICIAL'});
    field(wrapper, 'Reason').vm.$emit('update:modelValue', 'Client visit');
    field(wrapper, 'Decision').vm.$emit('update:modelValue', {
      id: 'APPROVED_WAIVED',
    });
    await flushPromises();
    await wrapper.find('.wfo-raise-save').trigger('click');
    await flushPromises();
    expect(mockCreate).toHaveBeenCalledWith('/api/v2/wfo/exceptions', {
      empNumber: 3,
      date: '2027-01-07',
      category: 'OFFICIAL',
      reason: 'Client visit',
      makeupDate: null,
      decision: 'APPROVED_WAIVED',
      comment: null,
    });
  });

  test('raising needs the employee, date, category and reason', async () => {
    const wrapper = await mountPage(true);
    await wrapper.find('.wfo-raise').trigger('click');
    await flushPromises();
    await wrapper.find('.wfo-raise-save').trigger('click');
    await flushPromises();
    expect(mockCreate).not.toHaveBeenCalled();
    expect(wrapper.findAll('.wfo-raise-dialog .wfo-field-error')).toHaveLength(
      4,
    );
  });
});
