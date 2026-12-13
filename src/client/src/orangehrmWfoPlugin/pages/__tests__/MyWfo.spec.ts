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

// The date composable needs the layout's date format and the oxd library; dates stay as the API sends them
jest.mock('@/orangehrmWfoPlugin/util/useWfoDate', () => ({
  __esModule: true,
  default: () => ({formatApiDate: (date: string) => date}),
}));

jest.mock('@/core/util/services/api.service', () => ({
  APIService: jest.fn().mockImplementation(() => ({
    getAll: () => Promise.resolve({data: {data: mockSummary}}),
  })),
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
    ...data,
  };
  const wrapper = mount(MyWfo, {
    global: {
      mocks: {$t},
      stubs: {
        'oxd-text': {template: '<div><slot /></div>'},
        'oxd-divider': true,
      },
    },
  });
  await flushPromises();
  return wrapper;
};

describe('orangehrmWfoPlugin/pages/MyWfo.vue', () => {
  beforeEach(() => {
    Object.assign(window, {appGlobal: {baseUrl: '', publicPath: ''}});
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
});
