<?php

namespace App\Services;

use App\Models\Expense;
use App\Models\ExpensePayment;
use App\Models\GiftEnvelope;
use App\Models\Revenue;
use App\Models\Wedding;
use Closure;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasManyThrough;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * CSV exports of a wedding's revenues, expense payments and gift envelopes (soft-deleted records excluded).
 *
 * - Streamed in chunks of CHUNK rows, so memory stays flat however many records there are.
 * - UTF-8 with a BOM: without it Excel guesses a legacy code page and Lao text is garbled.
 * - Every row shows the original amount, its currency, the snapshotted rate and the base amount.
 * - Cells are escaped against formula injection (see escape()).
 */
final class RecordsCsvExporter
{
    private const int CHUNK = 500;

    private const string BOM = "\u{FEFF}";

    public function revenues(Wedding $wedding): StreamedResponse
    {
        $base = $wedding->base_currency->value;

        return $this->stream($wedding, 'revenues', $wedding->revenues()->with('category'), [
            'ID', 'Category', 'Source', 'Status', 'Expected date', 'Received date', 'Payment method',
            'Amount', 'Currency', 'Exchange rate', "Base amount ({$base})", 'Notes',
        ], fn (Revenue $revenue): array => [
            $revenue->id,
            $revenue->category->name,
            $revenue->source,
            $revenue->status->value,
            $revenue->expected_date?->toDateString(),
            $revenue->received_date?->toDateString(),
            $revenue->payment_method?->value,
            $revenue->amount,
            $revenue->currency->value,
            $revenue->exchange_rate,
            $revenue->base_amount,
            $revenue->notes,
        ]);
    }

    /**
     * Money actually paid only (decided 2026-11-23): one row per payment, at the rate snapshot
     * of its paid date, so the base column adds up to the dashboard's paid total. Estimates,
     * outstanding balances, statuses and due dates are not exported. Payments of soft-deleted
     * expenses are excluded by the through relation.
     */
    public function expenses(Wedding $wedding): StreamedResponse
    {
        $base = $wedding->base_currency->value;

        return $this->stream($wedding, 'expenses', $wedding->expensePayments()->with(['expense.category', 'payer']), [
            'Payment ID', 'Expense ID', 'Paid date', 'Payer ID', 'Payer', 'Category', 'Description', 'Vendor', 'Payment method',
            'Amount', 'Currency', 'Exchange rate', "Base amount ({$base})", 'Notes', 'Payment notes',
        ], fn (ExpensePayment $payment): array => [
            $payment->id,
            $payment->expense->id,
            $payment->paid_date->toDateString(),
            $payment->payer_id,
            $payment->payer?->name,
            $payment->expense->category->name,
            $payment->expense->description,
            $payment->expense->vendor_name,
            $payment->payment_method?->value,
            $payment->amount,
            $payment->currency->value,
            $payment->exchange_rate,
            $payment->base_amount,
            $payment->expense->notes,
            $payment->notes,
        ]);
    }

    /**
     * The revenue and expense report (FinancialReportService::build()) as one sheet: a Section
     * column says which breakdown a row belongs to; codes (guest groups) stay
     * untranslated, like the other exports. Amounts are in the base currency.
     *
     * @param  array<string, mixed>  $report
     */
    public function report(Wedding $wedding, array $report): StreamedResponse
    {
        $base = $wedding->base_currency->value;
        $period = sprintf('%s – %s', $report['period']['from'] ?? '…', $report['period']['to'] ?? '…');
        $rows = [
            ['Section', 'Item', 'Count', "Amount ({$base})", 'Share %'],
            ['Period', $period, '', '', ''],
            ['Totals', 'Revenue received', '', $report['totals']['revenue_received'], ''],
            ['Totals', 'Gift envelopes (included above)', '', $report['totals']['gift_envelopes'], ''],
            ['Totals', 'Expenses paid', '', $report['totals']['expenses_paid'], ''],
            ['Totals', 'Net', '', $report['totals']['net'], ''],
        ];

        foreach ([
            'Revenue by category' => ['revenue_by_category', 'name'],
            'Gift envelopes by guest group' => ['gift_envelopes_by_group', 'group'],
            'Expenses by category' => ['expenses_by_category', 'name'],
            'Expenses by payer' => ['expenses_by_payer', 'name'],
        ] as $section => [$key, $label]) {
            foreach ($report[$key] as $row) {
                $rows[] = [$section, $row[$label] ?? 'not_specified', $row['count'], $row['amount'], $row['share_percent']];
            }
        }

        return $this->streamRows($wedding, 'report', $rows);
    }

    /**
     * Envelope amounts are already in the base currency, so there is no rate column.
     */
    public function giftEnvelopes(Wedding $wedding): StreamedResponse
    {
        $base = $wedding->base_currency->value;

        return $this->stream($wedding, 'gift-envelopes', $wedding->giftEnvelopes(), [
            'ID', 'Full name', 'Guest group', 'Received date', "Amount ({$base})", 'Notes',
        ], fn (GiftEnvelope $envelope): array => [
            $envelope->id,
            $envelope->full_name,
            $envelope->guest_group->value,
            $envelope->received_date->toDateString(),
            $envelope->amount,
            $envelope->notes,
        ]);
    }

    /**
     * Neutralize spreadsheet formulas (OWASP "CSV injection"): a cell starting with = + - @
     * (or a tab / carriage return, which some spreadsheets strip before parsing) is prefixed with
     * a single quote, so text like "=HYPERLINK(...)" in a vendor name is shown, never run.
     * Amounts cannot be negative (DB CHECK), so no number is altered.
     */
    public static function escape(mixed $value): string
    {
        $value = (string) $value;

        return $value !== '' && str_contains("=+-@\t\r", $value[0]) ? "'".$value : $value;
    }

    /**
     * @param  HasMany<covariant Revenue|GiftEnvelope, Wedding>|HasManyThrough<ExpensePayment, Expense, Wedding>  $records
     * @param  list<string>  $header
     * @param  Closure(Revenue|ExpensePayment|GiftEnvelope): list<mixed>  $row
     */
    private function stream(Wedding $wedding, string $type, HasMany|HasManyThrough $records, array $header, Closure $row): StreamedResponse
    {
        return $this->respond($wedding, $type, function ($output) use ($records, $header, $row): void {
            $this->write($output, $header);

            // lazyById pages on the primary key, so rows added during the export cannot shift pages.
            foreach ($records->lazyById(self::CHUNK) as $record) {
                $this->write($output, $row($record));
            }
        });
    }

    /**
     * Already aggregated rows (a few dozen at most), header first.
     *
     * @param  list<list<mixed>>  $rows
     */
    private function streamRows(Wedding $wedding, string $type, array $rows): StreamedResponse
    {
        return $this->respond($wedding, $type, function ($output) use ($rows): void {
            foreach ($rows as $row) {
                $this->write($output, $row);
            }
        });
    }

    /**
     * @param  Closure(resource): void  $writeRows
     */
    private function respond(Wedding $wedding, string $type, Closure $writeRows): StreamedResponse
    {
        $suffix = sprintf('-%s-%s.csv', $type, now(DashboardSummaryService::TIMEZONE)->format('Y-m-d'));

        return response()->stream(function () use ($writeRows): void {
            $output = fopen('php://output', 'wb');
            fwrite($output, self::BOM);
            $writeRows($output);
            fclose($output);
        }, 200, [
            'Content-Disposition' => HeaderUtils::makeDisposition(
                HeaderUtils::DISPOSITION_ATTACHMENT,
                self::fileNamePart($wedding->name, $wedding->getKey()).$suffix,
                self::asciiFileNamePart($wedding->name, $wedding->getKey()).$suffix,
            ),
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    /**
     * The wedding name as a file name part, Lao text kept ("ງານແຕ່ງ Vanh & Noy" → "ງານແຕ່ງ-Vanh-&-Noy").
     * Characters Windows refuses in file names (/ \ : * ? " < > |), control and other invisible
     * characters, and "%" (which Symfony refuses in a disposition) are replaced with a hyphen;
     * runs of hyphens, dots and spaces become one hyphen ("A/B: 100%" → "A-B-100").
     */
    public static function fileNamePart(string $weddingName, int $weddingId): string
    {
        $name = preg_replace('/[\\\\\/:*?"<>|%\p{C}]/u', '-', $weddingName) ?? '';
        $name = trim(preg_replace('/[\s.-]+/u', '-', $name) ?? '', '-');
        $name = mb_substr($name, 0, 80);

        return $name === '' ? self::asciiFileNamePart($weddingName, $weddingId) : $name;
    }

    /**
     * ASCII fallback for clients that ignore filename* (RFC 6266): "Vanh & Noy" → "vanh-noy",
     * or "wedding-12" when nothing ASCII is left, e.g. for an all-Lao name.
     */
    public static function asciiFileNamePart(string $weddingName, int $weddingId): string
    {
        $slug = Str::slug(Str::ascii($weddingName));

        return $slug === '' ? 'wedding-'.$weddingId : mb_substr($slug, 0, 80);
    }

    /**
     * @param  resource  $output
     * @param  list<mixed>  $cells
     */
    private function write($output, array $cells): void
    {
        // Explicit escape "" (RFC 4180 quoting only; PHP 8.4 deprecates the default "\\") and CRLF for Excel.
        fputcsv($output, array_map(self::escape(...), $cells), ',', '"', '', "\r\n");
    }
}
