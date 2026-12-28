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
import UploadsTab from '../UploadsTab.vue';

const mockGetAll = jest.fn();
const mockCreate = jest.fn();
const mockRequest = jest.fn();
const mockSetIgnorePath = jest.fn();
const mockShowError = jest.fn();
const mockSaveSuccess = jest.fn();

jest.mock('@/core/util/helper/navigation', () => ({navigate: jest.fn()}));
jest.mock('@/core/util/validation/rules', () => ({
  required: () => true,
  maxFileSize: () => () => true,
  validFileTypes: () => () => true,
}));
jest.mock('@/orangehrmWfoPlugin/util/wfo', () => ({
  ...jest.requireActual('@/orangehrmWfoPlugin/util/wfo'),
  wfoToday: () => '2027-01-12',
}));
jest.mock('@/orangehrmWfoPlugin/util/useWfoDate', () => ({
  __esModule: true,
  default: () => ({formatApiDate: (date: string) => date}),
}));
jest.mock('@/orangehrmWfoPlugin/util/useWfoError', () => ({
  __esModule: true,
  default: () => ({showError: mockShowError, handleError: jest.fn()}),
}));
jest.mock('@/orangehrmWfoPlugin/util/lookups', () => ({
  loadWfoLookups: () =>
    Promise.resolve({
      jobTitles: [],
      // loadWfoLookups leaves the top sub-unit out and gives its id
      subunits: [{id: 2, name: 'Engineering', level: 1}],
      rootSubunitId: 1,
      employmentStatuses: [],
      locations: [{id: 3, name: 'Pune'}],
    }),
}));
jest.mock('@/core/util/services/api.service', () => ({
  APIService: class {
    private path: string;
    constructor(baseUrl: string, path: string) {
      this.path = path;
    }
    setIgnorePath(ignorePath: string) {
      mockSetIgnorePath(this.path, ignorePath);
    }
    getAll(params: object) {
      return mockGetAll(this.path, params);
    }
    create(data: object) {
      return mockCreate(this.path, data);
    }
    request(config: object) {
      return mockRequest(this.path, config);
    }
  },
}));

// eslint-disable-next-line @typescript-eslint/no-explicit-any
(window as any).appGlobal = {baseUrl: 'http://x'};

const UPLOADS = [
  {
    id: 9,
    location: {id: 3, name: 'Pune'},
    subunit: {id: 2, name: 'Engineering'},
    effectiveFrom: '2027-01-11',
    status: 'CURRENT',
    replacedOn: null,
    rowCount: 86,
    savedCount: 84,
    failedCount: 2,
    fileName: 'pune.xlsx',
    uploadedBy: {empNumber: null, name: 'HR Admin'},
    uploadedAt: '2027-01-08 09:00:00',
  },
  {
    id: 7,
    location: {id: 3, name: 'Pune'},
    subunit: {id: 2, name: 'Engineering'},
    effectiveFrom: '2026-12-07',
    status: 'REPLACED',
    replacedOn: '2027-01-11',
    rowCount: 81,
    savedCount: 81,
    failedCount: 0,
    fileName: 'old.xlsx',
    uploadedBy: {empNumber: null, name: 'HR Admin'},
    uploadedAt: '2026-12-01 09:00:00',
  },
];

const CHECK = {
  uploadId: 'tok',
  fileName: 'pune.xlsx',
  fileError: null,
  rows: [
    {
      line: 2,
      employeeId: 'E1',
      employeeName: 'Aarav',
      weekdays: 'Tue,Thu',
      errors: [],
      saved: false,
    },
    {
      line: 3,
      employeeId: 'ZZ',
      employeeName: null,
      weekdays: 'Tue',
      errors: ['No current employee has this Employee Id'],
      saved: false,
    },
  ],
};

const InputStub = {
  props: ['modelValue'],
  template:
    '<input :value="modelValue" @input="$emit(\'update:modelValue\', $event.target.value)" />',
};
const SelectStub = {
  props: ['modelValue', 'options'],
  template: '<select />',
};
const ButtonStub = {
  props: ['label', 'disabled'],
  template: '<button :disabled="disabled">{{ label }}</button>',
};

const mountTab = async () => {
  mockGetAll.mockImplementation(() =>
    Promise.resolve({data: {data: UPLOADS, meta: {total: 2}}}),
  );
  const wrapper = mount(UploadsTab, {
    global: {
      mocks: {
        $t,
        $toast: {saveSuccess: mockSaveSuccess},
      },
      stubs: {
        'oxd-input-field': SelectStub,
        'date-input': InputStub,
        'oxd-button': ButtonStub,
      },
    },
  });
  await flushPromises();
  return wrapper;
};

const fillScope = async (wrapper: Awaited<ReturnType<typeof mountTab>>) => {
  await wrapper.setData({
    form: {
      location: {id: 3, label: 'Pune'},
      subunit: {id: 2, label: 'Engineering'},
      effectiveFrom: '2027-01-18',
      file: {name: 'pune.xlsx'},
    },
  });
};

describe('orangehrmWfoPlugin/components/UploadsTab.vue', () => {
  beforeEach(() => {
    jest.clearAllMocks();
    window.open = jest.fn();
  });

  test('the ignore path is set for the uploads API', async () => {
    await mountTab();
    expect(mockSetIgnorePath).toHaveBeenCalledWith(
      '/api/v2/wfo/schedule-uploads',
      '/wfo/schedule-uploads',
    );
  });

  test('defaults the effective date to the next Monday', async () => {
    const wrapper = await mountTab();
    expect(
      (wrapper.find('.wfo-upload-effective input').element as HTMLInputElement)
        .value,
    ).toBe('2027-01-18');
  });

  test('the template link is disabled until the scope is set', async () => {
    const wrapper = await mountTab();
    const link = () => wrapper.find('.wfo-template-link');
    expect(link().attributes('disabled')).toBeDefined();
    // Says why it is disabled
    expect(wrapper.find('.wfo-template-hint').exists()).toBe(true);
    await wrapper.setData({
      form: {
        location: null,
        subunit: {id: 2, label: 'Engineering'},
        effectiveFrom: '2027-01-18',
        file: null,
      },
    });
    expect(link().attributes('disabled')).toBeDefined();
    await fillScope(wrapper);
    expect(link().attributes('disabled')).toBeUndefined();
    expect(wrapper.find('.wfo-template-hint').exists()).toBe(false);
    expect(link().text()).toContain('Download template for Pune · Engineering');
    await link().trigger('click');
    expect(window.open).toHaveBeenCalledWith(
      'http://x/wfo/export/schedule-template.xlsx?locationId=3&subunitId=2&effectiveFrom=2027-01-18',
      '_blank',
    );
  });

  test('no sub-unit means the whole location: the top sub-unit is sent', async () => {
    mockCreate.mockResolvedValue({data: {data: CHECK}});
    const wrapper = await mountTab();
    await wrapper.setData({
      form: {
        location: {id: 3, label: 'Pune'},
        subunit: null,
        effectiveFrom: '2027-01-18',
        file: {name: 'pune.xlsx'},
      },
    });
    const link = wrapper.find('.wfo-template-link');
    expect(link.text()).toContain('Download template for Pune · All sub-units');
    await link.trigger('click');
    expect(window.open).toHaveBeenCalledWith(
      'http://x/wfo/export/schedule-template.xlsx?locationId=3&subunitId=1&effectiveFrom=2027-01-18',
      '_blank',
    );
    await wrapper.find('.wfo-upload-check').trigger('click');
    await flushPromises();
    expect(mockCreate).toHaveBeenCalledWith(
      '/api/v2/wfo/schedule-uploads',
      expect.objectContaining({locationId: 3, subunitId: 1}),
    );
  });

  test('check sends the file with location, sub-unit and effective date', async () => {
    mockCreate.mockResolvedValue({data: {data: CHECK}});
    const wrapper = await mountTab();
    await fillScope(wrapper);
    await wrapper.find('.wfo-upload-check').trigger('click');
    await flushPromises();
    expect(mockCreate).toHaveBeenCalledWith('/api/v2/wfo/schedule-uploads', {
      file: {name: 'pune.xlsx'},
      locationId: 3,
      subunitId: 2,
      effectiveFrom: '2027-01-18',
    });
    expect(wrapper.text()).toContain(
      'No current employee has this Employee Id',
    );
    expect(wrapper.text()).toContain('1 rows have errors. Save the other 1?');
  });

  test('a non-Monday date cannot be checked', async () => {
    const wrapper = await mountTab();
    await fillScope(wrapper);
    await wrapper.setData({
      form: {
        location: {id: 3, label: 'Pune'},
        subunit: {id: 2, label: 'Engineering'},
        effectiveFrom: '2027-01-19',
        file: {name: 'pune.xlsx'},
      },
    });
    expect(
      wrapper.find('.wfo-upload-check').attributes('disabled'),
    ).toBeDefined();
  });

  test('save refreshes the list, toasts and keeps the check table', async () => {
    mockCreate.mockResolvedValue({data: {data: CHECK}});
    mockRequest.mockResolvedValue({
      data: {
        data: {
          id: 12,
          fileName: 'pune.xlsx',
          rows: [
            {...CHECK.rows[0], saved: true},
            {...CHECK.rows[1], saved: false},
          ],
        },
      },
    });
    const wrapper = await mountTab();
    await fillScope(wrapper);
    await wrapper.find('.wfo-upload-check').trigger('click');
    await flushPromises();
    mockGetAll.mockClear();
    await wrapper.find('.wfo-upload-save').trigger('click');
    await flushPromises();
    expect(mockRequest).toHaveBeenCalledWith('/api/v2/wfo/schedule-uploads', {
      method: 'PUT',
      data: {uploadId: 'tok', saveValidRows: true},
    });
    expect(mockSaveSuccess).toHaveBeenCalled();
    expect(mockGetAll).toHaveBeenCalledTimes(1);
    expect(wrapper.find('.wfo-upload-result').exists()).toBe(true);
    expect(wrapper.text()).toContain('Saved');
  });

  test('picking another file clears the check result', async () => {
    mockCreate.mockResolvedValue({data: {data: CHECK}});
    const wrapper = await mountTab();
    await fillScope(wrapper);
    await wrapper.find('.wfo-upload-check').trigger('click');
    await flushPromises();
    expect(wrapper.find('.wfo-upload-result').exists()).toBe(true);
    await wrapper.setData({
      form: {
        location: {id: 3, label: 'Pune'},
        subunit: {id: 2, label: 'Engineering'},
        effectiveFrom: '2027-01-18',
        file: {name: 'other.xlsx'},
      },
    });
    expect(wrapper.find('.wfo-upload-result').exists()).toBe(false);
  });

  test('lists active uploads first and switches to all', async () => {
    const wrapper = await mountTab();
    expect(mockGetAll).toHaveBeenLastCalledWith(
      '/api/v2/wfo/schedule-uploads',
      expect.objectContaining({status: 'active'}),
    );
    expect(wrapper.findAll('.wfo-upload-row')).toHaveLength(2);
    expect(wrapper.text()).toContain('Current');
    expect(wrapper.text()).toContain('Replaced 2027-01-11');
    await wrapper.findAll('.wfo-chip')[1].trigger('click');
    await flushPromises();
    expect(mockGetAll).toHaveBeenLastCalledWith(
      '/api/v2/wfo/schedule-uploads',
      expect.objectContaining({status: 'all'}),
    );
  });

  test('a 422 on check shows the server message once', async () => {
    mockCreate.mockRejectedValue({
      status: 422,
      data: {error: {message: 'A schedule must start on a Monday'}},
    });
    const wrapper = await mountTab();
    await fillScope(wrapper);
    await wrapper.find('.wfo-upload-check').trigger('click');
    await flushPromises();
    expect(mockShowError).toHaveBeenCalledTimes(1);
    expect(mockShowError).toHaveBeenCalledWith(
      'A schedule must start on a Monday',
    );
  });

  test('a 422 on save shows the server message', async () => {
    mockCreate.mockResolvedValue({data: {data: CHECK}});
    mockRequest.mockRejectedValue({
      status: 422,
      data: {error: {message: 'Rows have errors'}},
    });
    const wrapper = await mountTab();
    await fillScope(wrapper);
    await wrapper.find('.wfo-upload-check').trigger('click');
    await flushPromises();
    await wrapper.find('.wfo-upload-save').trigger('click');
    await flushPromises();
    expect(mockShowError).toHaveBeenCalledWith('Rows have errors');
  });

  test('rows are keyboard reachable and chips expose their state', async () => {
    const wrapper = await mountTab();
    const row = wrapper.findAll('.wfo-upload-row')[0];
    expect(row.attributes('tabindex')).toBe('0');
    expect(row.attributes('role')).toBe('link');
    await row.trigger('keyup.enter');
    expect(navigate).toHaveBeenCalledWith('/wfo/scheduleUpload/{id}', {id: 9});
    const chips = wrapper.findAll('.wfo-chip');
    expect(chips[0].attributes('aria-pressed')).toBe('true');
    expect(chips[1].attributes('aria-pressed')).toBe('false');
  });

  test('a row click opens the upload detail', async () => {
    const wrapper = await mountTab();
    await wrapper.findAll('.wfo-upload-row')[0].trigger('click');
    expect(navigate).toHaveBeenCalledWith('/wfo/scheduleUpload/{id}', {id: 9});
  });

  test('the file link downloads without opening the detail', async () => {
    const wrapper = await mountTab();
    const link = wrapper.findAll('.wfo-upload-file')[0];
    expect(link.attributes('href')).toBe(
      'http://x/wfo/export/schedule-uploads/9/file',
    );
    await link.trigger('click');
    expect(navigate).not.toHaveBeenCalled();
  });

  test('the export button downloads the current schedule', async () => {
    const wrapper = await mountTab();
    await wrapper.find('.wfo-upload-export').trigger('click');
    expect(window.open).toHaveBeenCalledWith(
      'http://x/wfo/export/current-schedule.xlsx',
    );
  });
});
