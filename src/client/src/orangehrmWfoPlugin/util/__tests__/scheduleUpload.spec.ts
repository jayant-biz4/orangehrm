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
import {
  TEMPLATE_HEADERS,
  countUploadRows,
  templateCsv,
} from '../scheduleUpload';

describe('orangehrmWfoPlugin/util/scheduleUpload', () => {
  it('counts valid, error and saved rows', () => {
    const rows = [
      {errors: [], saved: true},
      {errors: ['Bad date'], saved: false},
      {errors: [], saved: true},
      {errors: [], saved: false},
    ];
    expect(countUploadRows(rows)).toEqual({
      valid: 3,
      errors: 1,
      saved: {saved: 2, failed: 2},
    });
  });

  it('builds a template Excel opens as UTF-8', () => {
    expect(templateCsv(TEMPLATE_HEADERS)).toBe(
      '\uFEFFEmployee Id,Policy,Weekdays,Client,Client from,Client to,Effective from\r\n',
    );
  });
});
