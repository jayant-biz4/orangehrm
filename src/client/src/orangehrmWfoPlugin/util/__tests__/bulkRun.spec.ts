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
import {describeRun, BulkRun} from '../bulkRun';

const $t = (key: string) => key;
const formatApiDate = (date: string) => `d(${date})`;

const run: BulkRun = {
  id: 3,
  policy: {id: 1, name: 'Standard'},
  effectiveFrom: '2027-01-04',
  filters: {
    locationIds: [{id: 2, name: 'Pune'}],
    subunitIds: [
      {id: 5, name: 'HR Operations'},
      {id: 4, name: 'Platform'},
    ],
  },
  assignedCount: 12,
  skippedCount: 1,
  createdBy: {userName: 'neha', employeeName: 'Neha P'},
  createdAt: '2026-12-13T18:39:21Z',
};

describe('orangehrmWfoPlugin/util/bulkRun', () => {
  it('describes a run, filters in form order', () => {
    const described = describeRun(run, $t, formatApiDate);
    expect(described).toMatchObject({
      id: 3,
      runBy: 'Neha P',
      policy: 'Standard',
      effectiveFrom: 'd(2027-01-04)',
      filters:
        'general.sub_unit: HR Operations, Platform; general.location: Pune',
      assigned: 12,
      skipped: 1,
    });
    expect(described.runOn).toMatch(/^d\(\d{4}-\d{2}-\d{2}\) \d{2}:\d{2}$/);
  });

  it('names Exempt, no filters and a deleted user', () => {
    expect(
      describeRun(
        {...run, policy: null, filters: {}, createdBy: null},
        $t,
        formatApiDate,
      ),
    ).toMatchObject({
      policy: 'wfo.exempt',
      filters: 'admin.all_employees',
      runBy: '',
    });
  });

  it('names a run of the assignment rules', () => {
    expect(
      describeRun(
        {...run, policy: null, filters: {assignmentRules: true}},
        $t,
        formatApiDate,
      ),
    ).toMatchObject({
      policy: 'wfo.assignment_rules',
      filters: 'wfo.assignment_rules',
    });
  });

  it('falls back to the user name', () => {
    expect(
      describeRun(
        {...run, createdBy: {userName: 'neha', employeeName: null}},
        $t,
        formatApiDate,
      ).runBy,
    ).toBe('neha');
  });
});
