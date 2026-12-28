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
import AssignmentRuleList from '../AssignmentRuleList.vue';

const mockGetAll = jest.fn();
const mockRequest = jest.fn();
const mockDeleteAll = jest.fn();
const mockSetIgnorePath = jest.fn();
const mockHandleError = jest.fn();

jest.mock('@/core/components/dialogs/DeleteConfirmationDialog', () => ({
  __esModule: true,
  default: {
    template: '<div />',
    methods: {showDialog: () => Promise.resolve('ok')},
  },
}));
const mockApplyAnswer = jest.fn();
const mockInfo = jest.fn();
const mockNavigate = jest.fn();
jest.mock('@/core/components/dialogs/ConfirmationDialog', () => ({
  __esModule: true,
  default: {
    template: '<div />',
    methods: {showDialog: () => Promise.resolve(mockApplyAnswer())},
  },
}));
jest.mock('@/core/util/helper/navigation', () => ({
  navigate: (url: string) => mockNavigate(url),
}));
jest.mock('@/orangehrmWfoPlugin/components/AssignmentRuleDialog', () => ({
  __esModule: true,
  default: {template: '<div />'},
}));
jest.mock('@/orangehrmWfoPlugin/util/useWfoError', () => ({
  __esModule: true,
  default: () => ({showError: jest.fn(), handleError: mockHandleError}),
}));
jest.mock('@/orangehrmWfoPlugin/util/lookups', () => ({
  loadWfoLookups: () =>
    Promise.resolve({
      subunits: [{id: 3, name: 'Delivery', level: 0}],
      allSubunits: [{id: 3, name: 'Delivery', level: 0}],
      rootSubunitId: null,
      jobTitles: [
        {id: 7, name: 'CTO', subunitIds: []},
        {id: 8, name: 'Architect', subunitIds: [3]},
      ],
      employmentStatuses: [{id: 1, name: 'Full-Time'}],
      locations: [{id: 2, name: 'Pune'}],
    }),
}));
jest.mock('@/core/util/services/api.service', () => ({
  APIService: class {
    private path: string;
    constructor(baseUrl: string, path: string) {
      this.path = path;
    }
    setIgnorePath(ignorePath: string) {
      mockSetIgnorePath(this.path, ignorePath);
    }
    getAll() {
      return mockGetAll(this.path);
    }
    deleteAll(data: object) {
      return mockDeleteAll(this.path, data);
    }
    request(options: object) {
      return mockRequest(this.path, options);
    }
  },
}));

// eslint-disable-next-line @typescript-eslint/no-explicit-any
(window as any).appGlobal = {baseUrl: ''};

const rule = (id: number, sortOrder: number, overrides: object = {}) => ({
  id,
  sortOrder,
  policy: {id: 1, name: 'Standard', isActive: true},
  subunitIds: [],
  includeChildren: true,
  jobTitleMode: 'ANY',
  jobTitleIds: [],
  locationIds: [],
  matches: 0,
  ...overrides,
});

const RULES = [
  rule(11, 1, {
    subunitIds: [3],
    jobTitleMode: 'ONLY',
    jobTitleIds: [7, 8],
    matches: 9,
  }),
  rule(12, 2, {
    subunitIds: [3],
    includeChildren: false,
    jobTitleMode: 'EXCEPT',
    jobTitleIds: [7],
    locationIds: [2],
    policy: null,
  }),
  rule(13, 3),
];

const DEFAULT_NOT_SET = {set: false, exempt: false, policy: null};

const mountList = async (defaultPolicy: object = DEFAULT_NOT_SET) => {
  mockGetAll.mockImplementation((path: string) =>
    Promise.resolve(
      path === '/api/v2/wfo/default-policy'
        ? {data: {data: defaultPolicy}}
        : {data: {data: RULES, meta: {total: 3}}},
    ),
  );
  const wrapper = shallowMount(AssignmentRuleList, {
    props: {
      policyOptions: [
        {id: 1, label: 'Standard'},
        {id: 2, label: 'Managers'},
      ],
    },
    global: {
      mocks: {
        $t: (key: string) => key,
        $toast: {
          saveSuccess: jest.fn(),
          deleteSuccess: jest.fn(),
          info: mockInfo,
        },
      },
      stubs: {'delete-confirmation': false, 'confirmation-dialog': false},
    },
  });
  await flushPromises();
  // eslint-disable-next-line @typescript-eslint/no-explicit-any
  return {wrapper, vm: wrapper.vm as any};
};

const reordered = (ids: number[]) => ({
  data: {
    data: ids.map((id, index) => ({
      ...RULES.find((item) => item.id === id),
      sortOrder: index + 1,
    })),
  },
});

describe('orangehrmWfoPlugin/components/AssignmentRuleList.vue', () => {
  beforeEach(() => {
    mockGetAll.mockReset();
    mockRequest.mockReset();
    mockDeleteAll.mockReset();
    mockHandleError.mockReset();
  });

  it('lists the rules in order with their criteria in words', async () => {
    const {vm} = await mountList();
    expect(mockGetAll).toHaveBeenCalledWith('/api/v2/wfo/assignment-rules');
    expect(vm.rows).toEqual([
      {
        id: 11,
        number: 1,
        subunit: 'Delivery wfo.plus_sub_units',
        jobTitles: 'wfo.only_these: CTO, Architect',
        location: 'wfo.any',
        policy: 'Standard',
        matches: 9,
        named: null,
      },
      {
        id: 12,
        number: 2,
        subunit: 'Delivery',
        jobTitles: 'wfo.all_except_these: CTO',
        location: 'Pune',
        policy: 'wfo.exempt',
        matches: 0,
        named: null,
      },
      {
        id: 13,
        number: 3,
        subunit: 'wfo.any',
        jobTitles: 'wfo.any',
        location: 'wfo.any',
        policy: 'Standard',
        matches: 0,
        named: null,
      },
    ]);
  });

  it('moves a rule down and up with the arrows', async () => {
    const {vm} = await mountList();
    mockRequest.mockResolvedValue(reordered([12, 11, 13]));

    vm.moveDown(0);
    await flushPromises();
    expect(mockRequest).toHaveBeenLastCalledWith(
      '/api/v2/wfo/assignment-rules/order',
      {method: 'PUT', data: {ids: [12, 11, 13]}},
    );
    expect(vm.rows.map((row: {id: number}) => row.id)).toEqual([12, 11, 13]);

    mockRequest.mockResolvedValue(reordered([12, 13, 11]));
    vm.moveUp(2);
    await flushPromises();
    expect(mockRequest).toHaveBeenLastCalledWith(
      '/api/v2/wfo/assignment-rules/order',
      {method: 'PUT', data: {ids: [12, 13, 11]}},
    );
  });

  it('does not move the first rule up or the last rule down', async () => {
    const {vm} = await mountList();
    vm.moveUp(0);
    vm.moveDown(2);
    await flushPromises();
    expect(mockRequest).not.toHaveBeenCalled();
  });

  it('moves a dragged rule to where it is dropped', async () => {
    const {vm} = await mountList();
    mockRequest.mockResolvedValue(reordered([13, 11, 12]));

    vm.onDragStart(2);
    vm.onDrop(0);
    await flushPromises();
    expect(mockRequest).toHaveBeenCalledWith(
      '/api/v2/wfo/assignment-rules/order',
      {method: 'PUT', data: {ids: [13, 11, 12]}},
    );
  });

  it('toasts a rejected rule call once, by its own error handler', async () => {
    const {vm} = await mountList();
    // the API service leaves 422 and 400 of the rule paths to handleError
    expect(mockSetIgnorePath).toHaveBeenCalledWith(
      '/api/v2/wfo/assignment-rules',
      '/wfo/assignment-rules',
    );
    expect(mockSetIgnorePath).toHaveBeenCalledWith(
      '/api/v2/wfo/assignment-rules/order',
      '/wfo/assignment-rules',
    );
    const error = {response: {status: 422}};
    mockRequest.mockRejectedValue(error);

    vm.moveDown(0);
    await flushPromises();
    expect(mockHandleError).toHaveBeenCalledTimes(1);
    expect(mockHandleError).toHaveBeenCalledWith(error);
  });

  it('renumbers the rules left after a delete', async () => {
    const {vm} = await mountList();
    mockDeleteAll.mockResolvedValue({data: {data: [11]}});
    mockRequest.mockResolvedValue(reordered([12, 13]));

    vm.onClickDelete({id: 11});
    await flushPromises();
    expect(mockDeleteAll).toHaveBeenCalledWith('/api/v2/wfo/assignment-rules', {
      ids: [11],
    });
    expect(mockRequest).toHaveBeenCalledWith(
      '/api/v2/wfo/assignment-rules/order',
      {method: 'PUT', data: {ids: [12, 13]}},
    );
  });

  it('gives the dialog the sub-units in tree order and the sub-units of each job title', async () => {
    const {vm} = await mountList();
    expect(vm.lookupOptions.subunits).toEqual([
      {id: 3, label: 'Delivery', _indent: 1, level: 0},
    ]);
    expect(vm.lookupOptions.jobTitles).toEqual([
      {id: 7, label: 'CTO', subunitIds: []},
      {id: 8, label: 'Architect', subunitIds: [3]},
    ]);
    // Employment status is no longer a rule criterion
    expect(Object.keys(vm.lookupOptions)).toEqual([
      'subunits',
      'jobTitles',
      'locations',
    ]);
  });
});

describe('orangehrmWfoPlugin/components/AssignmentRuleList.vue everyone else', () => {
  beforeEach(() => {
    mockGetAll.mockReset();
    mockRequest.mockReset();
  });

  const saved = (data: object) => ({data: {data}});

  it('shows the saved default policy, or None', async () => {
    const {vm} = await mountList({
      set: true,
      exempt: false,
      policy: {id: 2, name: 'Managers'},
    });
    expect(mockGetAll).toHaveBeenCalledWith('/api/v2/wfo/default-policy');
    expect(vm.defaultLabel).toBe('Managers');
    expect(vm.defaultMatches).toBeNull();

    const {vm: notSet} = await mountList();
    expect(notSet.defaultLabel).toBe('wfo.none');
    expect(notSet.defaultMatches).toBeNull();

    const {vm: counted} = await mountList({
      set: true,
      exempt: true,
      policy: null,
      matches: 34,
    });
    expect(counted.defaultMatches).toBe(34);
  });

  it('offers Exempt and the active policies for everyone else', async () => {
    const {vm} = await mountList();
    expect(vm.defaultOptions).toEqual([
      {id: 0, label: 'wfo.exempt'},
      {id: 1, label: 'Standard'},
      {id: 2, label: 'Managers'},
    ]);
  });

  it('sends Exempt as exempt without a policy', async () => {
    mockRequest.mockResolvedValue(
      saved({set: true, exempt: true, policy: null}),
    );
    const {vm} = await mountList();
    vm.onEditDefault();
    vm.defaultChoice = {id: 0, label: 'wfo.exempt'};
    vm.onSaveDefault();
    await flushPromises();
    expect(mockRequest).toHaveBeenCalledWith('/api/v2/wfo/default-policy', {
      method: 'PUT',
      data: {policyId: null, exempt: true},
    });
    expect(vm.defaultLabel).toBe('wfo.exempt');
  });

  it('sends a policy, or neither for none, and closes the editor', async () => {
    mockRequest.mockResolvedValue(
      saved({set: true, exempt: false, policy: {id: 2, name: 'Managers'}}),
    );
    const {vm} = await mountList();
    vm.onEditDefault();
    expect(vm.isEditingDefault).toBe(true);
    vm.defaultChoice = {id: 2, label: 'Managers'};
    vm.onSaveDefault();
    await flushPromises();
    expect(mockRequest).toHaveBeenLastCalledWith('/api/v2/wfo/default-policy', {
      method: 'PUT',
      data: {policyId: 2, exempt: false},
    });
    expect(vm.isEditingDefault).toBe(false);
    expect(vm.defaultLabel).toBe('Managers');

    mockRequest.mockResolvedValue(saved(DEFAULT_NOT_SET));
    vm.onEditDefault();
    expect(vm.defaultChoice).toEqual({id: 2, label: 'Managers'});
    vm.defaultChoice = null;
    vm.onSaveDefault();
    await flushPromises();
    expect(mockRequest).toHaveBeenLastCalledWith('/api/v2/wfo/default-policy', {
      method: 'PUT',
      data: {policyId: null, exempt: false},
    });
    expect(vm.defaultLabel).toBe('wfo.none');
  });

  it('describes a named rule by its employees, five at most', async () => {
    const {vm} = await mountList();
    const employees = (count: number) =>
      Array.from({length: count}, (_, i) => ({
        empNumber: i + 1,
        name: `E${i + 1}`,
        isPastEmployee: i === 1,
      }));
    expect(
      vm.describeNamed(
        rule(20, 1, {empNumbers: [1, 2], employees: employees(2)}),
      ),
    ).toBe('E1, E2 general.past_employee');
    expect(
      vm.describeNamed(
        rule(21, 1, {
          empNumbers: [1, 2, 3, 4, 5, 6, 7],
          employees: employees(7),
        }),
      ),
    ).toBe('wfo.named_more');
    expect(vm.describeNamed(rule(22, 1, {empNumbers: null}))).toBeNull();
  });

  it('asks to apply the rules after a save: yes opens Apply rules', async () => {
    const {vm} = await mountList();
    const loadsBefore = mockGetAll.mock.calls.filter(
      ([path]: [string]) => path === '/api/v2/wfo/default-policy',
    ).length;
    mockApplyAnswer.mockReturnValue('ok');
    mockNavigate.mockReset();
    vm.onSaved();
    await flushPromises();
    expect(mockNavigate).toHaveBeenCalledWith('/wfo/applyAssignmentRules');
    // The Everyone else count is loaded again
    expect(
      mockGetAll.mock.calls.filter(
        ([path]: [string]) => path === '/api/v2/wfo/default-policy',
      ).length,
    ).toBe(loadsBefore + 1);
  });

  it('asks to apply the rules after a save: no says they can be applied later', async () => {
    const {vm} = await mountList();
    mockApplyAnswer.mockReturnValue('cancel');
    mockNavigate.mockReset();
    mockInfo.mockReset();
    vm.onSaved();
    await flushPromises();
    expect(mockNavigate).not.toHaveBeenCalled();
    expect(mockInfo).toHaveBeenCalledWith({
      title: 'general.info',
      message: 'wfo.apply_rules_later',
    });
  });
});
