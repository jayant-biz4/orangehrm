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
import {mount} from '@vue/test-utils';
import {$t} from '@/orangehrmWfoPlugin/util/__tests__/helpers/wfoLang';
import MissedDaysList from '../MissedDaysList.vue';

jest.mock('@/orangehrmWfoPlugin/util/useWfoDate', () => ({
  __esModule: true,
  default: () => ({formatApiDate: (date: string) => date}),
}));

const missed = (extra = {}) => ({
  date: '2026-12-18',
  status: 'MISSED_OPEN',
  windowEnd: '2027-01-01',
  makeupDay: null,
  flagNoApproval: false,
  exception: null,
  canApply: true,
  canEdit: false,
  ...extra,
});

const mountList = (days: object[]) => {
  Object.assign(window, {appGlobal: {baseUrl: '/web/index.php'}});
  return mount(MissedDaysList, {props: {days}, global: {mocks: {$t}}});
};

describe('orangehrmWfoPlugin/components/MissedDaysList.vue', () => {
  test('Apply links to the date, Edit to the exception id', () => {
    const wrapper = mountList([
      missed(),
      missed({
        date: '2026-12-17',
        canApply: false,
        canEdit: true,
        exception: {id: 12, status: 'PENDING', category: 'ILLNESS'},
      }),
    ]);
    const links = wrapper.findAll('a');
    expect(links[0].attributes('href')).toBe(
      '/web/index.php/wfo/applyException?date=2026-12-18',
    );
    expect(links[0].text()).toBe('Apply exception');
    expect(links[1].attributes('href')).toBe(
      '/web/index.php/wfo/applyException?id=12',
    );
    expect(links[1].text()).toBe('Edit exception');
    expect(wrapper.findAll('.wfo-missed-row')[1].text()).toContain(
      'Exception pending · Illness',
    );
  });

  test('Too late to apply when neither applies', () => {
    const wrapper = mountList([missed({status: 'VIOLATION', canApply: false})]);
    expect(wrapper.find('a').exists()).toBe(false);
    expect(wrapper.text()).toContain('Too late to apply');
    expect(wrapper.text()).toContain('Window ended 2027-01-01');
  });

  test('violation and missed rows differ in class and icon', () => {
    const wrapper = mountList([
      missed(),
      missed({status: 'VIOLATION', canApply: false}),
    ]);
    const rows = wrapper.findAll('.wfo-missed-row');
    expect(rows[0].classes()).toContain('--missed-open');
    expect(rows[1].classes()).toContain('--violation');
    expect(rows[0].find('.wfo-status-badge').classes()).toContain('--missed');
    expect(rows[1].find('.wfo-status-badge').classes()).toContain(
      '--violation',
    );
  });

  test('made-up or excused rows without an exception show no "too late" text', () => {
    const wrapper = mountList([
      missed({status: 'MADE_UP', canApply: false}),
      missed({status: 'EXCUSED', canApply: false}),
    ]);
    expect(wrapper.text()).not.toContain('Too late to apply');
  });

  test('links carry a per-row aria-label with the date', () => {
    const wrapper = mountList([missed()]);
    expect(wrapper.find('a').attributes('aria-label')).toBe(
      'Apply exception for 2026-12-18',
    );
  });

  test('no action text for a decided exception', () => {
    const wrapper = mountList([
      missed({
        status: 'EXCUSED',
        canApply: false,
        exception: {id: 3, status: 'APPROVED_WAIVED', category: 'OFFICIAL'},
      }),
    ]);
    expect(wrapper.text()).not.toContain('Too late to apply');
    expect(wrapper.find('a').exists()).toBe(false);
  });

  test('a made-up row has the made-up class and the make-up date', () => {
    const wrapper = mountList([
      missed({
        status: 'MADE_UP',
        makeupDay: '2026-12-19',
        flagNoApproval: true,
      }),
    ]);
    const row = wrapper.find('.wfo-missed-row');
    expect(row.classes()).toContain('--made-up');
    expect(row.text()).toContain('Made up on 2026-12-19');
    expect(row.text()).toContain('No approval');
  });

  test('missed row says make up by', () => {
    const wrapper = mountList([missed()]);
    expect(wrapper.find('.wfo-missed-row').classes()).toContain(
      '--missed-open',
    );
    expect(wrapper.text()).toContain('Make up by 2027-01-01');
  });

  test('empty list', () => {
    expect(mountList([]).text()).toContain('No missed office days');
  });
});
