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

// Fork patch (eSSL device)
import {flushPromises, shallowMount} from '@vue/test-utils';
import Settings from '../Settings.vue';

const mockRequest = jest.fn();
// eslint-disable-next-line @typescript-eslint/no-explicit-any
let mockSettings: any;

// The rules load the translator, which loads oxd
jest.mock('@/core/util/validation/rules', () => ({
  required: () => true,
  validTimeFormat: () => true,
}));

jest.mock('@/core/components/inputs/TimeInput', () => ({
  __esModule: true,
  default: {template: '<div />'},
}));

jest.mock('@/core/util/services/api.service', () => ({
  APIService: class {
    getAll() {
      return Promise.resolve({data: {data: mockSettings}});
    }
    request(options: object) {
      return mockRequest(options);
    }
  },
}));

// eslint-disable-next-line @typescript-eslint/no-explicit-any
(window as any).appGlobal = {baseUrl: ''};

const loaded = {
  dayStart: '00:00',
  punchOutFrom: '18:00',
  clients: ['Mumbai office', 'Pune office'],
  lastImportAt: '2026-12-21T10:15:30Z',
  syncStale: false,
  moduleEnabled: true,
};

const mountPage = async (data: object = {}) => {
  mockSettings = {...loaded, ...data};
  const saveSuccess = jest.fn();
  const wrapper = shallowMount(Settings, {
    global: {
      mocks: {
        $t: (key: string) => key,
        $toast: {saveSuccess},
      },
    },
  });
  await flushPromises();
  return {wrapper, saveSuccess};
};

describe('orangehrmEsslDevicePlugin/pages/Settings.vue', () => {
  beforeEach(() => mockRequest.mockReset());

  it('loads the times, the clients, the last sync and the module state', async () => {
    const {wrapper} = await mountPage();
    // eslint-disable-next-line @typescript-eslint/no-explicit-any
    const vm = wrapper.vm as any;

    expect(vm.settings).toEqual({dayStart: '00:00', punchOutFrom: '18:00'});
    expect(vm.clients).toEqual(['Mumbai office', 'Pune office']);
    expect(wrapper.find('.essl-last-sync').text()).toContain('21/12/2026');
    expect(wrapper.find('.essl-last-sync').text()).toContain('IST');
    expect(wrapper.find('.essl-module-state').text()).toBe(
      'attendance.essl_module_on',
    );
    expect(wrapper.findAll('.essl-clients li')).toHaveLength(2);
  });

  it('shows no warning while the sync is fresh', async () => {
    const {wrapper} = await mountPage();
    expect(wrapper.find('.essl-sync-stale').exists()).toBe(false);
  });

  it('warns when the sync is stale', async () => {
    const {wrapper} = await mountPage({syncStale: true});
    expect(wrapper.find('.essl-sync-stale').text()).toBe(
      'attendance.essl_sync_stale',
    );
  });

  it('says so when nothing has synced and no client is allowed', async () => {
    const {wrapper} = await mountPage({lastImportAt: null, clients: []});
    expect(wrapper.find('.essl-last-sync').text()).toBe(
      'attendance.essl_never_synced',
    );
    expect(wrapper.find('.essl-no-clients').exists()).toBe(true);
  });

  it('shows the module as off', async () => {
    const {wrapper} = await mountPage({moduleEnabled: false});
    expect(wrapper.find('.essl-module-state').text()).toBe(
      'attendance.essl_module_off',
    );
  });

  it('saves both times with a PUT and shows the saved values', async () => {
    mockRequest.mockResolvedValue({
      data: {data: {...loaded, dayStart: '05:30', punchOutFrom: '17:00'}},
    });
    const {wrapper, saveSuccess} = await mountPage();
    // eslint-disable-next-line @typescript-eslint/no-explicit-any
    const vm = wrapper.vm as any;
    vm.settings.dayStart = '05:30';
    vm.settings.punchOutFrom = '17:00';

    vm.onSave();
    await flushPromises();

    expect(mockRequest).toHaveBeenCalledWith({
      method: 'PUT',
      data: {dayStart: '05:30', punchOutFrom: '17:00'},
    });
    expect(saveSuccess).toHaveBeenCalled();
    expect(vm.settings).toEqual({dayStart: '05:30', punchOutFrom: '17:00'});
  });
});
