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

import {
  buildSavePayload,
  clashMessage,
  findOptionalClash,
  flattenIds,
  locationNames,
  normalizeGroupItem,
} from '../holidayGroups';

const t = (key: string, params?: {location?: string}) =>
  params ? `${key}|${params.location}` : key;

const indore = {id: 2, name: 'Indore'};
const pune = {id: 1, name: 'Pune'};

describe('orangehrmLeavePlugin/util/holidayGroups', () => {
  it('joins location names and falls back to the all-locations label', () => {
    expect(locationNames([indore, pune], 'All')).toBe('Indore, Pune');
    expect(locationNames([], 'All')).toBe('All');
  });

  it('normalises a group item with its ids and names', () => {
    const item = {
      id: 4,
      name: 'Holi',
      date: '2027-03-22',
      ids: [4, 5],
      locations: [indore, pune],
    };
    expect(normalizeGroupItem(item, 'All')).toEqual({
      ...item,
      locationNames: 'Indore, Pune',
    });
    expect(normalizeGroupItem({...item, locations: []}, 'All')).toMatchObject({
      locationNames: 'All',
    });
  });

  it('flattens the ids of the chosen rows', () => {
    const items = [{ids: [1, 2]}, {ids: [7]}, {ids: [9, 10]}];
    expect(flattenIds(items)).toEqual([1, 2, 7, 9, 10]);
    expect(flattenIds([items[2], items[0]])).toEqual([9, 10, 1, 2]);
    expect(flattenIds([])).toEqual([]);
  });

  it('builds the save payload from the picked locations', () => {
    expect(
      buildSavePayload({name: 'Holi', date: '2027-03-22'}, [pune, indore]),
    ).toEqual({name: 'Holi', date: '2027-03-22', locationIds: [1, 2]});
    expect(buildSavePayload({name: 'Holi'}, [])).toEqual({
      name: 'Holi',
      locationIds: [],
    });
    expect(buildSavePayload({name: 'Holi'}, null, [4, 5])).toEqual({
      name: 'Holi',
      locationIds: [],
      ids: [4, 5],
    });
  });

  it('picks the clash message', () => {
    expect(clashMessage('clash', pune, t)).toBe(
      'leave.holiday_location_clash|Pune',
    );
    expect(clashMessage('clash', null, t)).toBe('leave.holiday_date_clash');
    expect(clashMessage('allLocations', null, t)).toBe(
      'leave.holiday_all_locations',
    );
    expect(clashMessage('clash', pune, t, true)).toBe(
      'leave.optional_holiday_location_clash|Pune',
    );
    expect(clashMessage('clash', null, t, true)).toBe(
      'leave.optional_holiday_date_clash',
    );
  });

  describe('findOptionalClash', () => {
    const items = [
      {ids: [1, 2], locations: [pune, indore]},
      {ids: [3], locations: []},
    ];

    it('leaves out the group being edited', () => {
      expect(findOptionalClash([items[0]], [pune], [1, 2])).toBeNull();
    });

    it('names the first selected location that clashes', () => {
      const other = {id: 3, name: 'Goa'};
      expect(findOptionalClash([items[0]], [other, indore], [])).toEqual({
        location: indore,
      });
      expect(findOptionalClash([items[0]], [other], [])).toBeNull();
    });

    it('an org-wide holiday clashes with any location', () => {
      expect(findOptionalClash([items[1]], [pune], [])).toEqual({
        location: pune,
      });
    });

    it('no location selected clashes with any holiday, nameless', () => {
      expect(findOptionalClash([items[0]], [], [])).toEqual({location: null});
      expect(findOptionalClash([], [], [])).toBeNull();
    });
  });
});
