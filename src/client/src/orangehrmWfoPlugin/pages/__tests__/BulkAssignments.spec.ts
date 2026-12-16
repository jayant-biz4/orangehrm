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
import BulkAssignments from '../BulkAssignments.vue';

const mockNavigate = jest.fn();

// The sections have their own specs (and pull in oxd)
jest.mock('@/orangehrmWfoPlugin/components/AssignmentRuleList', () => ({
  __esModule: true,
  default: {
    name: 'WfoAssignmentRuleList',
    props: ['policyOptions'],
    template: '<div><slot name="actions" /></div>',
  },
}));
jest.mock('@/orangehrmWfoPlugin/components/BulkRunList', () => ({
  __esModule: true,
  default: {template: '<div />'},
}));
jest.mock('@/orangehrmWfoPlugin/components/BulkRunDetail', () => ({
  __esModule: true,
  default: {template: '<div />'},
}));
jest.mock('@/core/util/helper/navigation', () => ({
  navigate: (path: string) => mockNavigate(path),
}));
jest.mock('@/core/util/services/api.service', () => ({
  APIService: class {
    getAll() {
      return Promise.resolve({
        data: {
          data: [
            {id: 1, name: 'Standard', isActive: true},
            {id: 2, name: 'Old', isActive: false},
          ],
        },
      });
    }
  },
}));

// eslint-disable-next-line @typescript-eslint/no-explicit-any
(window as any).appGlobal = {baseUrl: ''};

const mountPage = async () => {
  const wrapper = shallowMount(BulkAssignments, {
    global: {
      mocks: {$t: (key: string) => key},
      // Rendered (it is a mock), so the Apply Rules button in its slot can be found
      stubs: {WfoAssignmentRuleList: false},
    },
  });
  await flushPromises();
  return wrapper;
};

describe('orangehrmWfoPlugin/pages/BulkAssignments.vue', () => {
  beforeEach(() => mockNavigate.mockReset());

  it('shows the assignment rules, with Everyone else, given the active policies', async () => {
    const wrapper = await mountPage();
    const rules = wrapper.findComponent({name: 'WfoAssignmentRuleList'});
    expect(rules.exists()).toBe(true);
    expect(rules.props('policyOptions')).toEqual([{id: 1, label: 'Standard'}]);
  });

  it('puts Apply Rules next to the rules and opens the preview', async () => {
    const wrapper = await mountPage();
    const rules = wrapper.findComponent({name: 'WfoAssignmentRuleList'});
    const apply = rules.find('[label="wfo.apply_rules"]');
    expect(apply.exists()).toBe(true);
    // eslint-disable-next-line @typescript-eslint/no-explicit-any
    (wrapper.vm as any).onClickApplyRules();
    expect(mockNavigate).toHaveBeenCalledWith('/wfo/applyAssignmentRules');
  });

  it('has no one-time bulk assign form: the rules replace it', async () => {
    const wrapper = await mountPage();
    expect(wrapper.find('bulk-assign-stub').exists()).toBe(false);
    expect(wrapper.text()).not.toContain('wfo.bulk_one_time_note');
    expect(wrapper.text()).toContain('wfo.bulk_assignments_note');
  });

  it('keeps the previous runs, the manual ones included', async () => {
    const wrapper = await mountPage();
    expect(wrapper.find('bulk-run-list-stub').exists()).toBe(true);
  });
});
