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

import {$t} from './helpers/wfoLang';
import {officeDaysText, typeText} from '../scheduleView';

// eslint-disable-next-line @typescript-eslint/no-explicit-any
const row = (policy: object): any => ({
  shown: {policy: {from: '2027-01-01', ...policy}, schedule: null},
  next: {policy: null, schedule: null},
});

describe('orangehrmWfoPlugin/util/scheduleView', () => {
  test('flexible days are singular for one day', () => {
    const flex = (period: string, requiredDays: number) =>
      officeDaysText(
        row({scheduleType: 'FLEX', period, requiredDays}),
        $t as never,
      );
    expect(flex('W', 1)).toBe('1 day a week, any days');
    expect(flex('M', 8)).toBe('8 days a month, any days');
    expect(flex('Q', 1)).toBe('1 day a quarter, any days');
  });

  test('type text uses the existing core and wfo labels', () => {
    const type = (scheduleType: string, period: string | null) =>
      typeText(row({scheduleType, period}), $t as never);
    expect(type('FIXED', 'W')).toBe('Weekly · Fixed');
    expect(type('FLEX', 'M')).toBe('Monthly · Flexible');
    expect(type('BLOCK', 'Q')).toBe('Quarterly · Block');
    expect(type('EXEMPT', null)).toBe('Exempt');
  });
});
