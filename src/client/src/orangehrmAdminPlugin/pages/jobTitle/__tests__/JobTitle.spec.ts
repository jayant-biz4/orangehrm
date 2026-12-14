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

// Fork patch (job title sub-units): the list shows each job title's sub units, or All

jest.mock('@ohrm/core/util/composable/usePaginate', () => ({}), {
  virtual: true,
});
jest.mock('@ohrm/core/util/composable/useSort', () => ({}), {virtual: true});
jest.mock('@ohrm/core/util/helper/navigation', () => ({}), {virtual: true});
jest.mock('@ohrm/components/dialogs/DeleteConfirmationDialog.vue', () => ({}), {
  virtual: true,
});
jest.mock('@/core/util/services/api.service', () => ({APIService: class {}}));

// eslint-disable-next-line @typescript-eslint/no-var-requires
const JobTitle = require('../JobTitle.vue').default;

describe('JobTitle list sub units column', () => {
  it('lists the sub units, or All for a job title used everywhere', () => {
    const vm = {
      items: {
        data: [
          {id: 1, title: 'Developer'},
          {id: 2, title: 'Clerk'},
        ],
        meta: {
          total: 2,
          subunits: {
            1: [
              {id: 3, name: 'Engineering'},
              {id: 2, name: 'Sales'},
            ],
          },
        },
      },
      $t: (key: string) => key,
    };
    expect(
      JobTitle.computed.tableItems
        .call(vm)
        .map((item: {subunits: string}) => item.subunits),
    ).toEqual(['Engineering, Sales', 'admin.all']);
  });

  it('copes with an empty list (meta subunits as an empty array)', () => {
    const vm = {
      items: {data: [], meta: {total: 0, subunits: []}},
      $t: () => '',
    };
    expect(JobTitle.computed.tableItems.call(vm)).toEqual([]);
  });
});
