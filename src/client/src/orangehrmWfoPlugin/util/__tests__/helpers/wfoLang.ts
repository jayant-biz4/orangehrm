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
// The wfo lang strings the My WFO dashboard uses (installer/Migration/Fork/Wfo/lang-string/wfo.yaml)
export const langStrings: {[key: string]: string} = {
  'wfo.wfo_starts_on': 'WFO starts on {date}',
  'wfo.wfo_start_date_not_set': 'The WFO start date is not set yet',
  'wfo.you_are_exempt': 'You are exempt from WFO',
  'wfo.no_policy_assigned': 'No policy is assigned to you yet',
  'wfo.client_posting_summary': 'Posted at {client} from {from} to {to}',
  'wfo.open_ended': 'Open-ended',
  'wfo.results_update_nightly':
    'Results update nightly: period totals change the morning after.',
  'wfo.results_as_of': 'Results as of {date}',
  'wfo.this_week_office': 'This Week at the Office',
  'wfo.office_days_done': '{done} of {total} office days done',
  'wfo.today_date': 'Today · {date}',
  'wfo.you_are_in': "You're in",
  'wfo.not_in_yet': 'Not in yet',
  'wfo.not_an_office_day': 'Not an office day',
  'wfo.punched_in_at': 'Punched in at {time}',
  'wfo.next_office_day': 'Next office day: {date}',
  'wfo.weekday_today': '{weekday} · Today',
  'wfo.apply_exception_for_date': 'Apply exception for {date}',
  'wfo.edit_exception_for_date': 'Edit exception for {date}',
  'wfo.week_of': 'Week of {date}',
  'wfo.upcoming_office_days': 'Upcoming Office Days',
  'wfo.legend_office_day': 'Office day',
  'wfo.legend_holiday': 'Holiday',
  'wfo.holiday_named': 'Holiday: {name}',
  'wfo.half_holiday': 'Half holiday',
  'wfo.on_leave': 'On leave',
  'wfo.legend_optional_holiday': 'Optional holiday',
  'wfo.legend_exception_applied': 'Exception applied',
  'wfo.legend_makeup_day': 'Make-up day',
  'wfo.remote_day': 'Remote',
  'wfo.missed_office_days': 'Missed Office Days',
  'wfo.exception_column': 'Exception',
  'wfo.apply_exception_action': 'Apply exception',
  'wfo.edit_exception_action': 'Edit exception',
  'wfo.too_late_to_apply': 'Too late to apply',
  'wfo.no_approval': 'No approval',
  'wfo.waived_by_hr': 'Waived by HR',
  'wfo.window_ended': 'Window ended {date}',
  'wfo.no_missed_days': 'No missed office days',
  'wfo.missed': 'Missed',
  'wfo.none': 'None',
  'wfo.make_up_by': 'Make up by {date}',
  'wfo.made_up_on': 'Made up on {date}',
  'wfo.status_attended': 'Attended',
  'wfo.status_attended_manual': 'Attended',
  'wfo.status_missed_open': 'Missed, make-up pending',
  'wfo.status_made_up': 'Made up',
  'wfo.status_excused': 'Excused',
  'wfo.status_excused_pending': 'Excused (leave pending)',
  'wfo.status_violation': 'Violation',
  'wfo.status_not_yet': 'Not yet',
  'wfo.exception_status_pending': 'Exception pending',
  'wfo.exception_status_approved_makeup': 'Approved, make-up',
  'wfo.exception_status_approved_waived': 'Approved, waived',
  'wfo.exception_category_illness': 'Illness',
  'wfo.exception_category_official': 'Official work',
  'wfo.tab_set_schedule': 'Set schedule',
  'wfo.tab_uploads': 'Uploads',
  'wfo.set_schedule_hint':
    'Pick employees, choose office days, save. Saving replaces their current schedule from the effective date.',
  'wfo.download_current_schedule': 'Download current schedule (Excel)',
  'wfo.show_employees': 'Show employees',
  'wfo.show_all': 'Show all',
  'wfo.not_set_only': 'Not set only',
  'wfo.employees_count': 'Employees ({count})',
  'wfo.selected_count': '{count} selected',
  'wfo.select_all': 'Select all employees',
  'wfo.select_employee': 'Select {name}',
  'wfo.office_days_now': 'Office days now',
  'wfo.set_by': 'Set by',
  'wfo.source_upload': 'Upload {date}',
  'wfo.source_edit': 'Edit {date}',
  'wfo.source_earlier': 'Earlier setup',
  'wfo.source_not_set': 'Not set',
  'wfo.source_by_upload': 'By upload',
  'wfo.source_by_edit': 'By edit',
  'wfo.source_by_earlier': 'Earlier setup (before this list)',
  'wfo.new_schedule_for': 'New schedule for {count} employees',
  'wfo.days_picked_hint':
    'Click a day to turn it on or off. {count} days picked.',
  'wfo.remark': 'Remark',
  'wfo.will_be_skipped': 'These employees will be skipped',
  'wfo.save_for_of': 'Save for {saved} of {total}',
  'wfo.saved_for_count': 'Saved for {count} employees',
  'general.unexpected_error': 'Unexpected Error!',
  'general.date': 'Date',
  'general.status': 'Status',
};
export const $t = (key: string, params: {[key: string]: string} = {}): string =>
  (langStrings[key] ?? key).replace(
    /{(\w+)}/g,
    (_, name) => params[name] ?? '',
  );
