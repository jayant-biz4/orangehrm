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

import {flushPromises, shallowMount} from '@vue/test-utils';
import SaveOptionalHoliday from '../SaveOptionalHoliday.vue';

const mockGet = jest.fn();
const mockGetAll = jest.fn();
const mockCreate = jest.fn();
const mockUpdate = jest.fn();

jest.mock(
  '@ohrm/core/util/services/api.service',
  () => ({
    APIService: class {
      get(id: number) {
        return mockGet(id);
      }
      getAll(params: object) {
        return mockGetAll(params);
      }
      create(payload: object) {
        return mockCreate(payload);
      }
      update(id: number, payload: object) {
        return mockUpdate(id, payload);
      }
    },
  }),
  {virtual: true},
);
jest.mock('@ohrm/core/util/helper/navigation', () => ({navigate: jest.fn()}), {
  virtual: true,
});
jest.mock(
  '@ohrm/core/util/validation/rules',
  () => ({
    required: jest.fn(),
    shouldNotExceedCharLength: () => jest.fn(),
    validDateFormat: () => jest.fn(),
  }),
  {virtual: true},
);
jest.mock('@ohrm/oxd', () => ({promiseDebounce: (fn: unknown) => fn}), {
  virtual: true,
});
jest.mock('@/core/util/helper/year-range', () => ({yearRange: () => []}));
jest.mock('@/core/util/composable/useDateFormat', () => () => ({
  userDateFormat: 'yyyy-MM-dd',
}));

// eslint-disable-next-line @typescript-eslint/no-explicit-any
(window as any).appGlobal = {baseUrl: ''};

const pune = {id: 1, label: 'Pune'};
const indore = {id: 2, label: 'Indore'};
const goa = {id: 3, label: 'Goa'};

const mountPage = async (optionalHolidayId: number | null) => {
  mockGet.mockResolvedValue({
    data: {
      data: {
        id: 4,
        name: 'Gudi Padwa',
        date: '2027-04-07',
        location: {id: 1, name: 'Pune'},
        ids: [4, 5],
        locations: [
          {id: 2, name: 'Indore'},
          {id: 1, name: 'Pune'},
        ],
      },
    },
  });
  const wrapper = shallowMount(SaveOptionalHoliday, {
    props: {optionalHolidayId, locations: [pune, indore, goa]},
    global: {
      mocks: {
        $t: (key: string, params?: {location: string}) =>
          params ? `${key}|${params.location}` : key,
        $toast: {
          saveSuccess: () => Promise.resolve(),
          updateSuccess: () => Promise.resolve(),
        },
      },
    },
  });
  await flushPromises();
  // eslint-disable-next-line @typescript-eslint/no-explicit-any
  return wrapper.vm as any;
};

describe('orangehrmLeavePlugin/pages/configure/optionalHoliday/SaveOptionalHoliday.vue', () => {
  beforeEach(() => {
    mockGet.mockReset();
    mockGetAll.mockReset();
    mockCreate.mockReset();
    mockUpdate.mockReset();
  });

  it('adds with locationIds; empty means all', async () => {
    mockCreate.mockResolvedValue({});
    const vm = await mountPage(null);
    vm.optionalHoliday.name = 'Holi';
    vm.optionalHoliday.date = '2027-03-22';
    vm.onSave();
    expect(mockCreate).toHaveBeenCalledWith({
      name: 'Holi',
      date: '2027-03-22',
      locationIds: [],
    });
  });

  it('edits the whole group: preselects, sends locationIds and ids', async () => {
    mockUpdate.mockResolvedValue({});
    const vm = await mountPage(4);
    expect(vm.optionalHoliday.locations).toEqual([indore, pune]);
    vm.optionalHoliday.locations = [pune, goa];
    vm.onSave();
    expect(mockUpdate).toHaveBeenCalledWith(4, {
      name: 'Gudi Padwa',
      date: '2027-04-07',
      locationIds: [1, 3],
      ids: [4, 5],
    });
  });

  it('date check leaves out the group and tests each picked location', async () => {
    mockGetAll.mockResolvedValue({
      data: {
        data: [
          {ids: [4, 5], locations: [{id: 1, name: 'Pune'}]},
          {ids: [8], locations: [{id: 3, name: 'Goa'}]},
        ],
      },
    });
    const vm = await mountPage(4);
    vm.optionalHoliday.locations = [pune, goa];
    const message = await vm.validateDate('2027-04-07');
    expect(mockGetAll).toHaveBeenCalledWith({
      fromDate: '2027-04-07',
      toDate: '2027-04-07',
      limit: 0,
      grouped: true,
    });
    expect(message).toBe('leave.optional_holiday_location_clash|Goa');
    vm.optionalHoliday.locations = [pune];
    expect(await vm.validateDate('2027-04-07')).toBe(true);
  });
});
