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
const mockNavigate = jest.fn();
const mockSaveSuccess = jest.fn();

// The date composable needs the layout's date format and the oxd library
jest.mock('@/orangehrmWfoPlugin/util/useWfoDate', () => ({
  __esModule: true,
  default: () => ({formatApiDate: (date: string) => `d:${date}`}),
}));
jest.mock('@/core/util/composable/useDateFormat', () => ({
  __esModule: true,
  default: () => ({userDateFormat: 'yyyy-mm-dd'}),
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
  },
}));

// The wfo lang strings the page uses (installer/Migration/Fork/Wfo/lang-string/wfo.yaml)
const mockLangStrings: {[key: string]: string} = {
  'wfo.apply_for_exception': 'Apply for Exception',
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
      mocks: {$t: mockT, $toast: {saveSuccess: mockSaveSuccess}},
      stubs: {
        'oxd-text': {
          props: ['tag'],
          template: '<component :is="tag || \'div\'"><slot /></component>',
        },
        'oxd-divider': true,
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
        'required-text': true,
        'submit-button': true,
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
    expect(mockNavigate).toHaveBeenCalledWith('/wfo/viewMyWfo');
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
    expect(mockNavigate).toHaveBeenCalledWith('/wfo/viewMyWfo');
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
    expect(mockNavigate).toHaveBeenCalledWith('/wfo/viewMyWfo');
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
});
