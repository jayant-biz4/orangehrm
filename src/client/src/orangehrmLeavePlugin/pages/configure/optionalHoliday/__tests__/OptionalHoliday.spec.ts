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

import {shallowMount} from '@vue/test-utils';
import {ref} from 'vue';
import Page from '../OptionalHoliday.vue';

const mockPaginate = jest.fn();
const mockDeleteAll = jest.fn();
const mockResponse = ref<object | null>(null);
const mockExecQuery = jest.fn();

jest.mock('@/core/util/services/api.service', () => ({
  APIService: class {
    deleteAll(payload: object) {
      return mockDeleteAll(payload);
    }
  },
}));
jest.mock(
  '@ohrm/core/util/composable/usePaginate',
  () =>
    (...args: unknown[]) => {
      // eslint-disable-next-line @typescript-eslint/no-var-requires
      const {ref} = require('vue');
      mockPaginate(...args);
      return {
        showPaginator: ref(false),
        currentPage: ref(1),
        total: ref(0),
        pages: ref(1),
        pageSize: ref(50),
        response: mockResponse,
        isLoading: ref(false),
        execQuery: mockExecQuery,
      };
    },
  {virtual: true},
);
jest.mock('@ohrm/components/dialogs/DeleteConfirmationDialog', () => ({}), {
  virtual: true,
});
jest.mock('@ohrm/core/util/helper/navigation', () => ({navigate: jest.fn()}), {
  virtual: true,
});
jest.mock('@ohrm/core/util/helper/year-range', () => ({yearRange: () => []}), {
  virtual: true,
});
jest.mock('@/core/util/validation/rules', () => ({
  endDateShouldBeAfterStartDate: () => jest.fn(),
  required: jest.fn(),
  validDateFormat: () => jest.fn(),
}));
jest.mock('@/core/util/composable/useDateFormat', () => () => ({
  jsDateFormat: 'yyyy-MM-dd',
  userDateFormat: 'yyyy-MM-dd',
}));
jest.mock('@/core/util/composable/useLocale', () => () => ({locale: null}));
jest.mock('@/core/util/composable/usei18n', () => () => ({
  $t: (key: string) => key,
}));

// eslint-disable-next-line @typescript-eslint/no-explicit-any
(window as any).appGlobal = {baseUrl: ''};

const pune = {id: 1, name: 'Pune'};
const indore = {id: 2, name: 'Indore'};
const raw = [
  {
    id: 4,
    name: 'Holi',
    date: '2027-03-22',
    recurring: false,
    lengthName: 'Full Day',
    ids: [4, 5],
    locations: [indore, pune],
  },
  {
    id: 8,
    name: 'Diwali',
    date: '2027-11-01',
    recurring: true,
    lengthName: 'Full Day',
    ids: [8],
    locations: [],
  },
  {
    id: 9,
    name: 'Onam',
    date: '2027-09-01',
    recurring: false,
    lengthName: 'Full Day',
    ids: [9, 10],
    locations: [pune],
  },
];

const mountPage = () => {
  mockPaginate.mockReset();
  mockDeleteAll.mockReset().mockResolvedValue({});
  const wrapper = shallowMount(Page, {
    props: {
      leavePeriod: {startDate: '2027-01-01', endDate: '2027-12-31'},
      locations: [{id: 1, label: 'Pune'}],
    },
    global: {
      mocks: {
        $t: (key: string) => key,
        $toast: {deleteSuccess: () => Promise.resolve()},
      },
      stubs: {
        'delete-confirmation': {
          template: '<div />',
          methods: {showDialog: () => Promise.resolve('ok')},
        },
      },
    },
  });
  const options = mockPaginate.mock.calls[0][1];
  mockResponse.value = {data: options.normalizer(raw)};
  // eslint-disable-next-line @typescript-eslint/no-explicit-any
  return {vm: wrapper.vm as any, options};
};

describe('orangehrmLeavePlugin/pages/configure/optionalHoliday/OptionalHoliday.vue', () => {
  it('requests grouped lists', () => {
    const {options} = mountPage();
    expect(options.query.value).toMatchObject({
      fromDate: '2027-01-01',
      toDate: '2027-12-31',
      grouped: true,
    });
  });

  it('shows every location of a group, or the all-locations label', () => {
    const {vm} = mountPage();
    expect(vm.items.data.map((i: {location: string}) => i.location)).toEqual([
      'Indore, Pune',
      'leave.all_locations',
      'Pune',
    ]);
  });

  it('org wide filter still sends orgWideOnly', () => {
    const {vm, options} = mountPage();
    vm.filters.location = {id: 0, label: 'leave.org_wide_holidays'};
    expect(options.query.value).toMatchObject({orgWideOnly: true});
    expect(options.query.value.locationId).toBeUndefined();
    vm.filters.location = {id: 1, label: 'Pune'};
    expect(options.query.value).toMatchObject({locationId: 1});
    expect(options.query.value.orgWideOnly).toBeUndefined();
  });

  it('row delete sends every id of the group', async () => {
    const {vm} = mountPage();
    await vm.onClickDelete(vm.items.data[0]);
    await new Promise((r) => setTimeout(r));
    expect(mockDeleteAll).toHaveBeenCalledWith({ids: [4, 5]});
  });

  it('bulk delete sends the flattened ids', async () => {
    const {vm} = mountPage();
    vm.checkedItems = [0, 2];
    vm.onClickDeleteSelected();
    await new Promise((r) => setTimeout(r));
    expect(mockDeleteAll).toHaveBeenCalledWith({ids: [4, 5, 9, 10]});
  });
});
