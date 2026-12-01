<script setup lang="ts">
import type { Report, ResourceResponse } from '~/types/api'

/**
 * Revenue and expense report of actual money: received revenue (gift envelopes included) and
 * paid expenses over an optional period, broken down by category, envelope side (groom's or
 * bride's), guest group and payer type. The period lives in the URL (?date_from=&date_to=), so a reload or a shared link
 * shows the same report. Every amount is summed by the API in the base currency.
 */
definePageMeta({
  layout: 'app',
  middleware: 'auth',
  validate: route => /^\d+$/.test(String(route.params.weddingId))
})

const { t, d } = useI18n()
const route = useRoute()
const router = useRouter()
const api = useApi()
const categoryName = useCategoryName()
const groupName = useGuestGroupName()
const { weddingId, wedding } = useCurrentWedding()
const { exporting, exportCsv } = useCsvExport(weddingId)

useHead({ title: () => t('report.title') })

const DATE = /^\d{4}-\d{2}-\d{2}$/

function readDate(key: string): string {
  const value = route.query[key]

  return typeof value === 'string' && DATE.test(value) ? value : ''
}

const dateFrom = computed(() => readDate('date_from'))
// The API requires date_to >= date_from; a hand-edited URL breaking that is ignored.
const dateTo = computed(() => {
  const to = readDate('date_to')

  return to && (!dateFrom.value || to >= dateFrom.value) ? to : ''
})
const period = computed(() => {
  const query: Record<string, string> = {}
  if (dateFrom.value) query.date_from = dateFrom.value
  if (dateTo.value) query.date_to = dateTo.value

  return query
})

function setDate(key: 'date_from' | 'date_to', value: string): void {
  router.replace({ query: { ...route.query, [key]: value || undefined } })
}

const report = ref<Report | null>(null)
const loading = ref(true)

async function load(): Promise<void> {
  loading.value = true

  try {
    report.value = (await api.get<ResourceResponse<Report>>(`/weddings/${weddingId.value}/report`, { query: period.value })).data
  } catch {
    // Toasted by useApi.
  } finally {
    loading.value = false
  }
}

watch([weddingId, period], load, { immediate: true, deep: true })

const periodLabel = computed(() => {
  const format = (value: string) => d(dateForDisplay(value), 'long')

  if (dateFrom.value && dateTo.value) {
    return t('report.period.between', { from: format(dateFrom.value), to: format(dateTo.value) })
  }
  if (dateFrom.value) {
    return t('report.period.from', { from: format(dateFrom.value) })
  }
  if (dateTo.value) {
    return t('report.period.to', { to: format(dateTo.value) })
  }

  return t('report.period.all')
})

const revenueRows = computed(() => (report.value?.revenue_by_category ?? []).map(row => ({
  key: row.id, label: categoryName(row.name), count: row.count, amount: row.amount, share: row.share_percent
})))
const envelopeRows = computed(() => (report.value?.gift_envelopes_by_group ?? []).map(row => ({
  key: row.id ?? NO_GROUP,
  label: groupName(row.name),
  count: row.count,
  amount: row.amount,
  share: row.share_percent
})))
const envelopeSideRows = computed(() => (report.value?.gift_envelopes_by_side ?? []).map(row => ({
  key: row.side ?? NO_SIDE,
  label: t(sideLabelKey(row.side)),
  count: row.count,
  amount: row.amount,
  share: row.share_percent
})))
const expenseRows = computed(() => (report.value?.expenses_by_category ?? []).map(row => ({
  key: row.id, label: categoryName(row.name), count: row.count, amount: row.amount, share: row.share_percent
})))
// Grouped by payer id by the API, so a renamed payer stays one line.
const payerRows = computed(() => (report.value?.expenses_by_payer ?? []).map(row => ({
  key: row.id ?? NO_PAYER,
  label: row.name ?? t('payers.none'),
  count: row.count,
  amount: row.amount,
  share: row.share_percent
})))

function print(): void {
  window.print()
}
</script>

<template>
  <div class="space-y-6">
    <div class="flex flex-wrap items-end justify-between gap-3">
      <div>
        <h1 class="text-2xl font-semibold text-highlighted">
          {{ $t('report.title') }}
        </h1>
        <p class="text-sm text-muted">
          <!-- On paper there is no wedding selector, so the name is printed with the period. -->
          <span class="hidden print:inline">{{ wedding?.name }} · </span>{{ periodLabel }}
        </p>
      </div>

      <div class="flex flex-wrap gap-2 print:hidden">
        <UButton
          icon="i-lucide-printer"
          :label="$t('report.print')"
          color="neutral"
          variant="outline"
          :disabled="!report"
          @click="print"
        />
        <UButton
          icon="i-lucide-download"
          :label="$t('report.csv')"
          color="neutral"
          variant="outline"
          :loading="exporting === 'report'"
          :disabled="exporting !== null || !report"
          @click="exportCsv('report', period)"
        />
      </div>
    </div>

    <div class="grid grid-cols-2 gap-2 sm:flex sm:flex-wrap sm:items-end print:hidden">
      <UFormField
        :label="$t('report.dateFrom')"
        class="sm:w-48"
      >
        <DateInput
          :model-value="dateFrom"
          :max="dateTo || undefined"
          clearable
          @update:model-value="setDate('date_from', $event)"
        />
      </UFormField>
      <UFormField
        :label="$t('report.dateTo')"
        class="sm:w-48"
      >
        <DateInput
          :model-value="dateTo"
          :min="dateFrom || undefined"
          clearable
          @update:model-value="setDate('date_to', $event)"
        />
      </UFormField>
      <UButton
        v-if="dateFrom || dateTo"
        :label="$t('report.allDates')"
        icon="i-lucide-calendar-x"
        color="neutral"
        variant="ghost"
        class="col-span-2 justify-self-start"
        @click="router.replace({ query: {} })"
      />
    </div>

    <div
      v-if="loading && !report"
      class="grid gap-4 sm:grid-cols-3"
    >
      <USkeleton
        v-for="index in 3"
        :key="index"
        class="h-32"
      />
    </div>

    <template v-else-if="report">
      <section
        :aria-label="$t('report.totalsLabel')"
        class="grid gap-4 sm:grid-cols-3 print:grid-cols-3"
      >
        <SummaryCard
          :title="$t('report.revenueReceived')"
          icon="i-lucide-hand-coins"
          :money="report.totals.revenue_received"
          :rows="[{ label: $t('dashboard.giftEnvelopesIncluded'), money: report.totals.gift_envelopes }]"
        />
        <SummaryCard
          :title="$t('report.expensesPaid')"
          icon="i-lucide-receipt"
          :money="report.totals.expenses_paid"
        />
        <SummaryCard
          :title="$t('report.net')"
          icon="i-lucide-scale"
          :money="report.totals.net"
          :tone="signOf(report.totals.net.amount) < 0 ? 'negative' : 'default'"
          :description="$t('report.netHelp')"
        >
          <template
            v-if="signOf(report.totals.net.amount) < 0"
            #status
          >
            <UBadge
              :label="$t('dashboard.cards.paidMoreThanReceived')"
              icon="i-lucide-triangle-alert"
              color="error"
              variant="subtle"
              class="self-start"
            />
          </template>
        </SummaryCard>
      </section>

      <!-- The payer breakdown first: it answers "who paid for what" at a glance. -->
      <div class="grid gap-4 lg:grid-cols-2 print:grid-cols-2">
        <ReportBreakdown
          :title="$t('report.expensesByPayer')"
          icon="i-lucide-users"
          :rows="payerRows"
          :empty="$t('report.noExpenses')"
          :total="report.totals.expenses_paid"
        />
        <ReportBreakdown
          :title="$t('report.expensesByCategory')"
          icon="i-lucide-receipt"
          :rows="expenseRows"
          :empty="$t('report.noExpenses')"
          :total="report.totals.expenses_paid"
        />
        <ReportBreakdown
          :title="$t('report.revenueByCategory')"
          icon="i-lucide-hand-coins"
          :rows="revenueRows"
          :empty="$t('report.noRevenue')"
        />
        <ReportBreakdown
          :title="$t('report.envelopesBySide')"
          icon="i-lucide-heart-handshake"
          :rows="envelopeSideRows"
          :empty="$t('report.noEnvelopes')"
          :total="report.totals.gift_envelopes"
        />
        <ReportBreakdown
          :title="$t('report.envelopesByGroup')"
          icon="i-lucide-mail"
          :rows="envelopeRows"
          :empty="$t('report.noEnvelopes')"
          :total="report.totals.gift_envelopes"
        />
      </div>

      <p class="text-xs text-muted">
        {{ $t('report.sharesNote') }}
      </p>
    </template>
  </div>
</template>
