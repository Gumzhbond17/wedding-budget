<script setup lang="ts">
/**
 * Dashboard of one wedding. Every amount comes from GET /weddings/{id}/dashboard in the base
 * currency, already summed by the API; this page only formats and draws (no money math in JS).
 * A wedding without any revenue or expense gets getting-started guidance instead.
 */
definePageMeta({
  layout: 'app',
  middleware: 'auth',
  // Only numeric ids reach the page; anything else is a 404 route.
  validate: route => /^\d+$/.test(String(route.params.weddingId))
})

const { t } = useI18n()
const { weddingId, wedding } = useCurrentWedding()
const { label } = useCurrency()
const { dashboard, loading, failed, load } = useDashboard(weddingId)
const { exporting, exportCsv } = useCsvExport(weddingId)
const lookups = useWeddingLookups(weddingId)

useHead({ title: () => wedding.value?.name ?? t('dashboard.title') })

const active = computed(() => !!dashboard.value && hasActivity(dashboard.value))

// Rates only matter for the getting-started checklist.
watch([dashboard, active], ([value, isActive]) => {
  if (value && !isActive) {
    lookups.loadRates().catch(() => {
      // Toasted by useApi; the step just stays unticked.
    })
  }
})

const summary = computed(() => dashboard.value?.summary)

/**
 * Gift envelopes within received revenue, then their split by side (groom's, bride's; not
 * specified only when there is some), shown only once envelopes exist.
 */
const revenueRows = computed(() => {
  const value = summary.value

  if (!value) {
    return []
  }

  const rows = [{ label: t('dashboard.giftEnvelopesIncluded'), money: value.revenue.gift_envelopes }]

  if (!isZero(value.revenue.gift_envelopes)) {
    for (const side of SIDE_OPTIONS) {
      const money = value.gift_envelopes_by_side[side]
      if (side !== NO_SIDE || !isZero(money)) {
        rows.push({ label: `· ${t(sideLabelKey(side))}`, money })
      }
    }
  }

  return rows
})
</script>

<template>
  <div class="space-y-6">
    <div class="flex flex-wrap items-end justify-between gap-3">
      <div v-if="wedding">
        <h1 class="text-2xl font-semibold text-highlighted">
          {{ wedding.name }}
        </h1>
        <p class="text-sm text-muted">
          {{ $t('dashboard.totalsIn', { currency: label(wedding.base_currency) }) }}
        </p>
      </div>
      <USkeleton
        v-else
        class="h-14 w-64"
      />

      <div
        v-if="active"
        class="flex flex-wrap gap-2"
      >
        <UButton
          icon="i-lucide-download"
          :label="$t('exports.revenues')"
          color="neutral"
          variant="outline"
          :loading="exporting === 'revenues'"
          :disabled="exporting !== null"
          @click="exportCsv('revenues')"
        />
        <UButton
          icon="i-lucide-download"
          :label="$t('exports.expenses')"
          color="neutral"
          variant="outline"
          :loading="exporting === 'expenses'"
          :disabled="exporting !== null"
          @click="exportCsv('expenses')"
        />
      </div>
    </div>

    <div
      v-if="loading && !dashboard"
      class="grid gap-4 sm:grid-cols-3"
    >
      <USkeleton
        v-for="index in 3"
        :key="index"
        class="h-32"
      />
    </div>

    <UCard v-else-if="failed && !dashboard">
      <UEmpty
        icon="i-lucide-cloud-off"
        :title="$t('dashboard.failed')"
        :actions="[{ label: $t('common.retry'), icon: 'i-lucide-refresh-cw', onClick: () => load() }]"
        variant="naked"
      />
    </UCard>

    <DashboardGettingStarted
      v-else-if="dashboard && !active"
      :wedding-id="weddingId"
      :has-rates="lookups.rates.value.length > 0"
      :has-category-budgets="!isZero(dashboard.summary.planned_total)"
    />

    <template v-else-if="dashboard && summary">
      <!-- A report of actual money only: received revenue (gift envelopes included) and paid
           expenses. Expected revenue, estimates, budgets and gaps are not shown. -->
      <section
        :aria-label="$t('dashboard.summaryLabel')"
        class="grid gap-4 sm:grid-cols-3"
      >
        <SummaryCard
          :title="$t('dashboard.cards.revenue')"
          icon="i-lucide-hand-coins"
          :money="summary.revenue.received"
          :rows="revenueRows"
          :description="$t('dashboard.cards.revenueReceivedHelp')"
        />

        <SummaryCard
          :title="$t('dashboard.cards.expenses')"
          icon="i-lucide-receipt"
          :money="summary.expenses.paid"
          :description="$t('dashboard.cards.expensesPaidHelp')"
        />

        <SummaryCard
          :title="$t('dashboard.cards.netCash')"
          icon="i-lucide-wallet"
          :money="summary.net_cash_position"
          :tone="signOf(summary.net_cash_position.amount) < 0 ? 'negative' : 'default'"
          :description="$t('dashboard.cards.netCashHelp')"
        >
          <template
            v-if="signOf(summary.net_cash_position.amount) < 0"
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

      <ExpenseBreakdownChart :slices="dashboard.expense_breakdown" />

      <CashFlowChart
        :months="dashboard.cash_flow"
        :currency="dashboard.base_currency"
      />

      <CurrencyBreakdown :rows="dashboard.per_currency" />
    </template>
  </div>
</template>
