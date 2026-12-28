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
      empNumbers: null,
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
      empNumbers: null,
    });
  });

  it('does not ask for employment status', async () => {
    const {wrapper} = await mountDialog();
    expect(wrapper.find('[label="wfo.employment_statuses"]').exists()).toBe(
      false,
    );
  });

  it('picks job titles from a multi-select with a search box above it', async () => {
    const {wrapper, vm} = await mountDialog();
    vm.setJobTitleMode('ONLY');
    await flushPromises();
    expect(
      wrapper.find('.wfo-rule-job-titles .wfo-rule-job-title-search').exists(),
    ).toBe(true);
    expect(
      wrapper.find('.wfo-rule-job-titles [type="multiselect"]').exists(),
    ).toBe(true);
  });
});

describe('orangehrmWfoPlugin/components/AssignmentRuleDialog.vue job titles by sub-unit', () => {
  // Tree order: Engineering > (Platform > Infra), then HR
  const TREE_LOOKUPS = {
    subunits: [
      {id: 1, label: 'Engineering', _indent: 1, level: 0},
      {id: 2, label: 'Platform', _indent: 2, level: 1},
      {id: 4, label: 'Infra', _indent: 3, level: 2},
      {id: 5, label: 'HR', _indent: 1, level: 0},
    ],
    // No sub-units: used everywhere
    jobTitles: [
      {id: 10, label: 'Analyst', subunitIds: []},
      {id: 11, label: 'Developer', subunitIds: [1]},
      {id: 12, label: 'SRE', subunitIds: [4]},
      {id: 13, label: 'Recruiter', subunitIds: [5]},
      {id: 14, label: 'Tech Writer', subunitIds: [2, 5]},
    ],
    locations: [],
  };

  const mountTree = async (rule: object | null = null) => {
    const wrapper = shallowMount(AssignmentRuleDialog, {
      props: {rule, lookups: TREE_LOOKUPS, policyOptions: []},
      global: {
        mocks: {$t: (key: string) => key, $toast: {saveSuccess: jest.fn()}},
        stubs: {'oxd-dialog': false},
      },
    });
    await flushPromises();
    // The component's own proxy: changes made through it are reactive, so the options follow them
    // eslint-disable-next-line @typescript-eslint/no-explicit-any
    return (wrapper.vm as any).$.proxy;
  };
  const subunits = (...ids: number[]) =>
    TREE_LOOKUPS.subunits.filter((option) => ids.includes(option.id));
  const ids = (options: {id: number}[]) => options.map((option) => option.id);

  it('lists every job title while no sub-unit is chosen', async () => {
    const vm = await mountTree();
    expect(ids(vm.jobTitleOptions)).toEqual([10, 11, 12, 13, 14]);
  });

  it('lists the titles used in a chosen sub-unit, and those used everywhere', async () => {
    const vm = await mountTree();
    vm.form.includeChildren = false;
    vm.form.subunits = subunits(5);
    expect(ids(vm.jobTitleOptions)).toEqual([10, 13, 14]);
  });

  it('lists the titles of any of the chosen sub-units', async () => {
    const vm = await mountTree();
    vm.form.includeChildren = false;
    vm.form.subunits = subunits(1, 5);
    expect(ids(vm.jobTitleOptions)).toEqual([10, 11, 13, 14]);
  });

  it('counts titles of sub-units under a chosen one when they are included', async () => {
    const vm = await mountTree();
    vm.form.subunits = subunits(1);
    vm.form.includeChildren = true;
    expect(ids(vm.jobTitleOptions)).toEqual([10, 11, 12, 14]);

    vm.form.includeChildren = false;
    expect(ids(vm.jobTitleOptions)).toEqual([10, 11]);
  });

  it('stops at the end of the chosen sub-unit', async () => {
    const vm = await mountTree();
    vm.form.subunits = subunits(4);
    vm.form.includeChildren = true;
    expect(ids(vm.jobTitleOptions)).toEqual([10, 12]);
  });

  it("keeps the rule's own job titles listed and chosen outside the sub-units", async () => {
    const vm = await mountTree({
      id: 30,
      sortOrder: 1,
      policy: null,
      subunitIds: [5],
      includeChildren: false,
      jobTitleMode: 'ONLY',
      jobTitleIds: [11, 13],
      locationIds: [],
      matches: 0,
    });
    expect(ids(vm.form.jobTitles)).toEqual([11, 13]);
    expect(ids(vm.jobTitleOptions)).toEqual([10, 11, 13, 14]);
  });

  it('lists every title of the chosen sub-units while the search box is empty', async () => {
    const vm = await mountTree();
    vm.form.includeChildren = false;
    vm.form.subunits = subunits(5);
    vm.jobTitleSearch = '';
    expect(ids(vm.jobTitleChoices)).toEqual([10, 13, 14]);
  });

  it('narrows the titles of the chosen sub-units by what is typed', async () => {
    const vm = await mountTree();
    vm.form.includeChildren = false;
    vm.form.subunits = subunits(5);
    // Developer (r) is not used in HR
    vm.jobTitleSearch = 'R';
    expect(ids(vm.jobTitleChoices)).toEqual([13, 14]);
    vm.jobTitleSearch = '  writer ';
    expect(ids(vm.jobTitleChoices)).toEqual([14]);
    vm.jobTitleSearch = 'zzz';
    expect(ids(vm.jobTitleChoices)).toEqual([]);
  });

  it('keeps the chosen titles in the options, so their chips stay', async () => {
    const vm = await mountTree();
    vm.form.jobTitles = [TREE_LOOKUPS.jobTitles[0]];
    vm.jobTitleSearch = 'writer';
    expect(ids(vm.jobTitleChoices)).toEqual([10, 14]);
  });

  it('takes regex characters as plain text', async () => {
    const vm = await mountTree();
    vm.jobTitleSearch = '(';
    expect(() => vm.jobTitleChoices).not.toThrow();
    expect(ids(vm.jobTitleChoices)).toEqual([]);
    vm.jobTitleSearch = '[';
    expect(ids(vm.jobTitleChoices)).toEqual([]);
  });

  it('names employees instead of organisation criteria', async () => {
    const {wrapper, vm} = await mountDialog();
    expect(vm.form.matchBy).toBe('ORGANISATION');
    expect(wrapper.find('.wfo-rule-named').exists()).toBe(false);

    vm.form.subunits = [LOOKUPS.subunits[0]];
    vm.setMatchBy('NAMED');
    await flushPromises();
    expect(wrapper.find('.wfo-rule-named').exists()).toBe(true);
    expect(wrapper.find('.wfo-rule-job-title-box').exists()).toBe(false);

    vm.form.employees = [
      {id: 4, label: 'Asha Rao'},
      {id: 9, label: 'Ravi Kumar'},
    ];
    vm.form.policy = {id: 1, label: 'Standard'};
    vm.onSave();
    await flushPromises();
    expect(mockCreate).toHaveBeenCalledWith({
      policyId: 1,
      subunitIds: [],
      includeChildren: true,
      jobTitleMode: 'ANY',
      jobTitleIds: [],
      locationIds: [],
      empNumbers: [4, 9],
    });
  });

  it('opens a named rule with its employees, past ones marked', async () => {
    const {vm} = await mountDialog({
      id: 14,
      sortOrder: 1,
      policy: {id: 1, name: 'Standard', isActive: true},
      subunitIds: [],
      includeChildren: true,
      jobTitleMode: 'ANY',
      jobTitleIds: [],
      locationIds: [],
      empNumbers: [4, 6],
      employees: [
        {empNumber: 4, name: 'Asha Rao', isPastEmployee: false},
        {empNumber: 6, name: 'Gone Away', isPastEmployee: true},
      ],
      matches: 1,
    });
    expect(vm.form.matchBy).toBe('NAMED');
    expect(vm.form.employees).toEqual([
      {id: 4, label: 'Asha Rao'},
      {id: 6, label: 'Gone Away general.past_employee'},
    ]);

    vm.onSave();
    await flushPromises();
    expect(mockUpdate).toHaveBeenCalledWith(
      14,
      expect.objectContaining({empNumbers: [4, 6], subunitIds: []}),
    );
  });
});
