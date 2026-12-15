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
import AssignmentRuleDialog from '../AssignmentRuleDialog.vue';

const mockCreate = jest.fn();
const mockUpdate = jest.fn();

// oxd is ES modules; the dialog shell only needs to render its content
jest.mock('@ohrm/oxd', () => ({
  OxdDialog: {template: '<div><slot /></div>'},
}));
jest.mock('@/core/util/validation/rules', () => ({
  required: () => true,
}));
jest.mock('@/orangehrmWfoPlugin/util/useWfoError', () => ({
  __esModule: true,
  default: () => ({showError: jest.fn(), handleError: jest.fn()}),
}));
jest.mock('@/core/util/services/api.service', () => ({
  APIService: class {
    setIgnorePath() {
      return undefined;
    }
    create(data: object) {
      return mockCreate(data);
    }
    update(id: number, data: object) {
      return mockUpdate(id, data);
    }
  },
}));

// eslint-disable-next-line @typescript-eslint/no-explicit-any
(window as any).appGlobal = {baseUrl: ''};

const LOOKUPS = {
  subunits: [{id: 3, label: 'Delivery', _indent: 1}],
  jobTitles: [
    {id: 7, label: 'CTO'},
    {id: 8, label: 'Architect'},
  ],
  employmentStatuses: [{id: 1, label: 'Full-Time'}],
  locations: [{id: 2, label: 'Pune'}],
};

const mountDialog = async (rule: object | null = null) => {
  const wrapper = shallowMount(AssignmentRuleDialog, {
    props: {
      rule,
      lookups: LOOKUPS,
      policyOptions: [{id: 1, label: 'Standard'}],
    },
    global: {
      mocks: {
        $t: (key: string) => key,
        $toast: {saveSuccess: jest.fn(), addSuccess: jest.fn()},
      },
      stubs: {'oxd-dialog': false},
    },
  });
  await flushPromises();
  // eslint-disable-next-line @typescript-eslint/no-explicit-any
  return {wrapper, vm: wrapper.vm as any};
};

describe('orangehrmWfoPlugin/components/AssignmentRuleDialog.vue', () => {
  beforeEach(() => {
    mockCreate.mockReset().mockResolvedValue({data: {data: {id: 20}}});
    mockUpdate.mockReset().mockResolvedValue({data: {data: {id: 12}}});
  });

  it('hides the job titles while the switch is Any', async () => {
    const {wrapper, vm} = await mountDialog();
    expect(vm.form.jobTitleMode).toBe('ANY');
    expect(wrapper.find('.wfo-rule-job-titles').exists()).toBe(false);

    vm.setJobTitleMode('ONLY');
    await flushPromises();
    expect(wrapper.find('.wfo-rule-job-titles').exists()).toBe(true);

    vm.setJobTitleMode('EXCEPT');
    await flushPromises();
    expect(wrapper.find('.wfo-rule-job-titles').exists()).toBe(true);

    vm.setJobTitleMode('ANY');
    await flushPromises();
    expect(wrapper.find('.wfo-rule-job-titles').exists()).toBe(false);
  });

  it('adds a rule with the job title mode and ids', async () => {
    const {wrapper, vm} = await mountDialog();
    vm.setJobTitleMode('EXCEPT');
    vm.form.jobTitles = [LOOKUPS.jobTitles[0]];
    vm.form.subunits = [LOOKUPS.subunits[0]];
    vm.form.includeChildren = false;
    vm.form.policy = {id: 1, label: 'Standard'};

    vm.onSave();
    await flushPromises();
    expect(mockCreate).toHaveBeenCalledWith({
      policyId: 1,
      subunitIds: [3],
      includeChildren: false,
      jobTitleMode: 'EXCEPT',
      jobTitleIds: [7],
      locationIds: [],
      empStatusIds: [],
    });
    expect(wrapper.emitted('saved')).toBeTruthy();
  });

  it('sends no job titles for Any, and Exempt as a null policy', async () => {
    const {vm} = await mountDialog();
    vm.setJobTitleMode('ONLY');
    vm.form.jobTitles = [LOOKUPS.jobTitles[1]];
    vm.setJobTitleMode('ANY');
    vm.form.policy = {id: 0, label: 'wfo.exempt'};

    vm.onSave();
    await flushPromises();
    expect(mockCreate).toHaveBeenCalledWith(
      expect.objectContaining({
        policyId: null,
        jobTitleMode: 'ANY',
        jobTitleIds: [],
      }),
    );
  });

  it('edits a rule in place and keeps its inactive policy choosable', async () => {
    const {vm} = await mountDialog({
      id: 12,
      sortOrder: 2,
      policy: {id: 5, name: 'Old', isActive: false},
      subunitIds: [3],
      includeChildren: true,
      jobTitleMode: 'ONLY',
      jobTitleIds: [8],
      locationIds: [2],
      empStatusIds: [1],
      matches: 4,
    });
    expect(vm.form.jobTitles).toEqual([LOOKUPS.jobTitles[1]]);
    expect(vm.form.policy).toEqual({id: 5, label: 'Old'});
    expect(vm.policySelectOptions.map((o: {id: number}) => o.id)).toEqual([
      0, 1, 5,
    ]);

    vm.onSave();
    await flushPromises();
    expect(mockUpdate).toHaveBeenCalledWith(12, {
      policyId: 5,
      subunitIds: [3],
      includeChildren: true,
      jobTitleMode: 'ONLY',
      jobTitleIds: [8],
      locationIds: [2],
      empStatusIds: [1],
    });
  });
});
