<script setup lang="ts">
import type { DropdownMenuItem, TableColumn } from '@nuxt/ui'
import type { GiftEnvelope, GiftEnvelopeSummary, PaginatedResponse, WeddingSide } from '~/types/api'

/**
 * Invitation card money, one row per guest. Amounts are in the base currency and count as
 * received revenue on the dashboard. Filters and page live in the URL like the other lists;
 * the totals per side and group are filter buttons, each counting the rows a click lists.
 *
 * Drafts (saved without an amount or a date) carry a badge and count in no total; the
 * summary links to them (?draft=1) so they can be completed.
 */
definePageMeta({
  layout: 'app',
  middleware: 'auth',
  validate: route => /^\d+$/.test(String(route.params.weddingId))
})

const { t, d } = useI18n()
const api = useApi()
const alert = useAlert()
const route = useRoute()
const router = useRouter()
const { format } = useCurrency()
const { weddingId, wedding } = useCurrentWedding()
const { exporting, exportCsv } = useCsvExport(weddingId)
// A spreadsheet to sort and sum, or a printable list; the whole wedding, filters not applied.
// The list's sort is sent so the file's rows and numbers come in the order on screen.
const exportItems = computed<DropdownMenuItem[]>(() => (['xlsx', 'pdf'] as const).map(format => ({
  label: t(format === 'xlsx' ? 'exports.excel' : 'exports.pdf'),
  icon: format === 'xlsx' ? 'i-lucide-file-spreadsheet' : 'i-lucide-file-text',
  onSelect: () => exportCsv('gift-envelopes', { format, sort: filters.value.sort }, format)
})))
const lookups = useWeddingLookups(weddingId)
const groupName = useGuestGroupName()

// Groups for the filter and the form; managed in Settings, so reloaded with the wedding.
watch(weddingId, () => lookups.loadGuestGroups().catch(() => { /* Toasted by useApi. */ }), { immediate: true })

useHead({ title: () => t('giftEnvelopes.title') })

const DATE = /^\d{4}-\d{2}-\d{2}$/
/** Sortable fields; each can run ascending or descending ("-" prefix in the URL and API). */
const SORT_FIELDS = ['created_at', 'full_name', 'amount', 'received_date'] as const
type SortField = typeof SORT_FIELDS[number]
/** Oldest first: the order the envelopes were entered. */
const DEFAULT_SORT = 'created_at'
const ALL = 'all'
/** Group filter value for envelopes with no group yet; same string as the API. */
const NO_GROUP = 'none'

function read(key: string): string | undefined {
  const value = route.query[key]

  return typeof value === 'string' && value !== '' ? value : undefined
}

// URL values are checked against the API's contract, so a hand-edited URL cannot make the
// list request fail with a 422 the page cannot show.
const filters = computed(() => {
  const group = read('guest_group_id')
  const side = read('side')
  const from = read('date_from')
  const to = read('date_to')
  const sort = read('sort')

  return {
    search: read('search')?.slice(0, 150),
    // "none" or any positive id: one of another wedding simply matches nothing.
    guest_group_id: group && (group === NO_GROUP || /^[1-9]\d{0,9}$/.test(group)) ? group : undefined,
    side: side && (SIDE_OPTIONS as readonly string[]).includes(side) ? side as SideOption : undefined,
    draft: read('draft') === '1' ? '1' : undefined,
    date_from: from && DATE.test(from) ? from : undefined,
    date_to: to && DATE.test(to) && (!from || !DATE.test(from) || to >= from) ? to : undefined,
    sort: sort && (SORT_FIELDS as readonly string[]).includes(sort.replace(/^-/, '')) ? sort : DEFAULT_SORT
  }
})

const page = computed(() => {
  const value = Number(read('page'))

  return Number.isInteger(value) && value > 1 ? value : 1
})

/** Page sizes offered under the list; the first is the default. The API allows up to 100. */
const PER_PAGE_OPTIONS = [20, 50, 100] as const
const perPageItems = PER_PAGE_OPTIONS.map(value => ({ value: value as number, label: String(value) }))

// From the URL like the filters, so a reload or a shared link keeps the page size. A value
// that is not offered falls back to the default rather than reach the API.
const perPage = computed<number>(() => {
  const value = Number(read('per_page'))

  return (PER_PAGE_OPTIONS as readonly number[]).includes(value) ? value : PER_PAGE_OPTIONS[0]
})

const hasFilters = computed(() => Boolean(filters.value.search || filters.value.guest_group_id || filters.value.side || filters.value.draft || filters.value.date_from || filters.value.date_to))

const apiQuery = computed(() => {
  const query: Record<string, string | number> = { page: page.value, per_page: perPage.value, sort: filters.value.sort }

  for (const key of ['search', 'guest_group_id', 'side', 'draft', 'date_from', 'date_to'] as const) {
    const value = filters.value[key]
    if (value !== undefined) {
      query[key] = value
    }
  }

  return query
})

/** Any filter change starts again at page 1. */
function setFilter(key: string, value: string | undefined): void {
  router.replace({ query: { ...route.query, [key]: value || undefined, page: undefined } })
}

function setPage(value: number): void {
  router.replace({ query: { ...route.query, page: value > 1 ? String(value) : undefined } })
}

/** A new page size starts again at page 1: the old page number may no longer exist. */
function setPerPage(value: number): void {
  router.replace({ query: { ...route.query, per_page: value === PER_PAGE_OPTIONS[0] ? undefined : String(value), page: undefined } })
}

// Search box: typed text updates the URL after a short pause, not on every key.
const searchText = ref(filters.value.search ?? '')
let searchTimer: ReturnType<typeof setTimeout> | undefined

watch(searchText, (text) => {
  clearTimeout(searchTimer)
  searchTimer = setTimeout(() => setFilter('search', text.trim() || undefined), 300)
})

watch(() => filters.value.search, (search) => {
  if ((search ?? '') !== searchText.value.trim()) {
    searchText.value = search ?? ''
  }
})

onBeforeUnmount(() => clearTimeout(searchTimer))

const groupFilterItems = computed(() => [
  { value: ALL, label: t('giftEnvelopes.allGroups') },
  ...lookups.guestGroups.value.map(group => ({ value: String(group.id), label: groupName(group.name) })),
  { value: NO_GROUP, label: groupName(null) }
])
const sideFilterItems = computed(() => [
  { value: ALL, label: t('giftEnvelopes.allSides') },
  ...SIDE_OPTIONS.map(side => ({ value: side, label: t(sideLabelKey(side)) }))
])
const sortItems = computed(() => SORT_FIELDS.map(value => ({ value, label: t(`giftEnvelopes.sort.${value}`) })))
const sortField = computed(() => filters.value.sort.replace(/^-/, '') as SortField)
const sortDescending = computed(() => filters.value.sort.startsWith('-'))

/** A new field keeps the chosen direction; the default sort is left out of the URL. */
function setSort(field: SortField, descending: boolean): void {
  const value = `${descending ? '-' : ''}${field}`
  setFilter('sort', value === DEFAULT_SORT ? undefined : value)
}

const envelopes = ref<GiftEnvelope[]>([])
const summary = ref<GiftEnvelopeSummary | null>(null)
const total = ref(0)
/** Number of the first row on this page (the API's meta.from), so numbering runs on across pages. */
const firstRow = ref(1)
const loading = ref(true)

/** "21–40 of 95" for the rows on screen. */
const range = computed(() => ({
  from: (page.value - 1) * perPage.value + 1,
  to: Math.min(page.value * perPage.value, total.value),
  total: total.value
}))

/** Only the latest request may fill the page: quick clicks on filters can answer out of order. */
let latestLoad = 0

async function load(): Promise<void> {
  const current = ++latestLoad
  loading.value = true

  try {
    const response = await api.get<PaginatedResponse<GiftEnvelope> & { meta: { summary: GiftEnvelopeSummary } }>(
      `/weddings/${weddingId.value}/gift-envelopes`,
      { query: apiQuery.value }
    )
    if (current !== latestLoad) {
      return
    }
    envelopes.value = response.data
    summary.value = response.meta.summary
    total.value = response.meta.total
    firstRow.value = response.meta.from ?? 1
  } catch {
    // Toasted by useApi.
  } finally {
    if (current === latestLoad) {
      loading.value = false
    }
  }
}

watch([weddingId, apiQuery], load, { immediate: true, deep: true })

/**
 * Groups with envelopes under the other filters, then "not specified". The active one stays
 * even at zero, so it can be clicked off again.
 */
const groupTotals = computed(() => {
  if (!summary.value) {
    return []
  }

  return [
    ...summary.value.groups.map(({ id, name, count, total }) => ({ value: String(id), name: groupName(name), count, total })),
    { value: NO_GROUP, name: groupName(null), ...summary.value.ungrouped }
  ].filter(group => group.count > 0 || group.value === filters.value.guest_group_id)
})

/** Groom's and bride's side always shown (a zero is informative); "not specified" only when used or active. */
const sideTotals = computed(() => {
  const sides = summary.value?.sides

  if (!sides) {
    return []
  }

  return SIDE_OPTIONS
    .filter(side => side !== NO_SIDE || sides.none.count > 0 || filters.value.side === NO_SIDE)
    .map(side => ({ side, ...sides[side] }))
})

function sideLabel(envelope: GiftEnvelope): string {
  return t(sideLabelKey(envelope.side))
}

/** Details not entered yet show a dash. */
const MISSING = '—'

function receivedOn(envelope: GiftEnvelope): string {
  return envelope.received_date ? d(dateForDisplay(envelope.received_date), 'short') : MISSING
}

function groupLabel(envelope: GiftEnvelope): string {
  return groupName(envelope.guest_group?.name)
}

function amountLabel(envelope: GiftEnvelope): string {
  return envelope.amount ? format(envelope.amount) : MISSING
}

const columns = computed<TableColumn<GiftEnvelope>[]>(() => [
  { id: 'rowNumber', header: t('common.rowNumber'), cell: ({ row }) => h('span', { class: 'text-muted tabular-nums' }, firstRow.value + row.index) },
  { accessorKey: 'full_name', header: t('giftEnvelopes.fields.fullName') },
  { id: 'group', header: t('giftEnvelopes.fields.group') },
  { id: 'side', header: t('giftEnvelopes.fields.side') },
  { id: 'date', header: t('revenues.fields.receivedDate') },
  { accessorKey: 'notes', header: t('giftEnvelopes.fields.description') },
  { id: 'amount', header: () => h('span', { class: 'block text-end' }, t('fields.amount')) },
  { id: 'actions', header: () => h('span', { class: 'sr-only' }, t('common.actions')) }
])

// Dialogs
const formOpen = ref(false)
const editing = ref<GiftEnvelope | null>(null)
/** The date of the last envelope saved, so a batch typed later keeps its day. */
const lastDate = ref<string | null>(null)
const defaultDate = computed(() => lastDate.value ?? wedding.value?.wedding_date ?? todayInAppTimezone())
/** The group of the last envelope saved, suggested for the next one. */
const lastGroupId = ref<number | null>(null)
/** The side of the last envelope saved: a batch is usually one family's stack of cards. */
const lastSide = ref<WeddingSide | null>(null)

function openForm(envelope: GiftEnvelope | null): void {
  editing.value = envelope
  formOpen.value = true
}

async function onSaved(envelope: GiftEnvelope): Promise<void> {
  // A draft saved without a date keeps the previous suggestion.
  lastDate.value = envelope.received_date ?? lastDate.value
  lastGroupId.value = envelope.guest_group_id
  lastSide.value = envelope.side
  // Toast mode: the form may stay open for the next envelope, and must keep the focus.
  await Promise.all([alert.success(t('giftEnvelopes.saved', { name: envelope.full_name }), undefined, { toast: true }), load()])
}

async function askDelete(envelope: GiftEnvelope): Promise<void> {
  const deleted = await alert.confirmDestructive({
    title: t('giftEnvelopes.deleteTitle', { name: envelope.full_name }),
    text: t('giftEnvelopes.deleteDescription'),
    confirmLabel: t('common.delete'),
    action: async () => {
      await api.delete(`/weddings/${weddingId.value}/gift-envelopes/${envelope.id}`, { expectedStatuses: DIALOG_ERROR_STATUSES })
    }
  })

  if (deleted) {
    await Promise.all([alert.success(t('giftEnvelopes.deleted')), load()])
  }
}
</script>

<template>
  <div class="space-y-4">
    <div class="flex flex-wrap items-center justify-between gap-3">
      <div>
        <h1 class="text-2xl font-semibold text-highlighted">
          {{ $t('giftEnvelopes.title') }}
        </h1>
        <p class="text-sm text-muted">
          {{ $t('giftEnvelopes.help', { currency: wedding?.base_currency ?? '' }) }}
        </p>
      </div>
      <div class="flex flex-wrap gap-2">
        <UDropdownMenu
          :items="exportItems"
          :disabled="exporting !== null || summary?.count === 0"
        >
          <UButton
            icon="i-lucide-download"
            trailing-icon="i-lucide-chevron-down"
            :label="$t('exports.giftEnvelopes')"
            color="neutral"
            variant="outline"
            :loading="exporting === 'gift-envelopes'"
            :disabled="exporting !== null || summary?.count === 0"
          />
        </UDropdownMenu>
        <UButton
          icon="i-lucide-plus"
          :label="$t('giftEnvelopes.add')"
          @click="openForm(null)"
        />
      </div>
    </div>

    <!-- Totals of the filtered list, then per side and per group. Shown while the wedding has
         any envelope, so a filter that matches nothing can still be clicked off. -->
    <UCard
      v-if="summary && summary.count > 0"
      :ui="{ body: 'p-4 sm:p-4' }"
    >
      <div class="flex flex-wrap items-baseline justify-between gap-2">
        <p class="text-sm text-muted">
          {{ hasFilters
            ? $t('giftEnvelopes.filteredCount', { count: summary.filtered.count, total: summary.count })
            : $t('giftEnvelopes.totalCount', { count: summary.count }, summary.count) }}
        </p>
        <p class="text-2xl font-semibold text-highlighted tabular-nums">
          {{ format(summary.filtered.total) }}
        </p>
      </div>
      <!-- Per side first: the split the two families settle between them. A tile filters the
           list to that side; clicking the active one shows every side again. -->
      <div class="mt-3 grid gap-2 sm:grid-cols-3">
        <button
          v-for="item in sideTotals"
          :key="item.side"
          type="button"
          class="rounded-md border px-3 py-2 text-start transition-colors"
          :class="filters.side === item.side ? 'border-primary bg-primary/10' : 'border-default hover:bg-elevated'"
          :aria-pressed="filters.side === item.side"
          @click="setFilter('side', filters.side === item.side ? undefined : item.side)"
        >
          <span class="block text-sm text-muted">
            {{ $t(sideLabelKey(item.side)) }} · {{ item.count }}
          </span>
          <span class="block text-lg font-semibold tabular-nums text-highlighted">{{ format(item.total) }}</span>
        </button>
      </div>
      <!-- Per group, same behaviour. The negative margin keeps the text aligned with the card
           while the hover and active background extends past it. -->
      <ul
        v-if="groupTotals.length > 0"
        class="mt-3 grid gap-x-6 gap-y-0.5 border-t border-default pt-3 text-sm sm:grid-cols-2 lg:grid-cols-3"
      >
        <li
          v-for="group in groupTotals"
          :key="group.value"
          class="-mx-2"
        >
          <button
            type="button"
            class="flex w-full items-baseline justify-between gap-3 rounded-md px-2 py-1 text-start transition-colors"
            :class="filters.guest_group_id === group.value ? 'bg-primary/10 ring ring-inset ring-primary' : 'hover:bg-elevated'"
            :aria-pressed="filters.guest_group_id === group.value"
            @click="setFilter('guest_group_id', filters.guest_group_id === group.value ? undefined : group.value)"
          >
            <span class="min-w-0 text-muted">{{ group.name }} · {{ group.count }}</span>
            <span class="shrink-0 tabular-nums text-highlighted">{{ format(group.total) }}</span>
          </button>
        </li>
      </ul>
      <!-- Drafts count in no total; this toggles the list to them so they can be completed. -->
      <div
        v-if="summary.drafts > 0 || filters.draft"
        class="mt-3"
      >
        <UButton
          :icon="filters.draft ? 'i-lucide-x' : 'i-lucide-file-pen-line'"
          :label="filters.draft ? $t('giftEnvelopes.showAll') : $t('giftEnvelopes.draftsToComplete', { count: summary.drafts }, summary.drafts)"
          color="warning"
          variant="soft"
          size="sm"
          @click="setFilter('draft', filters.draft ? undefined : '1')"
        />
      </div>
    </UCard>

    <!-- Six equal columns in one row from desktop width, two per row on phones (search on
         its own). Date ranges use the placeholder instead of a label above, so every control
         has the same height. The clear button sits outside the grid so the columns stay equal. -->
    <div class="flex items-start gap-2">
      <div class="grid min-w-0 flex-1 grid-cols-2 gap-2 lg:grid-cols-6">
        <UInput
          v-model="searchText"
          icon="i-lucide-search"
          :placeholder="$t('giftEnvelopes.search')"
          :aria-label="$t('giftEnvelopes.search')"
          class="col-span-2 w-full lg:col-span-1"
        />
        <Select2Input
          :model-value="filters.guest_group_id ?? ALL"
          :items="groupFilterItems"
          :aria-label="$t('giftEnvelopes.fields.group')"
          class="w-full"
          @update:model-value="setFilter('guest_group_id', $event === ALL ? undefined : $event)"
        />
        <Select2Input
          :model-value="filters.side ?? ALL"
          :items="sideFilterItems"
          :aria-label="$t('giftEnvelopes.fields.side')"
          class="w-full"
          @update:model-value="setFilter('side', $event === ALL ? undefined : $event)"
        />
        <!-- Sort field, then a button flipping ascending / descending. -->
        <div class="col-span-2 flex min-w-0 gap-1 lg:col-span-1">
          <Select2Input
            :model-value="sortField"
            :items="sortItems"
            :aria-label="$t('giftEnvelopes.sortLabel')"
            class="min-w-0 flex-1"
            @update:model-value="setSort($event as SortField, sortDescending)"
          />
          <UButton
            :icon="sortDescending ? 'i-lucide-arrow-down-wide-narrow' : 'i-lucide-arrow-up-narrow-wide'"
            color="neutral"
            variant="outline"
            :aria-label="$t(sortDescending ? 'giftEnvelopes.sortDescending' : 'giftEnvelopes.sortAscending')"
            :title="$t(sortDescending ? 'giftEnvelopes.sortDescending' : 'giftEnvelopes.sortAscending')"
            class="shrink-0"
            @click="setSort(sortField, !sortDescending)"
          />
        </div>
        <DateInput
          :model-value="filters.date_from ?? ''"
          :max="filters.date_to"
          :placeholder="$t('filters.from', { field: $t('revenues.fields.receivedDate') })"
          :aria-label="$t('filters.from', { field: $t('revenues.fields.receivedDate') })"
          clearable
          @update:model-value="setFilter('date_from', $event || undefined)"
        />
        <DateInput
          :model-value="filters.date_to ?? ''"
          :min="filters.date_from"
          :placeholder="$t('filters.to', { field: $t('revenues.fields.receivedDate') })"
          :aria-label="$t('filters.to', { field: $t('revenues.fields.receivedDate') })"
          clearable
          @update:model-value="setFilter('date_to', $event || undefined)"
        />
      </div>
      <UButton
        v-if="hasFilters"
        icon="i-lucide-x"
        color="neutral"
        variant="ghost"
        :aria-label="$t('filters.clear')"
        :title="$t('filters.clear')"
        class="shrink-0"
        @click="router.replace({ query: {} })"
      />
    </div>

    <USkeleton
      v-if="loading && envelopes.length === 0"
      class="h-48"
    />

    <UEmpty
      v-else-if="envelopes.length === 0"
      icon="i-lucide-mail"
      :title="hasFilters ? $t('filters.noMatch') : $t('giftEnvelopes.empty')"
      :description="hasFilters ? undefined : $t('giftEnvelopes.emptyHelp')"
    />

    <template v-else>
      <!-- Tablet and desktop: table. -->
      <UTable
        :data="envelopes"
        :columns="columns"
        :loading="loading"
        class="hidden rounded-lg border border-default md:block"
      >
        <template #full_name-cell="{ row }">
          <div class="flex items-center gap-2">
            <span class="font-medium text-highlighted">{{ row.original.full_name }}</span>
            <UBadge
              v-if="row.original.is_draft"
              :label="$t('giftEnvelopes.draft')"
              color="warning"
              variant="subtle"
              size="sm"
            />
          </div>
        </template>
        <template #group-cell="{ row }">
          <UBadge
            :label="groupLabel(row.original)"
            color="neutral"
            :variant="row.original.guest_group ? 'subtle' : 'outline'"
          />
        </template>
        <template #side-cell="{ row }">
          <UBadge
            :label="sideLabel(row.original)"
            :color="row.original.side ? 'primary' : 'neutral'"
            :variant="row.original.side ? 'subtle' : 'outline'"
          />
        </template>
        <template #date-cell="{ row }">
          {{ receivedOn(row.original) }}
        </template>
        <template #notes-cell="{ row }">
          <span class="line-clamp-2 max-w-64 whitespace-normal text-muted">{{ row.original.notes }}</span>
        </template>
        <template #amount-cell="{ row }">
          <div
            class="text-end font-medium tabular-nums"
            :class="row.original.amount ? 'text-highlighted' : 'text-dimmed'"
          >
            {{ amountLabel(row.original) }}
          </div>
        </template>
        <template #actions-cell="{ row }">
          <div class="flex justify-end gap-1">
            <UButton
              icon="i-lucide-pencil"
              color="neutral"
              variant="ghost"
              :aria-label="$t('common.editItem', { name: row.original.full_name })"
              @click="openForm(row.original)"
            />
            <UButton
              icon="i-lucide-trash-2"
              color="error"
              variant="ghost"
              :aria-label="$t('common.deleteItem', { name: row.original.full_name })"
              @click="askDelete(row.original)"
            />
          </div>
        </template>
      </UTable>

      <!-- Phones: cards. -->
      <ul class="space-y-3 md:hidden">
        <li
          v-for="envelope in envelopes"
          :key="envelope.id"
        >
          <UCard :ui="{ body: 'space-y-2 p-4 sm:p-4' }">
            <div class="flex items-start justify-between gap-3">
              <div class="min-w-0">
                <div class="flex items-center gap-2">
                  <p class="truncate font-medium text-highlighted">
                    {{ envelope.full_name }}
                  </p>
                  <UBadge
                    v-if="envelope.is_draft"
                    :label="$t('giftEnvelopes.draft')"
                    color="warning"
                    variant="subtle"
                    size="sm"
                  />
                </div>
                <p class="text-sm text-muted">
                  {{ sideLabel(envelope) }} · {{ groupLabel(envelope) }} · {{ receivedOn(envelope) }}
                </p>
              </div>
              <p
                class="shrink-0 font-medium tabular-nums"
                :class="envelope.amount ? 'text-highlighted' : 'text-dimmed'"
              >
                {{ amountLabel(envelope) }}
              </p>
            </div>
            <p
              v-if="envelope.notes"
              class="text-sm text-muted"
            >
              {{ envelope.notes }}
            </p>
            <div class="flex justify-end gap-1">
              <UButton
                icon="i-lucide-pencil"
                color="neutral"
                variant="ghost"
                :aria-label="$t('common.editItem', { name: envelope.full_name })"
                @click="openForm(envelope)"
              />
              <UButton
                icon="i-lucide-trash-2"
                color="error"
                variant="ghost"
                :aria-label="$t('common.deleteItem', { name: envelope.full_name })"
                @click="askDelete(envelope)"
              />
            </div>
          </UCard>
        </li>
      </ul>

      <!-- Page size on the left, pages on the right; stacked on phones. The size picker stays
           visible on a single page so a smaller size can still be chosen. -->
      <div class="flex flex-col items-center gap-3 sm:flex-row sm:justify-between">
        <div class="flex items-center gap-2 text-sm text-muted">
          <span>{{ $t('filters.perPage') }}</span>
          <USelect
            :model-value="perPage"
            :items="perPageItems"
            :aria-label="$t('filters.perPage')"
            size="sm"
            class="w-20"
            @update:model-value="setPerPage(Number($event))"
          />
          <span>{{ $t('filters.range', range) }}</span>
        </div>
        <UPagination
          v-if="total > perPage"
          :page="page"
          :total="total"
          :items-per-page="perPage"
          @update:page="setPage"
        />
      </div>
    </template>

    <GiftEnvelopeFormModal
      v-model:open="formOpen"
      :wedding-id="weddingId"
      :envelope="editing"
      :default-date="defaultDate"
      :groups="lookups.guestGroups.value"
      :default-group-id="lastGroupId"
      :default-side="lastSide"
      @saved="onSaved"
    />
  </div>
</template>
