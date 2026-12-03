<script setup lang="ts">
import type { Receipt } from '~/types/api'

/**
 * The receipt files of one payment, one row each: open (image in the gallery, PDF download) or
 * remove. File names are user input and rendered as text only.
 */
defineProps<{ receipts: Receipt[] }>()

defineEmits<{
  open: [receipt: Receipt]
  remove: [receipt: Receipt]
}>()
</script>

<template>
  <ul class="space-y-0.5">
    <li
      v-for="receipt in receipts"
      :key="receipt.id"
      class="flex items-center gap-1"
    >
      <UButton
        :icon="isPdfReceipt(receipt) ? 'i-lucide-file-down' : 'i-lucide-image'"
        :label="receipt.original_name"
        :title="`${receipt.original_name} · ${formatFileSize(receipt.size)}`"
        color="neutral"
        variant="link"
        size="xs"
        class="min-w-0 flex-1"
        :ui="{ label: 'truncate' }"
        @click="$emit('open', receipt)"
      />
      <span class="shrink-0 text-xs text-muted tabular-nums">{{ formatFileSize(receipt.size) }}</span>
      <UButton
        icon="i-lucide-x"
        color="error"
        variant="ghost"
        size="xs"
        class="shrink-0"
        :aria-label="`${$t('receipts.remove')}: ${receipt.original_name}`"
        @click="$emit('remove', receipt)"
      />
    </li>
  </ul>
</template>
