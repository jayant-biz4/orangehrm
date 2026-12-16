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
  <div class="wfo-history">
    <oxd-text tag="h6" class="wfo-history-title">
      {{ $t('recruitment.history') }}
    </oxd-text>
    <oxd-text
      v-for="item in items"
      :key="item.id"
      tag="p"
      class="wfo-history-item"
    >
      {{ describe(item) }}
    </oxd-text>
    <oxd-text v-if="loaded && !items.length" tag="p" class="wfo-hint">
      {{ $t('wfo.no_history') }}
    </oxd-text>
  </div>
</template>

<script>
import {APIService} from '@/core/util/services/api.service';
import useWfoDate from '@/orangehrmWfoPlugin/util/useWfoDate';
import {toWfoDateTime} from '@/orangehrmWfoPlugin/util/wfo';

// The panel shows the latest changes only
const LIMIT = 50;

/**
 * The history of one WFO record (FR-11.1), newest first: when, who, and the status it moved to
 */
export default {
  name: 'WfoHistoryPanel',
  props: {
    entity: {
      type: String,
      required: true,
    },
    entityId: {
      type: Number,
      required: true,
    },
  },

  setup() {
    const {formatApiDate} = useWfoDate();
    const http = new APIService(
      window.appGlobal.baseUrl,
      '/api/v2/wfo/history',
    );
    return {http, formatApiDate};
  },

  data() {
    return {items: [], loaded: false};
  },

  created() {
    this.http
      .getAll({entity: this.entity, entityId: this.entityId, limit: LIMIT})
      .then(({data}) => {
        this.items = data.data;
      })
      .finally(() => {
        this.loaded = true;
      });
  },

  methods: {
    describe(item) {
      const {date, time} = toWfoDateTime(item.createdAt);
      const value = item.newValue ?? {};
      return [
        `${this.formatApiDate(date)} ${time}`,
        item.user?.name ?? '',
        value.status
          ? this.$t(`wfo.exception_status_${value.status.toLowerCase()}`)
          : '',
        value.cancelReason ?? value.decisionComment ?? '',
      ]
        .filter((part) => part)
        .join(' · ');
    },
  },
};
</script>

<style src="../pages/wfo.scss" lang="scss" scoped></style>
