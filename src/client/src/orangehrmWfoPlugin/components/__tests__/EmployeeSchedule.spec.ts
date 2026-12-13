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
import EmployeeSchedule from '../EmployeeSchedule.vue';

// eslint-disable-next-line @typescript-eslint/no-explicit-any
let mockAssignments: any[] = [];

jest.mock('@/core/util/validation/rules', () => ({
  required: () => true,
  validDateFormat: () => () => true,
}));
jest.mock('@/core/util/composable/useDateFormat', () => ({
  __esModule: true,
  default: () => ({userDateFormat: 'yyyy-MM-dd'}),
}));
jest.mock('@/orangehrmWfoPlugin/util/useWfoDate', () => ({
  __esModule: true,
  default: () => ({formatApiDate: (date: string) => date}),
}));
jest.mock('@/orangehrmWfoPlugin/util/useWfoError', () => ({
  __esModule: true,
  default: () => ({handleError: jest.fn()}),
}));
jest.mock('@/orangehrmWfoPlugin/util/wfo', () => ({
  ...jest.requireActual('@/orangehrmWfoPlugin/util/wfo'),
  wfoToday: () => '2026-12-14',
}));
jest.mock('@/core/util/services/api.service', () => ({
  APIService: class {
    path: string;
    constructor(baseUrl: string, path: string) {
      this.path = path;
    }
    setIgnorePath() {
      return undefined;
    }
    getAll() {
      const data = this.path.endsWith('/assignments') ? mockAssignments : [];
      return Promise.resolve({data: {data}});
    }
  },
}));

// eslint-disable-next-line @typescript-eslint/no-explicit-any
(window as any).appGlobal = {baseUrl: ''};

const $t = (key: string, params: {[key: string]: string} = {}) =>
  `${key}${Object.keys(params).length ? JSON.stringify(params) : ''}`;

const policyText = async () => {
  const wrapper = shallowMount(EmployeeSchedule, {
    props: {empNumber: 5},
    global: {mocks: {$t}},
  });
  await flushPromises();
  // eslint-disable-next-line @typescript-eslint/no-explicit-any
  return (wrapper.vm as any).policyText;
};

describe('orangehrmWfoPlugin/components/EmployeeSchedule.vue policy line', () => {
  it('shows the assignment in force today', async () => {
    // newest first, as the API returns them
    mockAssignments = [
      {effectiveFrom: '2027-01-04', policy: {name: 'Managers'}},
      {effectiveFrom: '2026-12-07', policy: {name: 'Standard'}},
    ];
    expect(await policyText()).toBe(
      'wfo.policy_from{"policy":"Standard","date":"2026-12-07"}',
    );
  });

  it('shows the next assignment when none is in force yet', async () => {
    mockAssignments = [
      {effectiveFrom: '2027-02-01', policy: {name: 'Managers'}},
      {effectiveFrom: '2027-01-04', policy: {name: 'Standard'}},
    ];
    expect(await policyText()).toBe(
      'wfo.policy_from{"policy":"Standard","date":"2027-01-04"}',
    );
  });

  it('names Exempt', async () => {
    mockAssignments = [{effectiveFrom: '2026-12-07', policy: null}];
    expect(await policyText()).toBe(
      'wfo.policy_from{"policy":"wfo.exempt","date":"2026-12-07"}',
    );
  });

  it('says there is no policy', async () => {
    mockAssignments = [];
    expect(await policyText()).toBe('wfo.reason_no_policy');
  });
});
