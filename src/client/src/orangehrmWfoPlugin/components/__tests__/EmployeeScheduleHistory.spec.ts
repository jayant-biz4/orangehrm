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
import EmployeeScheduleHistory from '../EmployeeScheduleHistory.vue';

const mockGetAll = jest.fn();
const mockShowError = jest.fn();

jest.mock('@ohrm/oxd', () => ({
  OxdDialog: {template: '<div><slot /></div>'},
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
    setIgnorePath() {
      return undefined;
    }
    getAll() {
      return mockGetAll();
    }
  },
}));

// eslint-disable-next-line @typescript-eslint/no-explicit-any
(window as any).appGlobal = {baseUrl: ''};

describe('orangehrmWfoPlugin/components/EmployeeScheduleHistory.vue', () => {
  test('a failed load shows an error, not the empty text', async () => {
    mockGetAll.mockRejectedValueOnce({
      response: {status: 500, data: {error: {message: 'Boom'}}},
    });
    const wrapper = mount(EmployeeScheduleHistory, {
      props: {empNumber: 3},
      global: {mocks: {$t}},
    });
    await flushPromises();
    expect(mockShowError).toHaveBeenCalledWith('Boom');
    expect(wrapper.text()).not.toContain('Not set');
  });

  test('says Not set when the employee has no schedule rows', async () => {
    mockGetAll.mockResolvedValueOnce({data: {data: []}});
    const wrapper = mount(EmployeeScheduleHistory, {
      props: {empNumber: 3},
      global: {mocks: {$t}},
    });
    await flushPromises();
    expect(wrapper.text()).toContain('Not set');
  });
});
