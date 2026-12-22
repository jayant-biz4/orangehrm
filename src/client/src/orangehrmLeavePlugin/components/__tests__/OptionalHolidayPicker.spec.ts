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

// Fork patch (optional holiday tiles)
import {flushPromises, mount} from '@vue/test-utils';
import OptionalHolidayPicker from '../OptionalHolidayPicker.vue';

const mockRequest = jest.fn();

jest.mock('@/core/util/services/api.service', () => ({
  APIService: class {
    request(options: object) {
      return mockRequest(options);
    }
  },
}));
jest.mock('@ohrm/oxd', () => ({OxdSpinner: {render: () => null}}), {
  virtual: true,
});
jest.mock('@/core/util/composable/useLocale', () => () => ({locale: null}));
jest.mock('@/orangehrmLeavePlugin/components/LeavePeriodDropdown', () => ({
  name: 'LeavePeriodDropdown',
  props: ['modelValue'],
  render: () => null,
}));

// eslint-disable-next-line @typescript-eslint/no-explicit-any
(window as any).appGlobal = {baseUrl: ''};

const period = {startDate: '2027-01-01', endDate: '2027-12-31'};
const nextPeriod = {startDate: '2028-01-01', endDate: '2028-12-31'};

// Today is 2027-06-14 for these statuses; the server decides past, the client never reads the clock
const holidays = [
  {id: 1, date: '2027-03-22', name: 'Holi', status: 'past'},
  {id: 2, date: '2027-04-07', name: 'Gudi Padwa', status: 'taken'},
  {id: 3, date: '2027-07-16', name: 'Muharram', status: 'available'},
  {id: 4, date: '2027-08-24', name: 'Raksha Bandhan', status: 'pending'},
  {id: 5, date: '2027-09-15', name: 'Ganesh Chaturthi', status: 'scheduled'},
];

let picks: object[];
let balance: number | null;

const respond = (options: {url: string}) => {
  if (options.url === '/api/v2/leave/leave-periods') {
    return Promise.resolve({
      data: {
        data: [period, nextPeriod],
        meta: {leavePeriodDefined: true, currentLeavePeriod: period},
      },
    });
  }
  return Promise.resolve({
    data: {data: picks, meta: {balance, leaveTypeId: 9, empNumber: 7}},
  });
};

const slotStub = {template: '<div><slot /></div>'};

const mountPicker = async (props: object = {}) => {
  const wrapper = mount(OptionalHolidayPicker, {
    props: {modelValue: null, empNumber: null, allowExceed: false, ...props},
    global: {
      mocks: {$t: (key: string) => key},
      stubs: {
        'oxd-grid': slotStub,
        'oxd-grid-item': slotStub,
        'oxd-form-row': slotStub,
      },
    },
  });
  await flushPromises();
  return wrapper;
};

const tiles = (wrapper: ReturnType<typeof mount>) =>
  wrapper.findAll('button.orangehrm-optional-holiday-tile');

describe('orangehrmLeavePlugin/components/OptionalHolidayPicker.vue', () => {
  beforeEach(() => {
    mockRequest.mockReset();
    mockRequest.mockImplementation(respond);
    picks = holidays;
    balance = 2;
  });

  it('fetches the picks of the current leave period', async () => {
    await mountPicker();
    expect(mockRequest).toHaveBeenLastCalledWith({
      method: 'GET',
      url: '/api/v2/leave/optional-holiday-picks',
      params: {fromDate: '2027-01-01', toDate: '2027-12-31'},
    });
  });

  it('renders one tile per holiday with its status note', async () => {
    const wrapper = await mountPicker();
    const all = tiles(wrapper);
    expect(all).toHaveLength(5);
    expect(all[0].text()).toContain('Holi');
    expect(all[0].text()).toContain('22 Mar');
    expect(all[0].text()).toContain('Mon');
    expect(all.map((t) => t.find('.--note').text())).toEqual([
      'leave.optional_holiday_past',
      'leave.taken',
      'leave.optional_holiday_available',
      'leave.pending_approval',
      'leave.scheduled',
    ]);
  });

  it('disables past, taken, pending and scheduled tiles', async () => {
    const wrapper = await mountPicker();
    const disabled = tiles(wrapper).map(
      (t) => t.attributes('disabled') !== undefined,
    );
    expect(disabled).toEqual([true, true, false, true, true]);
  });

  it('emits the date when an available tile is clicked', async () => {
    const wrapper = await mountPicker();
    await tiles(wrapper)[2].trigger('click');
    expect(wrapper.emitted('update:modelValue')).toEqual([['2027-07-16']]);
  });

  it('shows the selected tile and emits null when it is clicked again', async () => {
    const wrapper = await mountPicker({modelValue: '2027-07-16'});
    const tile = tiles(wrapper)[2];
    expect(tile.attributes('aria-pressed')).toBe('true');
    expect(tile.classes()).toContain('--selected');
    expect(tile.find('.--note').text()).toBe('leave.optional_holiday_selected');
    await tile.trigger('click');
    expect(wrapper.emitted('update:modelValue')).toEqual([[null]]);
  });

  it('blocks available tiles and shows the banner when no balance is left', async () => {
    balance = 0;
    const wrapper = await mountPicker();
    const tile = tiles(wrapper)[2];
    expect(tile.find('.--note').text()).toBe(
      'leave.optional_holiday_no_balance',
    );
    expect(tile.attributes('disabled')).toBeDefined();
    expect(tile.classes()).toContain('--blocked');
    expect(wrapper.find('.orangehrm-optional-holiday-banner').text()).toBe(
      'leave.optional_holiday_balance_used',
    );
  });

  it('keeps tiles pickable without a banner when balance may be exceeded', async () => {
    balance = 0;
    const wrapper = await mountPicker({allowExceed: true, empNumber: 7});
    expect(mockRequest).toHaveBeenLastCalledWith({
      method: 'GET',
      url: '/api/v2/leave/optional-holiday-picks',
      params: {fromDate: '2027-01-01', toDate: '2027-12-31', empNumber: 7},
    });
    const tile = tiles(wrapper)[2];
    expect(tile.attributes('disabled')).toBeUndefined();
    expect(wrapper.find('.orangehrm-optional-holiday-banner').exists()).toBe(
      false,
    );
  });

  it('shows the empty message when there are no holidays', async () => {
    picks = [];
    balance = 0;
    const wrapper = await mountPicker();
    expect(tiles(wrapper)).toHaveLength(0);
    expect(wrapper.find('.orangehrm-optional-holiday-empty').text()).toBe(
      'leave.no_optional_holidays_in_period',
    );
    expect(wrapper.find('.orangehrm-optional-holiday-banner').exists()).toBe(
      false,
    );
  });

  it('re-fetches and clears the selection when the period or employee changes', async () => {
    const wrapper = await mountPicker({modelValue: '2027-07-16', empNumber: 7});
    wrapper
      .findComponent({name: 'LeavePeriodDropdown'})
      .vm.$emit('update:modelValue', {
        id: '2028-01-01_2028-12-31',
        ...nextPeriod,
      });
    await flushPromises();
    expect(mockRequest).toHaveBeenLastCalledWith({
      method: 'GET',
      url: '/api/v2/leave/optional-holiday-picks',
      params: {fromDate: '2028-01-01', toDate: '2028-12-31', empNumber: 7},
    });
    expect(wrapper.emitted('update:modelValue')).toEqual([[null]]);

    await wrapper.setProps({modelValue: '2028-03-01', empNumber: 8});
    await flushPromises();
    expect(mockRequest).toHaveBeenLastCalledWith({
      method: 'GET',
      url: '/api/v2/leave/optional-holiday-picks',
      params: {fromDate: '2028-01-01', toDate: '2028-12-31', empNumber: 8},
    });
    expect(wrapper.emitted('update:modelValue')).toEqual([[null], [null]]);
  });
  it('shows a loading state and no tiles while a new list loads', async () => {
    const wrapper = await mountPicker({empNumber: 7});
    let resolvePicks: (value: unknown) => void = () => undefined;
    mockRequest.mockImplementation(
      () => new Promise((resolve) => (resolvePicks = resolve)),
    );
    await wrapper.setProps({empNumber: 8});
    expect(tiles(wrapper)).toHaveLength(0);
    expect(wrapper.find('.orangehrm-optional-holiday-loading').exists()).toBe(
      true,
    );
    expect(wrapper.find('.orangehrm-optional-holiday-empty').exists()).toBe(
      false,
    );

    resolvePicks({data: {data: holidays, meta: {balance: 2}}});
    await flushPromises();
    expect(tiles(wrapper)).toHaveLength(5);
    expect(wrapper.find('.orangehrm-optional-holiday-loading').exists()).toBe(
      false,
    );
  });

  it('shows an error and no tiles when the list fails to load', async () => {
    const wrapper = await mountPicker({empNumber: 7});
    mockRequest.mockImplementation(() => Promise.reject(new Error('500')));
    await wrapper.setProps({empNumber: 8});
    await flushPromises();
    expect(tiles(wrapper)).toHaveLength(0);
    expect(wrapper.find('.orangehrm-optional-holiday-error').text()).toBe(
      'leave.optional_holiday_load_failed',
    );
    expect(wrapper.find('.orangehrm-optional-holiday-empty').exists()).toBe(
      false,
    );
    expect(wrapper.find('.orangehrm-optional-holiday-banner').exists()).toBe(
      false,
    );
  });
});
