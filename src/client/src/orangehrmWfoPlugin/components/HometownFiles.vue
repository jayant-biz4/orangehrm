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
  <div data-field="attachment">
    <oxd-input-field
      v-if="modelValue.length < maxFiles"
      v-model="file"
      type="file"
      :label="$t('general.attachments')"
      :button-label="$t('general.browse')"
      :placeholder="$t('general.no_file_selected')"
    />
    <oxd-text tag="p" class="wfo-hint">
      {{ $t('wfo.attachments_hint', {count: maxFiles}) }}
      <template v-if="maxFileSize">
        {{ $t('general.accepts_up_to_n_mb', {count: maxFileSizeMb}) }}
      </template>
    </oxd-text>
    <div v-for="(item, index) in modelValue" :key="index" class="wfo-file">
      <oxd-text tag="span">{{ item.name }}</oxd-text>
      <oxd-icon-button name="trash" @click="onRemove(index)" />
    </div>
    <oxd-text v-if="message" tag="p" class="wfo-field-error">
      {{ message }}
    </oxd-text>
  </div>
</template>

<script>
import {maxFileSize, validFileTypes} from '@/core/util/validation/rules';

const FILE_TYPES = ['application/pdf', 'image/png', 'image/jpeg'];
// AttachmentService::MAX_FILES
const MAX_FILES = 5;

/**
 * The documents of a home-town request before upload (up to 5; PDF, JPG, PNG; the size limit from the settings).
 * v-model is the list of chosen files; a file that fails the checks is not added and its message shows
 */
export default {
  name: 'WfoHometownFiles',
  props: {
    modelValue: {
      type: Array,
      required: true,
    },
    // Bytes per file (wfo.attachment_max_mb); null: the API checks it
    maxFileSize: {
      type: Number,
      default: null,
    },
    // An error from the API
    error: {
      type: String,
      default: null,
    },
  },
  emits: ['update:modelValue'],

  data() {
    return {
      file: null,
      checkError: null,
      maxFiles: MAX_FILES,
    };
  },

  computed: {
    message() {
      return this.checkError ?? this.error;
    },
    maxFileSizeMb() {
      return Math.round((this.maxFileSize / (1024 * 1024)) * 100) / 100;
    },
  },

  watch: {
    file(file) {
      if (!file) return;
      this.file = null;
      const rules = [validFileTypes(FILE_TYPES)];
      if (this.maxFileSize) rules.push(maxFileSize(this.maxFileSize));
      const message = rules
        .map((rule) => rule(file))
        .find((result) => result !== true);
      this.checkError = message ?? null;
      if (message === undefined && this.modelValue.length < MAX_FILES) {
        this.$emit('update:modelValue', [...this.modelValue, file]);
      }
    },
  },

  methods: {
    onRemove(index) {
      this.checkError = null;
      this.$emit(
        'update:modelValue',
        this.modelValue.filter((_, i) => i !== index),
      );
    },
  },
};
</script>

<style src="../pages/wfo.scss" lang="scss" scoped></style>
<style lang="scss" scoped>
.wfo-file {
  display: flex;
  align-items: center;
  gap: 0.5rem;
}
</style>
