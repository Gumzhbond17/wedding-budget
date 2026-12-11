/**
 * Shapes returned by the Laravel API Resources (backend/app/Http/Resources).
 *
 * Money is always a decimal STRING ("150000000.00"), never a number: DECIMAL(20,2) holds
 * values beyond Number.MAX_SAFE_INTEGER, and binary floats cannot represent most decimals.
 * Strings go straight to Intl.NumberFormat for display and back to the API unchanged; any
 * arithmetic stays on the server.
 */

export type CurrencyCode = 'LAK' | 'USD' | 'THB'

/** Decimal string with up to 2 decimals, e.g. "21850.50". */
export type DecimalString = string

/** Exchange rate as stored, DECIMAL(20,8), e.g. "21850.00000000". */
export type RateString = string

/** Calendar date "YYYY-MM-DD", no time zone. */
export type IsoDate = string

/** ISO 8601 timestamp with offset. */
export type IsoDateTime = string

export interface Money {
  amount: DecimalString
  currency: CurrencyCode
}

export interface OutstandingMoney extends Money {
  /** "estimated" while the invoice (actual_amount) is unknown. */
  basis: 'estimated' | 'actual'
}

export type WeddingStatus = 'planning' | 'completed'
export type CategoryType = 'revenue' | 'expense'
export type RevenueStatus = 'expected' | 'received'
export type ExpenseStatus = 'planned' | 'booked' | 'partially_paid' | 'paid' | 'cancelled'
export type PaymentMethod = 'cash' | 'bank_transfer' | 'other'
export type BudgetHealth = 'green' | 'amber' | 'red'

export interface User {
  id: number
  name: string
  email: string
}

export interface Wedding {
  id: number
  name: string
  wedding_date: IsoDate | null
  status: WeddingStatus
  base_currency: CurrencyCode
  budget_target: Money
  notes: string | null
  created_at: IsoDateTime | null
  updated_at: IsoDateTime | null
}

export interface Category {
  id: number
  type: CategoryType
  name: string
  /** In the wedding's base currency; expense categories only. */
  planned_amount: Money | null
}

/** Minimal category embedded in revenue and expense records. */
export interface CategorySummary {
  id: number
  type: CategoryType
  name: string
}

export interface ExchangeRate {
  id: number
  from_currency: CurrencyCode
  to_currency: CurrencyCode
  rate: RateString
  effective_date: IsoDate
}

export interface Revenue {
  id: number
  category_id: number
  category?: CategorySummary
  source: string
  amount: Money
  exchange_rate: RateString
  base_amount: Money
  status: RevenueStatus
  expected_date: IsoDate | null
  received_date: IsoDate | null
  payment_method: PaymentMethod | null
  notes: string | null
  created_at: IsoDateTime | null
  updated_at: IsoDateTime | null
}

/**
 * Who gave gift envelopes (Settings), referenced by envelopes by id. New weddings get the
 * defaults (backend GuestGroup::DEFAULT_NAMES), shown translated while unrenamed.
 */
export interface GuestGroup {
  id: number
  name: string
  /** On the list only: envelopes in this group, deleted ones included (in use: cannot be deleted). */
  envelopes_count?: number
  created_at: IsoDateTime | null
  updated_at: IsoDateTime | null
}

/** Who pays expenses (Settings), referenced by payments by id. Not a user account. */
export interface Payer {
  id: number
  name: string
  /** On the list only: payments made by this payer (in use: cannot be deleted). */
  payments_count?: number
  created_at: IsoDateTime | null
  updated_at: IsoDateTime | null
}

/**
 * Invitation card money from one guest; amount is always in the wedding's base currency.
 * Only the name is required: amount, group and date may be filled in later. Without an amount
 * or a date the envelope is a draft and counts in no total.
 */
export interface GiftEnvelope {
  id: number
  full_name: string
  amount: Money | null
  guest_group_id: number | null
  guest_group: { id: number, name: string } | null
  /** Groom's or bride's side; null while not specified. */
  side: WeddingSide | null
  received_date: IsoDate | null
  is_draft: boolean
  notes: string | null
  created_at: IsoDateTime | null
  updated_at: IsoDateTime | null
}

/**
 * meta.summary of the envelope list. count and total cover the whole wedding; drafts, groups,
 * ungrouped and sides follow every list filter except their own. Counts
 * include drafts; totals do not.
 */
export interface GiftEnvelopeSummary {
  count: number
  drafts: number
  total: Money
  /** The envelopes matching every list filter. */
  filtered: { count: number, total: Money }
  /** Every group of the wedding, in Settings order, zeros when unused. */
  groups: Array<{ id: number, name: string, count: number, total: Money }>
  /** Envelopes with no group yet. */
  ungrouped: { count: number, total: Money }
  /** Per side, always all three; `none`: side not specified. */
  sides: Record<WeddingSide | 'none', { count: number, total: Money }>
}

/** Which side of the couple an envelope came from (backend App\Enums\WeddingSide). */
export type WeddingSide = 'groom' | 'bride'

export interface Receipt {
  id: number
  original_name: string
  mime_type: string
  size: number
}

export interface ExpensePayment {
  id: number
  expense_id: number
  amount: Money
  exchange_rate: RateString
  base_amount: Money
  paid_date: IsoDate
  payment_method: PaymentMethod | null
  payer_id: number | null
  /** Absent on receipt responses, which do not load it. */
  payer?: { id: number, name: string } | null
  notes: string | null
  /** Up to RECEIPT_MAX_FILES files, in upload order. */
  receipts: Receipt[]
  created_at: IsoDateTime | null
  updated_at: IsoDateTime | null
}

export interface Expense {
  id: number
  category_id: number
  category?: CategorySummary
  description: string
  vendor_name: string | null
  currency: CurrencyCode
  exchange_rate: RateString
  estimated_amount: Money
  actual_amount: Money | null
  paid_amount: Money
  base_estimated_amount: Money
  base_actual_amount: Money | null
  base_paid_amount: Money
  outstanding_amount: OutstandingMoney
  is_overpaid: boolean
  status: ExpenseStatus
  due_date: IsoDate | null
  notes: string | null
  /** Present on GET /expenses/{id} only. */
  payments?: ExpensePayment[]
  /** Latest payment date; sent on the list only. */
  last_paid_date?: IsoDate | null
  created_at: IsoDateTime | null
  updated_at: IsoDateTime | null
}

export interface MoneyPair {
  /** Total in the original currency. */
  amount: Money
  /** The same records' snapshotted base-currency total. */
  base: Money
}

export interface Dashboard {
  as_of: IsoDate
  timezone: string
  base_currency: CurrencyCode
  summary: {
    budget_target: Money
    /** gift_envelopes is already included in received. */
    revenue: { expected: Money, received: Money, total: Money, gift_envelopes: Money }
    /** revenue.gift_envelopes split by side; the three add up to it. */
    gift_envelopes_by_side: Record<WeddingSide | 'none', Money>
    expenses: { estimated: Money, actual: Money, paid: Money, committed: Money }
    remaining_budget: Money
    net_cash_position: Money
    funding_gap: Money
    secured_gap: Money
    planned_total: Money
    unallocated_budget: Money
  }
  per_currency: Array<{
    currency: CurrencyCode
    revenue: Record<RevenueStatus, MoneyPair>
    expenses: Record<'estimated' | 'actual' | 'paid' | 'committed', MoneyPair>
  }>
  categories: Array<{
    id: number
    name: string
    planned: Money | null
    estimated: Money
    actual: Money
    paid: Money
    committed: Money
    /** Decimal string, 2 decimals; null without a plan. */
    used_percent: DecimalString | null
    health: BudgetHealth | null
  }>
  expense_breakdown: Array<{
    category_id: number
    name: string
    paid: Money
    share_percent: DecimalString
  }>
  /** Expense categories with committed spending but no planned budget (no health). */
  unplanned_spending: Array<{
    category_id: number
    name: string
    committed: Money
  }>
  cash_flow: Array<{
    /** "YYYY-MM" */
    month: string
    inflow: Money
    outflow: Money
    net: Money
    cumulative: Money
  }>
  upcoming_payments: Array<{
    expense_id: number
    description: string
    vendor_name: string | null
    category: { id: number, name: string }
    status: ExpenseStatus
    due_date: IsoDate
    outstanding_amount: OutstandingMoney
  }>
}

/** Single resource envelope. */
export interface ResourceResponse<T> {
  data: T
}

/** Collection without pagination (categories, payments). */
export interface CollectionResponse<T> {
  data: T[]
}

/** Laravel LengthAwarePaginator envelope. */
export interface PaginatedResponse<T> {
  data: T[]
  links: {
    first: string | null
    last: string | null
    prev: string | null
    next: string | null
  }
  meta: {
    current_page: number
    from: number | null
    last_page: number
    path: string
    per_page: number
    to: number | null
    total: number
  }
}

/** Body of a 422 response. */
export interface ValidationErrorBody {
  message: string
  errors: Record<string, string[]>
}

/** One line of a report breakdown, in the base currency. */
export interface ReportRow {
  amount: Money
  /** Records (revenues, envelopes or payments) in the line. */
  count: number
  /** Share of the section total, 2 decimals. */
  share_percent: DecimalString
}

/** GET /weddings/{id}/report: actual money only (received revenue, paid expenses). */
export interface Report {
  period: { from: IsoDate | null, to: IsoDate | null }
  base_currency: CurrencyCode
  totals: {
    /** Gift envelopes included. */
    revenue_received: Money
    gift_envelopes: Money
    expenses_paid: Money
    net: Money
  }
  revenue_by_category: Array<ReportRow & { id: number, name: string }>
  /** id and name null: envelopes with no group yet. Grouped by id, so a rename keeps one line. */
  gift_envelopes_by_group: Array<ReportRow & { id: number | null, name: string | null }>
  /** Only sides with envelopes in the period; side null: not specified. */
  gift_envelopes_by_side: Array<ReportRow & { side: WeddingSide | null }>
  expenses_by_category: Array<ReportRow & { id: number, name: string }>
  /** id and name null: payments without a payer. Grouped by id, so a rename keeps one line. */
  expenses_by_payer: Array<ReportRow & { id: number | null, name: string | null }>
}
