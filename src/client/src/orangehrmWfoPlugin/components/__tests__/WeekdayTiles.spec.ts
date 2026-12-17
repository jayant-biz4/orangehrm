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
import WeekdayTiles from '../WeekdayTiles.vue';

const mountTiles = (modelValue: string[] = [], props: object = {}) =>
  mount(WeekdayTiles, {
    props: {modelValue, ...props},
    global: {mocks: {$t}},
  });

describe('orangehrmWfoPlugin/components/WeekdayTiles.vue', () => {
  test('one toggle button per weekday, Monday first', () => {
    const tiles = mountTiles().findAll('button');
    expect(tiles.map((tile) => tile.text())).toEqual([
      'Mon',
      'Tue',
      'Wed',
      'Thu',
      'Fri',
      'Sat',
      'Sun',
    ]);
  });

  test('aria-pressed follows the value', () => {
    const tiles = mountTiles(['Tue', 'Thu']).findAll('button');
    expect(tiles.map((tile) => tile.attributes('aria-pressed'))).toEqual([
      'false',
      'true',
      'false',
      'true',
      'false',
      'false',
      'false',
    ]);
  });

  test('a click adds the day in week order, another removes it', async () => {
    const wrapper = mountTiles(['Thu']);
    await wrapper.findAll('button')[1].trigger('click');
    expect(wrapper.emitted('update:modelValue')?.[0]).toEqual([['Tue', 'Thu']]);
    await wrapper.findAll('button')[3].trigger('click');
    expect(wrapper.emitted('update:modelValue')?.[1]).toEqual([[]]);
  });

  test('Saturday and Sunday are disabled by default and do not toggle', async () => {
    const wrapper = mountTiles();
    const tiles = wrapper.findAll('button');
    expect(tiles[5].attributes('disabled')).toBeDefined();
    expect(tiles[6].attributes('disabled')).toBeDefined();
    expect(tiles[4].attributes('disabled')).toBeUndefined();
    await tiles[5].trigger('click');
    expect(wrapper.emitted('update:modelValue')).toBeUndefined();
  });

  test('says how many days are picked', () => {
    expect(mountTiles(['Tue', 'Thu']).text()).toContain('2 days picked');
  });
});
