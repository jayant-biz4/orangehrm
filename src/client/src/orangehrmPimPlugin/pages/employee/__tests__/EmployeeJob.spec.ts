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

// Fork patch (job title sub-units): the Job tab offers only job titles used in the chosen sub-unit

jest.mock('@ohrm/oxd', () => ({OxdSwitchInput: {}}), {virtual: true});
jest.mock(
  '@ohrm/core/util/services/api.service',
  () => ({APIService: class {}}),
  {
    virtual: true,
  },
);
jest.mock(
  '@ohrm/core/util/validation/rules',
  () => ({
    required: () => true,
    validDateFormat: () => () => true,
    endDateShouldBeAfterStartDate: () => () => true,
    validFileTypes: () => () => true,
    maxFileSize: () => () => true,
  }),
  {virtual: true},
);
jest.mock('@/core/components/inputs/FileUploadInput', () => ({}));
jest.mock('@/orangehrmPimPlugin/components/EditEmployeeLayout', () => ({}));
jest.mock('@/orangehrmPimPlugin/components/JobSpecDownload', () => ({}));
jest.mock('@/orangehrmPimPlugin/components/ProfileActionHeader', () => ({}));
jest.mock('@/orangehrmPimPlugin/components/TerminateModal', () => ({}));
jest.mock('@/core/util/composable/useDateFormat', () => ({}));
jest.mock('@/core/util/helper/datefns', () => ({}));
jest.mock('@/core/util/composable/useLocale', () => ({}));

// eslint-disable-next-line @typescript-eslint/no-var-requires
const EmployeeJob = require('../EmployeeJob.vue').default;

const titles = [
  {id: 1, label: 'Developer'},
  {id: 2, label: 'Clerk'},
  {id: 3, label: 'Sales Rep'},
];

// Developer is used in Engineering (2) and Backend (3); Sales Rep in Sales (4); Clerk everywhere
function page(jobTitleId: number | null, subunitId: number | null) {
  const vm: Record<string, unknown> = {
    jobTitleSubunits: {1: [2, 3], 3: [4]},
    normalizedJobTitles: titles,
    job: {
      jobTitleId: jobTitleId ? {id: jobTitleId} : null,
      subunitId: subunitId ? {id: subunitId} : null,
    },
    savedPair: {jobTitleId: 3, subunitId: 2},
    $t: (key: string) => key,
  };
  vm.isAllowedPair = EmployeeJob.methods.isAllowedPair.bind(vm);
  vm.rules = EmployeeJob.data.call({
    ...vm,
    userDateFormat: 'yyyy-mm-dd',
    allowedFileTypes: [],
    maxFileSize: 1,
  }).rules;
  return vm;
}

const options = (vm: Record<string, unknown>) =>
  EmployeeJob.computed.jobTitleOptions.call(vm).map((t: {id: number}) => t.id);

describe('EmployeeJob job titles by sub unit', () => {
  it('offers no job title before a sub unit is chosen, except the current one', () => {
    expect(options(page(null, null))).toEqual([]);
    expect(options(page(3, null))).toEqual([3]);
  });

  it('offers the titles used in the sub unit', () => {
    expect(options(page(null, 3))).toEqual([1, 2]);
    expect(options(page(null, 4))).toEqual([2, 3]);
  });

  it('keeps the chosen job title in the list', () => {
    expect(options(page(1, 4))).toEqual([1, 2, 3]);
  });

  it('refuses a new pair that is not allowed, but keeps the saved one', () => {
    const rule = (vm: Record<string, unknown>) =>
      (vm.rules as {jobTitleId: ((v: unknown) => unknown)[]}).jobTitleId[0](
        (vm.job as {jobTitleId: unknown}).jobTitleId,
      );
    expect(rule(page(1, 4))).toBe('pim.job_title_not_in_sub_unit');
    expect(rule(page(1, 3))).toBe(true);
    // Sales Rep in Engineering is saved already
    expect(rule(page(3, 2))).toBe(true);
    expect(rule(page(3, 3))).toBe('pim.job_title_not_in_sub_unit');
  });
});

describe('EmployeeJob sub unit change', () => {
  const change = (jobTitleId: number, subunitId: number) => {
    const vm = page(jobTitleId, null);
    EmployeeJob.methods.onSubunitChanged.call(vm, {id: subunitId});
    return (vm.job as {jobTitleId: {id: number} | null}).jobTitleId?.id ?? null;
  };

  it('clears a job title not used in the new sub unit', () => {
    expect(change(1, 4)).toBe(null);
  });

  it('keeps a job title used there, and the saved pair', () => {
    expect(change(1, 3)).toBe(1);
    expect(change(2, 4)).toBe(2);
    expect(change(3, 2)).toBe(3);
  });
});
