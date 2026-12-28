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
import {$t} from '@/orangehrmWfoPlugin/util/__tests__/helpers/wfoLang';
import SetScheduleTab from '../SetScheduleTab.vue';

const mockGetAll = jest.fn();
const mockCreate = jest.fn();
const mockShowError = jest.fn();
const mockSetIgnorePath = jest.fn();
const mockSaveSuccess = jest.fn();

jest.mock('@ohrm/oxd', () => ({
  OxdDialog: {template: '<div />'},
}));
jest.mock('@/core/util/validation/rules', () => ({
  required: () => true,
  shouldNotExceedCharLength: () => () => true,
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
      jobTitles: [{id: 5, name: 'Engineer', subunitIds: []}],
      subunits: [{id: 2, name: 'Engineering', level: 1}],
      employmentStatuses: [],
      locations: [{id: 1, name: 'Pune'}],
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
  },
}));

// eslint-disable-next-line @typescript-eslint/no-explicit-any
(window as any).appGlobal = {baseUrl: ''};

const employee = (empNumber: number, name: string, extra: object = {}) => ({
  empNumber,
  employeeId: `E${empNumber}`,
  name,
  jobTitle: 'Engineer',
  subunit: 'Engineering',
  locations: ['Pune'],
  policy: {name: 'Standard', type: 'FIXED', requiredDays: 2},
  weekdays: ['Tue', 'Thu'],
  effectiveFrom: '2027-01-04',
  source: {
    type: 'UPLOAD',
    uploadId: 9,
    date: '2027-01-04',
    by: null,
    remark: null,
  },
  ...extra,
});

const EMPLOYEES = [
  employee(1, 'Aarav Mehta'),
  employee(2, 'Neha Kulkarni'),
  employee(3, 'Rohan Joshi'),
  employee(4, 'Sana Shaikh', {
    weekdays: [],
    effectiveFrom: null,
    source: {type: 'NONE', uploadId: null, date: null, by: null, remark: null},
  }),
];

const InputStub = {
  props: ['modelValue'],
  template:
    '<input :value="modelValue" @input="$emit(\'update:modelValue\', $event.target.value)" />',
};
const ButtonStub = {
  props: ['label', 'disabled'],
  template: '<button :disabled="disabled">{{ label }}</button>',
};

const mountTab = async (props: object = {}) => {
  mockGetAll.mockImplementation(() =>
    Promise.resolve({data: {data: EMPLOYEES, meta: {total: 4}}}),
  );
  const wrapper = mount(SetScheduleTab, {
    props,
    global: {
      mocks: {
        $t,
        $toast: {saveSuccess: mockSaveSuccess, success: mockSaveSuccess},
      },
      stubs: {
        'oxd-input-field': InputStub,
        'date-input': InputStub,
        'oxd-button': ButtonStub,
        'wfo-employee-autocomplete': true,
        'employee-schedule-history': true,
      },
    },
  });
  await flushPromises();
  return wrapper;
};

const saveButton = (wrapper: Awaited<ReturnType<typeof mountTab>>) =>
  wrapper.find('.wfo-set-save');

const fillPanel = async (wrapper: Awaited<ReturnType<typeof mountTab>>) => {
  await wrapper.find('.wfo-select-all').setValue(true);
  const tiles = wrapper.findAll('.wfo-weekday-tile');
  await tiles[1].trigger('click');
  await tiles[3].trigger('click');
  await wrapper.find('.wfo-remark input').setValue('Floor change');
};

describe('orangehrmWfoPlugin/components/SetScheduleTab.vue', () => {
  beforeEach(() => {
    jest.clearAllMocks();
  });

  test('read-only for a WFO Planner: no selection, no new schedule panel', async () => {
    const wrapper = await mountTab({canEdit: false});
    expect(wrapper.findAll('tbody tr')).toHaveLength(4);
    expect(wrapper.find('.wfo-select-all').exists()).toBe(false);
    expect(wrapper.find('.wfo-select-row').exists()).toBe(false);
    expect(wrapper.find('.wfo-set-panel').exists()).toBe(false);
  });

  test('lists the employees with who set their days', async () => {
    const wrapper = await mountTab();
    expect(wrapper.findAll('tbody tr')).toHaveLength(4);
    expect(wrapper.text()).toContain('Aarav Mehta');
    expect(wrapper.text()).toContain('Tue, Thu');
    expect(wrapper.text()).toContain('Upload 2027-01-04');
    expect(wrapper.text()).toContain('Not set');
  });

  test('defaults the effective date to the next Monday', async () => {
    const wrapper = await mountTab();
    expect(
      (wrapper.find('.wfo-effective input').element as HTMLInputElement).value,
    ).toBe('2027-01-18');
  });

  test('select-all selects every visible row', async () => {
    const wrapper = await mountTab();
    await wrapper.find('.wfo-select-all').setValue(true);
    const boxes = wrapper.findAll('.wfo-select-row');
    expect(boxes).toHaveLength(4);
    expect(
      boxes.every((box) => (box.element as HTMLInputElement).checked),
    ).toBe(true);
    expect(wrapper.text()).toContain('New schedule for 4 employees');
    await wrapper.find('.wfo-select-all').setValue(false);
    expect(
      boxes.every((box) => !(box.element as HTMLInputElement).checked),
    ).toBe(true);
  });

  test('Save is disabled with no selection, no days or no remark', async () => {
    const wrapper = await mountTab();
    expect(saveButton(wrapper).attributes('disabled')).toBeDefined();
    await wrapper.find('.wfo-select-all').setValue(true);
    expect(saveButton(wrapper).attributes('disabled')).toBeDefined();
    const tiles = wrapper.findAll('.wfo-weekday-tile');
    await tiles[1].trigger('click');
    expect(saveButton(wrapper).attributes('disabled')).toBeDefined();
    await wrapper.find('.wfo-remark input').setValue('Floor change');
    expect(saveButton(wrapper).attributes('disabled')).toBeUndefined();
    await tiles[1].trigger('click');
    expect(saveButton(wrapper).attributes('disabled')).toBeDefined();
  });

  test('Save runs a dry run, lists the skipped and offers "Save for 3 of 4"', async () => {
    const wrapper = await mountTab();
    mockCreate.mockResolvedValueOnce({
      data: {
        data: {
          saved: [1, 2, 3].map((empNumber) => ({empNumber, name: 'x'})),
          skipped: [
            {empNumber: 4, name: 'Sana Shaikh', reason: 'Exempt employee'},
          ],
        },
      },
    });
    await fillPanel(wrapper);
    await saveButton(wrapper).trigger('click');
    await flushPromises();
    expect(mockCreate).toHaveBeenCalledTimes(1);
    expect(mockCreate).toHaveBeenCalledWith('/api/v2/wfo/schedules/bulk', {
      empNumbers: [1, 2, 3, 4],
      weekdays: ['Tue', 'Thu'],
      effectiveFrom: '2027-01-18',
      remark: 'Floor change',
      dryRun: true,
    });
    expect(wrapper.text()).toContain('Sana Shaikh');
    expect(wrapper.text()).toContain('Exempt employee');
    expect(saveButton(wrapper).text()).toBe('Save for 3 of 4');
  });

  test('confirming posts dryRun false, toasts, reloads and clears the selection', async () => {
    const wrapper = await mountTab();
    mockCreate
      .mockResolvedValueOnce({
        data: {
          data: {
            saved: [{empNumber: 1, name: 'a'}],
            skipped: [{empNumber: 4, name: 'Sana Shaikh', reason: 'Exempt'}],
          },
        },
      })
      .mockResolvedValueOnce({
        data: {data: {saved: [{empNumber: 1, name: 'a'}], skipped: []}},
      });
    await fillPanel(wrapper);
    await saveButton(wrapper).trigger('click');
    await flushPromises();
    mockGetAll.mockClear();
    await saveButton(wrapper).trigger('click');
    await flushPromises();
    expect(mockCreate).toHaveBeenLastCalledWith(
      '/api/v2/wfo/schedules/bulk',
      expect.objectContaining({dryRun: false, empNumbers: [1]}),
    );
    expect(mockSaveSuccess).toHaveBeenCalledWith(
      expect.objectContaining({message: 'Saved for 1 employees'}),
    );
    expect(mockGetAll).toHaveBeenCalled();
    expect(
      wrapper
        .findAll('.wfo-select-row')
        .some((box) => (box.element as HTMLInputElement).checked),
    ).toBe(false);
  });

  test('saves straight away when the dry run skips nobody', async () => {
    const wrapper = await mountTab();
    const all = {
      data: {
        data: {
          saved: EMPLOYEES.map((e) => ({empNumber: e.empNumber, name: e.name})),
          skipped: [],
        },
      },
    };
    mockCreate.mockResolvedValue(all);
    await fillPanel(wrapper);
    await saveButton(wrapper).trigger('click');
    await flushPromises();
    expect(mockCreate).toHaveBeenCalledTimes(2);
    expect(mockCreate.mock.calls[1][1].dryRun).toBe(false);
  });

  test('asks the API for the filters and for the one employee when opened with an empNumber', async () => {
    await mountTab({empNumber: 3, empName: 'Rohan Joshi'});
    expect(mockGetAll).toHaveBeenCalledWith(
      '/api/v2/wfo/schedule-employees',
      expect.objectContaining({empNumber: 3}),
    );
  });

  test('the API calls leave 422/400 toasts to the component', async () => {
    await mountTab();
    expect(mockSetIgnorePath).toHaveBeenCalledWith(
      '/api/v2/wfo/schedule-employees',
      expect.any(String),
    );
    expect(mockSetIgnorePath).toHaveBeenCalledWith(
      '/api/v2/wfo/schedules/bulk',
      expect.any(String),
    );
  });

  test('the over-1000 422 shows as an inline hint, with no toast, an empty table and Save disabled', async () => {
    const wrapper = await mountTab();
    await fillPanel(wrapper);
    mockGetAll.mockRejectedValueOnce({
      response: {
        status: 422,
        data: {error: {message: 'Narrow the filters'}},
      },
    });
    await wrapper.setData({
      filters: {...wrapper.vm.filters, location: {id: 1}},
    });
    await flushPromises();
    expect(mockShowError).not.toHaveBeenCalled();
    expect(wrapper.find('.wfo-cap-hint').text()).toBe('Narrow the filters');
    expect(wrapper.findAll('tbody tr')).toHaveLength(0);
    expect(saveButton(wrapper).attributes('disabled')).toBeDefined();
    // the hint goes when a load works again
    mockGetAll.mockResolvedValueOnce({
      data: {data: EMPLOYEES, meta: {total: 4}},
    });
    await wrapper.setData({
      filters: {...wrapper.vm.filters, location: {id: 2}},
    });
    await flushPromises();
    expect(wrapper.find('.wfo-cap-hint').exists()).toBe(false);
    expect(wrapper.findAll('tbody tr')).toHaveLength(4);
  });

  test('other list errors still toast', async () => {
    const wrapper = await mountTab();
    mockGetAll.mockRejectedValueOnce({
      response: {status: 400, data: {error: {message: 'Bad filter'}}},
    });
    await wrapper.setData({
      filters: {...wrapper.vm.filters, location: {id: 1}},
    });
    await flushPromises();
    expect(mockShowError).toHaveBeenCalledWith('Bad filter');
    expect(wrapper.find('.wfo-cap-hint').exists()).toBe(false);
  });

  test('a filter change drops ticks of rows that leave the list and blocks Save until it loads', async () => {
    const wrapper = await mountTab();
    await fillPanel(wrapper);
    expect(wrapper.text()).toContain('New schedule for 4 employees');
    let resolve: (value: object) => void = () => undefined;
    mockGetAll.mockReturnValueOnce(
      new Promise((done) => {
        resolve = done;
      }),
    );
    await wrapper.setData({
      filters: {...wrapper.vm.filters, location: {id: 1}},
    });
    expect(saveButton(wrapper).attributes('disabled')).toBeDefined();
    resolve({data: {data: [EMPLOYEES[0]], meta: {total: 1}}});
    await flushPromises();
    expect(wrapper.text()).toContain('New schedule for 1 employees');
    expect(saveButton(wrapper).attributes('disabled')).toBeUndefined();
  });
});
