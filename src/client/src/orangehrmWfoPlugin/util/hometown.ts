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
import {APIService} from '@/core/util/services/api.service';

/**
 * Uploads a home-town request's documents one per request, in order; an uploaded file leaves the list, so after a
 * failure the list holds the files still to upload. A 422 rejects with the response (field errors)
 */
export const uploadHometownFiles = async (
  path: string,
  files: object[],
): Promise<void> => {
  if (!files.length) return;
  // eslint-disable-next-line @typescript-eslint/no-explicit-any
  const http = new APIService((window as any).appGlobal.baseUrl, path);
  http.setIgnorePath(path);
  while (files.length) {
    await http.create({attachment: files[0]});
    files.shift();
  }
};
