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
import useWfoDate from '@/orangehrmWfoPlugin/util/useWfoDate';

jest.mock('@/core/util/composable/useDateFormat', () => ({
  __esModule: true,
  default: () => ({jsDateFormat: 'yyyy-MM-dd', jsTimeFormat: 'HH:mm'}),
}));
jest.mock('@/core/util/composable/useLocale', () => ({
  __esModule: true,
  default: () => ({locale: undefined}),
}));

describe('orangehrmWfoPlugin/util/useWfoDate', () => {
  test('formatApiDateTime shows the UTC timestamp as local date and time', () => {
    const {formatApiDateTime} = useWfoDate();
    const when = new Date('2027-01-21T22:45:00Z');
    const pad = (value: number) => String(value).padStart(2, '0');
    expect(formatApiDateTime('2027-01-21T22:45:00Z')).toBe(
      `${when.getFullYear()}-${pad(when.getMonth() + 1)}-${pad(
        when.getDate(),
      )} ${pad(when.getHours())}:${pad(when.getMinutes())}`,
    );
    expect(formatApiDateTime(null)).toBe('');
    expect(formatApiDateTime('not a date')).toBe('');
  });
});
