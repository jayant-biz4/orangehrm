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
import MyHometownRequests from '../MyHometownRequests.vue';

const mockGetAll = jest.fn();
const mockUpdate = jest.fn();
const mockConfirm = jest.fn();

jest.mock('@ohrm/oxd', () => ({}));
jest.mock('@/orangehrmWfoPlugin/util/useWfoDate', () => ({
  __esModule: true,
  default: () => ({formatApiDate: (date: string) => (date ? `d:${date}` : '')}),
}));
jest.mock('@/orangehrmWfoPlugin/util/wfo', () => ({
  ...jest.requireActual('@/orangehrmWfoPlugin/util/wfo'),
  wfoToday: () => '2027-01-10',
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
  },
}));

const row = (data: object) => ({
  id: 1,
  employee: {empNumber: 3, firstName: 'Ann', lastName: 'Lee'},
  requestedFrom: '2027-02-01',
  requestedTo: '2027-03-15',
  fromDate: '2027-02-01',
  toDate: '2027-03-15',
  workDays: 31,
  homeTown: 'Nagpur',
  reason: 'Surgery',
  status: 'PENDING',
  source: 'EMPLOYEE',
  decisionComment: null,
  decidedBy: null,
  decidedAt: null,
  createdAt: '2027-01-05T04:30:00Z',
  attachmentCount: 0,
  ...data,
});
const ROWS = [
  row({}),
  row({
    id: 2,
    status: 'APPROVED',
    fromDate: '2027-01-20',
    toDate: '2027-01-24',
  }),
  row({
    id: 3,
    status: 'APPROVED',
    fromDate: '2027-01-06',
    toDate: '2027-01-12',
  }),
  row({id: 4, status: 'REJECTED', source: 'HR'}),
  row({id: 5, status: 'INFO_REQUESTED'}),
];

const mountList = async () => {
  const wrapper = mount(MyHometownRequests, {
    global: {
      mocks: {$t, $toast: {updateSuccess: jest.fn()}},
      stubs: {
        'oxd-text': {
          props: ['tag'],
          template: '<component :is="tag || \'div\'"><slot /></component>',
        },
        'oxd-divider': true,
        'oxd-pagination': true,
        'hometown-apply': {
          props: ['request'],
          emits: ['saved', 'close'],
          template: '<div class="apply-stub" />',
        },
        'hometown-detail': {
          props: ['request', 'mine'],
          template: '<div class="detail-stub" />',
        },
        'confirmation-dialog': {
          template: '<div />',
          methods: {showDialog: () => mockConfirm()},
        },
      },
    },
  });
  await flushPromises();
  return wrapper;
};

const listCalls = () =>
  mockGetAll.mock.calls.filter(
    ([path]) => path === '/api/v2/wfo/my/hometown-requests',
  );

describe('orangehrmWfoPlugin/components/MyHometownRequests.vue', () => {
  beforeEach(() => {
    Object.assign(window, {appGlobal: {baseUrl: '', publicPath: ''}});
    mockGetAll.mockReset();
    mockUpdate.mockReset();
    mockConfirm.mockReset();
    mockGetAll.mockResolvedValue({data: {data: ROWS, meta: {total: 5}}});
    mockUpdate.mockResolvedValue({data: {data: {}}});
    mockConfirm.mockResolvedValue('ok');
  });

  test('lists the own requests with from, to, home town and status', async () => {
    const wrapper = await mountList();
    const rows = wrapper.findAll('.wfo-my-hometown-row');
    expect(rows).toHaveLength(5);
    ['d:2027-02-01', 'd:2027-03-15', 'Nagpur', 'Request pending'].forEach(
      (text) => expect(rows[0].text()).toContain(text),
    );
  });

  test('cancel: pending, or approved before it starts', async () => {
    const wrapper = await mountList();
    const cancels = wrapper
      .findAll('.wfo-my-hometown-row')
      .map((item) => item.find('.wfo-cancel').exists());
    expect(cancels).toEqual([true, true, false, false, true]);
  });

  test('cancelling asks first, then reloads', async () => {
    const wrapper = await mountList();
    const before = listCalls().length;
    await wrapper.find('.wfo-cancel').trigger('click');
    await flushPromises();
    expect(mockUpdate).toHaveBeenCalledWith(
      '/api/v2/wfo/my/hometown-requests',
      1,
      {action: 'CANCEL'},
    );
    expect(listCalls().length).toBe(before + 1);
  });

  test('declining the confirmation cancels nothing', async () => {
    mockConfirm.mockResolvedValue('cancel');
    const wrapper = await mountList();
    await wrapper.find('.wfo-cancel').trigger('click');
    await flushPromises();
    expect(mockUpdate).not.toHaveBeenCalled();
  });

  test('only a sent-back request has Resubmit, which opens the form prefilled and reloads on save', async () => {
    const wrapper = await mountList();
    const resubmits = wrapper
      .findAll('.wfo-my-hometown-row')
      .map((item) => item.find('.wfo-resubmit').exists());
    expect(resubmits).toEqual([false, false, false, false, true]);
    expect(wrapper.findAll('.wfo-my-hometown-row')[4].text()).toContain(
      'Needs information',
    );
    expect(wrapper.find('.apply-stub').exists()).toBe(false);
    await wrapper.find('.wfo-resubmit').trigger('click');
    expect(wrapper.find('.apply-stub').exists()).toBe(true);
    const before = listCalls().length;
    await (
      wrapper.vm as unknown as {onResubmitted: () => Promise<void>}
    ).onResubmitted();
    await flushPromises();
    expect(listCalls().length).toBe(before + 1);
    expect(wrapper.find('.apply-stub').exists()).toBe(false);
  });

  test('view opens the own detail', async () => {
    const wrapper = await mountList();
    await wrapper.find('.wfo-view').trigger('click');
    expect(wrapper.find('.detail-stub').exists()).toBe(true);
  });
});
