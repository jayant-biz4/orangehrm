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
import {flushPromises, mount} from '@vue/test-utils';
import {navigate} from '@/core/util/helper/navigation';
import {$t} from '@/orangehrmWfoPlugin/util/__tests__/helpers/wfoLang';
import ScheduleUploadDetail from '../ScheduleUploadDetail.vue';

const mockGet = jest.fn();

jest.mock('@/orangehrmWfoPlugin/util/lookups', () => ({
  loadWfoLookups: () => Promise.resolve({rootSubunitId: 1}),
}));
jest.mock('@/core/util/helper/navigation', () => ({navigate: jest.fn()}));
jest.mock('@/orangehrmWfoPlugin/util/useWfoDate', () => ({
  __esModule: true,
  default: () => ({formatApiDate: (date: string) => date}),
}));
jest.mock('@/core/util/services/api.service', () => ({
  APIService: class {
    get(id: number) {
      return mockGet(id);
    }
  },
}));

// eslint-disable-next-line @typescript-eslint/no-explicit-any
(window as any).appGlobal = {baseUrl: 'http://x'};

const row = (line: number, name: string | null, now: object, extra = {}) => ({
  line,
  employeeId: `E${line}`,
  empNumber: name ? line : null,
  name,
  weekdays: ['Tue', 'Thu'],
  error: null,
  now,
  ...extra,
});

const DETAIL = {
  id: 9,
  location: {id: 3, name: 'Pune'},
  subunit: {id: 2, name: 'Engineering'},
  effectiveFrom: '2027-01-11',
  status: 'CURRENT',
  replacedOn: null,
  rowCount: 6,
  savedCount: 5,
  failedCount: 1,
  fileName: 'pune.xlsx',
  uploadedBy: {empNumber: null, name: 'HR Admin'},
  uploadedAt: '2027-01-08 09:00:00',
  counts: {
    IN_FORCE: 2,
    STARTS: 1,
    CHANGED_BY_EDIT: 1,
    CHANGED_BY_UPLOAD: 1,
    NOT_SAVED: 1,
  },
  rows: [
    row(2, 'Aarav Mehta', {status: 'IN_FORCE', effectiveFrom: '2027-01-11'}),
    row(3, 'Neha Kulkarni', {status: 'STARTS', effectiveFrom: '2027-01-25'}),
    row(4, 'Rohan Joshi', {
      status: 'CHANGED_BY_EDIT',
      effectiveFrom: '2027-01-15',
      by: 'HR Admin',
    }),
    row(5, 'Meera Iyer', {
      status: 'CHANGED_BY_UPLOAD',
      effectiveFrom: '2027-01-25',
      uploadId: 11,
      scope: 'Pune · QA',
    }),
    row(6, 'Kabir Singh', {status: 'IN_FORCE', effectiveFrom: '2027-01-11'}),
    row(
      7,
      null,
      {status: 'NOT_SAVED', error: 'No current employee'},
      {
        weekdays: null,
        error: 'No current employee',
      },
    ),
  ],
};

const SelectStub = {
  props: ['modelValue', 'options'],
  template: '<select class="stub-select" />',
};
const ButtonStub = {
  props: ['label'],
  template: '<button>{{ label }}</button>',
};

const mountPage = async (detail = DETAIL) => {
  mockGet.mockResolvedValue({data: {data: detail}});
  const wrapper = mount(ScheduleUploadDetail, {
    props: {uploadId: 9},
    global: {
      mocks: {$t},
      stubs: {'oxd-input-field': SelectStub, 'oxd-button': ButtonStub},
    },
  });
  await flushPromises();
  return wrapper;
};

describe('orangehrmWfoPlugin/pages/ScheduleUploadDetail.vue', () => {
  beforeEach(() => jest.clearAllMocks());

  test('loads the upload and shows the header and count tiles', async () => {
    const wrapper = await mountPage();
    expect(mockGet).toHaveBeenCalledWith(9);
    expect(wrapper.text()).toContain('Pune · Engineering');
    expect(wrapper.text()).toContain('5 saved, 1 failed');
    const tiles = wrapper.findAll('.wfo-detail-tile');
    expect(tiles).toHaveLength(4);
    // In force counts both IN_FORCE and STARTS
    expect(tiles[0].text()).toContain('3');
    expect(tiles[1].text()).toContain('1');
    expect(tiles[2].text()).toContain('1');
    expect(tiles[3].text()).toContain('1');
    expect(wrapper.find('.wfo-detail-file').attributes('href')).toBe(
      'http://x/wfo/export/schedule-uploads/9/file',
    );
  });

  test('an upload for the top sub-unit reads as the whole location', async () => {
    const wrapper = await mountPage({
      ...DETAIL,
      subunit: {id: 1, name: 'Biz4solutions'},
    });
    expect(wrapper.text()).toContain('Pune · All sub-units');
    expect(wrapper.text()).not.toContain('Biz4solutions');
  });

  test('the back link goes to the uploads tab', async () => {
    const wrapper = await mountPage();
    await wrapper.find('.wfo-detail-back').trigger('click');
    expect(navigate).toHaveBeenCalledWith(
      '/wfo/viewSchedules',
      {},
      {tab: 'uploads'},
    );
  });

  test('every row is shown, each with its Now text', async () => {
    const wrapper = await mountPage();
    expect(wrapper.findAll('tbody tr')).toHaveLength(6);
    expect(wrapper.text()).toContain('Starts 2027-01-25');
    expect(wrapper.text()).toContain('Changed by edit 2027-01-15 (HR Admin)');
    expect(wrapper.text()).toContain('Upload for Pune · QA from 2027-01-25');
  });

  test('the NOT_SAVED row shows its error', async () => {
    const wrapper = await mountPage();
    expect(wrapper.text()).toContain('Not saved: No current employee');
  });

  test('the filter narrows the rows', async () => {
    const wrapper = await mountPage();
    const names = () =>
      wrapper
        .findAll('tbody tr')
        .map((tr) => tr.find('td:nth-child(2)').text());
    await wrapper.setData({filter: {id: 'IN_FORCE', label: 'In force'}});
    expect(names()).toEqual(['Aarav Mehta', 'Neha Kulkarni', 'Kabir Singh']);
    await wrapper.setData({filter: {id: 'CHANGED', label: 'Changed later'}});
    expect(names()).toEqual(['Rohan Joshi', 'Meera Iyer']);
    await wrapper.setData({filter: {id: 'NOT_SAVED', label: 'Not saved'}});
    expect(wrapper.findAll('tbody tr')).toHaveLength(1);
    await wrapper.setData({filter: {id: 'ALL', label: 'All rows'}});
    expect(wrapper.findAll('tbody tr')).toHaveLength(6);
  });
});
