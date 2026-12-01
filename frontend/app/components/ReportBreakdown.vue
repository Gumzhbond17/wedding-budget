<script setup lang="ts">
import type { Money } from '~/types/api'

/**
 * One breakdown of the report: a line per category, guest group or payer type with its
 * amount, record count and share of the section total. The share bar is decoration only;
 * the percentage is always written next to it, so nothing depends on reading the bar.
 * Amounts and shares come from the API as they are (no money math here).
 */
defineProps<{
  title: string
  icon: string
  rows: Array<{ key: string | number, label: string, count: number, amount: Money, share: string }>
  empty: string
  /** Section total shown in the footer, when the rows make up a total. */
  total?: Money | null
}>()

const { format } = useCurrency()
</script>

<template>
  <UCard
    :ui="{ body: 'p-0 sm:p-0' }"
    class="break-inside-avoid"
  >
    <template #header>
      <h2 class="inline-flex items-center gap-2 font-semibold text-highlighted">
        <UIcon
          :name="icon"
          class="size-4 text-muted"
        />
        {{ title }}
      </h2>
    </template>

    <p
      v-if="!rows.length"
      class="p-4 text-sm text-muted sm:px-6"
    >
      {{ empty }}
    </p>

    <ul
      v-else
      class="divide-y divide-default"
    >
      <li
        v-for="row in rows"
        :key="row.key"
        class="space-y-1.5 px-4 py-3 sm:px-6"
      >
        <div class="flex items-baseline justify-between gap-3">
          <span class="min-w-0 font-medium wrap-break-word text-highlighted">{{ row.label }}</span>
          <span class="shrink-0 font-medium tabular-nums text-highlighted">{{ format(row.amount) }}</span>
        </div>
        <div class="flex items-center gap-3 text-xs text-muted">
          <div
            class="h-1.5 flex-1 overflow-hidden rounded-full bg-elevated print:hidden"
            aria-hidden="true"
          >
            <div
              class="h-full rounded-full bg-primary"
              :style="{ width: `${Math.min(100, Number(row.share))}%` }"
            />
          </div>
          <span class="tabular-nums">{{ $t('report.share', { percent: row.share }) }}</span>
          <span class="tabular-nums">{{ $t('report.count', { count: row.count }, row.count) }}</span>
        </div>
      </li>
    </ul>

    <template
      v-if="total && rows.length"
      #footer
    >
      <div class="flex items-baseline justify-between gap-3 text-sm">
        <span class="text-muted">{{ $t('report.total') }}</span>
        <span class="font-semibold tabular-nums text-highlighted">{{ format(total) }}</span>
      </div>
    </template>
  </UCard>
</template>
