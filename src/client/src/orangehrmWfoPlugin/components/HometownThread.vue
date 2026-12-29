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
  <div v-if="notes.length" class="wfo-hometown-thread">
    <oxd-text class="wfo-detail-label">{{ $t('wfo.conversation') }}</oxd-text>
    <div
      v-for="item in notes"
      :key="item.id"
      :class="['wfo-hometown-note', `--${item.kind.toLowerCase()}`]"
    >
      <oxd-text class="wfo-hometown-note-head">
        {{ item.kind === 'HR_NOTE' ? $t('wfo.hr_note') : $t('wfo.reply') }}
        <template v-if="item.author">
          · {{ item.author.firstName }} {{ item.author.lastName }}
        </template>
        · {{ formatApiDateTime(item.createdAt) }}
      </oxd-text>
      <oxd-text class="wfo-pre-line">{{ item.note }}</oxd-text>
    </div>
  </div>
</template>

<script>
import useWfoDate from '@/orangehrmWfoPlugin/util/useWfoDate';

/**
 * The notes thread of a home-town request, oldest first: each HR note and applicant reply with author and local date and time.
 * Shown to everyone who can see the request
 */
export default {
  name: 'WfoHometownThread',
  props: {
    notes: {
      type: Array,
      default: () => [],
    },
  },

  setup() {
    const {formatApiDateTime} = useWfoDate();
    return {formatApiDateTime};
  },
};
</script>

<style lang="scss" scoped>
.wfo-pre-line {
  white-space: pre-line;
}
.wfo-hometown-thread {
  margin-top: 1rem;
}
.wfo-hometown-note {
  margin-top: 0.5rem;
  padding: 0.5rem 0.75rem;
  border-radius: 0.5rem;
  background: #f5f6f8;
  &.--reply {
    background: #e5f0fb;
  }
}
.wfo-hometown-note-head {
  font-size: 0.8125rem;
  font-weight: 700;
}
</style>
