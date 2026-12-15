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

// The rules section has its own spec
jest.mock('@/orangehrmWfoPlugin/components/AssignmentRuleList', () => ({
  __esModule: true,
  default: {template: '<div><slot /></div>'},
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

jest.mock('@/core/util/services/api.service', () => ({
  APIService: class {
    setIgnorePath() {
      return undefined;
    }
    getAll() {
      return Promise.resolve({data: {data: []}});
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
  beforeEach(() => mockRequest.mockReset());

  const saved = (data: object) => ({data: {data}});

  it('sends Exempt as exempt without a policy', async () => {
    mockRequest.mockResolvedValue(
      saved({set: true, exempt: true, policy: null}),
    );
    const {vm} = await mountPage();
    vm.defaultChoice = {id: 0, label: 'wfo.exempt'};
    vm.onSaveDefault();
    await flushPromises();
    expect(mockRequest).toHaveBeenCalledWith({
      method: 'PUT',
      data: {policyId: null, exempt: true},
    });
    expect(vm.defaultPolicy).toEqual({id: 0, label: 'wfo.exempt'});
  });

  it('sends a policy, or neither for none', async () => {
    mockRequest.mockResolvedValue(
      saved({set: true, exempt: false, policy: {id: 2, name: 'Managers'}}),
    );
    const {vm} = await mountPage();
    vm.defaultChoice = {id: 2, label: 'Managers'};
    vm.onSaveDefault();
    await flushPromises();
    expect(mockRequest).toHaveBeenLastCalledWith({
      method: 'PUT',
      data: {policyId: 2, exempt: false},
    });
    expect(vm.savedDefaultPolicyId).toBe(2);

    mockRequest.mockResolvedValue(
      saved({set: false, exempt: false, policy: null}),
    );
    vm.defaultChoice = null;
    vm.onSaveDefault();
    await flushPromises();
    expect(mockRequest).toHaveBeenLastCalledWith({
      method: 'PUT',
      data: {policyId: null, exempt: false},
    });
    expect(vm.savedDefaultPolicyId).toBe(null);
    expect(vm.defaultLabel).toBe('wfo.none');
  });

  it('shows the saved default, marks it in the list, and closes the editor', async () => {
    mockRequest.mockResolvedValue(
      saved({set: true, exempt: false, policy: {id: 2, name: 'Managers'}}),
    );
    const {vm} = await mountPage();
    vm.items = [
      {id: 1, name: 'Standard', status: 'general.active'},
      {id: 2, name: 'Managers', status: 'general.active'},
    ];
    vm.onEditDefault();
    expect(vm.isEditingDefault).toBe(true);
    vm.defaultChoice = {id: 2, label: 'Managers'};
    vm.onSaveDefault();
    await flushPromises();
    expect(vm.isEditingDefault).toBe(false);
    expect(vm.defaultLabel).toBe('Managers');
    expect(vm.tableItems.map((item: {status: string}) => item.status)).toEqual([
      'general.active',
      'general.active · wfo.default',
    ]);
  });
});
