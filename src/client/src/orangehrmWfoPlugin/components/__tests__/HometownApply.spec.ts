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
import {$t} from '@/orangehrmWfoPlugin/util/__tests__/helpers/wfoLang';
import HometownApply from '../HometownApply.vue';

const mockGetAll = jest.fn();
const mockCreate = jest.fn();
const mockGet = jest.fn();
const mockUpdate = jest.fn();

jest.mock('@/orangehrmWfoPlugin/util/useWfoDate', () => ({
  __esModule: true,
  default: () => ({
    formatApiDate: (date: string) => (date ? `d:${date}` : ''),
    formatApiDateTime: (value: string) => `dt:${value}`,
  }),
}));
jest.mock('@/core/util/composable/useDateFormat', () => ({
  __esModule: true,
  default: () => ({userDateFormat: 'yyyy-MM-dd'}),
}));
jest.mock('@ohrm/oxd', () => ({}));
jest.mock('@/core/plugins/i18n/translate', () => ({
  translate: () => (key: string) => key,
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
    getAll(params: object) {
      return mockGetAll(this.path, params);
    }
    create(data: object) {
      return mockCreate(this.path, data);
    }
    get(id: number) {
      return mockGet(this.path, id);
    }
    update(id: number, data: object) {
      return mockUpdate(this.path, id, data);
    }
  },
}));

const FieldStub = {
  name: 'FieldStub',
  props: ['label', 'type', 'modelValue', 'rules'],
  emits: ['update:modelValue'],
  template: '<div class="field" :data-label="label"><slot /></div>',
};
const ButtonStub = {
  props: ['label', 'type'],
  emits: ['click'],
  template: '<button @click="$emit(\'click\')">{{ label }}</button>',
};
const slot = {template: '<div><slot /></div>'};

const mountForm = async (request: object | null = null) => {
  const wrapper = mount(HometownApply, {
    props: {maxFileSize: 1048576, request},
    global: {
      mocks: {$t, $toast: {saveSuccess: jest.fn()}},
      stubs: {
        'oxd-text': {
          props: ['tag'],
          template: '<component :is="tag || \'div\'"><slot /></component>',
        },
        'oxd-divider': true,
        'oxd-form': {
          template:
            '<form @submit.prevent="$emit(\'submitValid\')"><slot /></form>',
          emits: ['submitValid'],
        },
        'oxd-form-row': slot,
        'oxd-form-actions': slot,
        'oxd-grid': slot,
        'oxd-grid-item': slot,
        'oxd-input-field': FieldStub,
        'date-input': FieldStub,
        'oxd-button': ButtonStub,
        'oxd-icon-button': true,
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

const previewCalls = () =>
  mockGetAll.mock.calls.filter(
    ([path]) => path === '/api/v2/wfo/my/hometown-preview',
  );

// eslint-disable-next-line @typescript-eslint/no-explicit-any
const setRange = async (wrapper: VueWrapper<any>, from: string, to: string) => {
  field(wrapper, 'From').vm.$emit('update:modelValue', from);
  field(wrapper, 'To').vm.$emit('update:modelValue', to);
  await flushPromises();
};

describe('orangehrmWfoPlugin/components/HometownApply.vue', () => {
  beforeEach(() => {
    Object.assign(window, {appGlobal: {baseUrl: '', publicPath: ''}});
    mockGetAll.mockReset();
    mockCreate.mockReset();
    mockGet.mockReset();
    mockUpdate.mockReset();
    mockGet.mockResolvedValue({data: {data: {notes: []}}});
    mockUpdate.mockResolvedValue({data: {data: {id: 7}}});
    mockGetAll.mockResolvedValue({
      data: {
        data: {
          exceptions: ['2027-02-04', '2027-02-11'],
          makeups: [],
          warn: false,
          workDays: 20,
        },
      },
    });
    mockCreate.mockResolvedValue({data: {data: {id: 5}}});
  });

  test('no preview before both dates are set', async () => {
    const wrapper = await mountForm();
    field(wrapper, 'From').vm.$emit('update:modelValue', '2027-02-01');
    await flushPromises();
    expect(previewCalls()).toHaveLength(0);
    expect(wrapper.find('.wfo-hometown-warning').exists()).toBe(false);
  });

  test('warns about the exceptions in the range that approval would cancel', async () => {
    const wrapper = await mountForm();
    await setRange(wrapper, '2027-02-01', '2027-03-15');
    expect(previewCalls()[0][1]).toEqual({
      fromDate: '2027-02-01',
      toDate: '2027-03-15',
    });
    expect(wrapper.find('.wfo-hometown-warning').text()).toBe(
      'You have exceptions in this period (d:2027-02-04, d:2027-02-11). They will be cancelled if HR approves.',
    );
  });

  test('no warning without exceptions in the range', async () => {
    mockGetAll.mockResolvedValue({
      data: {data: {exceptions: [], makeups: [], warn: false, workDays: 5}},
    });
    const wrapper = await mountForm();
    await setRange(wrapper, '2027-02-01', '2027-02-05');
    expect(wrapper.find('.wfo-hometown-warning').exists()).toBe(false);
  });

  test('to before from: no preview', async () => {
    const wrapper = await mountForm();
    await setRange(wrapper, '2027-02-05', '2027-02-01');
    expect(previewCalls()).toHaveLength(0);
  });

  test('submits the request', async () => {
    const wrapper = await mountForm();
    await setRange(wrapper, '2027-02-01', '2027-03-15');
    field(wrapper, 'Home Town').vm.$emit('update:modelValue', 'Nagpur');
    field(wrapper, 'Reason').vm.$emit('update:modelValue', 'Surgery');
    await flushPromises();
    await wrapper.find('form').trigger('submit');
    await flushPromises();
    expect(mockCreate).toHaveBeenCalledWith(
      '/api/v2/wfo/my/hometown-requests',
      {
        fromDate: '2027-02-01',
        toDate: '2027-03-15',
        homeTown: 'Nagpur',
        reason: 'Surgery',
      },
    );
    expect(wrapper.emitted('saved')).toBeTruthy();
  });

  test('closing after the request was created but an upload failed reloads the list', async () => {
    mockCreate.mockImplementation((path: string) =>
      path === '/api/v2/wfo/my/hometown-requests'
        ? Promise.resolve({data: {data: {id: 5}}})
        : Promise.reject(new Error('upload failed')),
    );
    const wrapper = await mountForm();
    await setRange(wrapper, '2027-02-01', '2027-03-15');
    field(wrapper, 'Home Town').vm.$emit('update:modelValue', 'Nagpur');
    field(wrapper, 'Reason').vm.$emit('update:modelValue', 'Surgery');
    wrapper.vm.files.push({name: 'a.pdf'});
    await flushPromises();
    await wrapper.find('form').trigger('submit');
    await flushPromises();
    expect(wrapper.emitted('saved')).toBeFalsy();

    await wrapper.findAll('button')[0].trigger('click');
    expect(wrapper.emitted('saved')).toBeTruthy();
    expect(wrapper.emitted('close')).toBeFalsy();
  });

  test('closing before anything was saved just closes', async () => {
    const wrapper = await mountForm();
    await wrapper.findAll('button')[0].trigger('click');
    expect(wrapper.emitted('close')).toBeTruthy();
    expect(wrapper.emitted('saved')).toBeFalsy();
  });

  describe('resubmitting a sent-back request', () => {
    const sentBack = {
      id: 7,
      fromDate: '2027-02-01',
      toDate: '2027-03-15',
      homeTown: 'Nagpur',
      reason: 'Surgery',
      status: 'INFO_REQUESTED',
    };

    test('is prefilled, shows the thread and has no reply yet', async () => {
      mockGet.mockResolvedValue({
        data: {
          data: {
            notes: [
              {
                id: 1,
                kind: 'HR_NOTE',
                note: 'Add the report',
                createdAt: '2027-01-21T04:30:00Z',
                author: {
                  empNumber: 6,
                  firstName: 'Test',
                  lastName: 'Applicant',
                },
              },
            ],
          },
        },
      });
      const wrapper = await mountForm(sentBack);
      expect(mockGet).toHaveBeenCalledWith(
        '/api/v2/wfo/my/hometown-requests',
        7,
      );
      expect(field(wrapper, 'Home Town').props('modelValue')).toBe('Nagpur');
      expect(field(wrapper, 'From').props('modelValue')).toBe('2027-02-01');
      expect(field(wrapper, 'Reply').props('modelValue')).toBe('');
      expect(wrapper.find('.wfo-hometown-thread').text()).toContain(
        'Add the report',
      );
      expect(wrapper.find('.wfo-hometown-submit').text()).toBe('Resubmit');
    });

    test('puts RESUBMIT with the new values and the reply, never creating', async () => {
      const wrapper = await mountForm(sentBack);
      await setRange(wrapper, '2027-02-01', '2027-03-01');
      field(wrapper, 'Reply').vm.$emit(
        'update:modelValue',
        ' Report attached ',
      );
      await flushPromises();
      await wrapper.find('form').trigger('submit');
      await flushPromises();
      expect(mockUpdate).toHaveBeenCalledWith(
        '/api/v2/wfo/my/hometown-requests',
        7,
        {
          action: 'RESUBMIT',
          fromDate: '2027-02-01',
          toDate: '2027-03-01',
          homeTown: 'Nagpur',
          reason: 'Surgery',
          reply: 'Report attached',
        },
      );
      expect(mockCreate).not.toHaveBeenCalled();
      expect(wrapper.emitted('saved')).toBeTruthy();
    });

    test('the reply is a required field of the form', async () => {
      const wrapper = await mountForm(sentBack);
      const reply = field(wrapper, 'Reply');
      expect(reply.attributes('required')).toBeDefined();
      const rules = reply.props('rules') as ((value: string) => unknown)[];
      expect(rules.some((rule) => rule('') !== true)).toBe(true);
      expect(rules.every((rule) => rule('ok') === true)).toBe(true);
      expect(rules.some((rule) => rule('x'.repeat(1001)) !== true)).toBe(true);
    });

    test('a new application has no reply field', async () => {
      const wrapper = await mountForm();
      expect(() => field(wrapper, 'Reply')).toThrow();
    });
  });
});
