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
import SetScheduleDialog from '../SetScheduleDialog.vue';

const mockCreate = jest.fn();
const mockShowError = jest.fn();
const mockSetIgnorePath = jest.fn();

jest.mock('@ohrm/oxd', () => ({
  OxdDialog: {template: '<div><slot /></div>'},
}));
jest.mock('@/core/util/validation/rules', () => ({
  required: () => true,
  shouldNotExceedCharLength: () => () => true,
}));
jest.mock('@/orangehrmWfoPlugin/util/wfo', () => ({
  ...jest.requireActual('@/orangehrmWfoPlugin/util/wfo'),
  wfoToday: () => '2027-01-12',
}));
jest.mock('@/orangehrmWfoPlugin/util/useWfoError', () => ({
  __esModule: true,
  default: () => ({showError: mockShowError, handleError: jest.fn()}),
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
    create(data: object) {
      return mockCreate(this.path, data);
    }
  },
}));

// eslint-disable-next-line @typescript-eslint/no-explicit-any
(window as any).appGlobal = {baseUrl: ''};

const policy = {
  name: 'Standard 2 days',
  period: 'W',
  scheduleType: 'FIXED',
  requiredDays: 2,
  from: '2027-01-01',
};
const employee = (empNumber: number, name: string, extra: object = {}) => ({
  empNumber,
  employeeId: `E${empNumber}`,
  name,
  shown: {
    policy,
    schedule: {
      weekdays: ['Tue', 'Thu'],
      from: '2027-01-04',
      source: {type: 'UPLOAD', uploadId: 1, date: '2027-01-04'},
    },
  },
  next: {policy: null, schedule: null},
  ...extra,
});
const EMPLOYEES = [
  employee(1, 'Aarav Mehta'),
  employee(2, 'Neha Kulkarni', {
    next: {
      policy: null,
      schedule: {weekdays: ['Mon', 'Wed'], from: '2027-01-25'},
    },
  }),
  employee(3, 'Rohan Joshi'),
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

const mountDialog = async () => {
  const wrapper = mount(SetScheduleDialog, {
    props: {employees: EMPLOYEES},
    global: {
      mocks: {$t, $toast: {success: jest.fn()}},
      stubs: {
        'oxd-input-field': InputStub,
        'date-input': InputStub,
        'oxd-button': ButtonStub,
      },
    },
  });
  await flushPromises();
  return wrapper;
};

type Wrapper = Awaited<ReturnType<typeof mountDialog>>;

const wait = (ms: number) => new Promise((resolve) => setTimeout(resolve, ms));
const save = (wrapper: Wrapper) => wrapper.find('button.wfo-set-save');

const fillForm = async (wrapper: Wrapper) => {
  const tiles = wrapper.findAll('.wfo-weekday-tile');
  await tiles[1].trigger('click');
  await tiles[3].trigger('click');
  await wrapper.find('.wfo-remark input').setValue('Floor change');
  await wait(450);
  await flushPromises();
};

const DRY = {
  data: {
    data: {
      saved: [
        {empNumber: 1, name: 'Aarav Mehta'},
        {empNumber: 2, name: 'Neha Kulkarni'},
      ],
      skipped: [{empNumber: 3, name: 'Rohan Joshi', reason: 'Exempt employee'}],
    },
  },
};

describe('orangehrmWfoPlugin/components/SetScheduleDialog.vue', () => {
  beforeEach(() => {
    jest.resetAllMocks();
    mockCreate.mockResolvedValue(DRY);
  });

  test('titles the popup and lists the chosen employees with their days and next change', async () => {
    const wrapper = await mountDialog();
    expect(wrapper.text()).toContain('Set new schedule for 3 employees');
    expect(wrapper.findAll('.wfo-set-chosen tbody tr')).toHaveLength(3);
    const second = wrapper.findAll('.wfo-set-chosen tbody tr')[1].findAll('td');
    expect(second.map((td) => td.text())).toEqual([
      'E2',
      'Neha Kulkarni',
      'Standard 2 days',
      'Tue, Thu From 25 Jan: Mon, Wed',
    ]);
    expect(
      wrapper
        .findAll('.wfo-set-chosen tbody tr')[1]
        .find('.wfo-next-change')
        .text(),
    ).toBe('From 25 Jan: Mon, Wed');
    expect(wrapper.text()).toContain(
      "Saving sets each person's office days from the effective date.",
    );
  });

  test('defaults the effective date to the next Monday', async () => {
    const wrapper = await mountDialog();
    expect(
      (wrapper.find('.wfo-effective input').element as HTMLInputElement).value,
    ).toBe('2027-01-18');
  });

  test('does not check until days and a remark are given', async () => {
    const wrapper = await mountDialog();
    await wait(450);
    expect(mockCreate).not.toHaveBeenCalled();
    expect(save(wrapper).attributes('disabled')).toBeDefined();
  });

  test('checks (dry run) on input and shows who will be skipped', async () => {
    const wrapper = await mountDialog();
    await fillForm(wrapper);
    expect(mockCreate).toHaveBeenCalledTimes(1);
    expect(mockCreate).toHaveBeenCalledWith('/api/v2/wfo/schedules/bulk', {
      empNumbers: [1, 2, 3],
      weekdays: ['Tue', 'Thu'],
      effectiveFrom: '2027-01-18',
      remark: 'Floor change',
      dryRun: true,
    });
    expect(wrapper.text()).toContain('2 will be saved. 1 will be skipped.');
    expect(wrapper.text()).toContain('Rohan Joshi: Exempt employee');
    expect(save(wrapper).attributes('disabled')).toBeUndefined();
  });

  test('Save posts the same payload for the ones that will be saved, then shows the result', async () => {
    const wrapper = await mountDialog();
    await fillForm(wrapper);
    mockCreate.mockResolvedValueOnce({
      data: {
        data: {
          saved: [
            {empNumber: 1, name: 'Aarav Mehta'},
            {empNumber: 2, name: 'Neha Kulkarni'},
          ],
          skipped: [],
        },
      },
    });
    await save(wrapper).trigger('click');
    await flushPromises();
    expect(mockCreate).toHaveBeenLastCalledWith('/api/v2/wfo/schedules/bulk', {
      empNumbers: [1, 2],
      weekdays: ['Tue', 'Thu'],
      effectiveFrom: '2027-01-18',
      remark: 'Floor change',
      dryRun: false,
    });
    expect(wrapper.text()).toContain('Schedule saved for 2 of 3 employees');
    const rows = wrapper.findAll('.wfo-set-result tbody tr');
    expect(rows.map((tr) => tr.findAll('td').map((td) => td.text()))).toEqual([
      ['E1', 'Aarav Mehta', 'Saved', 'Tue, Thu'],
      ['E2', 'Neha Kulkarni', 'Saved', 'Tue, Thu'],
      ['E3', 'Rohan Joshi', 'Skipped', 'Exempt employee'],
    ]);
    expect(wrapper.find('.wfo-set-save').exists()).toBe(false);
  });

  test('Done closes with the saved ids', async () => {
    const wrapper = await mountDialog();
    await fillForm(wrapper);
    mockCreate.mockResolvedValueOnce({
      data: {
        data: {
          saved: [
            {empNumber: 1, name: 'a'},
            {empNumber: 2, name: 'b'},
          ],
          skipped: [],
        },
      },
    });
    await save(wrapper).trigger('click');
    await flushPromises();
    await wrapper.find('button.wfo-set-done').trigger('click');
    expect(wrapper.emitted('close')).toEqual([[[1, 2]]]);
  });

  test('Set schedule for skipped returns to the form with only the skipped employees', async () => {
    const wrapper = await mountDialog();
    await fillForm(wrapper);
    mockCreate.mockResolvedValueOnce({
      data: {
        data: {
          saved: [
            {empNumber: 1, name: 'a'},
            {empNumber: 2, name: 'b'},
          ],
          skipped: [],
        },
      },
    });
    await save(wrapper).trigger('click');
    await flushPromises();
    const again = wrapper.find('button.wfo-set-skipped');
    expect(again.text()).toBe('Set schedule for skipped (1)');
    await again.trigger('click');
    await flushPromises();
    expect(wrapper.find('.wfo-set-result').exists()).toBe(false);
    expect(wrapper.text()).toContain('Set new schedule for 1 employees');
    expect(wrapper.findAll('.wfo-set-chosen tbody tr')).toHaveLength(1);
    expect(wrapper.text()).toContain('Rohan Joshi');
    // the earlier days and remark stay
    expect(
      (wrapper.find('.wfo-remark input').element as HTMLInputElement).value,
    ).toBe('Floor change');
    // and Done afterwards still reports the earlier saves
    await wait(450);
    await flushPromises();
    mockCreate.mockResolvedValueOnce({
      data: {data: {saved: [{empNumber: 3, name: 'c'}], skipped: []}},
    });
    await save(wrapper).trigger('click');
    await flushPromises();
    await wrapper.find('button.wfo-set-done').trigger('click');
    expect(wrapper.emitted('close')).toEqual([[[1, 2, 3]]]);
  });

  test('no skipped button when everybody was saved', async () => {
    const wrapper = await mountDialog();
    mockCreate.mockResolvedValue({
      data: {
        data: {
          saved: EMPLOYEES.map(({empNumber, name}) => ({empNumber, name})),
          skipped: [],
        },
      },
    });
    await fillForm(wrapper);
    await save(wrapper).trigger('click');
    await flushPromises();
    expect(wrapper.text()).toContain('Schedule saved for 3 of 3 employees');
    expect(wrapper.find('button.wfo-set-skipped').exists()).toBe(false);
  });

  test('Save stays disabled when the check would save nobody', async () => {
    const wrapper = await mountDialog();
    mockCreate.mockResolvedValue({
      data: {
        data: {
          saved: [],
          skipped: EMPLOYEES.map(({empNumber, name}) => ({
            empNumber,
            name,
            reason: 'Exempt employee',
          })),
        },
      },
    });
    await fillForm(wrapper);
    expect(save(wrapper).attributes('disabled')).toBeDefined();
  });

  test('Cancel closes with no saved ids', async () => {
    const wrapper = await mountDialog();
    await wrapper.find('button.wfo-set-cancel').trigger('click');
    expect(wrapper.emitted('close')).toEqual([[[]]]);
  });

  describe('while a save is in flight', () => {
    const startSave = async () => {
      const wrapper = await mountDialog();
      await fillForm(wrapper);
      let finish: (value: object) => void = () => undefined;
      mockCreate.mockReturnValueOnce(
        new Promise((resolve) => {
          finish = resolve;
        }),
      );
      await save(wrapper).trigger('click');
      await flushPromises();
      return {wrapper, finish};
    };
    const SAVED = {
      data: {
        data: {
          saved: [
            {empNumber: 1, name: 'Aarav Mehta'},
            {empNumber: 2, name: 'Neha Kulkarni'},
          ],
          skipped: [],
        },
      },
    };

    test('the inputs and Cancel are disabled', async () => {
      const {wrapper} = await startSave();
      expect(
        wrapper
          .findAll('.wfo-weekday-tile')
          .every((tile) => tile.attributes('disabled') !== undefined),
      ).toBe(true);
      expect(
        wrapper.find('.wfo-remark input').attributes('disabled'),
      ).toBeDefined();
      expect(
        wrapper.find('.wfo-effective input').attributes('disabled'),
      ).toBeDefined();
      expect(
        wrapper.find('button.wfo-set-cancel').attributes('disabled'),
      ).toBeDefined();
    });

    test('Esc, the overlay and Cancel do not close the popup', async () => {
      const {wrapper, finish} = await startSave();
      // eslint-disable-next-line @typescript-eslint/no-explicit-any
      (wrapper.vm as any).onCancel();
      expect(wrapper.emitted('close')).toBeUndefined();
      finish(SAVED);
      await flushPromises();
      // eslint-disable-next-line @typescript-eslint/no-explicit-any
      (wrapper.vm as any).onCancel();
      expect(wrapper.emitted('close')).toEqual([[[1, 2]]]);
    });

    test('the result still shows when the preview is gone by the time the save returns', async () => {
      const {wrapper, finish} = await startSave();
      await wrapper.setData({form: {remark: 'Changed meanwhile'}});
      finish(SAVED);
      await flushPromises();
      expect(mockShowError).not.toHaveBeenCalled();
      expect(wrapper.text()).toContain('Schedule saved for 2 of 3 employees');
      const rows = wrapper.findAll('.wfo-set-result tbody tr');
      expect(rows.map((tr) => tr.findAll('td')[2].text())).toEqual([
        'Saved',
        'Saved',
        'Skipped',
      ]);
    });
  });

  test('a failed save toasts the error and stays on the form', async () => {
    const wrapper = await mountDialog();
    await fillForm(wrapper);
    mockCreate.mockRejectedValueOnce({
      response: {status: 422, data: {error: {message: 'Not a Monday'}}},
    });
    await save(wrapper).trigger('click');
    await flushPromises();
    expect(mockShowError).toHaveBeenCalledWith('Not a Monday');
    expect(wrapper.find('.wfo-set-result').exists()).toBe(false);
  });

  test('the bulk call leaves 422/400 toasts to the component', async () => {
    await mountDialog();
    expect(mockSetIgnorePath).toHaveBeenCalledWith(
      '/api/v2/wfo/schedules/bulk',
      expect.any(String),
    );
  });
});
