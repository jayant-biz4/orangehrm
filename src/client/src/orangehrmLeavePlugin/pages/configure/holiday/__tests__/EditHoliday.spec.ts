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
import EditHoliday from '../EditHoliday.vue';

const mockGet = jest.fn();
const mockUpdate = jest.fn();
const mockRequest = jest.fn();

jest.mock(
  '@ohrm/core/util/services/api.service',
  () => ({
    APIService: class {
      get(id: number) {
        return mockGet(id);
      }
      update(id: number, payload: object) {
        return mockUpdate(id, payload);
      }
      request(options: object) {
        return mockRequest(options);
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

const mountPage = async () => {
  mockGet.mockResolvedValue({
    data: {
      data: {
        id: 4,
        name: 'Holi',
        date: '2027-03-22',
        recurring: false,
        length: 0,
        location: {id: 1, name: 'Pune'},
        ids: [4, 5],
        locations: [
          {id: 2, name: 'Indore'},
          {id: 1, name: 'Pune'},
        ],
      },
    },
  });
  const wrapper = shallowMount(EditHoliday, {
    props: {
      holidayId: 4,
      holidayLengthList: [{id: 0, label: 'Full Day'}],
      locations: [pune, indore, goa],
    },
    global: {
      mocks: {
        $t: (key: string, params?: {location: string}) =>
          params ? `${key}|${params.location}` : key,
        $toast: {},
      },
    },
  });
  await flushPromises();
  return wrapper;
};

describe('orangehrmLeavePlugin/pages/configure/holiday/EditHoliday.vue', () => {
  beforeEach(() => {
    mockGet.mockReset();
    mockUpdate.mockReset();
    mockRequest.mockReset();
  });

  it('preselects every location of the group', async () => {
    const wrapper = await mountPage();
    // eslint-disable-next-line @typescript-eslint/no-explicit-any
    const vm = wrapper.vm as any;
    expect(vm.holiday.locations).toEqual([indore, pune]);
  });

  it('saves the group with locationIds and the loaded ids', async () => {
    mockUpdate.mockResolvedValue({});
    const wrapper = await mountPage();
    // eslint-disable-next-line @typescript-eslint/no-explicit-any
    const vm = wrapper.vm as any;
    vm.holiday.locations = [pune, goa];
    vm.$toast.updateSuccess = jest.fn().mockResolvedValue(undefined);
    vm.onSave();
    expect(mockUpdate).toHaveBeenCalledWith(4, {
      name: 'Holi',
      date: '2027-03-22',
      recurring: false,
      length: 0,
      locationIds: [1, 3],
      ids: [4, 5],
    });
  });

  it('checks the date against the picked locations and names the clash', async () => {
    mockRequest.mockResolvedValue({
      data: {
        data: {
          valid: false,
          reason: 'clash',
          location: {id: 1, name: 'Pune'},
        },
      },
    });
    const wrapper = await mountPage();
    // eslint-disable-next-line @typescript-eslint/no-explicit-any
    const vm = wrapper.vm as any;
    const message = await vm.validateDate('2027-03-22');
    expect(mockRequest).toHaveBeenCalledWith({
      method: 'GET',
      url: '/api/v2/leave/validation/holiday-date',
      params: {
        date: '2027-03-22',
        recurring: false,
        locationIds: [2, 1],
        holidayId: 4,
      },
    });
    expect(message).toBe('leave.holiday_location_clash|Pune');
  });
});
