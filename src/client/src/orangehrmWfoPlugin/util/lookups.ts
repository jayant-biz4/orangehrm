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
import {APIService} from '@/core/util/services/api.service';

export interface WfoLookups {
  // the sub-units each job title is used in (none: every sub-unit)
  jobTitles: {id: number; name: string; subunitIds: number[]}[];
  // the sub-units below the organisation: the top one stands for "every sub-unit" and is not offered
  subunits: {id: number; name: string; level: number}[];
  // every sub-unit, the top one included, for showing names
  allSubunits: {id: number; name: string; level: number}[];
  // the top sub-unit (the organisation), null if there is none
  rootSubunitId: number | null;
  employmentStatuses: {id: number; name: string}[];
  locations: {id: number; name: string}[];
}

/**
 * Job titles, sub-units, employment statuses and locations, readable by everyone who uses the WFO pages
 */
export const loadWfoLookups = (): Promise<WfoLookups> => {
  // @ts-expect-error: appGlobal is not in window object by default
  const baseUrl = window.appGlobal.baseUrl;
  return new APIService(baseUrl, '/api/v2/wfo/lookups')
    .getAll()
    .then(({data}) => {
      const lookups = data.data;
      const all = lookups.subunits ?? [];
      const root = all.find((item: {level: number}) => item.level === 0);
      return {
        ...lookups,
        allSubunits: all,
        subunits: all.filter((item: {level: number}) => item.level !== 0),
        rootSubunitId: root ? root.id : null,
      };
    });
};
