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
import useDateFormat from '@/core/util/composable/useDateFormat';
import useLocale from '@/core/util/composable/useLocale';
import {formatDate, parseDate} from '@/core/util/helper/datefns';

/**
 * API dates (yyyy-MM-dd) and UTC timestamps in the user's date format
 */
export default function useWfoDate() {
  const {jsDateFormat, jsTimeFormat} = useDateFormat();
  const {locale} = useLocale();

  const formatApiDate = (date: string | null | undefined): string => {
    const parsed = date ? parseDate(date) : null;
    return parsed ? formatDate(parsed, jsDateFormat, {locale}) ?? '' : '';
  };

  /**
   * An API UTC timestamp (ISO 8601) as the user's local date and time
   */
  const formatApiDateTime = (value: string | null | undefined): string => {
    const parsed = value ? new Date(value) : null;
    return parsed && !isNaN(parsed.getTime())
      ? formatDate(parsed, `${jsDateFormat} ${jsTimeFormat}`, {locale}) ?? ''
      : '';
  };

  return {formatApiDate, formatApiDateTime};
}
