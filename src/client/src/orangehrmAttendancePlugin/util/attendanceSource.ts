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

// Fork patch (attendance sources): label of a punch's source, from meta.sources of the record list
export type PunchSources = {punchIn: string; punchOut: string | null};

export const sourceLabelKey = function (
  key: string | null | undefined,
): string | null {
  if (!key) return null;
  return `attendance.source_${key}`;
};

export const withSources = function <T extends {id: number}>(
  items: T[],
  sources: Record<string, PunchSources> | undefined,
  $t: (key: string) => string,
): (T & {punchInSource: string; punchOutSource: string})[] {
  return items.map((item) => {
    const source = sources?.[String(item.id)];
    const inKey = sourceLabelKey(source?.punchIn);
    const outKey = sourceLabelKey(source?.punchOut);
    return {
      ...item,
      punchInSource: inKey ? $t(inKey) : '',
      punchOutSource: outKey ? $t(outKey) : '',
    };
  });
};
