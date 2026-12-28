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

/** Option id of "Exempt" in a policy select (the API takes policyId null for it) */
export const EXEMPT = 0;

export const WEEKDAYS = ['Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat', 'Sun'];

/**
 * Today's date (yyyy-MM-dd) on the WFO clock. Mirrors the server's WfoClock (Asia/Kolkata), so the
 * date rules (not in the past, a version that has started) agree with the API whatever the browser's zone.
 */
export const wfoToday = (): string =>
  new Date().toLocaleDateString('en-CA', {timeZone: 'Asia/Kolkata'});

interface ApiErrorLike {
  status?: number;
  data?: {error?: {message?: string; data?: {invalidParamKeys?: string[]}}};
  response?: ApiErrorLike;
}

/**
 * HTTP status of a rejected APIService call. A 400/422 on a path given to setIgnorePath() rejects with
 * the response itself, any other error rejects with the AxiosError that holds it
 */
export const getErrorStatus = (error?: ApiErrorLike): number | undefined =>
  error?.status ?? error?.response?.status;

/**
 * The API reports only the names of the invalid parameters (never the reason), so pages map those
 * names to messages
 */
export const getInvalidParamKeys = (error?: ApiErrorLike): string[] =>
  (error?.data ?? error?.response?.data)?.error?.data?.invalidParamKeys ?? [];

/**
 * The message of a rejected call, where the API gives one (the WFO services name the reason of a 422)
 */
export const getErrorMessage = (error?: ApiErrorLike): string | undefined =>
  (error?.data ?? error?.response?.data)?.error?.message || undefined;

export const isMonday = (date: string): boolean =>
  new Date(`${date}T00:00:00`).getDay() === 1;

/**
 * Policy select options with Exempt first
 */
export const withExempt = (
  policyOptions: {id: number; label: string}[],
  exemptLabel: string,
): {id: number; label: string}[] => [
  {id: EXEMPT, label: exemptLabel},
  ...policyOptions,
];

// A UTC timestamp of the API (yyyy-MM-ddTHH:mm:ssZ) as the date (yyyy-MM-dd) and time (HH:mm) in India
export const toWfoDateTime = (utc: string): {date: string; time: string} => {
  const instant = new Date(utc);
  return {
    date: instant.toLocaleDateString('en-CA', {timeZone: 'Asia/Kolkata'}),
    time: instant.toLocaleTimeString('en-GB', {
      timeZone: 'Asia/Kolkata',
      hour: '2-digit',
      minute: '2-digit',
    }),
  };
};
