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
import ClientPostingsTab from '../ClientPostingsTab.vue';

const mockGetAll = jest.fn();
const mockCreate = jest.fn();
const mockUpdate = jest.fn();
const mockDeleteAll = jest.fn();
const mockSetIgnorePath = jest.fn();
const mockShowError = jest.fn();
const mockConfirm = jest.fn();
const mockSaveSuccess = jest.fn();
const mockUpdateSuccess = jest.fn();
const mockDeleteSuccess = jest.fn();

jest.mock('@ohrm/oxd', () => ({
  OxdDialog: {template: '<div class="dialog"><slot /></div>'},
}));
jest.mock('@/core/util/composable/useToast', () => ({
  __esModule: true,
  default: () => ({noRecordsFound: jest.fn(), error: jest.fn()}),
}));
jest.mock('@/core/util/composable/useDateFormat', () => ({
  __esModule: true,
  default: () => ({userDateFormat: 'yyyy-MM-dd'}),
}));
jest.mock('@/core/util/validation/rules', () => ({
  required: (value: unknown) => !!value || 'Required',
  validDateFormat: () => () => true,
  shouldNotExceedCharLength: () => () => true,
  endDateShouldBeAfterStartDate: () => () => true,
}));
jest.mock('@/orangehrmWfoPlugin/util/wfo', () => ({
  ...jest.requireActual('@/orangehrmWfoPlugin/util/wfo'),
  wfoToday: () => '2027-01-12',
}));
jest.mock('@/orangehrmWfoPlugin/util/useWfoDate', () => ({
  __esModule: true,
  default: () => ({formatApiDate: (date: string) => date}),
}));
jest.mock('@/orangehrmWfoPlugin/util/useWfoError', () => ({
  __esModule: true,
  default: () => ({showError: mockShowError, handleError: jest.fn()}),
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
    create(data: object) {
      return mockCreate(this.path, data);
    }
    update(id: number, data: object) {
      return mockUpdate(id, data);
    }
    deleteAll(data: object) {
      return mockDeleteAll(data);
    }
  },
}));

// eslint-disable-next-line @typescript-eslint/no-explicit-any
(window as any).appGlobal = {baseUrl: 'http://x'};

const posting = (data: object) => ({
  id: 1,
  empNumber: 5,
  fromDate: '2027-01-05',
  toDate: '2027-01-20',
  clientName: 'Acme, Mumbai',
  note: 'Onsite',
  employee: {
    empNumber: 5,
    employeeId: 'E5',
    firstName: 'Ann',
    lastName: 'Lee',
    terminationId: null,
  },
  ...data,
});
const ROWS = [
  posting({id: 1}),
  posting({id: 2, fromDate: '2027-02-01', toDate: '2027-02-10', note: null}),
  posting({id: 3, fromDate: '2026-11-01', toDate: '2026-11-30'}),
  posting({id: 4, fromDate: '2027-01-02', toDate: null}),
];

const InputStub = {
  props: ['modelValue'],
  template: '<input :value="modelValue" />',
};
const ButtonStub = {
  props: ['label'],
  template: '<button type="button">{{ label }}</button>',
};

const mountTab = async () => {
  mockGetAll.mockImplementation(() =>
    Promise.resolve({data: {data: ROWS, meta: {total: 4}}}),
  );
  const wrapper = mount(ClientPostingsTab, {
    global: {
      mocks: {
        $t,
        $toast: {
          saveSuccess: mockSaveSuccess,
          updateSuccess: mockUpdateSuccess,
          deleteSuccess: mockDeleteSuccess,
        },
      },
      stubs: {
        'oxd-input-field': InputStub,
        'date-input': InputStub,
        'oxd-button': ButtonStub,
        'wfo-employee-autocomplete': InputStub,
        'delete-confirmation': {
          template: '<div />',
          methods: {showDialog: () => mockConfirm()},
        },
      },
    },
  });
  await flushPromises();
  return wrapper;
};

describe('orangehrmWfoPlugin/components/ClientPostingsTab.vue', () => {
  beforeEach(() => jest.clearAllMocks());

  test('the list loads the current postings, 50 a page', async () => {
    await mountTab();
    expect(mockGetAll).toHaveBeenCalledWith('/api/v2/wfo/client-postings', {
      status: 'current',
      limit: 50,
      offset: 0,
    });
    expect(mockSetIgnorePath).toHaveBeenCalledWith(
      '/api/v2/wfo/client-postings',
      '/wfo/client-postings',
    );
  });

  test('shows the hint line', async () => {
    const wrapper = await mountTab();
    expect(wrapper.text()).toContain(
      'Posted employees are exempt from office days for these dates.',
    );
  });

  test('rows show employee, dates, open-ended and a status pill', async () => {
    const wrapper = await mountTab();
    const rows = wrapper.findAll('tbody tr');
    expect(rows).toHaveLength(4);
    expect(rows[0].text()).toContain('Ann Lee');
    expect(rows[0].text()).toContain('E5');
    expect(rows[0].text()).toContain('Acme, Mumbai');
    expect(rows[0].find('.wfo-pill').classes()).toContain('--current');
    expect(rows[1].find('.wfo-pill').classes()).toContain('--upcoming');
    expect(rows[2].find('.wfo-pill').classes()).toContain('--past');
    expect(rows[3].text()).toContain('Open-ended');
  });

  test('End only for current/upcoming postings that are not already over', async () => {
    const wrapper = await mountTab();
    const rows = wrapper.findAll('tbody tr');
    expect(rows[0].find('.wfo-posting-end').exists()).toBe(true);
    expect(rows[1].find('.wfo-posting-end').exists()).toBe(true);
    expect(rows[2].find('.wfo-posting-end').exists()).toBe(false);
    expect(rows[3].find('.wfo-posting-end').exists()).toBe(true);
    expect(rows[2].find('.wfo-posting-delete').exists()).toBe(true);
  });

  test('a status chip reloads with that status and is pressed', async () => {
    const wrapper = await mountTab();
    const chips = wrapper.findAll('.wfo-chip');
    expect(chips.map((chip) => chip.text())).toEqual([
      'Current',
      'Upcoming',
      'Past',
      'All postings',
    ]);
    expect(chips[0].attributes('aria-pressed')).toBe('true');
    await chips[2].trigger('click');
    await flushPromises();
    expect(mockGetAll).toHaveBeenLastCalledWith('/api/v2/wfo/client-postings', {
      status: 'past',
      limit: 50,
      offset: 0,
    });
    expect(chips[2].attributes('aria-pressed')).toBe('true');
    expect(chips[0].attributes('aria-pressed')).toBe('false');
  });

  test('the employee filter narrows the list', async () => {
    const wrapper = await mountTab();
    await wrapper.setData({employee: {id: 5, label: 'Ann Lee'}});
    await flushPromises();
    expect(mockGetAll).toHaveBeenLastCalledWith('/api/v2/wfo/client-postings', {
      status: 'current',
      empNumber: 5,
      limit: 50,
      offset: 0,
    });
  });

  test('Add requires To', async () => {
    const wrapper = await mountTab();
    // eslint-disable-next-line @typescript-eslint/no-explicit-any
    const vm = wrapper.vm as any;
    expect(vm.rules.toDate[0](null)).not.toBe(true);
    expect(vm.rules.toDate[0]('2027-02-01')).toBe(true);
  });

  test('Add posts the posting, toasts and reloads', async () => {
    mockCreate.mockResolvedValue({data: {data: {}}});
    const wrapper = await mountTab();
    await wrapper.find('.wfo-posting-add').trigger('click');
    await wrapper.setData({
      form: {
        employee: {id: 5, label: 'Ann Lee'},
        clientName: ' Acme ',
        fromDate: '2027-01-05',
        toDate: '2027-01-20',
        note: '',
      },
    });
    // eslint-disable-next-line @typescript-eslint/no-explicit-any
    await (wrapper.vm as any).onAdd();
    await flushPromises();
    expect(mockCreate).toHaveBeenCalledWith('/api/v2/wfo/client-postings', {
      empNumber: 5,
      clientName: 'Acme',
      fromDate: '2027-01-05',
      toDate: '2027-01-20',
      note: null,
    });
    expect(mockSaveSuccess).toHaveBeenCalled();
    expect(mockGetAll).toHaveBeenCalledTimes(2);
    expect(wrapper.find('.wfo-posting-add-dialog').exists()).toBe(false);
  });

  test('a 422 on Add shows the server message once and keeps the dialog', async () => {
    mockCreate.mockRejectedValue({
      status: 422,
      data: {error: {message: 'Overlaps another posting'}},
    });
    const wrapper = await mountTab();
    await wrapper.find('.wfo-posting-add').trigger('click');
    await wrapper.setData({
      form: {
        employee: {id: 5, label: 'Ann Lee'},
        clientName: 'Acme',
        fromDate: '2027-01-05',
        toDate: '2027-01-20',
        note: '',
      },
    });
    // eslint-disable-next-line @typescript-eslint/no-explicit-any
    await (wrapper.vm as any).onAdd();
    await flushPromises();
    expect(mockShowError).toHaveBeenCalledTimes(1);
    expect(mockShowError).toHaveBeenCalledWith('Overlaps another posting');
    expect(wrapper.find('.wfo-posting-add-dialog').exists()).toBe(true);
  });

  test('End opens the end dialog and saves the new To', async () => {
    mockUpdate.mockResolvedValue({data: {data: {}}});
    const wrapper = await mountTab();
    expect(wrapper.find('.wfo-posting-end-dialog').exists()).toBe(false);
    await wrapper
      .findAll('tbody tr')[0]
      .find('.wfo-posting-end')
      .trigger('click');
    const dialog = wrapper.find('.wfo-posting-end-dialog');
    expect(dialog.exists()).toBe(true);
    expect(dialog.text()).toContain('End the posting at Acme, Mumbai');
    await wrapper.setData({endDate: '2027-01-15'});
    // eslint-disable-next-line @typescript-eslint/no-explicit-any
    await (wrapper.vm as any).onEnd();
    await flushPromises();
    expect(mockUpdate).toHaveBeenCalledWith(1, {toDate: '2027-01-15'});
    expect(mockUpdateSuccess).toHaveBeenCalled();
    expect(wrapper.find('.wfo-posting-end-dialog').exists()).toBe(false);
  });

  test('Delete asks first, then deletes and reloads', async () => {
    mockConfirm.mockResolvedValueOnce('cancel').mockResolvedValueOnce('ok');
    mockDeleteAll.mockResolvedValue({});
    const wrapper = await mountTab();
    const button = wrapper.findAll('tbody tr')[2].find('.wfo-posting-delete');
    await button.trigger('click');
    await flushPromises();
    expect(mockDeleteAll).not.toHaveBeenCalled();
    await button.trigger('click');
    await flushPromises();
    expect(mockDeleteAll).toHaveBeenCalledWith({ids: [3]});
    expect(mockDeleteSuccess).toHaveBeenCalled();
    expect(mockGetAll).toHaveBeenCalledTimes(2);
  });
});
