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
import MyWfo from '../MyWfo.vue';

// eslint-disable-next-line @typescript-eslint/no-explicit-any
let mockSummary: any;
let mockSummaryFails: boolean;
const mockPaths: string[] = [];
const mockReload = jest.fn();

jest.mock('@/orangehrmWfoPlugin/util/useWfoDate', () => ({
  __esModule: true,
  default: () => ({formatApiDate: (date: string) => date}),
}));

// The home-town components are stubbed; their imports reach oxd and i18n
jest.mock('@ohrm/oxd', () => ({}));
jest.mock('@/core/plugins/i18n/translate', () => ({
  translate: () => (key: string) => key,
}));
jest.mock('@/core/util/services/api.service', () => ({
  APIService: jest.fn().mockImplementation((baseUrl: string, path: string) => ({
    getAll: () => {
      mockPaths.push(path);
      return mockSummaryFails
        ? Promise.reject(new Error('500'))
        : Promise.resolve({data: {data: mockSummary}});
    },
  })),
}));

const dashboard = {
  thisWeek: [
    {
      date: '2026-12-21',
      officeDay: false,
      status: null,
      statusReason: null,
      isToday: false,
    },
    {
      date: '2026-12-22',
      officeDay: true,
      status: 'ATTENDED',
      statusReason: null,
      isToday: false,
    },
    {
      date: '2026-12-23',
      officeDay: true,
      status: 'MISSED_OPEN',
      statusReason: null,
      isToday: false,
    },
    {
      date: '2026-12-24',
      officeDay: true,
      status: 'ATTENDED',
      statusReason: null,
      isToday: true,
    },
    {
      date: '2026-12-25',
      officeDay: false,
      status: null,
      statusReason: null,
      isToday: false,
    },
  ],
  today: {
    date: '2026-12-24',
    officeDay: true,
    status: 'ATTENDED',
    punchIn: '09:41',
    nextOfficeDay: {date: '2026-12-29', holidayName: null},
  },
  upcomingOfficeDays: [
    {
      date: '2026-12-29',
      kind: 'OFFICE',
      holiday: null,
      optionalHoliday: null,
      exception: null,
    },
    {
      date: '2026-12-31',
      kind: 'OFFICE',
      holiday: {name: 'Year end', half: false},
      optionalHoliday: null,
      exception: null,
    },
    {
      date: '2027-01-05',
      kind: 'OFFICE',
      holiday: null,
      optionalHoliday: {name: 'Local fest'},
      exception: null,
    },
  ],
  missedDays: [
    {
      date: '2026-12-18',
      status: 'MISSED_OPEN',
      windowEnd: '2027-01-01',
      makeupDay: null,
      flagNoApproval: false,
      exception: null,
      canApply: true,
      canEdit: false,
    },
  ],
};

const mountPage = async (data: object, props: object = {}) => {
  mockSummary = {
    goLiveDate: null,
    started: true,
    policy: {
      name: 'Secret Policy Name',
      period: 'W',
      scheduleType: 'FIXED',
      requiredDays: 2,
    },
    exempt: false,
    schedule: null,
    clientPosting: null,
    resultsAsOf: '2026-12-15',
    ...dashboard,
    ...data,
  };
  const wrapper = mount(MyWfo, {
    props,
    global: {
      mocks: {$t},
      stubs: {
        'oxd-text': {
          props: ['tag'],
          template: '<component :is="tag || \'div\'"><slot /></component>',
        },
        'my-hometown-requests': {
          template: '<div class="my-hometown-stub" />',
          methods: {reload: mockReload},
        },
        'hometown-apply': {
          name: 'HometownApplyStub',
          props: ['maxFileSize'],
          emits: ['close', 'saved'],
          template: '<div class="hometown-apply-stub" />',
        },
      },
    },
  });
  await flushPromises();
  return wrapper;
};

describe('orangehrmWfoPlugin/pages/MyWfo.vue', () => {
  beforeEach(() => {
    Object.assign(window, {appGlobal: {baseUrl: '', publicPath: ''}});
    mockSummaryFails = false;
    mockPaths.length = 0;
  });

  test('loads only the summary and does not render the policy name', async () => {
    const wrapper = await mountPage({});
    expect(mockPaths).toEqual(['/api/v2/wfo/my/summary']);
    expect(wrapper.text()).not.toContain('Secret Policy Name');
  });

  test.each([
    [{holiday: {name: 'Year end', half: false}}, 'Holiday: Year end'],
    [{leave: 'FULL'}, 'On leave'],
    [{exception: {id: 2, status: 'APPROVED_WAIVED'}}, 'Approved, waived'],
  ])('today with %j is not "Not in yet"', async (flags, text) => {
    const wrapper = await mountPage({
      today: {...dashboard.today, status: 'NOT_YET', punchIn: null, ...flags},
    });
    const state = wrapper.find('.wfo-today-state').text();
    expect(state).toContain(text);
    expect(state).not.toContain('Not in yet');
  });

  test('before go-live: only the start date banner, no dashboard', async () => {
    const wrapper = await mountPage({started: false, goLiveDate: '2027-01-04'});
    expect(wrapper.text()).toContain('WFO starts on 2027-01-04');
    expect(wrapper.text()).not.toContain('This Week at the Office');
    expect(wrapper.text()).not.toContain('Results update nightly');
  });

  test('"Other requests" opens the home-town form only when the setting is link', async () => {
    const hidden = await mountPage({showOtherRequestsLink: false});
    expect(hidden.find('.wfo-other-requests').exists()).toBe(false);

    const wrapper = await mountPage(
      {showOtherRequestsLink: true},
      {maxFileSize: 1024},
    );
    expect(wrapper.find('.hometown-apply-stub').exists()).toBe(false);
    await wrapper.find('.wfo-other-requests').trigger('click');
    const form = wrapper.findComponent({name: 'HometownApplyStub'});
    expect(form.exists()).toBe(true);
    expect(form.props('maxFileSize')).toBe(1024);
    form.vm.$emit('saved');
    await flushPromises();
    expect(wrapper.find('.hometown-apply-stub').exists()).toBe(false);
    expect(mockReload).toHaveBeenCalled();
  });

  test('the own home-town requests list shows whatever the setting, also to an exempt employee', async () => {
    const wrapper = await mountPage({
      showOtherRequestsLink: false,
      exempt: true,
    });
    expect(wrapper.find('.my-hometown-stub').exists()).toBe(true);
  });

  test('start date not set', async () => {
    const wrapper = await mountPage({started: false});
    expect(wrapper.text()).toContain('The WFO start date is not set yet');
  });

  test('exempt employee sees the exempt text only', async () => {
    const wrapper = await mountPage({exempt: true});
    expect(wrapper.text()).toContain('You are exempt from WFO');
    expect(wrapper.text()).not.toContain('This Week at the Office');
  });

  test('no policy banner', async () => {
    const wrapper = await mountPage({policy: null});
    expect(wrapper.text()).toContain('No policy is assigned to you yet');
  });

  test('client posting banner', async () => {
    const wrapper = await mountPage({
      clientPosting: {clientName: 'Acme', fromDate: '2026-12-01', toDate: null},
    });
    expect(wrapper.text()).toContain(
      'Posted at Acme from 2026-12-01 to Open-ended',
    );
  });

  test('says results update nightly, with the results date', async () => {
    const wrapper = await mountPage({});
    expect(wrapper.text()).toContain('Results update nightly');
    expect(wrapper.text()).toContain('Results as of 2026-12-15');
  });

  test('This Week: 5 tiles with icons and modifier classes, and the done count', async () => {
    const wrapper = await mountPage({});
    const tiles = wrapper.findAll('.wfo-week-tile');
    expect(tiles).toHaveLength(5);
    expect(tiles[1].classes()).toContain('--attended');
    expect(tiles[1].find('svg polyline').exists()).toBe(true);
    expect(tiles[2].classes()).toContain('--missed');
    expect(tiles[2].find('svg line').exists()).toBe(true);
    expect(tiles[3].classes()).toContain('--today');
    expect(wrapper.text()).toContain('2 of 3 office days done');
  });

  test('Today card: in, with the punch time and the next office day', async () => {
    const wrapper = await mountPage({});
    const today = wrapper.find('.wfo-today');
    expect(today.text()).toContain("You're in");
    expect(today.text()).toContain('Punched in at 09:41');
    expect(today.text()).toContain('Next office day: 2026-12-29');
  });

  test('Today card: missed office day shows the status label', async () => {
    const wrapper = await mountPage({
      today: {
        date: '2026-12-24',
        officeDay: true,
        status: 'MISSED_OPEN',
        punchIn: null,
        nextOfficeDay: null,
      },
    });
    expect(wrapper.find('.wfo-today').text()).toContain(
      'Missed, make-up pending',
    );
    expect(wrapper.find('.wfo-today .wfo-status-badge.--missed').exists()).toBe(
      true,
    );
  });

  test('Today card: not in yet, and not an office day', async () => {
    let wrapper = await mountPage({
      today: {
        date: '2026-12-24',
        officeDay: true,
        status: 'NOT_YET',
        punchIn: null,
        nextOfficeDay: null,
      },
    });
    expect(wrapper.find('.wfo-today').text()).toContain('Not in yet');
    expect(wrapper.find('.wfo-today').text()).not.toContain('Punched in');
    wrapper = await mountPage({
      today: {
        date: '2026-12-24',
        officeDay: false,
        status: null,
        punchIn: null,
        nextOfficeDay: {date: '2026-12-29', holidayName: 'Fest'},
      },
    });
    expect(wrapper.find('.wfo-today').text()).toContain('Not an office day');
    expect(wrapper.find('.wfo-today').text()).toContain('2026-12-29 (Fest)');
  });

  test('Upcoming groups into week boxes with the legend', async () => {
    const wrapper = await mountPage({});
    const weeks = wrapper.findAll('.wfo-upcoming-week');
    expect(weeks).toHaveLength(2);
    expect(weeks[0].text()).toContain('Week of 2026-12-28');
    expect(weeks[1].text()).toContain('Week of 2027-01-04');
    expect(wrapper.findAll('.wfo-upcoming-tile.--holiday')).toHaveLength(1);
    expect(
      wrapper.findAll('.wfo-upcoming-tile.--optional-holiday'),
    ).toHaveLength(1);
    expect(wrapper.find('.wfo-legend').text()).toContain('Exception applied');
    expect(wrapper.find('.wfo-legend').text()).toContain('Make-up day');
  });

  test('Missed rows link to apply, and there is no My applications section', async () => {
    const wrapper = await mountPage({});
    expect(
      wrapper.find('a[href="/wfo/applyException?date=2026-12-18"]').exists(),
    ).toBe(true);
    expect(wrapper.text()).not.toContain('My Applications');
    expect(wrapper.text()).not.toContain('My applications');
  });

  test('shows the load error', async () => {
    mockSummaryFails = true;
    const wrapper = await mountPage({});
    expect(wrapper.text()).toContain('Unexpected Error!');
  });
});
