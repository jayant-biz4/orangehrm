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

type Translate = (key: string) => string;
type FormatDate = (date: string) => string;

interface NamedFilter {
  id: number;
  name: string;
}

export interface BulkRun {
  id: number;
  policy: {id: number; name: string} | null;
  effectiveFrom: string;
  // {assignmentRules: true} for a run of the assignment rules
  filters: {[key: string]: NamedFilter[] | boolean | undefined};
  assignedCount: number;
  skippedCount: number;
  createdBy: {userName: string; employeeName: string | null} | null;
  createdAt: string;
}

const FILTER_LABELS: {[key: string]: string} = {
  subunitIds: 'general.sub_unit',
  jobTitleIds: 'general.job_title',
  empStatusIds: 'general.employment_status',
  locationIds: 'general.location',
};

/**
 * A bulk assign run from the API as table text. The run time is shown in the browser's time zone.
 */
export const describeRun = (
  run: BulkRun,
  $t: Translate,
  formatApiDate: FormatDate,
) => {
  const byRules = run.filters.assignmentRules === true;
  const filters = Object.keys(FILTER_LABELS)
    .map((key) => [key, run.filters[key]] as [string, NamedFilter[]])
    .filter(([, list]) => Array.isArray(list) && list.length > 0)
    .map(
      ([key, list]) =>
        `${$t(FILTER_LABELS[key])}: ${list
          .map((filter) => filter.name)
          .join(', ')}`,
    )
    .join('; ');
  const runAt = new Date(run.createdAt);
  return {
    id: run.id,
    runOn: `${formatApiDate(
      [
        runAt.getFullYear(),
        String(runAt.getMonth() + 1).padStart(2, '0'),
        String(runAt.getDate()).padStart(2, '0'),
      ].join('-'),
    )} ${runAt.toTimeString().slice(0, 5)}`,
    runBy: run.createdBy
      ? run.createdBy.employeeName || run.createdBy.userName
      : '',
    // Each employee of a rules run gets the policy of their own rule
    policy: byRules
      ? $t('wfo.assignment_rules')
      : run.policy
      ? run.policy.name
      : $t('wfo.exempt'),
    effectiveFrom: formatApiDate(run.effectiveFrom),
    filters: byRules
      ? $t('wfo.assignment_rules')
      : filters || $t('admin.all_employees'),
    assigned: run.assignedCount,
    skipped: run.skippedCount,
  };
};
