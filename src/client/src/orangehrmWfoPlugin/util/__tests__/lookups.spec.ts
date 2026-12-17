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

import {loadWfoLookups} from '@/orangehrmWfoPlugin/util/lookups';

const mockGetAll = jest.fn();
jest.mock('@/core/util/services/api.service', () => ({
  APIService: class {
    getAll() {
      return mockGetAll();
    }
  },
}));

// eslint-disable-next-line @typescript-eslint/no-explicit-any
(window as any).appGlobal = {baseUrl: 'http://x'};

describe('orangehrmWfoPlugin/util/lookups.ts', () => {
  test('leaves the top sub-unit out of the options and gives its id', async () => {
    const subunits = [
      {id: 1, name: 'Biz4solutions', level: 0},
      {id: 2, name: 'Engineering', level: 1},
      {id: 5, name: 'QA', level: 2},
    ];
    mockGetAll.mockResolvedValue({
      data: {
        data: {jobTitles: [], subunits, employmentStatuses: [], locations: []},
      },
    });
    const lookups = await loadWfoLookups();
    expect(lookups.subunits.map(({id}) => id)).toEqual([2, 5]);
    expect(lookups.allSubunits).toEqual(subunits);
    expect(lookups.rootSubunitId).toBe(1);
  });
});
