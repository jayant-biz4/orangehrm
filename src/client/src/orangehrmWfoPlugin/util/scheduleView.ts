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
import {WEEKDAYS} from '@/orangehrmWfoPlugin/util/wfo';

type Translate = (key: string, params?: {[key: string]: unknown}) => string;

interface ShownPolicy {
  name: string;
  period: 'W' | 'M' | 'Q' | null;
  scheduleType: 'FIXED' | 'FLEX' | 'BLOCK' | 'EXEMPT' | 'NONE';
  requiredDays: number | null;
  from: string;
}

interface ScheduleRow {
  shown: {
    policy: ShownPolicy | null;
    schedule: {weekdays: string[]; from: string; source: object} | null;
  };
  next: {
    policy: ShownPolicy | null;
    schedule: {weekdays: string[]; from: string} | null;
  };
}

const DASH = '—';
const PERIOD_KEY = {
  W: 'pim.weekly',
  M: 'pim.monthly',
  Q: 'wfo.period_quarterly',
};
const KIND_KEY = {
  FIXED: 'wfo.kind_fixed',
  FLEX: 'wfo.type_flex',
  BLOCK: 'wfo.type_block',
  EXEMPT: 'wfo.exempt',
};
const PERIOD_UNIT = {W: 'week', M: 'month', Q: 'quarter'};

const MONTHS = [
  'Jan',
  'Feb',
  'Mar',
  'Apr',
  'May',
  'Jun',
  'Jul',
  'Aug',
  'Sep',
  'Oct',
  'Nov',
  'Dec',
];
const WEEKDAY_NAMES = [
  'Sunday',
  'Monday',
  'Tuesday',
  'Wednesday',
  'Thursday',
  'Friday',
  'Saturday',
];

const parts = (date: string): [number, number, number] => {
  const [year, month, day] = date.split('-').map(Number);
  return [year, month, day];
};

/** "11 Jan" from a yyyy-MM-dd API date */
export const shortDate = (date: string): string => {
  const [, month, day] = parts(date);
  return `${day} ${MONTHS[month - 1]}`;
};

/** "Tuesday, 12 Jan 2027" from a yyyy-MM-dd API date */
export const longDate = (date: string): string => {
  const [year, month, day] = parts(date);
  const weekday = WEEKDAY_NAMES[new Date(year, month - 1, day).getDay()];
  return `${weekday}, ${day} ${MONTHS[month - 1]} ${year}`;
};

const sortDays = (days: string[]): string[] =>
  WEEKDAYS.filter((day) => days.includes(day));

/** "Weekly · Fixed", "Exempt"; empty without a policy */
export const typeText = (row: ScheduleRow, t: Translate): string => {
  const policy = row.shown.policy;
  if (!policy || policy.scheduleType === 'NONE') return '';
  const kind = t(KIND_KEY[policy.scheduleType]);
  if (policy.scheduleType === 'EXEMPT' || !policy.period) return kind;
  return t('wfo.type_period_kind', {
    period: t(PERIOD_KEY[policy.period]),
    kind,
  });
};

/** Office days by policy type; a fixed row without a schedule gives null (the caller shows "Not set") */
export const officeDaysText = (
  row: ScheduleRow,
  t: Translate,
): string | null => {
  const policy = row.shown.policy;
  switch (policy?.scheduleType) {
    case 'FIXED':
      return row.shown.schedule
        ? sortDays(row.shown.schedule.weekdays).join(', ')
        : null;
    case 'FLEX':
      return policy.period && policy.requiredDays != null
        ? t(`wfo.flex_days_${PERIOD_UNIT[policy.period]}`, {
            count: policy.requiredDays,
          })
        : DASH;
    case 'BLOCK':
      return t('wfo.type_block');
    default:
      return DASH;
  }
};

/** The start date shown in From: the schedule's (fixed) or the assignment's (others) */
export const fromDate = (row: ScheduleRow): string | null => {
  const policy = row.shown.policy;
  if (!policy) return null;
  if (policy.scheduleType === 'FIXED') return row.shown.schedule?.from ?? null;
  return policy.from;
};

/** "From 11 Jan: Tue, Thu, Fri" under the office days, or null */
export const nextScheduleText = (
  row: ScheduleRow,
  t: Translate,
): string | null =>
  row.next.schedule
    ? t('wfo.next_change_line', {
        date: shortDate(row.next.schedule.from),
        value: sortDays(row.next.schedule.weekdays).join(', '),
      })
    : null;

/** "From 1 Feb: Managers monthly" under the policy, or null */
export const nextPolicyText = (row: ScheduleRow, t: Translate): string | null =>
  row.next.policy
    ? t('wfo.next_change_line', {
        date: shortDate(row.next.policy.from),
        value: row.next.policy.name,
      })
    : null;
