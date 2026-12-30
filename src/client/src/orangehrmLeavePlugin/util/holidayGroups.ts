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

// Fork patch (holiday on several locations), see docs/fork-location-holidays.md
export interface HolidayLocation {
  id: number;
  name: string;
}

export interface HolidayGroupItem {
  ids: number[];
  locations: HolidayLocation[];
  [key: string]: unknown;
}

export const locationNames = (
  locations: HolidayLocation[],
  allLabel: string,
): string => {
  return locations.length > 0
    ? locations.map((l) => l.name).join(', ')
    : allLabel;
};

export const normalizeGroupItem = (
  item: HolidayGroupItem,
  allLabel: string,
) => {
  return {...item, locationNames: locationNames(item.locations, allLabel)};
};

export const flattenIds = (items: {ids: number[]}[]): number[] => {
  return items.flatMap((item) => item.ids);
};

// An empty selection means every location
export const buildSavePayload = (
  fields: object,
  locations: {id: number}[] | null,
  ids?: number[],
) => {
  const payload: Record<string, unknown> = {
    ...fields,
    locationIds: (locations ?? []).map((l) => l.id),
  };
  if (ids) payload.ids = ids;
  return payload;
};

type Translate = (key: string, params?: {location: string}) => string;

export const clashMessage = (
  reason: string | null,
  location: HolidayLocation | null,
  t: Translate,
  optional = false,
): string => {
  const prefix = optional ? 'leave.optional_holiday' : 'leave.holiday';
  if (reason === 'allLocations') return t('leave.holiday_all_locations');
  if (location) return t(`${prefix}_location_clash`, {location: location.name});
  return t(`${prefix}_date_clash`);
};

// Same rule as the server (OptionalHolidayService): `groups` are the optional
// holidays of that date. Returns null when free, else the first clashing selected
// location (null when none is selected, which means every location).
export const findOptionalClash = (
  groups: HolidayGroupItem[],
  selected: HolidayLocation[],
  excludeIds: number[],
): {location: HolidayLocation | null} | null => {
  const others = groups.filter(
    (g) => !g.ids.some((id) => excludeIds.includes(id)),
  );
  if (others.length === 0) return null;
  if (selected.length === 0) return {location: null};
  for (const location of selected) {
    const hit = others.some(
      (g) =>
        g.locations.length === 0 ||
        g.locations.some((l) => l.id === location.id),
    );
    if (hit) return {location};
  }
  return null;
};
