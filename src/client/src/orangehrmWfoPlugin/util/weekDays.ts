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

// API dates are yyyy-MM-dd calendar dates: build them in local time so no timezone shifts the day
const toLocalDate = (date: string): Date => {
  const [year, month, day] = date.split('-').map(Number);
  return new Date(year, month - 1, day);
};

export const weekdayShort = (date: string): string =>
  toLocalDate(date).toLocaleDateString(undefined, {weekday: 'short'});

export const dayOfMonth = (date: string): number => toLocalDate(date).getDate();

/**
 * The Monday (yyyy-MM-dd) of the ISO week the date falls in
 */
export const mondayOf = (date: string): string => {
  const parsed = toLocalDate(date);
  parsed.setDate(parsed.getDate() - ((parsed.getDay() + 6) % 7));
  const pad = (value: number) => String(value).padStart(2, '0');
  return `${parsed.getFullYear()}-${pad(parsed.getMonth() + 1)}-${pad(
    parsed.getDate(),
  )}`;
};

const STATUS_KINDS: {[status: string]: string} = {
  ATTENDED: 'attended',
  ATTENDED_MANUAL: 'attended',
  MISSED_OPEN: 'missed',
  MADE_UP: 'made-up',
  EXCUSED: 'excused',
  EXCUSED_PENDING: 'excused',
  VIOLATION: 'violation',
};

/**
 * Icon / colour kind of a day status; null when the status has no icon
 */
export const statusKind = (status: string | null): string | null =>
  (status && STATUS_KINDS[status]) || null;

/**
 * A full holiday or full-day leave: no office presence is expected that day
 */
export const isFullDayOff = (day: {
  holiday?: {half: boolean} | null;
  leave?: string | null;
}): boolean => (!!day.holiday && !day.holiday.half) || day.leave === 'FULL';

/**
 * The first Monday (yyyy-MM-dd) after the date
 */
export const nextMonday = (date: string): string => {
  const parsed = toLocalDate(mondayOf(date));
  parsed.setDate(parsed.getDate() + 7);
  const pad = (value: number) => String(value).padStart(2, '0');
  return `${parsed.getFullYear()}-${pad(parsed.getMonth() + 1)}-${pad(
    parsed.getDate(),
  )}`;
};
