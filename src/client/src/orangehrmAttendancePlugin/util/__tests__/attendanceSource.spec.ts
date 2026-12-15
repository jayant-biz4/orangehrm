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

import {sourceLabelKey, withSources} from '../attendanceSource';

describe('orangehrmAttendancePlugin/util/attendanceSource', () => {
  const $t = (key: string) => `T(${key})`;

  test('label key of a source', () => {
    expect(sourceLabelKey('essl')).toBe('attendance.source_essl');
    expect(sourceLabelKey(null)).toBeNull();
  });

  test('adds labels by record id', () => {
    const rows = withSources(
      [{id: 8}, {id: 9}],
      {'8': {punchIn: 'web', punchOut: null}},
      $t,
    );
    expect(rows).toEqual([
      {id: 8, punchInSource: 'T(attendance.source_web)', punchOutSource: ''},
      {id: 9, punchInSource: '', punchOutSource: ''},
    ]);
  });

  test('no meta leaves labels empty', () => {
    expect(withSources([{id: 1}], undefined, $t)).toEqual([
      {id: 1, punchInSource: '', punchOutSource: ''},
    ]);
  });
});
