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
import UpcomingOfficeDays from '../UpcomingOfficeDays.vue';

jest.mock('@/orangehrmWfoPlugin/util/useWfoDate', () => ({
  __esModule: true,
  default: () => ({formatApiDate: (date: string) => date}),
}));

const entry = (date: string, extra = {}) => ({
  date,
  kind: 'OFFICE',
  holiday: null,
  optionalHoliday: null,
  exception: null,
  ...extra,
});

const mountList = (days: object[]) =>
  mount(UpcomingOfficeDays, {props: {days}, global: {mocks: {$t}}});

describe('orangehrmWfoPlugin/components/UpcomingOfficeDays.vue', () => {
  test('a half holiday reads Half holiday, a full one its name', () => {
    const wrapper = mountList([
      entry('2026-12-29', {holiday: {name: 'Half thing', half: true}}),
    ]);
    const tile = wrapper.find('.wfo-upcoming-tile');
    expect(tile.classes()).toContain('--holiday');
    expect(tile.text()).toContain('Half holiday');
    expect(tile.text()).not.toContain('Half thing');
  });

  test('holiday, optional holiday, exception and make-up tiles carry their modifiers', () => {
    const wrapper = mountList([
      entry('2026-12-29', {holiday: {name: 'Year end', half: false}}),
      entry('2026-12-30', {optionalHoliday: {name: 'Local fest'}}),
      entry('2026-12-31', {exception: {id: 4, status: 'PENDING'}}),
      entry('2027-01-01', {kind: 'MAKEUP'}),
      entry('2027-01-02'),
    ]);
    const tiles = wrapper.findAll('.wfo-upcoming-tile');
    expect(tiles.map((tile) => tile.classes()[1] ?? '')).toEqual([
      '--holiday',
      '--optional-holiday',
      '--exception',
      '--makeup',
      '',
    ]);
    expect(tiles[0].text()).toContain('Year end');
    expect(tiles[2].text()).toContain('Exception pending');
    expect(tiles[3].text()).toContain('Make-up day');
  });

  test('groups by week, labelled by the Monday', () => {
    const wrapper = mountList([
      entry('2026-12-31'),
      entry('2027-01-03'),
      entry('2027-01-04'),
    ]);
    const weeks = wrapper.findAll('.wfo-upcoming-week');
    expect(weeks.map((week) => week.find('.wfo-week-label').text())).toEqual([
      'Week of 2026-12-28',
      'Week of 2027-01-04',
    ]);
    expect(weeks[0].findAll('.wfo-upcoming-tile')).toHaveLength(2);
  });

  test('shows the legend', () => {
    const text = mountList([]).find('.wfo-legend').text();
    [
      'Office day',
      'Holiday',
      'Optional holiday',
      'Exception applied',
      'Make-up day',
    ].forEach((label) => expect(text).toContain(label));
  });
});
