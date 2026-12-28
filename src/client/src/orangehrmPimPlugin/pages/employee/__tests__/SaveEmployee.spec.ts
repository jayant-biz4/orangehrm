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
// Fork patch (WFO): the WFO Policy field on Add Employee
import {flushPromises, shallowMount} from '@vue/test-utils';

const mockCreate = jest.fn();

jest.mock('@ohrm/oxd', () => ({OxdSwitchInput: {template: '<div />'}}), {
  virtual: true,
});
jest.mock('@ohrm/core/util/helper/navigation', () => ({navigate: jest.fn()}), {
  virtual: true,
});
jest.mock('@/orangehrmPimPlugin/components/ProfileImageInput', () => ({
  template: '<div />',
}));
jest.mock('@/orangehrmPimPlugin/components/FullNameInput', () => ({
  template: '<div />',
}));
jest.mock('@/core/components/inputs/PasswordInput', () => ({
  template: '<div />',
}));
jest.mock(
  '@ohrm/core/util/validation/rules',
  () => ({
    required: () => true,
    shouldNotExceedCharLength: () => () => true,
    shouldNotLessThanCharLength: () => () => true,
    maxFileSize: () => () => true,
    validFileTypes: () => () => true,
  }),
  {virtual: true},
);
jest.mock('@/core/util/composable/useServerValidation', () => ({
  __esModule: true,
  default: () => ({createUniqueValidator: () => () => true}),
}));
jest.mock('@/core/util/services/api.service', () => ({
  APIService: class {
    getAll() {
      return Promise.resolve({data: {data: []}});
    }
    create(data: object) {
      return mockCreate(data);
    }
  },
}));

// eslint-disable-next-line @typescript-eslint/no-explicit-any
(window as any).appGlobal = {baseUrl: '', publicPath: ''};
// The page reads appGlobal when it loads, so it is loaded after this
// eslint-disable-next-line @typescript-eslint/no-var-requires
const SaveEmployee = require('../SaveEmployee.vue').default;

const choices = {
  policies: [
    {id: 2, label: 'Managers'},
    {id: 1, label: 'Standard'},
  ],
  exemptDefault: false,
  defaultPolicyId: 2,
};

const mountPage = async (wfoChoices: object | null) => {
  const wrapper = shallowMount(SaveEmployee, {
    props: {empId: '0042', allowedImageTypes: [], wfoChoices},
    global: {
      mocks: {
        $t: (key: string) => key,
        $toast: {saveSuccess: jest.fn()},
      },
    },
  });
  await flushPromises();
  // eslint-disable-next-line @typescript-eslint/no-explicit-any
  return wrapper.vm as any;
};

const sentBody = async (vm: {onSave: () => void}) => {
  mockCreate.mockResolvedValue({data: {data: {empNumber: 9}}});
  vm.onSave();
  await flushPromises();
  return mockCreate.mock.calls[mockCreate.mock.calls.length - 1][0];
};

describe('orangehrmPimPlugin/pages/employee/SaveEmployee.vue WFO policy', () => {
  beforeEach(() => mockCreate.mockReset());

  it('starts on the default policy and sends it', async () => {
    const vm = await mountPage(choices);
    expect(vm.wfoPolicy).toEqual({id: 2, label: 'Managers'});
    expect(await sentBody(vm)).toMatchObject({wfoPolicyId: 2});
  });

  it('starts on Exempt when it is the default and sends exempt', async () => {
    const vm = await mountPage({
      ...choices,
      exemptDefault: true,
      defaultPolicyId: null,
    });
    expect(vm.wfoPolicy).toEqual({id: 0, label: 'wfo.exempt'});
    const body = await sentBody(vm);
    expect(body.wfoExempt).toBe(true);
    expect(body).not.toHaveProperty('wfoPolicyId');
  });

  it('starts empty without a default', async () => {
    const vm = await mountPage({
      ...choices,
      exemptDefault: false,
      defaultPolicyId: null,
    });
    expect(vm.wfoPolicy).toBe(null);
  });

  it('sends nothing about WFO for users who do not choose', async () => {
    const vm = await mountPage(null);
    const body = await sentBody(vm);
    expect(body).not.toHaveProperty('wfoPolicyId');
    expect(body).not.toHaveProperty('wfoExempt');
  });
});
