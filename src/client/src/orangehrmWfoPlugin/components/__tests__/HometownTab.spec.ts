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
import {$t} from '@/orangehrmWfoPlugin/util/__tests__/helpers/wfoLang';
import HometownTab from '../HometownTab.vue';

const mockGetAll = jest.fn();
const mockLookups = jest.fn();

jest.mock('@ohrm/oxd', () => ({
  OxdDialog: {template: '<div class="dialog"><slot /></div>'},
}));
jest.mock('@/orangehrmWfoPlugin/util/useWfoDate', () => ({
  __esModule: true,
  default: () => ({formatApiDate: (date: string) => (date ? `d:${date}` : '')}),
}));
jest.mock('@/orangehrmWfoPlugin/util/lookups', () => ({
  loadWfoLookups: () => mockLookups(),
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

const REQUESTS = [
  {
    id: 1,
    employee: {empNumber: 3, firstName: 'Rahul', lastName: 'Deshmukh'},
    requestedFrom: '2027-02-01',
    requestedTo: '2027-03-15',
    fromDate: '2027-02-01',
    toDate: '2027-03-15',
    workDays: 31,
    homeTown: 'Nagpur',
    reason: 'Surgery',
    status: 'PENDING',
    source: 'EMPLOYEE',
    consulted: [],
    decisionComment: null,
    decidedBy: null,
    decidedAt: null,
    createdAt: '2027-01-20T04:30:00Z',
    attachmentCount: 0,
  },
];

const FieldStub = {
  name: 'FieldStub',
  props: ['label', 'type', 'options', 'modelValue'],
  emits: ['update:modelValue'],
  template: '<div class="field" :data-label="label"><slot /></div>',
};
const ButtonStub = {
  props: ['label'],
  emits: ['click'],
  template: '<button @click="$emit(\'click\')">{{ label }}</button>',
};
const slot = {template: '<div><slot /></div>'};

const mountTab = async (props: object) => {
  const wrapper = mount(HometownTab, {
    props: {isHr: false, isViewer: false, authEmpNumber: 6, ...props},
    global: {
      mocks: {$t, $toast: {updateSuccess: jest.fn(), saveSuccess: jest.fn()}},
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
        'hometown-detail': true,
        'hometown-record': true,
      },
    },
  });
  await flushPromises();
  return wrapper;
};

// eslint-disable-next-line @typescript-eslint/no-explicit-any
const labels = (wrapper: VueWrapper<any>) =>
  wrapper.findAllComponents(FieldStub).map((item) => item.props('label'));

const listCalls = () =>
  mockGetAll.mock.calls.filter(
    ([path]) => path === '/api/v2/wfo/hometown-requests',
  );

describe('orangehrmWfoPlugin/components/HometownTab.vue', () => {
  beforeEach(() => {
    Object.assign(window, {appGlobal: {baseUrl: '', publicPath: ''}});
    mockGetAll.mockReset();
    mockLookups.mockReset();
    mockLookups.mockResolvedValue({locations: [{id: 1, name: 'Pune'}]});
    mockGetAll.mockResolvedValue({data: {data: REQUESTS, meta: {total: 1}}});
  });

  test('HR sees Record period and the full filters', async () => {
    const wrapper = await mountTab({isHr: true});
    expect(wrapper.find('.wfo-hometown-record').exists()).toBe(true);
    expect(labels(wrapper)).toEqual([
      'Status',
      'Employee Name',
      'From Date',
      'To Date',
      'Location',
    ]);
    expect(mockLookups).toHaveBeenCalled();
  });

  test('lists pending first with employee, dates, work days, home town and status', async () => {
    const wrapper = await mountTab({isHr: true});
    expect(listCalls()[0][1]).toEqual(
      expect.objectContaining({pendingFirst: true, limit: 50, offset: 0}),
    );
    const row = wrapper.find('.wfo-hometown-row');
    ['Rahul Deshmukh', 'd:2027-02-01', 'd:2027-03-15', '31', 'Nagpur'].forEach(
      (text) => expect(row.text()).toContain(text),
    );
    expect(row.text()).toContain('Request pending');
  });

  test('a sent-back request reads Needs information, and the status filter offers it', async () => {
    mockGetAll.mockResolvedValue({
      data: {
        data: [{...REQUESTS[0], status: 'INFO_REQUESTED'}],
        meta: {total: 1},
      },
    });
    const wrapper = await mountTab({isHr: true});
    expect(wrapper.find('.wfo-hometown-row').text()).toContain(
      'Needs information',
    );
    const options = wrapper
      .findAllComponents(FieldStub)
      .find((item) => item.props('label') === 'Status')
      ?.props('options') as {id: string; label: string}[];
    expect(options).toContainEqual({
      id: 'INFO_REQUESTED',
      label: 'Needs information',
    });
  });

  test('a viewer reads with the full filters but cannot record', async () => {
    const wrapper = await mountTab({isViewer: true});
    expect(wrapper.find('.wfo-hometown-record').exists()).toBe(false);
    expect(labels(wrapper)).toContain('Employee Name');
  });

  test('a supervisor sees no Record button and no employee or location filter (no lookups they cannot read)', async () => {
    const wrapper = await mountTab({});
    expect(wrapper.find('.wfo-hometown-record').exists()).toBe(false);
    expect(labels(wrapper)).toEqual(['Status', 'From Date', 'To Date']);
    expect(mockLookups).not.toHaveBeenCalled();
    expect(wrapper.find('.wfo-hometown-row').exists()).toBe(true);
  });

  test('filters by status, employee, dates and location', async () => {
    const wrapper = await mountTab({isHr: true});
    const field = (label: string) =>
      wrapper
        .findAllComponents(FieldStub)
        .find((item) => item.props('label') === label);
    field('Status')?.vm.$emit('update:modelValue', {id: 'APPROVED'});
    field('Employee Name')?.vm.$emit('update:modelValue', {id: 3});
    field('From Date')?.vm.$emit('update:modelValue', '2027-01-01');
    field('To Date')?.vm.$emit('update:modelValue', '2027-03-31');
    field('Location')?.vm.$emit('update:modelValue', {id: 1});
    await (
      wrapper.vm as unknown as {execQuery: () => Promise<void>}
    ).execQuery();
    await flushPromises();
    expect(listCalls().pop()?.[1]).toEqual(
      expect.objectContaining({
        pendingFirst: true,
        status: 'APPROVED',
        empNumber: 3,
        fromDate: '2027-01-01',
        toDate: '2027-03-31',
        locationId: 1,
      }),
    );
  });
});
