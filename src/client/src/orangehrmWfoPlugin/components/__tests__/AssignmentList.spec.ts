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
import {shallowMount} from '@vue/test-utils';
import AssignmentList from '../AssignmentList.vue';

// eslint-disable-next-line @typescript-eslint/no-explicit-any
let mockNormalizer: (data: any[]) => any[] = (data) => data;

jest.mock('@/core/util/composable/usei18n', () => ({
  __esModule: true,
  default: () => ({$t: (key: string) => key}),
}));
jest.mock('@/orangehrmWfoPlugin/util/useWfoDate', () => ({
  __esModule: true,
  default: () => ({formatApiDate: (date: string) => date}),
}));
jest.mock('@/core/util/services/api.service', () => ({
  APIService: class {},
}));
jest.mock('@/core/util/composable/usePaginate', () => ({
  __esModule: true,
  // eslint-disable-next-line @typescript-eslint/no-explicit-any
  default: (http: unknown, {normalizer}: any) => {
    mockNormalizer = normalizer;
    return {response: {value: {data: []}}};
  },
}));

// eslint-disable-next-line @typescript-eslint/no-explicit-any
(window as any).appGlobal = {baseUrl: ''};

const mount = () =>
  shallowMount(AssignmentList, {
    global: {mocks: {$t: (key: string) => key}},
  });

describe('orangehrmWfoPlugin/components/AssignmentList.vue', () => {
  it('names Exempt and keeps the employee for picking', () => {
    mount();
    expect(
      mockNormalizer([
        {
          empNumber: 5,
          employeeId: 'E5',
          employeeName: 'Ann Lee',
          policy: null,
          effectiveFrom: '2027-01-04',
        },
        {
          empNumber: 6,
          employeeId: null,
          employeeName: 'Bo Ray',
          policy: {id: 1, name: 'Standard'},
          effectiveFrom: '2026-12-07',
        },
      ]),
    ).toEqual([
      {
        empNumber: 5,
        employeeId: 'E5',
        name: 'Ann Lee',
        policy: 'wfo.exempt',
        effectiveFrom: '2027-01-04',
      },
      {
        empNumber: 6,
        employeeId: null,
        name: 'Bo Ray',
        policy: 'Standard',
        effectiveFrom: '2026-12-07',
      },
    ]);
  });

  it('emits the employee when edit is clicked', () => {
    const wrapper = mount();
    // eslint-disable-next-line @typescript-eslint/no-explicit-any
    const actions = (wrapper.vm as any).headers.find(
      // eslint-disable-next-line @typescript-eslint/no-explicit-any
      (header: any) => header.name === 'actions',
    );
    actions.cellConfig.edit.onClick({empNumber: 5, name: 'Ann Lee'});
    expect(wrapper.emitted('select')).toEqual([[{id: 5, label: 'Ann Lee'}]]);
  });
});
