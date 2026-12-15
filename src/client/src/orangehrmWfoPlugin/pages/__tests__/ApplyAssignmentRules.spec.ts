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
import ApplyAssignmentRules from '../ApplyAssignmentRules.vue';

const mockGetAll = jest.fn();
const mockCreate = jest.fn();
const mockNavigate = jest.fn();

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
jest.mock('@/core/util/helper/navigation', () => ({
  navigate: (url: string) => mockNavigate(url),
}));
jest.mock('@/core/util/services/api.service', () => ({
  APIService: class {
    private path: string;
    constructor(baseUrl: string, path: string) {
      this.path = path;
    }
    setIgnorePath() {
      return undefined;
    }
    getAll(params: object) {
      return mockGetAll(this.path, params);
    }
    create(data: object) {
      return mockCreate(this.path, data);
    }
  },
}));

// eslint-disable-next-line @typescript-eslint/no-explicit-any
(window as any).appGlobal = {baseUrl: ''};

const PREVIEW = {
  effectiveFrom: '2027-01-04',
  counts: {total: 126, changing: 2, unchanged: 110, skipped: 14},
  employees: [
    {
      empNumber: 5,
      employeeId: '1042',
      name: 'Asha Rao',
      subunit: 'Delivery',
      jobTitle: 'Architect',
      currentPolicy: {id: 1, name: 'Standard'},
      newPolicy: {id: 2, name: 'Managers'},
      rule: {id: 11, sortOrder: 1},
    },
    {
      empNumber: 6,
      employeeId: null,
      name: 'Ravi K',
      subunit: null,
      jobTitle: null,
      currentPolicy: null,
      newPolicy: {id: null, name: null},
      rule: null,
    },
  ],
  skipped: [{empNumber: 9, name: 'Me Myself', reason: 'Your own record'}],
};

const mountPage = async () => {
  const wrapper = shallowMount(ApplyAssignmentRules, {
    global: {
      mocks: {
        $t: (key: string, params?: object) =>
          params ? `${key} ${JSON.stringify(params)}` : key,
        $toast: {saveSuccess: jest.fn()},
      },
    },
  });
  await flushPromises();
  // eslint-disable-next-line @typescript-eslint/no-explicit-any
  return {wrapper, vm: wrapper.vm as any};
};

describe('orangehrmWfoPlugin/pages/ApplyAssignmentRules.vue', () => {
  beforeEach(() => {
    mockGetAll.mockReset().mockResolvedValue({data: {data: PREVIEW}});
    mockCreate.mockReset().mockResolvedValue({
      data: {data: {bulkAssignmentId: 4, assigned: [], skipped: []}},
    });
    mockNavigate.mockReset();
  });

  it('previews the date: counts, changing employees and skipped ones', async () => {
    const {vm} = await mountPage();
    vm.effectiveFrom = '2027-01-04';
    vm.onPreview();
    await flushPromises();

    expect(mockGetAll).toHaveBeenCalledWith(
      '/api/v2/wfo/assignment-rule-preview',
      {effectiveFrom: '2027-01-04'},
    );
    expect(vm.counts).toEqual({
      total: 126,
      changing: 2,
      unchanged: 110,
      skipped: 14,
    });
    expect(vm.rows).toEqual([
      {
        empNumber: 5,
        employee: 'Asha Rao (1042)',
        subunit: 'Delivery',
        jobTitle: 'Architect',
        now: 'Standard',
        willBe: 'Managers',
        because: 'wfo.rule_n {"n":1}',
      },
      {
        empNumber: 6,
        employee: 'Ravi K',
        subunit: '',
        jobTitle: '',
        now: 'wfo.reason_no_policy',
        willBe: 'wfo.exempt',
        because: 'wfo.everyone_else',
      },
    ]);
    expect(vm.skipped).toEqual(PREVIEW.skipped);
    expect(vm.assignLabel).toBe('wfo.assign_n_employees {"count":2}');
  });

  it('assigns from the previewed date and goes back to Bulk Assignments', async () => {
    const {vm} = await mountPage();
    vm.effectiveFrom = '2027-01-04';
    vm.onPreview();
    await flushPromises();

    vm.onAssign();
    await flushPromises();
    expect(mockCreate).toHaveBeenCalledWith(
      '/api/v2/wfo/assignment-rule-runs',
      {effectiveFrom: '2027-01-04'},
    );
    expect(mockNavigate).toHaveBeenCalledWith('/wfo/viewBulkAssignments');
  });

  it('drops the preview when the date changes', async () => {
    const {vm} = await mountPage();
    vm.effectiveFrom = '2027-01-04';
    vm.onPreview();
    await flushPromises();
    expect(vm.preview).not.toBeNull();

    vm.effectiveFrom = '2027-02-01';
    await flushPromises();
    expect(vm.preview).toBeNull();
  });

  it('cancels back to Bulk Assignments', async () => {
    const {vm} = await mountPage();
    vm.onCancel();
    expect(mockNavigate).toHaveBeenCalledWith('/wfo/viewBulkAssignments');
  });
});
