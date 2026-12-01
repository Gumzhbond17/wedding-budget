<script setup lang="ts">
import type { TableColumn } from '@nuxt/ui'
import type { Expense, PaginatedResponse } from '~/types/api'

/**
 * Expense list: filters and page in the URL, a table from tablet width, cards on phones.
 * It reports money actually paid only (no estimate, outstanding or due date); the date
 * filter is on the payment date. Payments are managed on each expense's page.
 */
definePageMeta({
  layout: 'app',
  middleware: 'auth',
  validate: route => /^\d+$/.test(String(route.params.weddingId))
})

const { t, d } = useI18n()
const categoryName = useCategoryName()
const api = useApi()
const alert = useAlert()
const { weddingId } = useCurrentWedding()
const lookups = useWeddingLookups(weddingId)

useHead({ title: () => t('expenses.title') })

const STATUSES = ['planned', 'booked', 'partially_paid', 'paid', 'cancelled'] as const
const list = useListQuery({ defaultSort: '-created_at', sortable: ['base_paid_amount', 'last_paid_date', 'created_at'], statuses: STATUSES })

const expenses = ref<Expense[]>([])
const total = ref(0)
const perPage = ref(25)
/** Number of the first row on this page (the API's meta.from), so numbering runs on across pages. */
const firstRow = ref(1)
const loading = ref(true)

async function load(): Promise<void> {
  loading.value = true

  try {
    const response = await api.get<PaginatedResponse<Expense>>(`/weddings/${weddingId.value}/expenses`, { query: list.apiQuery.value })
    expenses.value = response.data
    total.value = response.meta.total
    perPage.value = response.meta.per_page
    firstRow.value = response.meta.from ?? 1
  } catch {
    // Toasted by useApi.
  } finally {
    loading.value = false
  }
}

watch([weddingId, list.apiQuery], load, { immediate: true, deep: true })

onMounted(() => {
  Promise.all([lookups.loadCategories(), lookups.loadRates(), lookups.loadPayers()]).catch(() => {
    // Toasted by useApi.
  })
})

const expenseCategories = computed(() => lookups.categoriesOf('expense'))

function paidDate(expense: Expense): string {
  return expense.last_paid_date ? d(dateForDisplay(expense.last_paid_date), 'short') : '—'
}

/** Everyone who paid towards the expense (usually one payer), in payment order. */
function paidBy(expense: Expense): string {
  const names = [...new Set((expense.payments ?? []).map(payment => payment.payer?.name).filter(Boolean))]

  return names.length ? names.join(', ') : '—'
}

// Payer filter: by id, from the payer list in Settings.
const payerFilterItems = computed(() => [
  { value: NO_PAYER, label: t('payers.all') },
  ...lookups.payers.value.map(payer => ({ value: String(payer.id), label: payer.name }))
])

function onPayerFilter(value: string): void {
  list.setFilter('payer_id', value === NO_PAYER ? undefined : value)
}

function detailLink(expense: Expense): string {
  return `/weddings/${weddingId.value}/expenses/${expense.id}`
}

const end = (label: string) => () => h('span', { class: 'block text-end' }, label)

const columns = computed<TableColumn<Expense>[]>(() => [
  { id: 'rowNumber', header: t('common.rowNumber'), cell: ({ row }) => h('span', { class: 'text-muted tabular-nums' }, firstRow.value + row.index) },
  { accessorKey: 'description', header: t('expenses.fields.description') },
  { id: 'category', header: t('fields.category') },
  { id: 'paidDate', header: t('payments.fields.paidDate') },
  { id: 'paidBy', header: t('payments.fields.payer') },
  { id: 'paid', header: end(t('expenses.fields.amountPaid')) },
  { id: 'receipt', header: t('receipts.column') },
  { id: 'actions', header: () => h('span', { class: 'sr-only' }, t('common.actions')) }
])

// Dialogs
const formOpen = ref(false)
const editing = ref<Expense | null>(null)

async function openForm(expense: Expense | null): Promise<void> {
  editing.value = expense
  formOpen.value = true
  await Promise.all([lookups.loadRates(), lookups.loadPayers()]).catch(() => {})
}

async function onSaved(): Promise<void> {
  // Quick entry records the payment with the expense, so the list is where the user goes on.
  // Payers: the form may have added one.
  await Promise.all([alert.success(t('expenses.saved')), load(), lookups.loadPayers().catch(() => {})])
}

async function askDelete(expense: Expense): Promise<void> {
  const deleted = await alert.confirmDestructive({
    title: t('expenses.deleteTitle', { description: expense.description }),
    text: t('records.deleteDescription'),
    confirmLabel: t('common.delete'),
    action: async () => {
      await api.delete(`/weddings/${weddingId.value}/expenses/${expense.id}`, { expectedStatuses: DIALOG_ERROR_STATUSES })
    }
  })

  if (deleted) {
    await Promise.all([alert.success(t('expenses.deleted')), load()])
  }
}
</script>

<template>
  <div class="space-y-4">
    <div class="flex flex-wrap items-center justify-between gap-3">
      <h1 class="text-2xl font-semibold text-highlighted">
        {{ $t('expenses.title') }}
      </h1>
      <UButton
        icon="i-lucide-plus"
        :label="$t('expenses.add')"
        @click="openForm(null)"
      />
    </div>

    <USelect
      :model-value="list.filters.value.payer_id ?? NO_PAYER"
      :items="payerFilterItems"
      :aria-label="$t('payers.filter')"
      icon="i-lucide-user"
      class="w-full md:max-w-sm"
      @update:model-value="onPayerFilter(String($event))"
    />

    <RecordFilters
      :filters="list.filters.value"
      :categories="expenseCategories"
      :statuses="STATUSES"
      :date-label="$t('payments.fields.paidDate')"
      :has-filters="list.hasFilters.value"
      @change="list.setFilter"
      @clear="list.clearFilters"
    />

    <USkeleton
      v-if="loading && expenses.length === 0"
      class="h-48"
    />

    <UEmpty
      v-else-if="expenses.length === 0"
      icon="i-lucide-receipt"
      :title="list.hasFilters.value ? $t('filters.noMatch') : $t('expenses.empty')"
    />

    <template v-else>
      <UTable
        :data="expenses"
        :columns="columns"
        :loading="loading"
        class="hidden rounded-lg border border-default md:block"
      >
        <template #description-cell="{ row }">
          <NuxtLink
            :to="detailLink(row.original)"
            class="font-medium text-highlighted hover:underline"
          >
            {{ row.original.description }}
          </NuxtLink>
          <p
            v-if="row.original.vendor_name"
            class="text-xs text-muted"
          >
            {{ row.original.vendor_name }}
          </p>
        </template>
        <template #category-cell="{ row }">
          {{ categoryName(row.original.category?.name) }}
        </template>
        <template #paidDate-cell="{ row }">
          {{ paidDate(row.original) }}
        </template>
        <template #paidBy-cell="{ row }">
          {{ paidBy(row.original) }}
        </template>
        <template #paid-cell="{ row }">
          <div class="text-end">
            <MoneyDisplay
              :money="row.original.paid_amount"
              :base="row.original.base_paid_amount"
            />
          </div>
        </template>
        <template #receipt-cell="{ row }">
          <ExpenseReceiptCell
            :wedding-id="weddingId"
            :expense="row.original"
            :detail-link="detailLink(row.original)"
            @changed="load"
          />
        </template>
        <template #actions-cell="{ row }">
          <div class="flex justify-end gap-1">
            <UButton
              icon="i-lucide-pencil"
              color="neutral"
              variant="ghost"
              :aria-label="$t('common.editItem', { name: row.original.description })"
              @click="openForm(row.original)"
            />
            <UButton
              icon="i-lucide-trash-2"
              color="error"
              variant="ghost"
              :aria-label="$t('common.deleteItem', { name: row.original.description })"
              @click="askDelete(row.original)"
            />
          </div>
        </template>
      </UTable>

      <ul class="space-y-3 md:hidden">
        <li
          v-for="expense in expenses"
          :key="expense.id"
        >
          <UCard :ui="{ body: 'space-y-3 p-4 sm:p-4' }">
            <div class="flex items-start justify-between gap-3">
              <div class="min-w-0">
                <NuxtLink
                  :to="detailLink(expense)"
                  class="block truncate font-medium text-highlighted"
                >
                  {{ expense.description }}
                </NuxtLink>
                <p class="text-sm text-muted">
                  {{ categoryName(expense.category?.name) }}<template v-if="expense.vendor_name">
                    · {{ expense.vendor_name }}
                  </template>
                </p>
              </div>
            </div>

            <dl class="grid grid-cols-2 gap-x-3 gap-y-2 text-sm">
              <div>
                <dt class="text-xs text-muted">
                  {{ $t('expenses.fields.amountPaid') }}
                </dt>
                <dd>
                  <MoneyDisplay
                    :money="expense.paid_amount"
                    :base="expense.base_paid_amount"
                  />
                </dd>
              </div>
              <div class="text-end">
                <dt class="text-xs text-muted">
                  {{ $t('payments.fields.paidDate') }}
                </dt>
                <dd>{{ paidDate(expense) }}</dd>
              </div>
              <div class="col-span-2">
                <dt class="text-xs text-muted">
                  {{ $t('payments.fields.payer') }}
                </dt>
                <dd>{{ paidBy(expense) }}</dd>
              </div>
              <div class="col-span-2">
                <dt class="text-xs text-muted">
                  {{ $t('receipts.column') }}
                </dt>
                <dd>
                  <ExpenseReceiptCell
                    :wedding-id="weddingId"
                    :expense="expense"
                    :detail-link="detailLink(expense)"
                    @changed="load"
                  />
                </dd>
              </div>
            </dl>

            <div class="flex justify-end gap-1">
              <UButton
                :to="detailLink(expense)"
                :label="$t('expenses.payments')"
                icon="i-lucide-wallet"
                color="neutral"
                variant="soft"
                size="sm"
              />
              <UButton
                icon="i-lucide-pencil"
                color="neutral"
                variant="ghost"
                :aria-label="$t('common.editItem', { name: expense.description })"
                @click="openForm(expense)"
              />
              <UButton
                icon="i-lucide-trash-2"
                color="error"
                variant="ghost"
                :aria-label="$t('common.deleteItem', { name: expense.description })"
                @click="askDelete(expense)"
              />
            </div>
          </UCard>
        </li>
      </ul>

      <div
        v-if="total > perPage"
        class="flex justify-center"
      >
        <UPagination
          :page="list.page.value"
          :total="total"
          :items-per-page="perPage"
          @update:page="list.setPage"
        />
      </div>
    </template>

    <ExpenseFormModal
      v-model:open="formOpen"
      :wedding-id="weddingId"
      :categories="expenseCategories"
      :rates="lookups.rates.value"
      :payers="lookups.payers.value"
      :expense="editing"
      @saved="onSaved"
    />
  </div>
</template>
