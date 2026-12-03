<script setup lang="ts">
import type { Expense } from '~/types/api'

/**
 * Proof of payment in the expense list. A quick-entry expense has one payment, whose receipt
 * files are added, viewed (gallery) or removed right here. An expense paid in instalments has
 * receipts per payment, so the cell links to its page instead.
 */
const props = defineProps<{
  weddingId: number
  expense: Expense
  detailLink: string
}>()

defineEmits<{ changed: [] }>()

const payments = computed(() => props.expense.payments ?? [])
const withReceipt = computed(() => payments.value.filter(payment => payment.receipts.length > 0).length)
</script>

<template>
  <ReceiptControl
    v-if="payments.length === 1"
    :wedding-id="weddingId"
    :expense-id="expense.id"
    :payment="payments[0]!"
    compact
    @changed="$emit('changed')"
  />

  <UButton
    v-else-if="payments.length > 1"
    :to="detailLink"
    :label="$t('receipts.perPayment', { attached: withReceipt, count: payments.length })"
    icon="i-lucide-files"
    color="neutral"
    variant="ghost"
    size="xs"
  />

  <span
    v-else
    class="text-sm text-muted"
  >—</span>
</template>
