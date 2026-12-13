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
import BulkAssign from '../BulkAssign.vue';

const mockGetAll = jest.fn();
const mockCreate = jest.fn();

// The dialog and the real rules load oxd (ES modules)
jest.mock('@/core/components/dialogs/ConfirmationDialog', () => ({
  __esModule: true,
  default: {
    template: '<div />',
    methods: {showDialog: () => Promise.resolve('ok')},
  },
}));
jest.mock('@/core/util/validation/rules', () => ({
  required: () => true,
  validDateFormat: () => () => true,
}));
jest.mock('@/core/util/composable/useDateFormat', () => ({
  __esModule: true,
  default: () => ({userDateFormat: 'yyyy-MM-dd'}),
}));
jest.mock('@/orangehrmWfoPlugin/util/useWfoError', () => ({
  __esModule: true,
  default: () => ({showError: jest.fn(), handleError: jest.fn()}),
}));
jest.mock('@/orangehrmWfoPlugin/util/lookups', () => ({
  loadWfoLookups: () =>
    Promise.resolve({
      subunits: [],
      jobTitles: [],
      employmentStatuses: [],
      locations: [],
    }),
}));
jest.mock('@/core/util/services/api.service', () => ({
  APIService: class {
    setIgnorePath() {
      return undefined;
    }
    getAll(params: object) {
      return mockGetAll(params);
    }
    create(data: object) {
      return mockCreate(data);
    }
  },
}));

// The component builds its API paths from the layout's base URL
// eslint-disable-next-line @typescript-eslint/no-explicit-any
(window as any).appGlobal = {baseUrl: ''};

const mountForm = async () => {
  const wrapper = shallowMount(BulkAssign, {
    props: {policyOptions: [{id: 1, label: 'Standard'}]},
    global: {
      mocks: {$t: (key: string) => key},
      stubs: {'confirmation-dialog': false},
    },
  });
  await flushPromises();
  // eslint-disable-next-line @typescript-eslint/no-explicit-any
  return wrapper.vm as any;
};

describe('orangehrmWfoPlugin/components/BulkAssign.vue filters', () => {
  beforeEach(() => {
    mockGetAll.mockReset();
    mockCreate.mockReset();
  });

  it('sends no filters when nothing is selected (all current employees)', async () => {
    const vm = await mountForm();
    expect(vm.apiFilters).toEqual({});
  });

  it('sends every selected id, one list per filter', async () => {
    const vm = await mountForm();
    vm.filters = {
      subunits: [{id: 2}, {id: 5}],
      jobTitles: [{id: 1}],
      empStatuses: [],
      locations: [{id: 3}, {id: 4}],
    };
    expect(vm.apiFilters).toEqual({
      subunitIds: [2, 5],
      jobTitleIds: [1],
      locationIds: [3, 4],
    });
  });

  it('counts and assigns with the same filters', async () => {
    mockGetAll.mockResolvedValue({data: {meta: {total: 7}}});
    mockCreate.mockResolvedValue({data: {data: {assigned: [], skipped: []}}});
    const vm = await mountForm();
    vm.filters = {
      subunits: [{id: 2}],
      jobTitles: [{id: 1}, {id: 6}],
      empStatuses: [],
      locations: [],
    };
    vm.policy = {id: 1};
    vm.effectiveFrom = '2027-01-04';

    await vm.onSubmit();
    await flushPromises();

    expect(mockGetAll).toHaveBeenCalledWith({
      limit: 1,
      subunitIds: [2],
      jobTitleIds: [1, 6],
    });
    expect(mockCreate).toHaveBeenCalledWith({
      filters: {subunitIds: [2], jobTitleIds: [1, 6]},
      policyId: 1,
      effectiveFrom: '2027-01-04',
    });
  });
});
