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
import {flushPromises, mount, VueWrapper} from '@vue/test-utils';
import ApplyException from '../ApplyException.vue';

const mockCreate = jest.fn();
const mockGetAll = jest.fn();
const mockGet = jest.fn();
const mockUpdate = jest.fn();
const mockDeleteAll = jest.fn();
const mockConfirm = jest.fn();
const mockNavigate = jest.fn();
const mockSaveSuccess = jest.fn();
const mockUpdateSuccess = jest.fn();
const mockDeleteSuccess = jest.fn();

// The date composable needs the layout's date format and the oxd library
jest.mock('@/orangehrmWfoPlugin/util/useWfoDate', () => ({
  __esModule: true,
  default: () => ({formatApiDate: (date: string) => `d:${date}`}),
}));
jest.mock('@/core/util/composable/useDateFormat', () => ({
  __esModule: true,
  default: () => ({userDateFormat: 'yyyy-mm-dd'}),
}));
jest.mock('@ohrm/oxd', () => ({
  OxdDialog: {template: '<div class="dialog"><slot /></div>'},
}));
jest.mock('@/core/util/composable/useToast', () => ({
  __esModule: true,
  default: () => ({noRecordsFound: jest.fn()}),
}));
jest.mock('@/core/util/helper/navigation', () => ({
  navigate: (url: string) => mockNavigate(url),
}));
jest.mock('@/core/util/services/api.service', () => ({
  APIService: class {
    private path: string;
    constructor(baseUrl: string, path: string) {
      this.path = path;
    }
    setIgnorePath() {
      return undefined;
    }
    create(data: object) {
      return mockCreate(this.path, data);
    }
    getAll(params: object) {
      return mockGetAll(this.path, params);
    }
    get(id: number) {
      return mockGet(this.path, id);
    }
    deleteAll(data: object) {
      return mockDeleteAll(this.path, data);
    }
    update(id: number, data: object) {
      return mockUpdate(this.path, id, data);
    }
  },
}));

// The wfo lang strings the page uses (installer/Migration/Fork/Wfo/lang-string/wfo.yaml)
const mockLangStrings: {[key: string]: string} = {
  'wfo.apply_for_exception': 'Apply for Exception',
  'wfo.wfo_exceptions': 'WFO Exceptions',
  'wfo.my_exceptions': 'My exceptions',
  'wfo.edit_exception_action': 'Edit exception',
  'wfo.filter_all_exceptions': 'All exceptions',
  'wfo.filter_pending_exceptions': 'Pending only',
  'wfo.filter_decided_exceptions': 'Decided',
  'wfo.no_applications': 'No applications yet',
  'wfo.exception_status_pending': 'Exception pending',
  'wfo.exception_status_rejected': 'Exception rejected',
  'wfo.exception_details': 'Exception Details',
  'wfo.history': 'History',
  'wfo.no_history': 'No history yet',
  'wfo.none': 'None',
  'general.edit': 'Edit',
  'wfo.cancel_application_confirmation': 'Cancel it?',
  'wfo.discard_changes_confirmation': 'Discard changes?',
  'general.view': 'View',
  'general.cancel': 'Cancel',
  'general.save': 'Save',
  'general.submit': 'Submit',
  'general.status': 'Status',
  'wfo.exceptions_not_available_exempt':
    'Exceptions are not available to Exempt employees',
  'wfo.no_days_to_apply_for': 'No expected office days to apply for',
  'wfo.exception_category': 'Category',
  'wfo.exception_category_personal': 'Personal reason',
  'wfo.exception_category_illness': 'Illness',
  'wfo.exception_category_official': 'Official work',
  'wfo.exception_category_other': 'Other reason',
  'wfo.reason': 'Reason',
  'wfo.makeup_date': 'Make-up Date',
  'wfo.attachments_hint': 'Up to {count} files: PDF, PNG or JPEG',
  'wfo.hr_told_on_submit':
    'HR is told when you submit; upload attachments right away.',
  'wfo.application_saved_upload_remaining':
    'The application is saved. Submit again to upload the remaining files.',
  'general.date': 'Date',
  'general.attachments': 'Attachments',
  'general.invalid': 'Invalid',
  'general.required': 'Required',
  'general.should_be_less_n_characters':
    'Should not exceed {amount} characters',
  'general.attachment_size_exceeded': 'Attachment Size Exceeded',
  'general.file_type_not_allowed': 'File type not allowed',
};
const mockT = (key: string, params: {[key: string]: string} = {}): string =>
  (mockLangStrings[key] ?? key).replace(
    /{(\w+)}/g,
    (_, name) => params[name] ?? '',
  );

// The core rules translate through the app's i18n; the tests use the same strings
jest.mock('@/core/plugins/i18n/translate', () => ({
  translate: () => (key: string, params: {[key: string]: string}) =>
    mockT(key, params),
}));

const FieldStub = {
  name: 'FieldStub',
  props: ['label', 'type', 'options', 'rules', 'modelValue', 'disabled'],
  emits: ['update:modelValue'],
  template: '<div class="field" :data-label="label"><slot /></div>',
};
const slot = {template: '<div><slot /></div>'};

const DATES = ['2027-01-07', '2027-01-12', '2027-01-14'];

const mountPage = async (props: object = {}) => {
  const wrapper = mount(ApplyException, {
    props: {exempt: false, dates: DATES, maxFileSize: 1048576, ...props},
    global: {
      mocks: {
        $t: mockT,
        $toast: {
          saveSuccess: mockSaveSuccess,
          updateSuccess: mockUpdateSuccess,
          deleteSuccess: mockDeleteSuccess,
        },
      },
      stubs: {
        'oxd-text': {
          props: ['tag'],
          template: '<component :is="tag || \'div\'"><slot /></component>',
        },
        'oxd-form': {template: '<form><slot /></form>'},
        'oxd-form-row': slot,
        'oxd-form-actions': slot,
        'oxd-grid': slot,
        'oxd-grid-item': slot,
        'oxd-input-field': FieldStub,
        'date-input': FieldStub,
        'oxd-icon-button': {
          emits: ['click'],
          template: '<button class="remove" @click="$emit(\'click\')" />',
        },
        'oxd-button': {
          props: ['label'],
          emits: ['click'],
          template: '<button @click="$emit(\'click\')">{{ label }}</button>',
        },
        'oxd-divider': true,
        'oxd-pagination': true,
        'confirmation-dialog': {
          props: ['subtitle'],
          methods: {
            showDialog() {
              return mockConfirm(this.subtitle);
            },
          },
          template: '<div />',
        },
        'delete-confirmation': {
          methods: {
            showDialog() {
              return mockConfirm('delete');
            },
          },
          template: '<div />',
        },
        'required-text': true,
      },
    },
  });
  await flushPromises();
  return wrapper;
};

// eslint-disable-next-line @typescript-eslint/no-explicit-any
const field = (wrapper: VueWrapper<any>, label: string) => {
  const found = wrapper
    .findAllComponents(FieldStub)
    .find((item) => item.props('label') === label);
  if (!found) throw new Error(`No field ${label}`);
  return found;
};

const PDF = {
  name: 'note.pdf',
  type: 'application/pdf',
  size: 1000,
  base64: 'AA',
};
const PNG = {name: 'scan.png', type: 'image/png', size: 2000, base64: 'BB'};

// eslint-disable-next-line @typescript-eslint/no-explicit-any
const fill = async (wrapper: VueWrapper<any>, makeupDate: string | null) => {
  field(wrapper, 'Date').vm.$emit('update:modelValue', {
    id: '2027-01-12',
    label: 'd:2027-01-12',
  });
  field(wrapper, 'Category').vm.$emit('update:modelValue', {
    id: 'ILLNESS',
    label: 'Illness',
  });
  field(wrapper, 'Reason').vm.$emit('update:modelValue', 'Doctor visit');
  field(wrapper, 'Make-up Date').vm.$emit('update:modelValue', makeupDate);
  await flushPromises();
};

// eslint-disable-next-line @typescript-eslint/no-explicit-any
const addFile = async (wrapper: VueWrapper<any>, file: object) => {
  field(wrapper, 'Attachments').vm.$emit('update:modelValue', file);
  await flushPromises();
};

const invalid = (key: string, message: string) => ({
  status: 422,
  data: {error: {status: '422', message, data: {invalidParamKeys: [key]}}},
});

describe('orangehrmWfoPlugin/pages/ApplyException.vue', () => {
  beforeEach(() => {
    Object.assign(window, {appGlobal: {baseUrl: '', publicPath: ''}});
    mockCreate.mockReset();
    mockNavigate.mockReset();
    mockSaveSuccess.mockReset();
    mockUpdateSuccess.mockReset();
    mockGetAll.mockReset();
    mockGet.mockReset();
    mockUpdate.mockReset();
    mockDeleteAll.mockReset();
    mockDeleteSuccess.mockReset();
    mockConfirm.mockReset();
    mockConfirm.mockResolvedValue('ok');
    mockGetAll.mockResolvedValue({
      data: {data: [], meta: {total: 0}},
    });
  });

  test('the date picker offers the expected days', async () => {
    const wrapper = await mountPage();
    expect(wrapper.text()).toContain('Apply for Exception');
    const date = field(wrapper, 'Date');
    expect(date.props('type')).toBe('select');
    expect(date.props('options')).toEqual([
      {id: '2027-01-07', label: 'd:2027-01-07'},
      {id: '2027-01-12', label: 'd:2027-01-12'},
      {id: '2027-01-14', label: 'd:2027-01-14'},
    ]);
    expect(wrapper.text()).not.toContain('No expected office days');
  });

  test('says so when there is no expected day to apply for', async () => {
    const wrapper = await mountPage({dates: []});
    expect(wrapper.text()).toContain('No expected office days to apply for');
  });

  test('an Exempt employee sees the not available text, no form', async () => {
    const wrapper = await mountPage({exempt: true});
    expect(wrapper.text()).toContain(
      'Exceptions are not available to Exempt employees',
    );
    expect(wrapper.findAllComponents(FieldStub)).toHaveLength(0);
    expect(wrapper.find('form').exists()).toBe(false);
  });

  test('category offers the four categories', async () => {
    const wrapper = await mountPage();
    expect(field(wrapper, 'Category').props('options')).toEqual([
      {id: 'PERSONAL', label: 'Personal reason'},
      {id: 'ILLNESS', label: 'Illness'},
      {id: 'OFFICIAL', label: 'Official work'},
      {id: 'OTHER', label: 'Other reason'},
    ]);
  });

  test('reason is required, up to 1,000 characters', async () => {
    const wrapper = await mountPage();
    const reason = field(wrapper, 'Reason');
    expect(reason.props('type')).toBe('textarea');
    const check = (value: string) =>
      (reason.props('rules') as ((value: string) => boolean | string)[])
        .map((rule) => rule(value))
        .find((result) => result !== true) ?? true;
    expect(check('')).toBe('Required');
    expect(check('x'.repeat(1000))).toBe(true);
    expect(check('x'.repeat(1001))).toBe('Should not exceed 1000 characters');
  });

  test('creates the exception, then uploads the attachments one by one', async () => {
    let resolveFirst: (value: unknown) => void = () => undefined;
    mockCreate.mockImplementation((path: string) => {
      if (path === '/api/v2/wfo/my/exceptions') {
        return Promise.resolve({data: {data: {id: 41}}});
      }
      if (mockCreate.mock.calls.length === 2) {
        return new Promise((resolve) => {
          resolveFirst = resolve;
        });
      }
      return Promise.resolve({data: {data: {id: 2}}});
    });
    const wrapper = await mountPage();
    const listCalls = mockGetAll.mock.calls.length;
    await fill(wrapper, '2027-01-15');
    await addFile(wrapper, PDF);
    await addFile(wrapper, PNG);
    expect(wrapper.text()).toContain('note.pdf');
    expect(wrapper.text()).toContain('scan.png');

    // oxd-form calls onSave on submit-valid after its own validation; the stub does not validate
    // eslint-disable-next-line @typescript-eslint/no-explicit-any
    (wrapper.vm as any).onSave();
    await flushPromises();

    expect(mockCreate.mock.calls[0]).toEqual([
      '/api/v2/wfo/my/exceptions',
      {
        date: '2027-01-12',
        category: 'ILLNESS',
        reason: 'Doctor visit',
        makeupDate: '2027-01-15',
      },
    ]);
    // The second file waits for the first
    expect(mockCreate).toHaveBeenCalledTimes(2);
    expect(mockCreate.mock.calls[1]).toEqual([
      '/api/v2/wfo/my/exceptions/41/attachments',
      {attachment: PDF},
    ]);
    resolveFirst({data: {data: {id: 1}}});
    await flushPromises();
    expect(mockCreate).toHaveBeenCalledTimes(3);
    expect(mockCreate.mock.calls[2]).toEqual([
      '/api/v2/wfo/my/exceptions/41/attachments',
      {attachment: PNG},
    ]);
    expect(mockSaveSuccess).toHaveBeenCalled();
    // Stays on the page: the form is reset, the applied date is no longer offered, the list is read again
    expect(mockNavigate).not.toHaveBeenCalled();
    expect(field(wrapper, 'Date').props('modelValue')).toBeNull();
    expect(field(wrapper, 'Reason').props('modelValue')).toBe('');
    expect(
      (field(wrapper, 'Date').props('options') as {id: string}[]).map(
        (option) => option.id,
      ),
    ).toEqual(['2027-01-07', '2027-01-14']);
    expect(mockGetAll.mock.calls.length).toBe(listCalls + 2);
  });

  test('no make-up date is sent as null', async () => {
    mockCreate.mockResolvedValue({data: {data: {id: 41}}});
    const wrapper = await mountPage();
    await fill(wrapper, null);
    // eslint-disable-next-line @typescript-eslint/no-explicit-any
    (wrapper.vm as any).onSave();
    await flushPromises();
    expect(mockCreate).toHaveBeenCalledTimes(1);
    expect(mockCreate.mock.calls[0][1].makeupDate).toBeNull();
    expect(mockNavigate).not.toHaveBeenCalled();
  });

  test('a make-up date refused by the API shows its message next to the field', async () => {
    mockCreate.mockRejectedValue(
      invalid(
        'makeupDate',
        'The make-up date must be inside the make-up window (until 2027-01-24)',
      ),
    );
    const wrapper = await mountPage();
    await fill(wrapper, '2027-01-25');
    // eslint-disable-next-line @typescript-eslint/no-explicit-any
    (wrapper.vm as any).onSave();
    await flushPromises();

    const message = wrapper.find('[data-field="makeupDate"] .wfo-field-error');
    expect(message.text()).toBe(
      'The make-up date must be inside the make-up window (until 2027-01-24)',
    );
    expect(wrapper.findAll('.wfo-field-error')).toHaveLength(1);
    expect(mockNavigate).not.toHaveBeenCalled();

    // Changing the field clears its message
    field(wrapper, 'Make-up Date').vm.$emit('update:modelValue', '2027-01-22');
    await flushPromises();
    expect(wrapper.findAll('.wfo-field-error')).toHaveLength(0);
  });

  test('a date refused by the API shows its message next to the date', async () => {
    mockCreate.mockRejectedValue(
      invalid('date', 'There is already an active exception for this date'),
    );
    const wrapper = await mountPage();
    await fill(wrapper, null);
    // eslint-disable-next-line @typescript-eslint/no-explicit-any
    (wrapper.vm as any).onSave();
    await flushPromises();
    expect(wrapper.find('[data-field="date"] .wfo-field-error').text()).toBe(
      'There is already an active exception for this date',
    );
  });

  test('a failed upload keeps the exception; submitting again uploads the rest only', async () => {
    mockCreate.mockImplementation(
      (path: string, data: {attachment?: {name: string}}) => {
        if (path === '/api/v2/wfo/my/exceptions') {
          return Promise.resolve({data: {data: {id: 41}}});
        }
        if (
          data.attachment?.name === PNG.name &&
          mockCreate.mock.calls.length === 3
        ) {
          return Promise.reject(
            invalid(
              'attachment',
              'Only PDF, PNG and JPEG files can be attached',
            ),
          );
        }
        return Promise.resolve({data: {data: {id: 1}}});
      },
    );
    const wrapper = await mountPage();
    await fill(wrapper, null);
    await addFile(wrapper, PDF);
    await addFile(wrapper, PNG);
    // eslint-disable-next-line @typescript-eslint/no-explicit-any
    (wrapper.vm as any).onSave();
    await flushPromises();

    expect(mockNavigate).not.toHaveBeenCalled();
    expect(
      wrapper.find('[data-field="attachment"] .wfo-field-error').text(),
    ).toBe('Only PDF, PNG and JPEG files can be attached');
    expect(wrapper.text()).toContain(
      'The application is saved. Submit again to upload the remaining files.',
    );
    expect(wrapper.text()).not.toContain('note.pdf');
    expect(wrapper.text()).toContain('scan.png');

    // eslint-disable-next-line @typescript-eslint/no-explicit-any
    (wrapper.vm as any).onSave();
    await flushPromises();
    const paths = mockCreate.mock.calls.map((call) => call[0]);
    expect(paths).toEqual([
      '/api/v2/wfo/my/exceptions',
      '/api/v2/wfo/my/exceptions/41/attachments',
      '/api/v2/wfo/my/exceptions/41/attachments',
      '/api/v2/wfo/my/exceptions/41/attachments',
    ]);
    expect(mockNavigate).not.toHaveBeenCalled();
  });

  test('attachments: PDF, PNG or JPEG within the size limit, at most 5, removable', async () => {
    const wrapper = await mountPage();
    expect(wrapper.text()).toContain('Up to 5 files: PDF, PNG or JPEG');
    expect(wrapper.text()).toContain(
      'HR is told when you submit; upload attachments right away.',
    );

    await addFile(wrapper, {...PDF, name: 'run.html', type: 'text/html'});
    expect(
      wrapper.find('[data-field="attachment"] .wfo-field-error').text(),
    ).toBe('File type not allowed');
    await addFile(wrapper, {...PDF, size: 1048577});
    expect(
      wrapper.find('[data-field="attachment"] .wfo-field-error').text(),
    ).toBe('Attachment Size Exceeded');
    expect(wrapper.findAll('.wfo-file')).toHaveLength(0);

    for (let i = 1; i <= 5; i++) {
      await addFile(wrapper, {...PNG, name: `f${i}.png`});
    }
    expect(wrapper.findAll('.wfo-file')).toHaveLength(5);
    expect(
      wrapper.findAllComponents(FieldStub).map((f) => f.props('label')),
    ).not.toContain('Attachments');

    await wrapper.findAll('.wfo-file .remove')[0].trigger('click');
    expect(wrapper.findAll('.wfo-file').map((f) => f.text())).toEqual([
      'f2.png',
      'f3.png',
      'f4.png',
      'f5.png',
    ]);
  });

  const exceptionItem = (data: object) => ({
    id: 7,
    date: '2027-01-05',
    category: 'ILLNESS',
    reason: 'Fever',
    makeupDate: '2027-01-08',
    status: 'PENDING',
    decisionComment: null,
    cancelReason: null,
    decidedBy: null,
    ...data,
  });
  const listOf = (...items: object[]) => ({
    data: {data: items, meta: {total: items.length}},
  });

  test('?date= preselects the date', async () => {
    const wrapper = await mountPage({date: '2027-01-12'});
    expect(field(wrapper, 'Date').props('modelValue')).toEqual({
      id: '2027-01-12',
      label: 'd:2027-01-12',
    });
    // A date outside the expected days is ignored
    const other = await mountPage({date: '2030-01-01'});
    expect(field(other, 'Date').props('modelValue')).toBeNull();
  });

  test('?id= loads the exception for editing: the date is fixed, Save sends the update', async () => {
    mockGet.mockResolvedValue({data: {data: exceptionItem({})}});
    mockUpdate.mockResolvedValue({data: {data: exceptionItem({})}});
    const wrapper = await mountPage({id: 7});

    expect(mockGet).toHaveBeenCalledWith('/api/v2/wfo/my/exceptions', 7);
    expect(wrapper.text()).toContain('Edit exception');
    const date = field(wrapper, 'Date');
    expect(date.props('disabled')).toBe(true);
    expect(date.props('modelValue')).toEqual({
      id: '2027-01-05',
      label: 'd:2027-01-05',
    });
    expect(field(wrapper, 'Reason').props('modelValue')).toBe('Fever');
    expect(wrapper.find('button[type="submit"]').text()).toBe('Save');

    field(wrapper, 'Reason').vm.$emit('update:modelValue', 'Fever, rest');
    field(wrapper, 'Make-up Date').vm.$emit('update:modelValue', null);
    await flushPromises();
    // eslint-disable-next-line @typescript-eslint/no-explicit-any
    (wrapper.vm as any).onSave();
    await flushPromises();

    expect(mockUpdate).toHaveBeenCalledWith('/api/v2/wfo/my/exceptions', 7, {
      action: 'update',
      category: 'ILLNESS',
      reason: 'Fever, rest',
      makeupDate: null,
    });
    expect(mockCreate).not.toHaveBeenCalled();
    expect(mockUpdateSuccess).toHaveBeenCalled();
    expect(mockNavigate).not.toHaveBeenCalled();
    // Back to apply mode
    expect(wrapper.text()).toContain('Apply for Exception');
    expect(wrapper.find('button[type="submit"]').text()).toBe('Submit');
  });

  test('lists my exceptions; the chips change the status query', async () => {
    mockGetAll.mockResolvedValue(
      listOf(
        exceptionItem({}),
        exceptionItem({id: 8, date: '2027-01-04', status: 'REJECTED'}),
      ),
    );
    const wrapper = await mountPage();

    const listCall = mockGetAll.mock.calls.find((call) => call[1].limit === 10);
    expect(listCall?.[0]).toBe('/api/v2/wfo/my/exceptions');
    expect(listCall?.[1].status).toBeUndefined();
    const rows = wrapper.findAll('.wfo-my-exception');
    expect(rows).toHaveLength(2);
    expect(rows[0].text()).toContain('d:2027-01-05');
    expect(rows[0].text()).toContain('Illness');
    expect(rows[0].text()).toContain('Exception pending');
    expect(rows[0].find('.wfo-edit').exists()).toBe(true);
    expect(rows[0].find('.wfo-cancel').exists()).toBe(true);
    expect(rows[0].find('.wfo-view').exists()).toBe(true);
    expect(rows[1].find('.wfo-view').exists()).toBe(true);
    expect(rows[1].find('.wfo-edit').exists()).toBe(false);

    await wrapper.find('[data-chip="PENDING"]').trigger('click');
    await flushPromises();
    expect(mockGetAll).toHaveBeenLastCalledWith(
      '/api/v2/wfo/my/exceptions',
      expect.objectContaining({status: 'PENDING'}),
    );
    await wrapper.find('[data-chip="DECIDED"]').trigger('click');
    await flushPromises();
    expect(mockGetAll).toHaveBeenLastCalledWith(
      '/api/v2/wfo/my/exceptions',
      expect.objectContaining({status: 'DECIDED'}),
    );
    await wrapper.find('[data-chip="ALL"]').trigger('click');
    await flushPromises();
    expect(mockGetAll.mock.calls.pop()?.[1].status).toBeUndefined();
  });

  test('Cancel puts the cancelled status and reloads the list', async () => {
    mockGetAll.mockResolvedValue(listOf(exceptionItem({})));
    mockUpdate.mockResolvedValue({data: {data: exceptionItem({})}});
    const wrapper = await mountPage();
    const calls = mockGetAll.mock.calls.length;

    // Declined: nothing is sent
    mockConfirm.mockResolvedValueOnce('cancel');
    await wrapper.find('.wfo-cancel').trigger('click');
    await flushPromises();
    expect(mockConfirm).toHaveBeenCalledWith('Cancel it?');
    expect(mockUpdate).not.toHaveBeenCalled();

    await wrapper.find('.wfo-cancel').trigger('click');
    await flushPromises();

    expect(mockUpdate).toHaveBeenCalledWith('/api/v2/wfo/my/exceptions', 7, {
      status: 'CANCELLED',
    });
    expect(mockUpdateSuccess).toHaveBeenCalled();
    // The list and the pending count are read again
    expect(mockGetAll.mock.calls.length).toBe(calls + 2);
  });

  test('Cancel offers the cancelled date again', async () => {
    mockGetAll.mockResolvedValue(
      listOf(exceptionItem({id: 7, date: '2027-01-08'})),
    );
    mockUpdate.mockResolvedValue({data: {data: exceptionItem({})}});
    const wrapper = await mountPage();
    await wrapper.find('.wfo-cancel').trigger('click');
    await flushPromises();
    expect(
      (field(wrapper, 'Date').props('options') as {id: string}[]).map(
        (option) => option.id,
      ),
    ).toEqual(['2027-01-07', '2027-01-08', '2027-01-12', '2027-01-14']);
  });

  test('an exception raised by HR has no Edit link', async () => {
    mockGetAll.mockResolvedValue(
      listOf(exceptionItem({raisedByHr: true}), exceptionItem({id: 8})),
    );
    const wrapper = await mountPage();
    const rows = wrapper.findAll('.wfo-my-exception');
    expect(rows[0].find('.wfo-edit').exists()).toBe(false);
    expect(rows[0].find('.wfo-cancel').exists()).toBe(true);
    expect(rows[1].find('.wfo-edit').exists()).toBe(true);
  });

  test('Edit in the list loads that exception into the form', async () => {
    mockGetAll.mockResolvedValue(listOf(exceptionItem({})));
    mockGet.mockResolvedValue({data: {data: exceptionItem({})}});
    const wrapper = await mountPage();
    await wrapper.find('.wfo-edit').trigger('click');
    await flushPromises();
    expect(mockGet).toHaveBeenCalledWith('/api/v2/wfo/my/exceptions', 7);
    expect(wrapper.text()).toContain('Edit exception');
    expect(field(wrapper, 'Date').props('disabled')).toBe(true);
  });

  test('View opens a read only dialog with the attachments and history', async () => {
    mockGetAll.mockImplementation((path: string) => {
      if (path === '/api/v2/wfo/my/exceptions') {
        return Promise.resolve(
          listOf(
            exceptionItem({
              id: 8,
              status: 'REJECTED',
              decisionComment: 'Not enough notice',
            }),
          ),
        );
      }
      if (path === '/api/v2/wfo/history') {
        return Promise.resolve({
          data: {
            data: [
              {
                id: 1,
                createdAt: '2027-01-06T04:30:00Z',
                user: {name: 'Hr Person'},
                newValue: {status: 'REJECTED'},
              },
            ],
          },
        });
      }
      return Promise.resolve({
        data: {data: [{id: 3, fileName: 'note.pdf'}]},
      });
    });
    const wrapper = await mountPage();
    expect(wrapper.find('.dialog').exists()).toBe(false);

    await wrapper.find('.wfo-view').trigger('click');
    await flushPromises();

    const dialog = wrapper.find('.dialog');
    expect(dialog.text()).toContain('Exception Details');
    expect(dialog.text()).toContain('Not enough notice');
    expect(dialog.text()).toContain('note.pdf');
    expect(dialog.text()).toContain('History');
    expect(dialog.text()).toContain('Hr Person');
    expect(dialog.find('form').exists()).toBe(false);
    expect(mockGetAll).toHaveBeenCalledWith(
      '/api/v2/wfo/history',
      expect.objectContaining({entity: 'exception', entityId: 8}),
    );
  });

  test('the Pending chip shows how many are pending', async () => {
    mockGetAll.mockResolvedValue({
      data: {data: [exceptionItem({})], meta: {total: 3}},
    });
    const wrapper = await mountPage();
    expect(wrapper.find('[data-chip="PENDING"]').text()).toBe(
      'Pending only · 3',
    );
    expect(mockGetAll).toHaveBeenCalledWith('/api/v2/wfo/my/exceptions', {
      status: 'PENDING',
      limit: 1,
    });
  });

  test('Edit with unsaved changes asks before discarding them', async () => {
    mockGetAll.mockResolvedValue(listOf(exceptionItem({})));
    mockGet.mockResolvedValue({data: {data: exceptionItem({})}});
    const wrapper = await mountPage();
    field(wrapper, 'Reason').vm.$emit('update:modelValue', 'typed');
    await flushPromises();

    mockConfirm.mockResolvedValueOnce('cancel');
    await wrapper.find('.wfo-edit').trigger('click');
    await flushPromises();
    expect(mockConfirm).toHaveBeenCalledWith('Discard changes?');
    expect(mockGet).not.toHaveBeenCalled();
    expect(field(wrapper, 'Reason').props('modelValue')).toBe('typed');

    await wrapper.find('.wfo-edit').trigger('click');
    await flushPromises();
    expect(mockGet).toHaveBeenCalled();
    expect(field(wrapper, 'Reason').props('modelValue')).toBe('Fever');
  });

  test('editing lists the uploaded attachments and can delete one', async () => {
    mockGet.mockResolvedValue({data: {data: exceptionItem({})}});
    mockGetAll.mockImplementation((path: string) =>
      path.endsWith('/attachments')
        ? Promise.resolve({data: {data: [{id: 3, fileName: 'note.pdf'}]}})
        : Promise.resolve({data: {data: [], meta: {total: 0}}}),
    );
    mockDeleteAll.mockResolvedValue({});
    const wrapper = await mountPage({id: 7});
    expect(wrapper.find('.wfo-uploaded').text()).toContain('note.pdf');

    await wrapper.find('.wfo-delete-uploaded').trigger('click');
    await flushPromises();
    expect(mockDeleteAll).toHaveBeenCalledWith(
      '/api/v2/wfo/my/exceptions/7/attachments',
      {ids: [3]},
    );
    expect(mockDeleteSuccess).toHaveBeenCalled();
  });

  test('cancelling the last row of a later page goes back a page', async () => {
    mockGetAll.mockResolvedValue({
      data: {data: [exceptionItem({})], meta: {total: 11}},
    });
    mockUpdate.mockResolvedValue({data: {data: exceptionItem({})}});
    const wrapper = await mountPage();
    // eslint-disable-next-line @typescript-eslint/no-explicit-any
    (wrapper.vm as any).currentPage = 2;
    await flushPromises();
    mockGetAll.mockClear();

    await wrapper.find('.wfo-cancel').trigger('click');
    await flushPromises();
    // eslint-disable-next-line @typescript-eslint/no-explicit-any
    expect((wrapper.vm as any).currentPage).toBe(1);
    expect(mockGetAll.mock.calls.some((call) => call[1].offset === 0)).toBe(
      true,
    );
  });
});
