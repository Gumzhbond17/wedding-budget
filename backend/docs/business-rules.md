# Business rules

Decisions agreed during development. Code and tests must follow this file; change it
first when a rule changes. Schema-level guarantees are in `database/ERD.md`.

## Currencies and exchange rates

- Supported currencies: LAK (default base), USD, THB (`App\Enums\Currency`).
- Each wedding has one `base_currency`. Dashboard totals are always in it.
- **Rates are stored foreign → base only**: `from_currency` is a non-base currency and
  `to_currency` must equal the wedding's `base_currency`. Meaning: 1 `from_currency` = `rate` base.
  No inverse or cross rates are derived.
- **Rate is always > 0** (validation and DB `CHECK`).
- One rate per pair per `effective_date`.
- **Same currency as base → rate 1**, without a rate lookup.
- **Lookup**: the latest rate with `effective_date` on or before the transaction date.
  **Never fall back to a later rate.** If none exists, the save fails with a 422 validation
  error that names the currency pair and the date (`App\Exceptions\MissingExchangeRateException`).
- **`base_currency` can only change** while the wedding has no revenues, expenses or gift
  envelopes (soft-deleted ones included) and no exchange rates. Rates point to the old base, so the user
  deletes them first; nothing is deleted implicitly.

## Rate snapshots

- On save, each record stores `exchange_rate` and its `base_*` amounts. The backend computes
  both; client-sent values are never accepted (not fillable).
- Snapshots are immutable history: editing or deleting a rate in Settings never changes
  an existing record.
- Transaction date used for the lookup, and when a new snapshot is taken:

| Record | Transaction date | New snapshot when | Amount-only edits |
|---|---|---|---|
| Revenue | `received_date`, else `expected_date`, else the save date | currency or that date changes (incl. expected → received) | reuse the stored rate |
| Expense (estimated / actual) | save date (creation day) | currency changes | reuse the stored rate, incl. setting `actual_amount` |
| Expense payment | `paid_date` | `paid_date` changes | reuse the stored rate |

- A `received` revenue requires `received_date`.

## Rounding

- `base = amount × rate`, multiplied at full precision with BCMath (`BcMath\Number`), never floats.
- Rounded once, **half away from zero, to 2 decimals** for `DECIMAL(20,2)` storage
  (0.005 → 0.01). Rates are used as stored (`DECIMAL(20,8)`) and never re-rounded.
- Totals are SUMs of stored base amounts and are never converted again, so a total always
  equals the sum of its lines.
- Display rounding (0 decimals for LAK) happens only in the frontend.
- Single implementation: `App\Services\CurrencyConversionService::convert()`.

## Expenses and payments

- **Same-currency payments**: a payment's currency must equal its expense's currency
  (422 validation error; composite FK in the DB). An expense's currency cannot change once
  it has payments.
- **Only one write path**: `App\Actions\Expenses\ManageExpensePayment` creates, updates and
  deletes payments, in one transaction with the expense row locked. It keeps the cached
  `paid_amount` / `base_paid_amount` equal to `SUM()` of the payments.
- **Status**: `planned`, `booked`, `cancelled` are set by the user. `partially_paid` and `paid`
  are derived from payments:
  - paid ≥ `actual_amount` → `paid`;
  - 0 < paid < actual, or any payment while `actual_amount` is unknown → `partially_paid`;
  - last payment removed → back to the user status, or `booked` if the status was derived;
  - `cancelled` stays `cancelled` whatever is paid.
- **Derived in the expense's own currency** (`paid_amount` vs `actual_amount`), never from
  base amounts, so exchange-rate movements cannot make a fully paid expense look over- or
  underpaid. Base amounts are only for dashboard totals.
- **Overpayment** (paid > actual) is accepted: status `paid`, `is_overpaid` = true.
- **Outstanding** = (`actual_amount`, or `estimated_amount` until the actual is set) − paid,
  never below 0, in the expense currency.
- **Cancelled expenses**: their payments still count as paid (forfeited deposit), but
  outstanding = 0, and they are excluded from upcoming payments and commitments on the dashboard.
- **Quick entry (decided 2026-11-23)**: the expense form records an expense once it is paid. It
  has one amount (the amount actually paid, sent as both `estimated_amount` and `actual_amount`)
  and a `paid_date`; no estimate, status or due date. When `paid_date` is sent, `ManageExpense`
  creates (or, on edit, updates) the expense's single payment of `actual_amount` on that date in
  the same transaction, through `ManageExpensePayment`, so the status derives to `paid`.
  `actual_amount` must then be > 0 and `paid_date` not in the future. An edit with `paid_date`
  on an expense with several payments fails with 422 on `paid_date`; those are edited per
  payment. The API still accepts estimates, due dates and statuses without `paid_date`.
- **Who paid (decided 2026-11-23)**: each wedding has a payer list managed in Settings
  (`/api/v1/weddings/{wedding}/payers`, e.g. the groom, the bride's mother; not user accounts,
  only the wedding owner logs in). Each payment has an optional `payer_id`, so the report groups
  by id and a rename keeps every payment and report line together.
  - Names are unique per wedding (case-insensitive), max 100. A payer still used by payments
    (soft-deleted expenses included) cannot be deleted: 409 `payer_in_use`, RESTRICT foreign key.
  - `ManageExpensePayment` checks that `payer_id` belongs to the expense's wedding (payments carry
    no `wedding_id`, so no foreign key can); a foreign or missing id gets the same 422 message.
  - Quick entry sends `payer_id` with `paid_date` and it is stored on the single payment; sent
    without `paid_date` it is ignored. The expense form can add a new payer by typing its name.
  - Shown in the expense list and page, exported in the CSV (`Payer ID`, `Payer`) and filterable
    with `?payer_id=`.- **Expense list**: each row has `last_paid_date` (latest payment). `date_from` / `date_to` keep
  expenses with at least one payment in the range; sortable by `base_paid_amount` and
  `last_paid_date`. The SPA list and expense page show only the amount paid and the paid date.
  The list, create and update responses embed the payments (with receipt metadata), so the SPA
  adds, views or removes a quick-entry expense's receipts from the list, and adds them from the
  form. The form uploads them after the save, one request per file; a failed upload only warns.
- **Receipts per payment** (decided 2026-12-01): a payment holds up to 5 files
  (`ManageExpensePayment::MAX_RECEIPTS`, rows in `expense_payment_receipts`, upload order). Each
  upload adds one file; past the limit the API answers 422 on `receipt` and keeps no file. Files
  are removed one at a time. The SPA shows the images one at a time in a PhotoSwipe gallery
  (swipe / arrow keys); PDFs are listed as downloads. The single `receipt_*` columns of
  `expense_payments` were moved into this table by migration.

## Gift envelopes

Money guests put in their invitation card envelope, one row per guest
(`App\Actions\GiftEnvelopes\ManageGiftEnvelope`, `/api/v1/weddings/{wedding}/gift-envelopes`).
Added as an approved exception to the MVP "no guests" scope: gift records only, no guest list,
RSVP or seating.

- Fields: `full_name` (required), `amount` (empty or > 0), `guest_group_id`, `received_date`, `notes`;
  all but the name are optional (decided 2026-11-24), so a stack of cards can be typed by name
  first and completed later.
- **One envelope per full name per wedding** (decided 2026-11-25): a second envelope with the
  same `full_name` is refused with a 422 on `full_name`, on create and on rename. The name is
  whitespace-squished before the check and stored that way; the comparison follows the column's
  case-insensitive collation. Soft-deleted envelopes do not count, and other weddings do not count.
  Enforced in the Form Requests only (no unique index), so rows saved before this rule stay as
  they are until edited.
- **Drafts**: an envelope with no `amount` or no `received_date` (`is_draft` in the API,
  `GiftEnvelope::counted()` / `drafts()` scopes) counts in no total: not the dashboard, cash flow,
  report or summary totals. A date is needed too because an envelope counted in received but
  missing from the monthly cash flow would make the cumulative stop matching net cash position.
  Summary counts include drafts (`meta.summary.drafts` says how many). A missing group does not
  make a draft: the envelope counts, under "not specified" (`meta.summary.ungrouped`, report row
  with `id` and `name` null).
- **Always in the wedding's `base_currency`**: no currency, rate or `base_amount` columns, so there
  is no snapshot. Any envelope (soft-deleted included) locks `base_currency`, like revenues and
  expenses.
- **Guest groups** are a per-wedding list managed in Settings (decided 2026-11-24, replacing the
  fixed `GuestGroup` enum): `/api/v1/weddings/{wedding}/guest-groups`, like payers. New weddings
  get `GuestGroup::DEFAULT_NAMES` (Groom's family, Bride's family, Relatives, Friends,
  Colleagues, Neighbors, Other) as editable rows, in English; the frontend translates them while
  unrenamed, like default categories. Existing weddings got the same rows by migration, each
  envelope keeping its former group.
  - Names are unique per wedding (case-insensitive). Envelopes reference a group by id, so a
    rename keeps every envelope, summary and report line.
  - Delete is refused (409 `guest_group_in_use`) while any envelope, trashed ones included, uses
    the group; the RESTRICT foreign key is the check. Nothing is moved silently.
  - An envelope may only use a group of its own wedding (validation; another wedding's id is
    refused like an unknown one).
- **Side** (decided 2026-11-30): `side` is `groom`, `bride` or null ("not specified"),
  `App\Enums\WeddingSide`. A field of its own, separate from the guest group, so one group
  (e.g. Friends) can hold envelopes of both sides. Existing envelopes were not guessed from their
  group name: they start with no side, and the default groups "Groom's family" / "Bride's family"
  stay as they are. A missing side does not make a draft.
  - Reported per side in: the list's `meta.summary.sides` (`groom`, `bride`, `none`, always all
    three; counts include drafts, totals do not); the report's `gift_envelopes_by_side` (only
    sides with envelopes in the period, `side` null = not specified, share of revenue received,
    like the group rows); the dashboard's `summary.gift_envelopes_by_side` (`groom`, `bride`,
    `none`, adding up to `revenue.gift_envelopes`); the XLSX/PDF exports (`Side` column; PDF
    subtotals per side under the total).
  - The per-group and per-side sections come from one `GROUP BY (group, side)` folded both ways,
    so they always add up to the same envelope total and the report and dashboard keep their
    fixed query counts.
- **Counted as received revenue** on the dashboard: in `revenue.received` and `revenue.total`, in the
  base currency's per-currency `received` row, and in the cash-flow inflow by `received_date`, so
  net cash position and the gaps include them. `revenue.gift_envelopes` shows their part of received.
  Envelopes have no revenue category.
- An expected "Guest Gifts" revenue is an estimate. Once envelopes are recorded, the user lowers or
  deletes that estimate; it is never reduced automatically, so it would otherwise count twice in
  `revenue.total` and the funding gap.
- The list (`?search=&guest_group_id=&side=&draft=&date_from=&date_to=&sort=&per_page=`; `side`
  is `groom`, `bride` or `none`; `guest_group_id` is an id, or `none` for no group yet; `draft=1`
  drafts only, `draft=0` complete only) returns `meta.summary`:
  - `count` and `total`: the whole wedding, filters not applied. `filtered`: the same for the
    filtered list.
  - `groups` (every group of the wedding, in Settings order), `ungrouped`, `sides` and `drafts`
    follow every filter except their own (decided 2026-12-11, replacing "filters not applied").
    On the page each line is a filter button, so its count is the number of rows a click lists.
  - Search matches any part of the full name; `%` and `_` match literally.
- Soft deleted; trashed envelopes are excluded from every total and export.
- Export (decided 2026-11-25, replacing CSV): `GET /api/v1/weddings/{wedding}/exports/gift-envelopes?format=xlsx|pdf`
  (`format` required), same authorization, rate limit, file naming and soft-delete rules as the
  CSV exports, amounts in the base currency, whole wedding (list filters not applied).
  - **Order and numbering** (decided 2026-11-30): optional `sort` takes the list's values
    (default `created_at`, oldest first: the order envelopes were entered, decided 2026-11-30); the frontend sends the list's current sort. Rows
    are numbered 1, 2, 3… in that order, like the list's "No." column. The database id is not
    exported (it does not count from 1 and has gaps).
  - **Font** (decided 2026-11-30, replacing Google Sans in the XLSX and Dhyana in the PDF):
    both files use **Phetsarath OT**, the official Lao font the app shows. The backend keeps TTF
    copies (Regular, Bold, Italic, BoldItalic) in `resources/fonts/phetsarath-ot` with the OFL
    license: mPDF cannot read the frontend's woff2 files, and the backend never reads the
    frontend's folder.
  - **XLSX** (OpenSpout, streamed), **entirely in Lao and set in Phetsarath OT** (decided
    2026-11-30), whatever the app language; text in `lang/lo/exports.php`. Sheet `ຊອງຂອງຂວັນ`;
    columns `ລຳດັບ` (row number), `ຊື່ ແລະ ນາມສະກຸນ`, `ກຸ່ມແຂກ` (a default group in Lao, a renamed or
    custom one as typed), `ຝ່າຍ` (`ຝ່າຍເຈົ້າບ່າວ` / `ຝ່າຍເຈົ້າສາວ`), `ໄດ້ຮັບວັນທີ` (date cell,
    shown `dd/mm/yyyy`), `ຈຳນວນເງິນ (<base>)` (number cell, display format `#,##0` for
    0-decimal currencies, else `#,##0.00`; an amount over 15 significant digits is written as
    text so Excel cannot alter it), `ລາຍລະອຽດ`, `ສະບັບຮ່າງ` (`ແມ່ນ`/`ບໍ່`). Missing details are
    empty cells. Text is always written as a string cell, never a formula, so no `'` prefix is
    needed. Every cell style names Phetsarath OT (OpenSpout does not merge a style with its
    fallback, so a style without the name would be Arial). An XLSX cannot embed a font: Excel
    shows Phetsarath OT where it is installed and substitutes another font elsewhere.
  - **PDF** (mPDF, A4), **entirely in Lao** (decided 2026-11-30, text in `lang/lo/exports.php`):
    columns `ລຳດັບ`, `ຊື່ ແລະ ນາມສະກຸນ` (drafts tagged `ສະບັບຮ່າງ`), `ຈຳນວນເງິນ (<base>)`,
    `ກຸ່ມແຂກ` (a default group in Lao, as in the XLSX), `ຝ່າຍ`; date and notes are left out (the
    XLSX has them). Then the total of counted envelopes, how many drafts were left out, and
    the subtotal per side (`ຝ່າຍເຈົ້າບ່າວ`, `ຝ່າຍເຈົ້າສາວ`, `ບໍ່ໄດ້ລະບຸຝ່າຍ`). Amounts are the stored value with thousands separators, never
    rounded; for a 0-decimal currency a `.00` fraction is dropped (a non-zero one is kept). The
    PDF embeds Phetsarath OT as its default font and for every Lao run (OpenType shaping on);
    text in another script (Thai, Chinese) still falls back to an mPDF font that has its glyphs.
    Lao dictionary line-breaking is off (it showed gaps between syllables). All user text is HTML-escaped.

## Dashboard

Implemented by `App\Services\DashboardSummaryService` (`GET /api/v1/weddings/{wedding}/dashboard`).

- All totals are in the wedding's base currency and are SQL `SUM`s of the stored `base_*`
  snapshots, never re-converted. Soft-deleted revenues and expenses (and payments of soft-deleted
  expenses) are excluded everywhere.
- A fixed number of queries (5), whatever the number of records; no record rows are loaded
  except the upcoming-payments list itself.
- **Cancelled expenses** count only what was paid on them (forfeited deposit): their estimated,
  actual and committed figures equal their paid amount, and the rest of their balance is dropped.
  They never appear in upcoming payments.
- **Committed** = `actual_amount`, or `estimated_amount` until the actual is known
  (cancelled: paid amount).

| Figure | Definition |
|---|---|
| Revenue expected / received / total | SUM `base_amount` by status, plus gift envelope amounts in received; total = expected + received |
| Gift envelopes | SUM of envelope `amount` (already part of received) |
| Expenses estimated / actual / paid / committed | SUM of the base columns, cancelled rule above; paid includes overpayments as paid |
| Remaining budget | `budget_target` − actual expenses (may be negative) |
| Net cash position | received revenue − paid expenses |
| Funding gap ("if all pledges arrive") | committed expenses − (expected + received revenue). Positive = money still missing, negative = surplus |
| Secured gap ("money received only") | committed expenses − received revenue; pledges not yet received are ignored. Positive = money still missing, negative = surplus |
| Unallocated budget | `budget_target` − SUM of expense categories' `planned_amount` (may be negative) |

- **Per-currency breakdown**: the same revenue and expense figures per original currency, with
  their base equivalent. Every supported currency is listed, with zeros when unused.
- **Budget vs actual per expense category**: planned, estimated, actual, paid and committed.
  `used_percent` = committed / planned (2 decimals, `null` without a plan). **Health** compares
  committed with planned: green < 90%, amber 90–100% (both inclusive), red > 100%; no plan → no
  health; a plan of 0 is red as soon as anything is committed.
- **Unplanned spending**: expense categories with committed > 0 and no plan (`planned_amount`
  null). They have no health and are never listed as over budget; a plan of 0 is a plan (red).
- **Expense breakdown**: paid per category (categories with nothing paid omitted), largest paid
  first (ties by name), with a share of total paid rounded per slice to 2 decimals (shares may add
  up to 99.99–100.01). Paid, not committed, since 2026-11-23 (actual-money report below).
- **Actual-money report (decided 2026-11-23)**: the SPA dashboard shows only received revenue
  (gift envelopes included), paid expenses, net cash position, the paid breakdown, monthly cash
  flow and the per-currency received / paid rows. Expected revenue, estimates, outstanding
  balances, budget target, gaps, unallocated budget, upcoming payments and category health are
  still computed by the API but not shown.
- **Monthly cash flow**: inflow = received revenue and gift envelopes by `received_date`; outflow = payments by
  `paid_date` at their own rate snapshot (payments on cancelled expenses included). Months
  between the first and last movement are filled with zeros; `cumulative` ends at the net cash
  position.
- **Upcoming payments**: expenses not cancelled, `due_date` from today to today + 30 days
  (inclusive), with an outstanding balance > 0; sorted by `due_date`. Outstanding is in the
  expense currency, `basis` `estimated` while `actual_amount` is null. Overdue balances are not
  part of this list.
- **"Today"** is the calendar date in `Asia/Vientiane`, whatever the server time zone.

## Revenue and expense report

Implemented by `App\Services\FinancialReportService` (`GET /api/v1/weddings/{wedding}/report`,
CSV at `/exports/report`), decided 2026-11-23. Actual money only, in the base currency.

- Optional period `?date_from=&date_to=` (inclusive, `date_to` ≥ `date_from`); none = all dates.
- **Revenue**: received revenues by `received_date`, per revenue category, plus gift envelopes
  by `received_date`, per guest group. Expected revenue is never counted.
- **Expenses**: payments by `paid_date`, per expense category and per payer (grouped by payer
  id, so a renamed payer stays one line); payments without a payer form one row with `id` and
  `name` null ("not specified").
- Totals: revenue received (envelopes included, also shown apart), expenses paid, net =
  received − paid (may be negative).
- Shares: revenue-category and envelope rows are shares of all money received; expense rows of
  all money paid. Rounded per row to 2 decimals (sections may add up to 99.99–100.01). Rows are
  largest first, ties by label.
- SQL `SUM` of stored base snapshots, never re-converted; soft-deleted revenues, envelopes and
  expenses (with their payments) are excluded. A fixed number of queries (4).
- The CSV has one row per line (`Section`, `Item`, `Count`, `Amount`, `Share %`), codes
  untranslated (`not_specified` for payments without a payer), same headers and formula
  escaping as the other exports.

## CSV export

- `GET /api/v1/weddings/{wedding}/exports/revenues` and `/exports/expenses`: policy-checked like
  every wedding endpoint, limited to 10 per minute per user, soft-deleted records excluded.
- Streamed in chunks, UTF-8 with a BOM (Excel shows Lao text correctly), CRLF line endings.
- File name `<wedding name>-<revenues|expenses>-<YYYY-MM-DD>.csv` (date in Lao time). Lao text is
  kept through `filename*` (RFC 6266); `/ \ : * ? " < > |`, control characters and `%` are
  replaced with `-`, and runs of spaces, dots and hyphens become one `-`. The ASCII `filename` fallback is a slug of the name, or `wedding-<id>` when nothing
  ASCII is left. `Content-Disposition` is exposed through CORS so the SPA can name the download.
- Each row has the original amount, currency, snapshotted rate and base amount(s).
- **The expenses export lists payments only (decided 2026-11-23)**: one row per payment (paid
  date, expense details, payment method, amount at the payment's own rate snapshot), so the base
  column adds up to the dashboard's paid total. Expenses with nothing paid, and payments of
  soft-deleted expenses, are not exported. No estimate, outstanding, status or due date columns.
- Formula injection: a cell starting with `=`, `+`, `-`, `@`, tab or carriage return is prefixed
  with `'`. Amounts are never negative, so numbers are not affected.

## Categories and deletion

- Default category names live in `App\Enums\CategoryType::defaultNames()` and are copied into
  each wedding when it is created; each wedding owns and can edit its copies.
- `planned_amount` (base currency) is for expense categories only.
- A record's `category_id` must belong to the same wedding and match the record type
  (revenue or expense). The write actions check this (422 on `category_id`, one message for
  every failure so foreign ids are never confirmed); a composite FK backs the same-wedding part.
- Deleting a category that still has revenues or expenses (soft-deleted included) fails with
  409 `category_in_use`; financial records are never deleted with it.
- Deleting a wedding goes through `App\Actions\Weddings\DeleteWedding`, which removes
  everything it owns in one transaction and its receipt files after the commit.

## Access and API behavior

- Every wedding-scoped request is authorized against the wedding owner (policies, run as
  controller middleware before validation). Another user's wedding, record, payment, rate or
  category answers **404** with the same body as a missing id (`{"message": "Not found."}`),
  never 403, so ids are not confirmed. Nested ids must belong to their parent (scoped bindings).
- Duplicate-key races surface as the standard 422 `{message, errors}` body.
- Rate limits: login/register 5 per minute per email and 20 per minute per IP; writes 60 per
  minute per user; reads are not limited.
- Receipts (JPEG, PNG, WebP or PDF, max 5 MB each, up to 5 per payment, MIME type sniffed from
  the content) live on the private `receipts` disk. Each file is reachable only through its own
  signed URL valid for 2 minutes, issued after the payment policy check, with a sanitized file name,
  `Cache-Control: private, no-store`, `nosniff` and `Referrer-Policy: no-referrer`. Images are
  shown inline under a strict sandbox CSP; PDFs are sent as `Content-Disposition: attachment`
  (downloaded, never rendered on the API origin). Signed URLs
  are never logged. The local disk's `storage/{path}` route is disabled.
- Amounts are JSON strings with their currency (`{"amount": "1500.00", "currency": "USD"}`);
  records expose both original and base amounts. `outstanding_amount.basis` is `estimated`
  until `actual_amount` is set, then `actual`.
