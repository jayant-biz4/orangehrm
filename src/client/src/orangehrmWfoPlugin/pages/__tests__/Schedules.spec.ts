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
import {shallowMount} from '@vue/test-utils';
import {$t} from '@/orangehrmWfoPlugin/util/__tests__/helpers/wfoLang';
import Schedules from '../Schedules.vue';
import SetScheduleTab from '../../components/SetScheduleTab.vue';
import UploadsTab from '../../components/UploadsTab.vue';
import ClientPostingsTab from '../../components/ClientPostingsTab.vue';

jest.mock('@/core/util/services/api.service', () => ({
  APIService: class {},
}));
jest.mock('@/core/util/helper/navigation', () => ({navigate: jest.fn()}));
jest.mock('@ohrm/oxd', () => ({
  OxdDialog: {template: '<div />'},
}));

// eslint-disable-next-line @typescript-eslint/no-explicit-any
(window as any).appGlobal = {baseUrl: ''};

const mountPage = (query: string, props: object = {}) => {
  window.history.replaceState({}, '', `/wfo/viewSchedules${query}`);
  return shallowMount(Schedules, {props, global: {mocks: {$t}}});
};

describe('orangehrmWfoPlugin/pages/Schedules.vue', () => {
  test('opens Set schedule by default', () => {
    const wrapper = mountPage('');
    expect(wrapper.findComponent(SetScheduleTab).exists()).toBe(true);
    expect(wrapper.findComponent(UploadsTab).exists()).toBe(false);
  });

  test('?tab=uploads opens Uploads', () => {
    const wrapper = mountPage('?tab=uploads');
    expect(wrapper.findComponent(UploadsTab).exists()).toBe(true);
    expect(wrapper.findComponent(SetScheduleTab).exists()).toBe(false);
  });

  test('?tab=postings opens Client postings', () => {
    const wrapper = mountPage('?tab=postings');
    expect(wrapper.findComponent(ClientPostingsTab).exists()).toBe(true);
    expect(wrapper.findComponent(SetScheduleTab).exists()).toBe(false);
  });

  test('an empNumber prop opens Set schedule filtered to that employee', () => {
    const wrapper = mountPage('?tab=uploads', {
      empNumber: 7,
      empName: 'Ann Lee',
    });
    const tab = wrapper.findComponent(SetScheduleTab);
    expect(tab.exists()).toBe(true);
    expect(tab.props()).toMatchObject({empNumber: 7, empName: 'Ann Lee'});
  });

  test('a WFO Planner gets no Client postings tab, even from the address', () => {
    const wrapper = mountPage('?tab=postings', {canEdit: false});
    expect(wrapper.findComponent(ClientPostingsTab).exists()).toBe(false);
    expect(wrapper.findComponent(SetScheduleTab).props('canEdit')).toBe(false);
    // eslint-disable-next-line @typescript-eslint/no-explicit-any
    const tabs = (wrapper.vm as any).tabs.map((tab: {id: string}) => tab.id);
    expect(tabs).toEqual(['set', 'uploads']);
  });

  test('choosing a tab shows it and keeps it in the address', async () => {
    const wrapper = mountPage('');
    // eslint-disable-next-line @typescript-eslint/no-explicit-any
    (wrapper.vm as any).onTab('uploads');
    await wrapper.vm.$nextTick();
    expect(wrapper.findComponent(UploadsTab).exists()).toBe(true);
    expect(window.location.search).toBe('?tab=uploads');
  });
});
