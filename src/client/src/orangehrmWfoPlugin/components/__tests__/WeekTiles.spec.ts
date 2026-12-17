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
import WeekTiles from '../WeekTiles.vue';

const day = (date: string, status: string | null, extra = {}) => ({
  date,
  officeDay: status !== null,
  status,
  statusReason: null,
  isToday: false,
  ...extra,
});

const mountTiles = (days: object[]) =>
  mount(WeekTiles, {props: {days}, global: {mocks: {$t}}});

describe('orangehrmWfoPlugin/components/WeekTiles.vue', () => {
  test('one tile per status with its modifier class and icon', () => {
    const wrapper = mountTiles([
      day('2026-12-21', 'ATTENDED'),
      day('2026-12-22', 'MISSED_OPEN'),
      day('2026-12-23', 'MADE_UP'),
      day('2026-12-24', 'EXCUSED'),
      day('2026-12-25', 'VIOLATION'),
      day('2026-12-26', null),
      day('2026-12-27', 'NOT_YET'),
    ]);
    const tiles = wrapper.findAll('.wfo-week-tile');
    expect(tiles.map((tile) => tile.classes()[1])).toEqual([
      '--attended',
      '--missed',
      '--made-up',
      '--excused',
      '--violation',
      '--remote',
      '--pending',
    ]);
    expect(tiles[2].find('svg path').exists()).toBe(true);
    expect(tiles[5].text()).toContain('Remote');
    expect(tiles[6].find('svg').exists()).toBe(false);
  });

  test('counts attended, made up and excused office days as done', () => {
    const wrapper = mountTiles([
      day('2026-12-21', 'ATTENDED_MANUAL'),
      day('2026-12-22', 'EXCUSED_PENDING'),
      day('2026-12-23', 'MADE_UP'),
      day('2026-12-24', 'MISSED_OPEN'),
      day('2026-12-25', null),
    ]);
    expect(wrapper.text()).toContain('3 of 4 office days done');
  });

  test('marks today', () => {
    const wrapper = mountTiles([day('2026-12-21', 'NOT_YET', {isToday: true})]);
    expect(wrapper.find('.wfo-week-tile').classes()).toContain('--today');
    expect(wrapper.find('.wfo-dow').text()).toContain('· Today');
  });
});
