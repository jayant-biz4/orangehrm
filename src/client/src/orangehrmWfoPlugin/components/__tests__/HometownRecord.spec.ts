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
import HometownRecord from '../HometownRecord.vue';

const mockCreate = jest.fn();

jest.mock('@ohrm/oxd', () => ({
  OxdDialog: {template: '<div class="dialog"><slot /></div>'},
}));
jest.mock('@/core/util/services/api.service', () => ({
  APIService: class {
    setIgnorePath() {
      return undefined;
    }
    create(data: object) {
      return mockCreate(data);
    }
  },
}));

const ButtonStub = {
  props: ['label'],
  emits: ['click'],
  template: '<button @click="$emit(\'click\')">{{ label }}</button>',
};
const slot = {template: '<div><slot /></div>'};

const mountRecord = () =>
  mount(HometownRecord, {
    global: {
      mocks: {$t},
      stubs: {
        'oxd-text': slot,
        'oxd-divider': true,
        'oxd-form': slot,
        'oxd-form-row': slot,
        'oxd-form-actions': slot,
        'oxd-grid': slot,
        'oxd-grid-item': slot,
        'oxd-input-field': true,
        'date-input': true,
        'hometown-files': true,
        'wfo-employee-autocomplete': true,
        'oxd-button': ButtonStub,
      },
    },
  });

describe('orangehrmWfoPlugin/components/HometownRecord.vue', () => {
  beforeEach(() => {
    Object.assign(window, {appGlobal: {baseUrl: '', publicPath: ''}});
  });

  test('closing after the period was saved but an upload failed reloads the list', async () => {
    const wrapper = mountRecord();
    wrapper.vm.savedId = 5;
    await wrapper.findAll('button')[0].trigger('click');
    expect(wrapper.emitted('saved')).toBeTruthy();
    expect(wrapper.emitted('close')).toBeFalsy();
  });

  test('records the period with the PM and/or DM comments', async () => {
    mockCreate.mockResolvedValue({data: {data: {id: 5}}});
    const wrapper = mountRecord();
    Object.assign(wrapper.vm.form, {
      employee: {id: 3},
      fromDate: '2027-02-01',
      toDate: '2027-02-10',
      homeTown: 'Nagpur',
      reason: 'Surgery',
      consulted: [{id: 9}],
      managerComments: ' DM agrees ',
    });
    await wrapper.find('.wfo-hometown-record-save').trigger('click');
    await flushPromises();
    expect(mockCreate).toHaveBeenCalledWith({
      empNumber: 3,
      fromDate: '2027-02-01',
      toDate: '2027-02-10',
      homeTown: 'Nagpur',
      reason: 'Surgery',
      consulted: [9],
      managerComments: 'DM agrees',
    });
  });

  test('the PM and/or DM comments are limited to 2000 characters', async () => {
    mockCreate.mockClear();
    const wrapper = mountRecord();
    Object.assign(wrapper.vm.form, {
      employee: {id: 3},
      fromDate: '2027-02-01',
      toDate: '2027-02-10',
      homeTown: 'Nagpur',
      reason: 'Surgery',
      managerComments: 'x'.repeat(2001),
    });
    await wrapper.find('.wfo-hometown-record-save').trigger('click');
    await flushPromises();
    expect(mockCreate).not.toHaveBeenCalled();
    expect(wrapper.vm.errors.managerComments).toBe(
      'Should not exceed 2000 characters',
    );
  });

  test('closing before anything was saved just closes', async () => {
    const wrapper = mountRecord();
    await wrapper.findAll('button')[0].trigger('click');
    expect(wrapper.emitted('close')).toBeTruthy();
    expect(wrapper.emitted('saved')).toBeFalsy();
  });
});
