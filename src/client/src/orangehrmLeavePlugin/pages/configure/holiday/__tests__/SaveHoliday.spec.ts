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
import SaveHoliday from '../SaveHoliday.vue';

const mockCreate = jest.fn();

jest.mock(
  '@ohrm/core/util/services/api.service',
  () => ({
    APIService: class {
      create(payload: object) {
        return mockCreate(payload);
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
jest.mock('@ohrm/core/util/helper/year-range', () => ({yearRange: () => []}), {
  virtual: true,
});
jest.mock('@/core/util/composable/useDateFormat', () => () => ({
  userDateFormat: 'yyyy-MM-dd',
}));

// eslint-disable-next-line @typescript-eslint/no-explicit-any
(window as any).appGlobal = {baseUrl: ''};

const pune = {id: 1, label: 'Pune'};
const indore = {id: 2, label: 'Indore'};

const mountPage = async () => {
  const wrapper = shallowMount(SaveHoliday, {
    props: {
      holidayLengthList: [{id: 0, label: 'Full Day'}],
      locations: [pune, indore],
    },
    global: {
      mocks: {
        $t: (key: string) => key,
        $toast: {saveSuccess: () => Promise.resolve()},
      },
    },
  });
  await flushPromises();
  // eslint-disable-next-line @typescript-eslint/no-explicit-any
  return wrapper.vm as any;
};

describe('orangehrmLeavePlugin/pages/configure/holiday/SaveHoliday.vue', () => {
  beforeEach(() => mockCreate.mockReset());

  it('starts with no location picked and sends locationIds: [] for all', async () => {
    mockCreate.mockResolvedValue({});
    const vm = await mountPage();
    expect(vm.holiday.locations).toEqual([]);
    vm.holiday.name = 'Holi';
    vm.holiday.date = '2027-03-22';
    vm.onSave();
    expect(mockCreate).toHaveBeenCalledWith({
      name: 'Holi',
      date: '2027-03-22',
      recurring: false,
      length: 0,
      locationIds: [],
    });
  });

  it('sends every picked location', async () => {
    mockCreate.mockResolvedValue({});
    const vm = await mountPage();
    vm.holiday.locations = [pune, indore];
    vm.onSave();
    expect(mockCreate.mock.calls[0][0].locationIds).toEqual([1, 2]);
  });
});
