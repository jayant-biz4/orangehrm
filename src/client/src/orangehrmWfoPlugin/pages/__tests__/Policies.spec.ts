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
import {flushPromises, shallowMount} from '@vue/test-utils';
import Policies from '../Policies.vue';

const mockCreate = jest.fn();
const mockRequest = jest.fn();

// The dialog pulls in oxd (ES modules); the page only needs it as a ref
jest.mock('@/core/components/dialogs/DeleteConfirmationDialog', () => ({
  __esModule: true,
  default: {template: '<div />'},
}));

// The real rules load the translator, which loads oxd
jest.mock('@/core/util/validation/rules', () => ({
  digitsOnly: () => true,
  required: () => true,
  shouldNotExceedCharLength: () => () => true,
  validDateFormat: () => () => true,
}));

jest.mock('@/orangehrmWfoPlugin/util/useWfoError', () => ({
  __esModule: true,
  default: () => ({showError: jest.fn(), handleError: jest.fn()}),
}));

jest.mock('@/core/util/composable/useDateFormat', () => ({
  __esModule: true,
  default: () => ({userDateFormat: 'yyyy-MM-dd'}),
}));

jest.mock('@/orangehrmWfoPlugin/util/useWfoDate', () => ({
  __esModule: true,
  default: () => ({formatApiDate: (date: string) => date}),
}));

const mockDefaultPolicy = jest
  .fn()
  .mockReturnValue({set: false, exempt: false, policy: null});

jest.mock('@/core/util/services/api.service', () => ({
  APIService: class {
    private path: string;
    constructor(baseUrl: string, path: string) {
      this.path = path;
    }
    setIgnorePath() {
      return undefined;
    }
    getAll() {
      return Promise.resolve({
        data: {
          data:
            this.path === '/api/v2/wfo/default-policy'
              ? mockDefaultPolicy()
              : [],
        },
      });
    }
    create(data: object) {
      return mockCreate(data);
    }
    request(options: object) {
      return mockRequest(options);
    }
  },
}));

// The page builds its API paths from the layout's base URL
// eslint-disable-next-line @typescript-eslint/no-explicit-any
(window as any).appGlobal = {baseUrl: ''};

const mountPage = async () => {
  const wrapper = shallowMount(Policies, {
    global: {
      mocks: {
        $t: (key: string) => key,
        $toast: {addSuccess: jest.fn(), saveSuccess: jest.fn()},
      },
    },
  });
  await flushPromises();
  // eslint-disable-next-line @typescript-eslint/no-explicit-any
  const vm = wrapper.vm as any;
  vm.onClickEdit({id: 2, name: 'Managers', description: '', isActive: false});
  await flushPromises();
  return {wrapper, vm};
};

describe('orangehrmWfoPlugin/pages/Policies.vue versions', () => {
  beforeEach(() => mockCreate.mockReset());

  it('keeps the add-version form closed until Add is clicked', async () => {
    const {vm} = await mountPage();
    expect(vm.showVersionForm).toBe(false);

    vm.onClickAddVersion();
    expect(vm.showVersionForm).toBe(true);
    expect(vm.version).toEqual({
      effectiveFrom: null,
      scheduleType: null,
      period: null,
      requiredDays: '',
    });
  });

  it('closes the add-version form after a version is saved', async () => {
    mockCreate.mockResolvedValue({data: {data: {id: 1}}});
    const {vm} = await mountPage();
    vm.onClickAddVersion();
    vm.version = {
      effectiveFrom: '2027-01-04',
      scheduleType: {id: 'FIXED'},
      period: {id: 'W'},
      requiredDays: '3',
    };

    vm.onSaveVersion();
    await flushPromises();

    expect(mockCreate).toHaveBeenCalledWith({
      effectiveFrom: '2027-01-04',
      scheduleType: 'FIXED',
      period: 'W',
      requiredDays: 3,
    });
    expect(vm.showVersionForm).toBe(false);
  });

  it('keeps the form open when the version is refused', async () => {
    mockCreate.mockRejectedValue({response: {status: 500}});
    const {vm} = await mountPage();
    vm.handleError = jest.fn();
    vm.onClickAddVersion();
    vm.version = {
      effectiveFrom: '2027-01-04',
      scheduleType: {id: 'FIXED'},
      period: {id: 'W'},
      requiredDays: '3',
    };

    vm.onSaveVersion();
    await flushPromises();

    expect(vm.showVersionForm).toBe(true);
  });
});

describe('orangehrmWfoPlugin/pages/Policies.vue default policy', () => {
  beforeEach(() =>
    mockDefaultPolicy
      .mockReset()
      .mockReturnValue({set: false, exempt: false, policy: null}),
  );

  it('has no assignment rules or default-policy editor: they are on Bulk Assignments', async () => {
    const {wrapper, vm} = await mountPage();
    expect(wrapper.find('assignment-rule-list-stub').exists()).toBe(false);
    expect(vm.onSaveDefault).toBeUndefined();
    expect(vm.onEditDefault).toBeUndefined();
  });

  it('marks the default policy in the list, so a refused deactivate is explained', async () => {
    mockDefaultPolicy.mockReturnValue({
      set: true,
      exempt: false,
      policy: {id: 2, name: 'Managers'},
    });
    const {vm} = await mountPage();
    expect(vm.savedDefaultPolicyId).toBe(2);
    vm.items = [
      {id: 1, name: 'Standard', status: 'general.active'},
      {id: 2, name: 'Managers', status: 'general.active'},
    ];
    expect(vm.tableItems.map((item: {status: string}) => item.status)).toEqual([
      'general.active',
      'general.active · wfo.default',
    ]);
  });
});
