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
import {flushPromises, shallowMount} from '@vue/test-utils';
import ClientPostingUpload from '../ClientPostingUpload.vue';

const mockCreate = jest.fn();
const mockRequest = jest.fn();
const mockSuccess = jest.fn();
const mockWarn = jest.fn();

jest.mock('@ohrm/oxd', () => ({
  OxdDialog: {template: '<div><slot /></div>'},
}));
jest.mock('@/core/util/validation/rules', () => ({
  required: () => true,
}));
jest.mock('@/orangehrmWfoPlugin/util/useWfoError', () => ({
  __esModule: true,
  default: () => ({showError: jest.fn(), handleError: jest.fn()}),
}));
jest.mock('@/orangehrmWfoPlugin/util/useWfoDate', () => ({
  __esModule: true,
  default: () => ({formatApiDate: (date: string) => `d:${date}`}),
}));
jest.mock('@/core/util/services/api.service', () => ({
  APIService: class {
    setIgnorePath() {
      return undefined;
    }
    create(data: object) {
      return mockCreate(data);
    }
    request(config: object) {
      return mockRequest(config);
    }
  },
}));

// eslint-disable-next-line @typescript-eslint/no-explicit-any
(window as any).appGlobal = {baseUrl: 'http://x'};

const FILE = {name: 'p.csv', type: 'text/csv', size: 10, base64: 'eA=='};
const CHECK = {
  uploadId: 'a'.repeat(32),
  fileName: 'p.csv',
  fileError: null,
  counts: {total: 3, valid: 2, warnings: 1, errors: 1},
  rows: [
    {
      line: 2,
      employeeId: 'E4',
      name: 'Asha Rao',
      clientName: 'Acme',
      fromDate: '2027-01-04',
      toDate: '2027-01-31',
      note: null,
      errors: [],
      overwrites: [],
      status: 'OK',
    },
    {
      line: 3,
      employeeId: 'E7',
      name: 'Ravi K',
      clientName: 'Initech',
      fromDate: '2027-01-04',
      toDate: '2027-01-31',
      note: null,
      errors: [],
      overwrites: [
        {
          clientName: 'Globex',
          fromDate: '2026-12-01',
          toDate: null,
          action: 'SPLIT',
          endDate: '2027-01-03',
          startDate: '2027-02-01',
        },
      ],
      status: 'WARNING',
    },
    {
      line: 4,
      employeeId: 'E99',
      name: null,
      clientName: 'Acme',
      fromDate: 'soon',
      toDate: '2027-01-31',
      note: null,
      errors: ['No current employee with this Employee Id'],
      overwrites: [],
      status: 'ERROR',
    },
  ],
};

const mountUpload = async () => {
  const wrapper = shallowMount(ClientPostingUpload, {
    global: {
      mocks: {
        $t: (key: string, params?: object) =>
          params ? `${key} ${JSON.stringify(params)}` : key,
        $toast: {saveSuccess: mockSuccess, warn: mockWarn},
      },
      stubs: {'oxd-dialog': false},
    },
  });
  await flushPromises();
  // eslint-disable-next-line @typescript-eslint/no-explicit-any
  return {wrapper, vm: wrapper.vm as any};
};

describe('orangehrmWfoPlugin/components/ClientPostingUpload.vue', () => {
  beforeEach(() => {
    jest.clearAllMocks();
    window.open = jest.fn();
  });

  it('downloads the template', async () => {
    const {vm} = await mountUpload();
    vm.onDownloadTemplate();
    expect(window.open).toHaveBeenCalledWith(
      'http://x/wfo/export/client-posting-template.xlsx',
      '_blank',
    );
  });

  it('checks the file and describes each row, overwrites in words', async () => {
    mockCreate.mockResolvedValue({data: {data: CHECK}});
    const {vm} = await mountUpload();
    vm.file = FILE;
    vm.onCheck();
    await flushPromises();
    expect(mockCreate).toHaveBeenCalledWith({file: FILE});
    expect(vm.rows.map((r: {status: string}) => r.status)).toEqual([
      'wfo.posting_row_ok',
      'wfo.posting_row_warning',
      'wfo.posting_row_error',
    ]);
    expect(vm.rows[1].details).toBe(
      'wfo.posting_overwrite_split {"client":"Globex","end":"d:2027-01-03","start":"d:2027-02-01"}',
    );
    expect(vm.rows[2].details).toBe(
      'No current employee with this Employee Id',
    );
    expect(vm.saveLabel).toBe('wfo.save_for_of {"saved":2,"total":3}');
  });

  it('saves the valid rows and tells the tab', async () => {
    mockCreate.mockResolvedValue({data: {data: CHECK}});
    mockRequest.mockResolvedValue({
      data: {
        data: {
          counts: {total: 3, saved: 2, failed: 1},
          rows: CHECK.rows.map((row) => ({
            ...row,
            saved: row.status !== 'ERROR',
          })),
        },
      },
    });
    const {wrapper, vm} = await mountUpload();
    vm.file = FILE;
    vm.onCheck();
    await flushPromises();
    vm.onSave();
    await flushPromises();
    expect(mockRequest).toHaveBeenCalledWith({
      method: 'PUT',
      data: {uploadId: CHECK.uploadId, saveValidRows: true},
    });
    expect(wrapper.emitted('saved')).toBeTruthy();
    expect(vm.rows.map((r: {status: string}) => r.status)).toEqual([
      'wfo.saved',
      'wfo.saved',
      'wfo.rows_filter_not_saved',
    ]);
    expect(vm.canSave).toBe(false);
  });

  it('shows a file error and offers no save', async () => {
    mockCreate.mockResolvedValue({
      data: {
        data: {
          ...CHECK,
          uploadId: null,
          fileError: "The 'To' column is missing",
          rows: [],
          counts: {total: 0, valid: 0, warnings: 0, errors: 0},
        },
      },
    });
    const {vm} = await mountUpload();
    vm.file = FILE;
    vm.onCheck();
    await flushPromises();
    expect(vm.fileError).toBe("The 'To' column is missing");
    expect(vm.canSave).toBe(false);
  });

  it('keeps the upload for another save after an interrupted save', async () => {
    mockCreate.mockResolvedValue({data: {data: CHECK}});
    mockRequest.mockResolvedValue({
      data: {
        data: {
          counts: {total: 3, saved: 1, failed: 2},
          rows: CHECK.rows,
          retry: true,
        },
      },
    });
    const {vm} = await mountUpload();
    vm.file = FILE;
    vm.onCheck();
    await flushPromises();
    vm.onSave();
    await flushPromises();
    expect(vm.result.uploadId).toBe(CHECK.uploadId);
    expect(vm.canSave).toBe(true);
    // Not a success: a warning, and the rows saved stay listed
    expect(mockSuccess).not.toHaveBeenCalled();
    expect(mockWarn).toHaveBeenCalled();
    expect(vm.rows).toHaveLength(3);
  });

  it('does not report success when nothing was saved', async () => {
    mockCreate.mockResolvedValue({data: {data: CHECK}});
    mockRequest.mockResolvedValue({
      data: {
        data: {
          counts: {total: 3, saved: 0, failed: 3},
          rows: CHECK.rows.map((row) => ({...row, saved: false})),
          retry: false,
        },
      },
    });
    const {wrapper, vm} = await mountUpload();
    vm.file = FILE;
    vm.onCheck();
    await flushPromises();
    vm.onSave();
    await flushPromises();
    expect(mockSuccess).not.toHaveBeenCalled();
    expect(mockWarn).toHaveBeenCalled();
    expect(wrapper.emitted('saved')).toBeFalsy();
  });

  it('an expired upload asks for the file to be checked again', async () => {
    mockCreate.mockResolvedValue({data: {data: CHECK}});
    mockRequest.mockRejectedValue({response: {status: 404}});
    const {vm} = await mountUpload();
    vm.file = FILE;
    vm.onCheck();
    await flushPromises();
    vm.onSave();
    await flushPromises();
    expect(vm.result).toBeNull();
    expect(mockWarn).toHaveBeenCalled();
  });
});
