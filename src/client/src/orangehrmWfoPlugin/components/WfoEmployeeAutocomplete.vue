<!--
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
 -->

<!-- Fork patch (WFO) -->
<template>
  <oxd-input-field
    type="autocomplete"
    :label="label"
    :clear="false"
    :create-options="loadEmployees"
  />
</template>

<script>
import {APIService} from '@/core/util/services/api.service';

/**
 * Autocomplete over the WFO employee lookup: current employees, whatever the caller's PIM access. The value is
 * {id, label, userId}: id is the employee number, userId the user that can hold a WFO role (or null).
 */
export default {
  name: 'WfoEmployeeAutocomplete',
  props: {
    label: {
      type: String,
      required: true,
    },
    // Only employees with a user that can hold a WFO role
    withUserOnly: {
      type: Boolean,
      default: false,
    },
  },
  setup() {
    const http = new APIService(
      window.appGlobal.baseUrl,
      '/api/v2/wfo/employees',
    );
    return {http};
  },
  methods: {
    loadEmployees(searchParam) {
      return new Promise((resolve) => {
        const nameOrId = searchParam.trim();
        if (nameOrId && nameOrId.length < 100) {
          this.http
            .getAll({
              nameOrId,
              limit: 10,
              withUserOnly: this.withUserOnly || undefined,
            })
            .then(({data}) => {
              resolve(
                data.data.map((employee) => ({
                  id: employee.empNumber,
                  label: employee.name,
                  userId: employee.userId,
                })),
              );
            });
        } else {
          resolve([]);
        }
      });
    },
  },
};
</script>
