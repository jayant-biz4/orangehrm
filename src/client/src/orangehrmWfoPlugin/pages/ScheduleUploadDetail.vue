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
  <div class="wfo-root orangehrm-background-container">
    <oxd-button
      class="wfo-detail-back"
      display-type="text"
      :label="$t('wfo.back_to_uploads')"
      @click="onBack"
    />
    <div v-if="upload" class="orangehrm-paper-container">
      <div class="wfo-detail-head">
        <div>
          <oxd-text tag="h6" class="orangehrm-main-title">
            {{ upload.location.name ?? $t('wfo.deleted_scope_name') }} ·
            {{ subunitName }}
            <span class="wfo-pill" :class="`--${upload.status.toLowerCase()}`">
              {{ statusText }}
            </span>
          </oxd-text>
          <oxd-text tag="p" class="wfo-hint">
            {{
              $t('wfo.upload_detail_summary', {
                date: formatApiDate(upload.effectiveFrom),
                by: upload.uploadedBy.name,
                at: uploadedOn,
                saved: upload.savedCount,
                failed: upload.failedCount,
              })
            }}
          </oxd-text>
        </div>
        <a class="wfo-detail-file" :href="fileUrl">
          {{ $t('wfo.original_file', {type: extension}) }}
        </a>
      </div>
      <div class="wfo-detail-tiles">
        <div v-for="tile in tiles" :key="tile.label" class="wfo-detail-tile">
          <span class="wfo-tile-count">{{ tile.count }}</span>
          <span class="wfo-tile-label">{{ tile.label }}</span>
        </div>
      </div>
    </div>
    <div v-if="upload" class="orangehrm-paper-container">
      <div class="wfo-detail-rows-head">
        <oxd-text tag="h6" class="orangehrm-main-title">
          {{ $t('wfo.employees_in_this_upload') }}
        </oxd-text>
        <oxd-input-field
          v-model="filter"
          class="wfo-detail-filter"
          type="select"
          :options="filterOptions"
          :clear="false"
        />
      </div>
      <div class="orangehrm-container wfo-rule-table-wrap">
        <table class="wfo-rule-table">
          <thead>
            <tr>
              <th>{{ $t('general.employee_id') }}</th>
              <th>{{ $t('general.employee_name') }}</th>
              <th>{{ $t('wfo.office_days_in_file') }}</th>
              <th>{{ $t('wfo.now') }}</th>
            </tr>
          </thead>
          <tbody>
            <tr v-for="row in visibleRows" :key="row.line">
              <td>{{ row.employeeId }}</td>
              <td>{{ row.name ?? '—' }}</td>
              <td>{{ row.weekdays ? row.weekdays.join(', ') : '—' }}</td>
              <td>
                <span
                  v-if="row.now.status === 'IN_FORCE'"
                  class="wfo-pill --current"
                >
                  {{ $t('wfo.now') }}
                </span>
                <span
                  :class="{'wfo-row-error': row.now.status === 'NOT_SAVED'}"
                >
                  {{ nowText(row.now) }}
                </span>
              </td>
            </tr>
          </tbody>
        </table>
      </div>
    </div>
  </div>
</template>

<script>
import {APIService} from '@/core/util/services/api.service';
import {navigate} from '@/core/util/helper/navigation';
import useWfoDate from '@/orangehrmWfoPlugin/util/useWfoDate';
import {toWfoDateTime} from '@/orangehrmWfoPlugin/util/wfo';
import {loadWfoLookups} from '@/orangehrmWfoPlugin/util/lookups';

// Which `now` values each row filter keeps (null: all)
const FILTERS = {
  ALL: null,
  IN_FORCE: ['IN_FORCE', 'STARTS'],
  CHANGED: ['CHANGED_BY_EDIT', 'CHANGED_BY_UPLOAD'],
  NOT_SAVED: ['NOT_SAVED'],
};

/**
 * One saved schedule upload: its scope, what happened to each row, and where each employee's schedule stands now
 */
export default {
  name: 'WfoScheduleUploadDetail',
  props: {
    uploadId: {
      type: Number,
      required: true,
    },
  },

  setup() {
    const {formatApiDate} = useWfoDate();
    const http = new APIService(
      window.appGlobal.baseUrl,
      '/api/v2/wfo/schedule-uploads',
    );
    return {http, formatApiDate};
  },

  data() {
    return {
      upload: null,
      // the top sub-unit: an upload scoped to it covers the whole location
      rootSubunitId: null,
      filter: {id: 'ALL', label: this.$t('wfo.rows_filter_all')},
    };
  },

  computed: {
    subunitName() {
      const {subunit} = this.upload;
      if (subunit.id !== null && subunit.id === this.rootSubunitId) {
        return this.$t('wfo.all_subunits');
      }
      return subunit.name ?? this.$t('wfo.deleted_scope_name');
    },
    filterOptions() {
      return [
        {id: 'ALL', label: this.$t('wfo.rows_filter_all')},
        {id: 'IN_FORCE', label: this.$t('wfo.now_in_force')},
        {id: 'CHANGED', label: this.$t('wfo.rows_filter_changed')},
        {id: 'NOT_SAVED', label: this.$t('wfo.rows_filter_not_saved')},
      ];
    },
    visibleRows() {
      const keep = FILTERS[this.filter?.id ?? 'ALL'];
      const rows = this.upload?.rows ?? [];
      return keep ? rows.filter((row) => keep.includes(row.now.status)) : rows;
    },
    tiles() {
      const counts = this.upload?.counts ?? {};
      return [
        {
          count: (counts.IN_FORCE ?? 0) + (counts.STARTS ?? 0),
          label: this.$t('wfo.now_in_force'),
        },
        {
          count: counts.CHANGED_BY_EDIT ?? 0,
          label: this.$t('wfo.tile_changed_by_edit'),
        },
        {
          count: counts.CHANGED_BY_UPLOAD ?? 0,
          label: this.$t('wfo.tile_changed_by_upload'),
        },
        {
          count: counts.NOT_SAVED ?? 0,
          label: this.$t('wfo.tile_not_saved'),
        },
      ];
    },
    statusText() {
      switch (this.upload.status) {
        case 'CURRENT':
          return this.$t('wfo.upload_status_current');
        case 'UPCOMING':
          return this.$t('wfo.upload_status_upcoming');
        default:
          return this.$t('wfo.upload_status_replaced', {
            date: this.formatApiDate(this.upload.replacedOn),
          });
      }
    },
    uploadedOn() {
      // The API gives a UTC "yyyy-MM-dd HH:mm:ss"
      return this.formatApiDate(
        toWfoDateTime(`${this.upload.uploadedAt.replace(' ', 'T')}Z`).date,
      );
    },
    fileUrl() {
      return `${window.appGlobal.baseUrl}/wfo/export/schedule-uploads/${this.uploadId}/file`;
    },
    extension() {
      const name = this.upload.fileName;
      const dot = name.lastIndexOf('.');
      return dot >= 0 ? name.slice(dot + 1) : name;
    },
  },

  created() {
    loadWfoLookups().then(({rootSubunitId}) => {
      this.rootSubunitId = rootSubunitId;
    });
    this.http.get(this.uploadId).then(({data}) => {
      this.upload = data.data;
    });
  },

  methods: {
    onBack() {
      navigate('/wfo/viewSchedules', {}, {tab: 'uploads'});
    },
    nowText(now) {
      const date = this.formatApiDate(now.effectiveFrom);
      switch (now.status) {
        case 'IN_FORCE':
          return this.$t('wfo.now_in_force');
        case 'STARTS':
          return this.$t('wfo.now_starts', {date});
        case 'CHANGED_BY_EDIT':
          return this.$t('wfo.now_changed_by_edit', {date, by: now.by ?? ''});
        case 'CHANGED_BY_UPLOAD':
          return this.$t('wfo.now_changed_by_upload', {
            scope: now.scope ?? '',
            date,
          });
        default:
          return this.$t('wfo.now_not_saved', {error: now.error ?? ''});
      }
    },
  },
};
</script>

<style src="./wfo.scss" lang="scss" scoped></style>
<style lang="scss" scoped>
.wfo-detail-head,
.wfo-detail-rows-head {
  display: flex;
  flex-wrap: wrap;
  justify-content: space-between;
  align-items: center;
  gap: 1rem;
}
.wfo-detail-tiles {
  display: flex;
  flex-wrap: wrap;
  gap: 1rem;
  margin-top: 1rem;
}
.wfo-detail-tile {
  flex: 1 1 160px;
  display: flex;
  flex-direction: column;
  padding: 0.75rem 1rem;
  border-radius: 10px;
  background-color: $oxd-background-pastel-white-color;
}
.wfo-tile-count {
  font-size: 1.5rem;
  font-weight: 800;
}
.wfo-tile-label {
  font-size: 0.8125rem;
  opacity: 0.8;
}
.wfo-row-error {
  color: $oxd-feedback-danger-color;
}
.wfo-pill {
  display: inline-block;
  margin-right: 0.5rem;
  padding: 0.125rem 0.625rem;
  border-radius: 100px;
  font-size: 0.75rem;
  font-weight: 700;
  white-space: nowrap;
  background: #eceff3;
  color: #5b6573;
  &.--current {
    background: #e3f5ea;
    color: #1d6b3a;
  }
  &.--upcoming {
    background: #e6effc;
    color: #1f4e96;
  }
}
</style>
