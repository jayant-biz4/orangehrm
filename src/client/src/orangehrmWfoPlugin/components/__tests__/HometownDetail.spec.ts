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
import HometownDetail from '../HometownDetail.vue';

const mockGetAll = jest.fn();
const mockGet = jest.fn();
const mockUpdate = jest.fn();
const mockCreate = jest.fn();
const mockDeleteAll = jest.fn();
const mockConfirm = jest.fn();
const mockDeleteConfirm = jest.fn();

jest.mock('@ohrm/oxd', () => ({
  OxdDialog: {template: '<div class="dialog"><slot /></div>'},
}));
jest.mock('@/orangehrmWfoPlugin/util/useWfoDate', () => ({
  __esModule: true,
  default: () => ({
    formatApiDate: (date: string) => (date ? `d:${date}` : ''),
    formatApiDateTime: (value: string) => `dt:${value}`,
  }),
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
    get(id: number) {
      return mockGet(this.path, id);
    }
    update(id: number, data: object) {
      return mockUpdate(this.path, id, data);
    }
    create(data: object) {
      return mockCreate(this.path, data);
    }
    deleteAll(data: object) {
      return mockDeleteAll(this.path, data);
    }
  },
}));

const request = (data: object = {}) => ({
  id: 1,
  employee: {empNumber: 3, firstName: 'Rahul', lastName: 'Deshmukh'},
  requestedFrom: '2027-02-01',
  requestedTo: '2027-03-15',
  fromDate: '2027-02-01',
  toDate: '2027-03-15',
  workDays: 31,
  homeTown: 'Nagpur',
  reason: 'Surgery',
  status: 'PENDING',
  source: 'EMPLOYEE',
  consulted: [{empNumber: 9, firstName: 'Yogesh', lastName: 'Mane'}],
  decisionComment: null,
  decidedBy: null,
  decidedAt: null,
  createdAt: '2027-01-20T04:30:00Z',
  attachmentCount: 1,
  ...data,
});

const FieldStub = {
  name: 'FieldStub',
  props: ['label', 'type', 'modelValue', 'multiple'],
  emits: ['update:modelValue'],
  template: '<div class="field" :data-label="label"><slot /></div>',
};
const ButtonStub = {
  props: ['label'],
  emits: ['click'],
  template: '<button @click="$emit(\'click\')">{{ label }}</button>',
};
const slot = {template: '<div><slot /></div>'};

const mountDetail = async (props: object) => {
  const wrapper = mount(HometownDetail, {
    props: {
      request: request(),
      isHr: false,
      isViewer: false,
      authEmpNumber: 6,
      ...props,
    },
    global: {
      mocks: {
        $t,
        $toast: {
          updateSuccess: jest.fn(),
          saveSuccess: jest.fn(),
          deleteSuccess: jest.fn(),
        },
      },
      stubs: {
        'confirmation-dialog': {
          template: '<div />',
          methods: {showDialog: () => mockConfirm()},
        },
        'delete-confirmation': {
          template: '<div />',
          methods: {showDialog: () => mockDeleteConfirm()},
        },
        'hometown-files': {
          props: ['modelValue'],
          emits: ['update:modelValue'],
          template: '<div class="files-stub" />',
        },
        'oxd-icon-button': {
          emits: ['click'],
          template: '<button class="icon" @click="$emit(\'click\')" />',
        },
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
        'wfo-employee-autocomplete': FieldStub,
        'oxd-button': ButtonStub,
        'wfo-history-panel': true,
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
    ([path]) => path === '/api/v2/wfo/hometown-preview',
  );

const DECISION = ['.wfo-hometown-approve', '.wfo-hometown-reject'];

describe('orangehrmWfoPlugin/components/HometownDetail.vue', () => {
  beforeEach(() => {
    Object.assign(window, {appGlobal: {baseUrl: '', publicPath: ''}});
    mockGetAll.mockReset();
    mockGet.mockReset();
    mockGet.mockResolvedValue({data: {data: {notes: []}}});
    mockUpdate.mockReset();
    mockCreate.mockReset();
    mockDeleteAll.mockReset();
    mockConfirm.mockReset();
    mockDeleteConfirm.mockReset();
    mockConfirm.mockResolvedValue('ok');
    mockDeleteConfirm.mockResolvedValue('ok');
    mockCreate.mockResolvedValue({data: {data: {}}});
    mockDeleteAll.mockResolvedValue({data: {data: []}});
    mockUpdate.mockResolvedValue({data: {data: {}}});
    mockGetAll.mockImplementation((path: string) => {
      if (path === '/api/v2/wfo/hometown-preview') {
        return Promise.resolve({
          data: {
            data: {
              exceptions: ['2027-02-04', '2027-02-11'],
              makeups: ['2027-02-18'],
              warn: true,
              workDays: 31,
            },
          },
        });
      }
      if (
        path === '/api/v2/wfo/hometown-requests/1/attachments' ||
        path === '/api/v2/wfo/my/hometown-requests/1/attachments'
      ) {
        return Promise.resolve({data: {data: [{id: 7, fileName: 'a.pdf'}]}});
      }
      return Promise.resolve({data: {data: []}});
    });
  });

  test('shows the details and the consulted managers', async () => {
    const wrapper = await mountDetail({isViewer: true});
    const text = wrapper.text();
    [
      'Rahul Deshmukh',
      'Nagpur',
      'Surgery',
      'd:2027-02-01',
      'Yogesh Mane',
    ].forEach((item) => expect(text).toContain(item));
    expect(text).toContain('Request pending');
  });

  test('HR on a pending request sees the warning and what approving does', async () => {
    const wrapper = await mountDetail({isHr: true});
    expect(previewCalls()[0][1]).toEqual({
      empNumber: 3,
      fromDate: '2027-02-01',
      toDate: '2027-03-15',
      excludeId: 1,
    });
    const warning = wrapper.find('.wfo-hometown-warning').text();
    expect(warning).toContain('Longer than the home-town warning length.');
    expect(warning).toContain(
      'Approving cancels the exceptions on d:2027-02-04, d:2027-02-11.',
    );
    expect(warning).toContain(
      'Approving releases the make-up dates d:2027-02-18.',
    );
  });

  test('a shortened range is previewed again', async () => {
    const wrapper = await mountDetail({isHr: true});
    field(wrapper, 'Approve To').vm.$emit('update:modelValue', '2027-02-28');
    await flushPromises();
    expect(previewCalls().pop()?.[1]).toEqual(
      expect.objectContaining({fromDate: '2027-02-01', toDate: '2027-02-28'}),
    );
  });

  test('no warning when the preview finds nothing', async () => {
    mockGetAll.mockImplementation((path: string) =>
      Promise.resolve({
        data: {
          data:
            path === '/api/v2/wfo/hometown-preview'
              ? {exceptions: [], makeups: [], warn: false, workDays: 5}
              : [],
        },
      }),
    );
    const wrapper = await mountDetail({isHr: true});
    expect(wrapper.find('.wfo-hometown-warning').exists()).toBe(false);
  });

  test('reject requires a comment', async () => {
    const wrapper = await mountDetail({isHr: true});
    await wrapper.find('.wfo-hometown-reject').trigger('click');
    await flushPromises();
    expect(mockUpdate).not.toHaveBeenCalled();
    expect(wrapper.find('.wfo-field-error').text()).toBe('Required');

    field(wrapper, 'Comment').vm.$emit('update:modelValue', 'Too long');
    await flushPromises();
    await wrapper.find('.wfo-hometown-reject').trigger('click');
    await flushPromises();
    expect(mockUpdate).toHaveBeenCalledWith(
      '/api/v2/wfo/hometown-requests',
      1,
      {
        action: 'REJECT',
        comment: 'Too long',
        consulted: [9],
        managerComments: '',
      },
    );
    expect(wrapper.emitted('saved')).toBeTruthy();
  });

  test('approve sends the range, consulted and comment', async () => {
    const wrapper = await mountDetail({
      isHr: true,
      request: request({consulted: []}),
    });
    field(wrapper, 'Approve To').vm.$emit('update:modelValue', '2027-02-28');
    field(wrapper, 'PM and/or DM consulted').vm.$emit('update:modelValue', [
      {id: 9, label: 'Yogesh Mane'},
    ]);
    await flushPromises();
    await wrapper.find('.wfo-hometown-approve').trigger('click');
    await flushPromises();
    expect(mockUpdate).toHaveBeenCalledWith(
      '/api/v2/wfo/hometown-requests',
      1,
      {
        action: 'APPROVE',
        fromDate: '2027-02-01',
        toDate: '2027-02-28',
        consulted: [9],
        managerComments: '',
        comment: null,
      },
    );
  });

  test('approve sends the PM and/or DM comments', async () => {
    const wrapper = await mountDetail({isHr: true});
    field(wrapper, 'Comments from PM and/or DM').vm.$emit(
      'update:modelValue',
      ' Fine by both ',
    );
    await flushPromises();
    await wrapper.find('.wfo-hometown-approve').trigger('click');
    await flushPromises();
    expect(mockUpdate).toHaveBeenCalledWith(
      '/api/v2/wfo/hometown-requests',
      1,
      expect.objectContaining({
        action: 'APPROVE',
        managerComments: 'Fine by both',
      }),
    );
  });

  test('approving with the PM/DM comments emptied sends an empty string, which clears them', async () => {
    const wrapper = await mountDetail({
      isHr: true,
      request: request({managerComments: 'Old text'}),
    });
    field(wrapper, 'Comments from PM and/or DM').vm.$emit(
      'update:modelValue',
      '  ',
    );
    await flushPromises();
    await wrapper.find('.wfo-hometown-approve').trigger('click');
    await flushPromises();
    expect(mockUpdate).toHaveBeenCalledWith(
      '/api/v2/wfo/hometown-requests',
      1,
      expect.objectContaining({action: 'APPROVE', managerComments: ''}),
    );
  });

  test('the PM/DM comments are limited to 2000 characters', async () => {
    const wrapper = await mountDetail({isHr: true});
    field(wrapper, 'Comments from PM and/or DM').vm.$emit(
      'update:modelValue',
      'x'.repeat(2001),
    );
    await flushPromises();
    await wrapper.find('.wfo-hometown-approve').trigger('click');
    await flushPromises();
    expect(mockUpdate).not.toHaveBeenCalled();
    expect(wrapper.find('.wfo-field-error').text()).toBe(
      'Should not exceed 2000 characters',
    );
  });

  test('on a pending request HR is told the comment goes to the employee on send back', async () => {
    const wrapper = await mountDetail({isHr: true});
    expect(wrapper.find('.wfo-send-back-hint').text()).toBe(
      'The comment is sent to the employee if you choose Send Back.',
    );
    const sentBack = await mountDetail({
      isHr: true,
      request: request({status: 'INFO_REQUESTED'}),
    });
    expect(sentBack.find('.wfo-send-back-hint').exists()).toBe(false);
  });

  test('send back requires a note, then sends it with consulted and the PM/DM comments', async () => {
    const wrapper = await mountDetail({isHr: true});
    await wrapper.find('.wfo-hometown-send-back').trigger('click');
    await flushPromises();
    expect(mockUpdate).not.toHaveBeenCalled();
    expect(wrapper.find('.wfo-field-error').text()).toBe('Required');

    field(wrapper, 'Comment').vm.$emit('update:modelValue', 'Add the report');
    field(wrapper, 'Comments from PM and/or DM').vm.$emit(
      'update:modelValue',
      'DM agrees',
    );
    await flushPromises();
    await wrapper.find('.wfo-hometown-send-back').trigger('click');
    await flushPromises();
    expect(mockUpdate).toHaveBeenCalledWith(
      '/api/v2/wfo/hometown-requests',
      1,
      {
        action: 'SEND_BACK',
        note: 'Add the report',
        consulted: [9],
        managerComments: 'DM agrees',
      },
    );
    expect(wrapper.emitted('saved')).toBeTruthy();
  });

  test('a sent-back request: HR can reject or cancel, not approve or send back again', async () => {
    const wrapper = await mountDetail({
      isHr: true,
      request: request({status: 'INFO_REQUESTED'}),
    });
    expect(wrapper.text()).toContain('Needs information');
    ['.wfo-hometown-approve', '.wfo-hometown-send-back'].forEach((selector) =>
      expect(wrapper.find(selector).exists()).toBe(false),
    );
    expect(previewCalls()).toHaveLength(0);
    field(wrapper, 'Comment').vm.$emit('update:modelValue', 'Not needed');
    await flushPromises();
    await wrapper.find('.wfo-hometown-reject').trigger('click');
    await flushPromises();
    expect(mockUpdate).toHaveBeenCalledWith(
      '/api/v2/wfo/hometown-requests',
      1,
      expect.objectContaining({action: 'REJECT', comment: 'Not needed'}),
    );
    await wrapper.find('.wfo-hometown-cancel').trigger('click');
    await flushPromises();
    expect(mockUpdate).toHaveBeenLastCalledWith(
      '/api/v2/wfo/hometown-requests',
      1,
      {action: 'CANCEL', reason: 'Not needed'},
    );
  });

  test('the notes thread comes from the single request, for every viewer', async () => {
    mockGet.mockResolvedValue({
      data: {
        data: {
          notes: [
            {
              id: 1,
              kind: 'HR_NOTE',
              note: 'Add the report',
              createdAt: '2027-01-21T04:30:00Z',
              author: {empNumber: 6, firstName: 'Test', lastName: 'Applicant'},
            },
            {
              id: 2,
              kind: 'REPLY',
              note: 'Attached now',
              createdAt: '2027-01-22T04:30:00Z',
              author: null,
            },
          ],
        },
      },
    });
    const wrapper = await mountDetail({mine: true});
    expect(mockGet).toHaveBeenCalledWith('/api/v2/wfo/my/hometown-requests', 1);
    const text = wrapper.find('.wfo-hometown-thread').text();
    // each note is formatted from its UTC createdAt (see useWfoDate.spec.ts)
    expect(text).toContain('dt:2027-01-21T04:30:00Z');
    [
      'HR Note',
      'Test Applicant',
      'Add the report',
      'Reply',
      'Attached now',
    ].forEach((item) => expect(text).toContain(item));
    const hr = await mountDetail({isViewer: true});
    expect(mockGet).toHaveBeenLastCalledWith(
      '/api/v2/wfo/hometown-requests',
      1,
    );
    expect(hr.find('.wfo-hometown-thread').exists()).toBe(true);
  });

  test('the PM/DM comments are read-only when HR cannot decide', async () => {
    const wrapper = await mountDetail({
      isViewer: true,
      request: request({managerComments: 'DM agrees'}),
    });
    expect(wrapper.text()).toContain('DM agrees');
    expect(wrapper.find('.wfo-hometown-approve').exists()).toBe(false);
  });

  test.each([
    ['a viewer', {isViewer: true}],
    ['a supervisor', {}],
    ['HR on their own request', {isHr: true, authEmpNumber: 3}],
  ])('%s gets no decision controls and no preview', async (_, props) => {
    const wrapper = await mountDetail(props);
    DECISION.forEach((selector) =>
      expect(wrapper.find(selector).exists()).toBe(false),
    );
    expect(wrapper.find('.wfo-hometown-end').exists()).toBe(false);
    expect(previewCalls()).toHaveLength(0);
  });

  test('HR on an approved request can end it early or cancel it', async () => {
    const wrapper = await mountDetail({
      isHr: true,
      request: request({status: 'APPROVED'}),
    });
    DECISION.forEach((selector) =>
      expect(wrapper.find(selector).exists()).toBe(false),
    );
    field(wrapper, 'New End Date').vm.$emit('update:modelValue', '2027-02-20');
    await flushPromises();
    await wrapper.find('.wfo-hometown-end').trigger('click');
    await flushPromises();
    expect(mockUpdate).toHaveBeenCalledWith(
      '/api/v2/wfo/hometown-requests',
      1,
      {
        action: 'END',
        toDate: '2027-02-20',
        comment: null,
      },
    );
    await wrapper.find('.wfo-hometown-cancel').trigger('click');
    await flushPromises();
    expect(mockUpdate).toHaveBeenLastCalledWith(
      '/api/v2/wfo/hometown-requests',
      1,
      {action: 'CANCEL', reason: null},
    );
  });

  test('HR Cancel asks first and does nothing when declined', async () => {
    const wrapper = await mountDetail({
      isHr: true,
      request: request({status: 'APPROVED'}),
    });
    mockConfirm.mockResolvedValue('cancel');
    await wrapper.find('.wfo-hometown-cancel').trigger('click');
    await flushPromises();
    expect(mockConfirm).toHaveBeenCalledTimes(1);
    expect(mockUpdate).not.toHaveBeenCalled();
    mockConfirm.mockResolvedValue('ok');
    await wrapper.find('.wfo-hometown-cancel').trigger('click');
    await flushPromises();
    expect(mockUpdate).toHaveBeenCalledWith(
      '/api/v2/wfo/hometown-requests',
      1,
      {action: 'CANCEL', reason: null},
    );
  });

  test.each([
    ['the employee on a pending request', {mine: true}, true],
    [
      'the employee on an approved request',
      {mine: true, request: request({status: 'APPROVED'})},
      false,
    ],
    [
      'the employee on a sent-back request',
      {mine: true, request: request({status: 'INFO_REQUESTED'})},
      true,
    ],
    [
      'HR on a sent-back request',
      {isHr: true, request: request({status: 'INFO_REQUESTED'})},
      true,
    ],
    ['a viewer', {isViewer: true}, false],
    ['a supervisor', {}, false],
    ['HR on a pending request', {isHr: true}, true],
    [
      'HR on an approved request',
      {isHr: true, request: request({status: 'APPROVED'})},
      true,
    ],
    [
      'HR on a cancelled request',
      {isHr: true, request: request({status: 'CANCELLED'})},
      false,
    ],
    ['HR on their own request', {isHr: true, authEmpNumber: 3}, false],
  ])('document controls: %s', async (_, props, shown) => {
    const wrapper = await mountDetail(props);
    expect(wrapper.find('.wfo-delete-uploaded').exists()).toBe(shown);
    expect(wrapper.find('.files-stub').exists()).toBe(shown);
  });

  test('removing a document asks, deletes and reloads the list', async () => {
    const wrapper = await mountDetail({mine: true});
    mockDeleteConfirm.mockResolvedValue('cancel');
    await wrapper.find('.wfo-delete-uploaded').trigger('click');
    await flushPromises();
    expect(mockDeleteAll).not.toHaveBeenCalled();

    mockDeleteConfirm.mockResolvedValue('ok');
    mockGetAll.mockClear();
    await wrapper.find('.wfo-delete-uploaded').trigger('click');
    await flushPromises();
    expect(mockDeleteAll).toHaveBeenCalledWith(
      '/api/v2/wfo/my/hometown-requests/1/attachments',
      {ids: [7]},
    );
    expect(mockGetAll).toHaveBeenCalledWith(
      '/api/v2/wfo/my/hometown-requests/1/attachments',
      undefined,
    );
  });

  test('adding documents uploads them to the right API', async () => {
    const wrapper = await mountDetail({isHr: true});
    wrapper
      .findComponent({name: 'WfoHometownDetail'})
      .vm.$data.newFiles.push({name: 'b.pdf'});
    await flushPromises();
    await wrapper.find('.wfo-hometown-add-files').trigger('click');
    await flushPromises();
    expect(mockCreate).toHaveBeenCalledWith(
      '/api/v2/wfo/hometown-requests/1/attachments',
      {attachment: {name: 'b.pdf'}},
    );
    expect(wrapper.find('.wfo-hometown-add-files').exists()).toBe(false);
  });

  test('end early needs a date', async () => {
    const wrapper = await mountDetail({
      isHr: true,
      request: request({status: 'APPROVED'}),
    });
    await wrapper.find('.wfo-hometown-end').trigger('click');
    await flushPromises();
    expect(mockUpdate).not.toHaveBeenCalled();
    expect(wrapper.find('.wfo-field-error').text()).toBe('Required');
  });

  test('documents open for HR and viewers; a supervisor sees file names only', async () => {
    const viewer = await mountDetail({isViewer: true});
    expect(viewer.find('a.wfo-attachment-link').attributes('href')).toBe(
      '/wfo/attachments/7?view=1',
    );
    const supervisor = await mountDetail({});
    expect(supervisor.find('a.wfo-attachment-link').exists()).toBe(false);
    expect(supervisor.find('.wfo-attachment-name').text()).toBe('a.pdf');
  });

  test("the employee's own view reads /my attachments, shows no consulted and no actions", async () => {
    const wrapper = await mountDetail({
      mine: true,
      request: request({consulted: undefined}),
    });
    expect(mockGetAll).toHaveBeenCalledWith(
      '/api/v2/wfo/my/hometown-requests/1/attachments',
      undefined,
    );
    expect(wrapper.text()).not.toContain('Consulted');
    DECISION.forEach((selector) =>
      expect(wrapper.find(selector).exists()).toBe(false),
    );
  });
});
