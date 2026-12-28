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

// Fork patch (WFO presence sources)
import {flushPromises, shallowMount} from '@vue/test-utils';
import Settings from '../Settings.vue';

const mockRequest = jest.fn();
let mockSettings: Record<string, unknown> = {};

// The real rules load the translator, which loads oxd
jest.mock('@/core/util/validation/rules', () => ({
  numberShouldBeBetweenMinAndMaxValue: () => () => true,
  required: () => true,
  validDateFormat: () => () => true,
}));

jest.mock('@/core/util/composable/useDateFormat', () => ({
  __esModule: true,
  default: () => ({userDateFormat: 'yyyy-MM-dd'}),
}));

jest.mock('@/orangehrmWfoPlugin/components/RoleRuleList', () => ({
  __esModule: true,
  default: {
    name: 'RoleRuleList',
    props: ['role', 'title'],
    template: '<div />',
  },
}));

jest.mock('@/core/util/services/api.service', () => ({
  APIService: class {
    private path: string;
    constructor(baseUrl: string, path: string) {
      this.path = path;
    }
    getAll() {
      if (this.path === '/api/v2/wfo/role-rules') {
        return Promise.resolve({data: {data: [], meta: {}}});
      }
      return Promise.resolve({data: {data: mockSettings}});
    }
    request(options: object) {
      return mockRequest(options);
    }
  },
}));

// eslint-disable-next-line @typescript-eslint/no-explicit-any
(window as any).appGlobal = {baseUrl: ''};

const loaded = (overrides: Record<string, unknown>) => ({
  goLiveDate: null,
  makeupWeeks: 2,
  allowMakeupBefore: false,
  settlingWorkDays: 2,
  halfDayExcuses: false,
  exceptionBackdateDays: 7,
  attachmentMaxMb: 5,
  hometownVisibility: 'link',
  hometownWarnDays: 30,
  blockMinDays: 5,
  blockPlanDeadlineDays: 14,
  presenceSources: ['essl'],
  availableSources: [
    {key: 'essl', active: true},
    {key: 'gate', active: false},
  ],
  presenceSourceActive: true,
  ...overrides,
});

const mountPage = async (
  overrides: Record<string, unknown> = {},
  props: Record<string, unknown> = {},
) => {
  mockSettings = loaded(overrides);
  const wrapper = shallowMount(Settings, {
    props,
    global: {
      mocks: {
        $t: (key: string) => key,
        $toast: {saveSuccess: jest.fn()},
      },
    },
  });
  await flushPromises();
  // eslint-disable-next-line @typescript-eslint/no-explicit-any
  return {wrapper, vm: wrapper.vm as any};
};

// Ticks or unticks a presence source. wrapper.vm hands back raw data here, so change the
// component's reactive data, as its checkbox's v-model does
// eslint-disable-next-line @typescript-eslint/no-explicit-any
const check = async (vm: any, key: string, value: boolean) => {
  vm.$.data.presenceSources[key] = value;
  await flushPromises();
};

describe('orangehrmWfoPlugin/pages/Settings.vue presence sources', () => {
  beforeEach(() => {
    mockRequest.mockReset();
    mockRequest.mockResolvedValue({data: {data: {}}});
  });

  it('lists the Viewer and Planner rules', async () => {
    const {wrapper} = await mountPage();
    const roles = wrapper
      .findAllComponents({name: 'RoleRuleList'})
      .map((list) => list.props('role'));
    expect(roles).toEqual(['VIEWER', 'PLANNER']);
  });

  it('shows a checkbox per available source, checked as configured', async () => {
    const {wrapper, vm} = await mountPage();
    expect(wrapper.findAll('.wfo-presence-source')).toHaveLength(2);
    expect(vm.presenceSources).toEqual({essl: true, gate: false});
    expect(vm.sourceLabel({key: 'essl', active: true})).toBe(
      'attendance.source_essl',
    );
    expect(vm.sourceLabel({key: 'gate', active: false})).toBe(
      'attendance.source_gate wfo.source_off',
    );
  });

  it('shows the banner only when no presence source is active', async () => {
    let {wrapper} = await mountPage();
    expect(wrapper.find('.wfo-no-presence-source').exists()).toBe(false);

    ({wrapper} = await mountPage({presenceSourceActive: false}));
    expect(wrapper.find('.wfo-no-presence-source').exists()).toBe(true);
  });

  it('saves the checked presence sources', async () => {
    const {vm} = await mountPage();
    await check(vm, 'gate', true);
    vm.onSave();
    await flushPromises();
    expect(mockRequest.mock.calls[0][0].data.presenceSources).toEqual([
      'essl',
      'gate',
    ]);
  });

  it('does not save without a presence source', async () => {
    const {vm} = await mountPage();
    await check(vm, 'essl', false);
    vm.onSave();
    await flushPromises();
    expect(mockRequest).not.toHaveBeenCalled();
    expect(vm.noPresenceSourceChosen).toBe(true);
  });
});

describe('orangehrmWfoPlugin/pages/Settings.vue mail warning', () => {
  it('warns only when email is not configured (spec §10)', async () => {
    let {wrapper} = await mountPage();
    expect(wrapper.find('.wfo-mail-not-configured').exists()).toBe(false);

    ({wrapper} = await mountPage({}, {mailConfigured: false}));
    expect(wrapper.find('.wfo-mail-not-configured').text()).toBe(
      'wfo.mail_not_configured',
    );
  });
});
