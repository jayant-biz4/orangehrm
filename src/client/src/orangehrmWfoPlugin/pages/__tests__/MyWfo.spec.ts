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
import MyWfo from '../MyWfo.vue';

// eslint-disable-next-line @typescript-eslint/no-explicit-any
let mockSummary: any;
// eslint-disable-next-line @typescript-eslint/no-explicit-any
let mockDays: any[];
let mockDaysTotal: number;
const mockDaysParams: object[] = [];
let mockSummaryFails: boolean;
// eslint-disable-next-line @typescript-eslint/no-explicit-any
let mockApplications: any[];
// eslint-disable-next-line @typescript-eslint/no-explicit-any
let mockAttachments: {[id: string]: any[]};
let mockAttachmentsFail: boolean;
const mockUpdate = jest.fn();

// The date composable needs the layout's date format and the oxd library; dates stay as the API sends them
jest.mock('@/orangehrmWfoPlugin/util/useWfoDate', () => ({
  __esModule: true,
  default: () => ({formatApiDate: (date: string) => date}),
}));

jest.mock('@/core/util/services/api.service', () => ({
  APIService: jest.fn().mockImplementation((baseUrl: string, path: string) => ({
    setIgnorePath: () => undefined,
    update: (id: number, data: object) => mockUpdate(path, id, data),
    getAll: (params: object) => {
      if (path === '/api/v2/wfo/my/exceptions') {
        return Promise.resolve({
          data: {
            data: mockApplications,
            meta: {total: mockApplications.length},
          },
        });
      }
      const attachments = path.match(
        /^\/api\/v2\/wfo\/my\/exceptions\/(\d+)\/attachments$/,
      );
      if (attachments) {
        if (mockAttachmentsFail) return Promise.reject(new Error('500'));
        return Promise.resolve({
          data: {data: mockAttachments[attachments[1]] ?? []},
        });
      }
      if (path === '/api/v2/wfo/my/days') {
        mockDaysParams.push(params);
        return Promise.resolve({
          data: {data: mockDays, meta: {total: mockDaysTotal}},
        });
      }
      return mockSummaryFails
        ? Promise.reject(new Error('500'))
        : Promise.resolve({data: {data: mockSummary}});
    },
  })),
}));

jest.mock('@/core/util/composable/useToast', () => ({
  __esModule: true,
  default: () => ({noRecordsFound: jest.fn()}),
}));

// The wfo lang strings the page uses (installer/Migration/Fork/Wfo/lang-string/wfo.yaml)
const langStrings: {[key: string]: string} = {
  'wfo.my_wfo': 'My WFO',
  'wfo.wfo_starts_on': 'WFO starts on {date}',
  'wfo.wfo_start_date_not_set': 'The WFO start date is not set yet',
  'wfo.you_are_exempt': 'You are exempt from WFO',
  'wfo.no_policy_assigned': 'No policy is assigned to you yet',
  'wfo.policy': 'Policy',
  'wfo.policy_summary': '{type}, {days} office days ({period})',
  'wfo.period_w': 'Per week',
  'wfo.type_fixed': 'Fixed weekdays',
  'wfo.office_days': 'Office Days',
  'wfo.client_posting_summary': 'Posted at {client} from {from} to {to}',
  'wfo.open_ended': 'Open-ended',
  'wfo.other_requests': 'Other requests',
  'wfo.upcoming_policy': 'From {date}: {policy}',
  'wfo.exempt': 'Exempt',
  'wfo.results_update_nightly':
    "Results update nightly: period totals and make-ups change the morning after. Today's office presence shows as soon as you punch.",
  'wfo.results_as_of': 'Results as of {date}',
  'wfo.period_results': 'Period Results',
  'wfo.period_dates': '{from} – {to}',
  'wfo.no_period_results': 'No period results yet',
  'wfo.required_office_days': 'Required office days',
  'wfo.days_in_office': 'Days in office',
  'wfo.open_misses': 'Missed, not made up yet',
  'wfo.violations': 'Violations',
  'wfo.status_in_progress': 'Period in progress',
  'wfo.status_compliant': 'Compliant',
  'wfo.status_violation': 'Violation',
  'wfo.status_attended': 'Attended',
  'wfo.status_missed_open': 'Missed, make-up pending',
  'wfo.status_made_up': 'Made up',
  'wfo.status_excused': 'Excused',
  'wfo.upcoming_office_days': 'Upcoming Office Days',
  'wfo.no_upcoming_office_days': 'No expected office days in the next 4 weeks',
  'wfo.open_makeups': 'Open Make-ups',
  'wfo.no_open_makeups': 'No misses waiting for a make-up',
  'wfo.make_up_by': 'Make up by {date}',
  'wfo.made_up_on': 'Made up on {date}',
  'wfo.makes_up_for': 'Makes up for {date}',
  'wfo.day_results': 'Day Results',
  'wfo.first_device_punch': 'First device punch',
  'wfo.last_device_punch': 'Last device punch',
  'wfo.details': 'Details',
  'wfo.day_reason_holiday': 'Excused: holiday',
  'wfo.day_reason_leave': 'Excused: leave',
  'wfo.day_reason_no_presence_source': 'No office presence source',
  'wfo.no_days_yet': 'No days yet',
  'wfo.my_applications': 'My Applications',
  'wfo.no_applications': 'No applications yet',
  'wfo.exception_category': 'Category',
  'wfo.exception_category_illness': 'Illness',
  'wfo.exception_category_official': 'Official work',
  'wfo.exception_status_pending': 'Exception pending',
  'wfo.exception_status_approved_makeup': 'Approved, make-up',
  'wfo.exception_status_rejected': 'Exception rejected',
  'wfo.makeup_date': 'Make-up Date',
  'wfo.decision_comment': 'Decision Comment',
  'general.attachments': 'Attachments',
  'general.actions': 'Actions',
  'general.cancel': 'Cancel',
  'general.unexpected_error': 'Unexpected Error!',
  'general.date': 'Date',
  'general.status': 'Status',
};
const $t = (key: string, params: {[key: string]: string} = {}): string =>
  (langStrings[key] ?? key).replace(
    /{(\w+)}/g,
    (_, name) => params[name] ?? '',
  );

const mountPage = async (data: object) => {
  mockSummary = {
    goLiveDate: null,
    started: true,
    policy: null,
    exempt: false,
    schedule: null,
    clientPosting: null,
    showOtherRequestsLink: false,
    upcoming: null,
    currentPeriod: null,
    previousPeriod: null,
    upcomingDays: [],
    openMakeUps: [],
    resultsAsOf: '2026-12-15',
    ...data,
  };
  const wrapper = mount(MyWfo, {
    global: {
      mocks: {$t, $toast: {updateSuccess: jest.fn()}},
      stubs: {
        'oxd-text': {
          props: ['tag'],
          template: '<component :is="tag || \'div\'"><slot /></component>',
        },
        'oxd-divider': true,
        'oxd-button': {
          props: ['label'],
          emits: ['click'],
          template: '<button @click="$emit(\'click\')">{{ label }}</button>',
        },
        'oxd-card-table': {
          props: ['items', 'headers'],
          template:
            '<div class="days"><div v-for="item in items" class="day">{{ headers.map((h) => item[h.name]).join(" | ") }}</div></div>',
        },
        'oxd-pagination': {
          props: ['current', 'length'],
          emits: ['update:current'],
          template:
            '<button class="next" @click="$emit(\'update:current\', current + 1)">{{ length }}</button>',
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
    mockDays = [];
    mockDaysTotal = 0;
    mockDaysParams.length = 0;
    mockSummaryFails = false;
    mockApplications = [];
    mockAttachments = {};
    mockAttachmentsFail = false;
    mockUpdate.mockReset().mockResolvedValue({data: {data: {}}});
  });

  test('before go-live: shows the start date, no Other requests link', async () => {
    const wrapper = await mountPage({
      started: false,
      goLiveDate: '2027-01-04',
      showOtherRequestsLink: false,
    });
    expect(wrapper.text()).toContain('WFO starts on 2027-01-04');
    expect(wrapper.text()).not.toContain('Other requests');
  });

  test('never shows the Other requests link in step 1, even when the setting allows it', async () => {
    const wrapper = await mountPage({showOtherRequestsLink: true});
    expect(wrapper.text()).not.toContain('Other requests');
    expect(wrapper.text()).not.toContain('WFO starts on');
  });

  test('shows the policy, office days and client posting', async () => {
    const wrapper = await mountPage({
      policy: {
        name: 'Standard',
        period: 'W',
        scheduleType: 'FIXED',
        requiredDays: 3,
      },
      schedule: {weekdays: ['Tue', 'Thu'], effectiveFrom: '2026-12-07'},
      clientPosting: {
        clientName: 'Acme',
        fromDate: '2026-12-01',
        toDate: null,
      },
    });
    const text = wrapper.text();
    expect(text).toContain('Standard');
    expect(text).toContain('Tue, Thu');
    expect(text).toContain('Acme');
  });

  test('exempt employee is told so', async () => {
    const wrapper = await mountPage({exempt: true});
    expect(wrapper.text()).toContain('exempt');
  });

  test('a dated assignment shows as upcoming before it starts', async () => {
    const wrapper = await mountPage({
      upcoming: {
        policyName: 'Standard',
        exempt: false,
        effectiveFrom: '2027-01-04',
      },
    });
    expect(wrapper.text()).toContain('No policy is assigned to you yet');
    expect(wrapper.text()).toContain('From 2027-01-04: Standard');
  });

  test('an upcoming Exempt assignment', async () => {
    const wrapper = await mountPage({
      upcoming: {policyName: null, exempt: true, effectiveFrom: '2027-01-04'},
    });
    expect(wrapper.text()).toContain('From 2027-01-04: Exempt');
  });

  test('no upcoming line without a dated assignment', async () => {
    const wrapper = await mountPage({});
    expect(wrapper.text()).not.toContain('From ');
  });

  const period = (data: object) => ({
    periodStart: '2026-12-14',
    periodEnd: '2026-12-20',
    required: 3,
    achieved: 1,
    excused: 1,
    madeUp: 0,
    openMisses: 1,
    violations: 0,
    status: 'IN_PROGRESS',
    ...data,
  });

  test('before go-live: only the start date, no results and no day list', async () => {
    const wrapper = await mountPage({
      started: false,
      goLiveDate: '2027-01-04',
      currentPeriod: period({}),
      upcomingDays: ['2027-01-05'],
    });
    const text = wrapper.text();
    expect(text).toContain('WFO starts on 2027-01-04');
    expect(text).not.toContain('Results update nightly');
    expect(text).not.toContain('Period Results');
    expect(text).not.toContain('Upcoming Office Days');
    expect(text).not.toContain('Day Results');
    expect(mockDaysParams).toHaveLength(0);
  });

  test('exempt employee sees the exempt text only, no results', async () => {
    const wrapper = await mountPage({
      exempt: true,
      currentPeriod: period({}),
    });
    const text = wrapper.text();
    expect(text).toContain('You are exempt from WFO');
    expect(text).not.toContain('Period Results');
    expect(text).not.toContain('Day Results');
    expect(mockDaysParams).toHaveLength(0);
  });

  test('says results update nightly, with the results date', async () => {
    const wrapper = await mountPage({resultsAsOf: '2026-12-15'});
    expect(wrapper.text()).toContain('Results update nightly');
    expect(wrapper.text()).toContain("Today's office presence shows");
    expect(wrapper.text()).toContain('Results as of 2026-12-15');
  });

  test('current and previous period cards are labelled with their dates', async () => {
    const wrapper = await mountPage({
      currentPeriod: period({}),
      previousPeriod: period({
        periodStart: '2026-12-07',
        periodEnd: '2026-12-13',
        achieved: 2,
        openMisses: 0,
        violations: 1,
        status: 'VIOLATION',
      }),
    });
    const cards = wrapper.findAll('.wfo-period-card');
    expect(cards).toHaveLength(2);
    expect(cards[0].find('h6').text()).toBe('2026-12-14 – 2026-12-20');
    expect(cards[0].text()).toContain('Period in progress');
    expect(cards[0].text()).toContain('Required office days: 3');
    expect(cards[0].text()).toContain('Days in office: 1');
    expect(cards[0].text()).toContain('Excused: 1');
    expect(cards[0].text()).toContain('Missed, not made up yet: 1');
    expect(cards[1].text()).toContain('2026-12-07 – 2026-12-13');
    expect(cards[1].text()).toContain('Violation');
    expect(cards[1].text()).toContain('Violations: 1');
  });

  test('no period result yet', async () => {
    const wrapper = await mountPage({});
    expect(wrapper.findAll('.wfo-period-card')).toHaveLength(0);
    expect(wrapper.text()).toContain('No period results yet');
  });

  test('upcoming office days', async () => {
    const wrapper = await mountPage({
      upcomingDays: ['2026-12-17', '2026-12-22'],
    });
    expect(wrapper.text()).toContain('Upcoming Office Days');
    expect(
      wrapper.findAll('.wfo-upcoming-days li').map((item) => item.text()),
    ).toEqual(['2026-12-17', '2026-12-22']);
    expect(wrapper.text()).not.toContain('No expected office days');
  });

  test('no upcoming office days', async () => {
    const wrapper = await mountPage({upcomingDays: []});
    expect(wrapper.text()).toContain(
      'No expected office days in the next 4 weeks',
    );
  });

  test('open make-ups with their window end', async () => {
    const wrapper = await mountPage({
      openMakeUps: [
        {date: '2026-12-09', windowEnd: '2027-01-03'},
        {date: '2026-12-10', windowEnd: null},
      ],
    });
    const text = wrapper.text();
    expect(text).toContain('Open Make-ups');
    expect(text).toContain('2026-12-09: Make up by 2027-01-03');
    expect(text).toContain('2026-12-10');
    expect(text).not.toContain('No misses waiting for a make-up');
  });

  test('no open make-ups', async () => {
    const wrapper = await mountPage({openMakeUps: []});
    expect(wrapper.text()).toContain('No misses waiting for a make-up');
  });

  test('day list: newest first as sent, status labels and make-up details', async () => {
    mockDays = [
      {
        date: '2026-12-16',
        status: 'ATTENDED',
        statusReason: null,
        deviceIn: '09:05',
        deviceOut: null,
        windowEnd: null,
        makeupDay: null,
        makeupFor: '2026-12-09',
        final: false,
      },
      {
        date: '2026-12-10',
        status: 'MADE_UP',
        statusReason: null,
        deviceIn: null,
        deviceOut: null,
        windowEnd: '2027-01-03',
        makeupDay: '2026-12-16',
        makeupFor: null,
        final: true,
      },
      {
        date: '2026-12-09',
        status: 'MISSED_OPEN',
        statusReason: null,
        deviceIn: null,
        deviceOut: null,
        windowEnd: '2027-01-03',
        makeupDay: null,
        makeupFor: null,
        final: true,
      },
    ];
    mockDaysTotal = 3;
    const wrapper = await mountPage({});
    expect(wrapper.text()).toContain('Day Results');
    const rows = wrapper.findAll('.day').map((row) => row.text());
    expect(rows).toEqual([
      '2026-12-16 | Attended | 09:05 |  | Makes up for 2026-12-09',
      '2026-12-10 | Made up |  |  | Made up on 2026-12-16',
      '2026-12-09 | Missed, make-up pending |  |  | Make up by 2027-01-03',
    ]);
  });

  test('day list pages through /my/days without an empNumber', async () => {
    mockDays = [];
    mockDaysTotal = 120;
    const wrapper = await mountPage({});
    expect(mockDaysParams).toEqual([{limit: 50, offset: 0}]);
    await wrapper.find('.next').trigger('click');
    await flushPromises();
    expect(mockDaysParams[1]).toEqual({limit: 50, offset: 50});
    mockDaysParams.forEach((params) =>
      expect(params).not.toHaveProperty('empNumber'),
    );
  });

  test('day list shows why a day was excused; a make-up detail wins', async () => {
    const day = {
      statusReason: null,
      deviceIn: null,
      deviceOut: null,
      windowEnd: null,
      makeupDay: null,
      makeupFor: null,
      final: true,
    };
    mockDays = [
      {...day, date: '2026-12-15', status: 'EXCUSED', statusReason: 'LEAVE'},
      {...day, date: '2026-12-14', status: 'EXCUSED', statusReason: 'HOLIDAY'},
      {
        ...day,
        date: '2026-12-11',
        status: 'NOT_EVALUATED',
        statusReason: 'NO_PRESENCE_SOURCE',
      },
      {
        ...day,
        date: '2026-12-10',
        status: 'MADE_UP',
        statusReason: 'LEAVE',
        makeupDay: '2026-12-16',
      },
    ];
    mockDaysTotal = 4;
    const wrapper = await mountPage({});
    const details = wrapper
      .findAll('.day')
      .map((row) => row.text().split(' | ')[4]);
    expect(details).toEqual([
      'Excused: leave',
      'Excused: holiday',
      'No office presence source',
      'Made up on 2026-12-16',
    ]);
    expect(wrapper.text()).not.toContain('No days yet');
  });

  test('day list empty state', async () => {
    const wrapper = await mountPage({});
    expect(wrapper.text()).toContain('No days yet');
  });

  test('summary failing to load: a message, not a blank page', async () => {
    mockSummaryFails = true;
    const wrapper = await mountPage({});
    expect(wrapper.text()).toContain('Unexpected Error!');
    expect(mockDaysParams).toHaveLength(0);
  });

  const application = (data: object) => ({
    id: 1,
    date: '2026-12-10',
    category: 'ILLNESS',
    reason: 'Fever',
    makeupDate: null,
    status: 'PENDING',
    decisionComment: null,
    ...data,
  });

  test('my applications: date, category, status, make-up date, comment and attachment links', async () => {
    mockApplications = [
      application({id: 7, makeupDate: '2026-12-18'}),
      application({
        id: 5,
        date: '2026-12-03',
        category: 'OFFICIAL',
        status: 'APPROVED_MAKEUP',
        makeupDate: '2026-12-05',
        decisionComment: 'Fine',
      }),
    ];
    mockAttachments = {
      7: [
        {
          id: 31,
          fileName: 'note.pdf',
          fileType: 'application/pdf',
          fileSize: 10,
        },
        {id: 32, fileName: 'scan.png', fileType: 'image/png', fileSize: 20},
      ],
    };
    const wrapper = await mountPage({});
    expect(wrapper.text()).toContain('My Applications');
    const rows = wrapper.findAll('.wfo-application');
    expect(rows).toHaveLength(2);
    const cells = (index: number) =>
      rows[index].findAll('td').map((cell) => cell.text());
    expect(cells(0).slice(0, 5)).toEqual([
      '2026-12-10',
      'Illness',
      'Exception pending',
      '2026-12-18',
      '',
    ]);
    expect(cells(1).slice(0, 5)).toEqual([
      '2026-12-03',
      'Official work',
      'Approved, make-up',
      '2026-12-05',
      'Fine',
    ]);
    const links = rows[0].findAll('a');
    expect(links.map((link) => link.text())).toEqual(['note.pdf', 'scan.png']);
    expect(links[0].attributes('href')).toBe('/wfo/attachments/31?view=1');
    expect(links[0].attributes('target')).toBe('_blank');
    expect(rows[1].findAll('a')).toHaveLength(0);
    expect(wrapper.text()).not.toContain('No applications yet');
  });

  test('cancel only on a pending application; cancelling reloads the list', async () => {
    mockApplications = [
      application({id: 7}),
      application({id: 5, status: 'APPROVED_MAKEUP'}),
      application({id: 4, status: 'REJECTED'}),
    ];
    const wrapper = await mountPage({});
    const rows = wrapper.findAll('.wfo-application');
    expect(rows[0].find('button.wfo-cancel').exists()).toBe(true);
    expect(rows[1].find('button.wfo-cancel').exists()).toBe(false);
    expect(rows[2].find('button.wfo-cancel').exists()).toBe(false);

    mockApplications = [application({id: 7, status: 'CANCELLED'})];
    await rows[0].find('button.wfo-cancel').trigger('click');
    await flushPromises();
    expect(mockUpdate).toHaveBeenCalledWith('/api/v2/wfo/my/exceptions', 7, {
      status: 'CANCELLED',
    });
    expect(wrapper.findAll('.wfo-application')).toHaveLength(1);
    expect(wrapper.find('button.wfo-cancel').exists()).toBe(false);
  });

  test('attachments failing to load: no links, no unhandled rejection', async () => {
    const unhandled = jest.fn();
    // eslint-disable-next-line @typescript-eslint/no-explicit-any
    const nodeProcess = (globalThis as any).process;
    nodeProcess.on('unhandledRejection', unhandled);
    mockApplications = [application({id: 7})];
    mockAttachmentsFail = true;
    try {
      const wrapper = await mountPage({});
      await new Promise((resolve) => setTimeout(resolve, 0));
      expect(wrapper.findAll('.wfo-application')).toHaveLength(1);
      expect(wrapper.find('.wfo-application a').exists()).toBe(false);
      expect(unhandled).not.toHaveBeenCalled();
    } finally {
      nodeProcess.off('unhandledRejection', unhandled);
    }
  });

  test('no applications yet', async () => {
    const wrapper = await mountPage({});
    expect(wrapper.text()).toContain('No applications yet');
  });
});
