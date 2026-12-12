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
import usei18n from '@/core/util/composable/usei18n';
import useToast from '@/core/util/composable/useToast';
import {getErrorStatus, getInvalidParamKeys} from './wfo';

/**
 * Error toasts for calls on paths given to APIService.setIgnorePath(): the API rejects those 422 and 400
 * responses without a toast. Any other status is toasted by APIService itself.
 */
export default function useWfoError() {
  const {$t} = usei18n();
  const toast = useToast();

  const showError = (message?: string) => {
    toast.error({
      title: $t('general.error'),
      message: message ?? $t('general.unexpected_error'),
    });
  };

  /**
   * @param error the rejection of the call
   * @param messages translated message by name of the invalid parameter (the API gives no reason)
   */
  const handleError = (
    error: Parameters<typeof getErrorStatus>[0],
    messages: {[key: string]: string} = {},
  ) => {
    const status = getErrorStatus(error);
    if (status === 422) {
      const key = getInvalidParamKeys(error).find((name) => name in messages);
      showError(key === undefined ? undefined : messages[key]);
    } else if (status === 400) {
      showError();
    }
  };

  return {showError, handleError};
}
