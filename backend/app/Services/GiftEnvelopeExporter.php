<?php

namespace App\Services;

use App\Enums\Currency;
use App\Enums\ExportFormat;
use App\Enums\WeddingSide;
use App\Models\GiftEnvelope;
use App\Models\Wedding;
use App\Support\Pdf\PhetsarathLanguageToFont;
use BcMath\Number;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\File;
use Mpdf\Config\ConfigVariables;
use Mpdf\Config\FontVariables;
use Mpdf\HTMLParserMode;
use Mpdf\Mpdf;
use Mpdf\Output\Destination;
use OpenSpout\Common\Entity\Cell;
use OpenSpout\Common\Entity\Cell\DateTimeCell;
use OpenSpout\Common\Entity\Cell\EmptyCell;
use OpenSpout\Common\Entity\Cell\NumericCell;
use OpenSpout\Common\Entity\Cell\StringCell;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Common\Entity\Style\Style;
use OpenSpout\Writer\XLSX\Options;
use OpenSpout\Writer\XLSX\Writer;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Gift envelope exports (soft-deleted envelopes excluded), in the order the list shows (its
 * sort, oldest first by default) and numbered from 1 in that order, like the list's "No."
 * column. The database id is not exported: it does not count from 1 and has gaps.
 *
 * - XLSX (OpenSpout): one row per envelope, streamed in chunks so memory stays flat. Dates and
 *   amounts are real date and number cells, so the sheet can be sorted and summed.
 * - PDF (mPDF): a printable list with the counted total. mPDF builds the whole document in
 *   memory; fine for a wedding's few thousand envelopes at most.
 *
 * Both files are set in Phetsarath OT (decided 2026-11-30): the XLSX names it, the PDF embeds
 * it. Both are entirely in Lao (decided 2026-11-30, lang/lo/exports.php), whatever the app
 * locale. The PDF lists only number, name, amount, group and side; the XLSX has every field.
 */
final class GiftEnvelopeExporter
{
    private const int CHUNK = 500;

    /** Excel stores numbers as doubles: past 15 significant digits a value would be altered. */
    private const int EXACT_DIGITS = 15;

    /**
     * Phetsarath OT, the official Lao font (decided 2026-11-30, replacing Google Sans). An XLSX
     * file only names its font, it cannot embed it: Excel uses Phetsarath OT where it is
     * installed (standard on Lao Windows set-ups) and its own substitute elsewhere.
     */
    private const string XLSX_FONT = 'Phetsarath OT';

    /**
     * TTF copies of the frontend's webfont (frontend/public/fonts): mPDF cannot read woff2, and
     * the backend never reads the frontend's folder (separate apps and Docker images).
     */
    private const string PDF_FONT_DIR = __DIR__.'/../../resources/fonts/phetsarath-ot';

    private const int XLSX_FONT_SIZE = 11;

    /** Both exports are entirely in Lao (lang/lo/exports.php), whatever the app locale. */
    private const string EXPORT_LOCALE = 'lo';

    /**
     * @param  string  $sortColumn  a column whitelisted by ExportGiftEnvelopesRequest
     * @param  'asc'|'desc'  $sortDirection
     */
    public function export(Wedding $wedding, ExportFormat $format, string $sortColumn = 'created_at', string $sortDirection = 'asc'): StreamedResponse|Response
    {
        $envelopes = $this->envelopes($wedding, $sortColumn, $sortDirection);

        return match ($format) {
            ExportFormat::Xlsx => $this->xlsx($wedding, $envelopes),
            ExportFormat::Pdf => $this->pdf($wedding, $envelopes),
        };
    }

    /**
     * @param  HasMany<GiftEnvelope, Wedding>  $envelopes
     */
    private function xlsx(Wedding $wedding, HasMany $envelopes): StreamedResponse
    {
        $base = $wedding->base_currency;

        return response()->stream(function () use ($base, $envelopes): void {
            // OpenSpout builds the sheet parts in a temp folder, by default sys_get_temp_dir().
            // A PHP server started without TEMP/TMP (artisan serve on Windows) answers
            // C:\WINDOWS, which is not writable, so the app's own storage is used instead.
            $tempDir = storage_path('framework/cache/openspout');
            File::ensureDirectoryExists($tempDir);
            // OpenSpout does not merge a cell's style with the fallback one: a style without a
            // font name would be written as Arial. Every style below starts from $font.
            $font = new Style(fontSize: self::XLSX_FONT_SIZE, fontName: self::XLSX_FONT);
            $options = new Options(FALLBACK_STYLE: $font, tempFolder: $tempDir);
            // Wider than for English: Lao words with vowel and tone marks take more room.
            $options->setColumnWidth(8, 1);
            $options->setColumnWidth(36, 2);
            $options->setColumnWidth(22, 3);
            $options->setColumnWidth(16, 4);
            $options->setColumnWidth(16, 5, 6);
            $options->setColumnWidth(40, 7);
            $options->setColumnWidth(12, 8);

            $writer = new Writer($options);
            $writer->openToFile('php://output');
            $writer->getCurrentSheet()->setName(self::lao('gift_envelopes.sheet'));

            $headers = ['number', 'full_name', 'guest_group', 'side', 'received_date', 'amount', 'notes', 'draft'];
            $writer->addRow(Row::fromValuesWithStyle(
                array_map(fn (string $key): string => self::lao("gift_envelopes.headers.{$key}", ['currency' => $base->value]), $headers),
                $font->withFontBold(true),
            ));

            // Day first, as dates are written in Laos; still a real date cell Excel can sort.
            $date = $font->withFormat('dd/mm/yyyy');
            $money = $font->withFormat($base->displayDecimals() === 0 ? '#,##0' : '#,##0.00');

            $number = 0;

            foreach ($envelopes->lazy(self::CHUNK) as $envelope) {
                $writer->addRow(new Row([
                    new NumericCell(++$number, $font),
                    self::text($envelope->full_name, $font),
                    self::text(self::laoGroupName($envelope->guestGroup?->name), $font),
                    self::text($envelope->side === null ? null : self::lao("side.{$envelope->side->value}"), $font),
                    $envelope->received_date === null ? new EmptyCell(null, $font) : new DateTimeCell($envelope->received_date, $date),
                    self::amount($envelope->amount, $money),
                    self::text($envelope->notes, $font),
                    new StringCell(self::lao($envelope->isDraft() ? 'gift_envelopes.draft.yes' : 'gift_envelopes.draft.no'), $font),
                ]));
            }

            $writer->close();
        }, 200, $this->headers($wedding, ExportFormat::Xlsx));
    }

    /**
     * @param  HasMany<GiftEnvelope, Wedding>  $envelopes
     */
    private function pdf(Wedding $wedding, HasMany $envelopes): Response
    {
        $base = $wedding->base_currency;
        $total = new Number('0.00');
        $count = 0;
        $drafts = 0;
        $rows = '';
        /** @var array<string, Number> $sideTotals counted total per side code, "none" (not specified) last */
        $sideTotals = [];
        foreach (WeddingSide::cases() as $side) {
            $sideTotals[$side->value] = new Number('0.00');
        }
        $sideTotals['none'] = new Number('0.00');

        foreach ($envelopes->lazy(self::CHUNK) as $envelope) {
            $count++;
            $isDraft = $envelope->isDraft();

            if ($isDraft) {
                $drafts++;
            } else {
                $total += new Number($envelope->amount);
                $sideTotals[$envelope->side->value ?? 'none'] += new Number($envelope->amount);
            }

            // Four columns after the number (decided 2026-11-30): name, amount, group, side.
            // Every value is escaped: names and group names are user input, and mPDF reads HTML.
            $rows .= sprintf(
                '<tr%s><td class="num">%d</td><td>%s%s</td><td class="num">%s</td><td>%s</td><td>%s</td></tr>',
                $isDraft ? ' class="draft"' : '',
                $count,
                e($envelope->full_name),
                $isDraft ? ' <span class="tag">'.e(self::lao('gift_envelopes.headers.draft')).'</span>' : '',
                $envelope->amount === null ? '' : self::formatAmount($envelope->amount, $base),
                e(self::laoGroupName($envelope->guestGroup?->name) ?? ''),
                $envelope->side === null ? '' : e(self::lao("side.{$envelope->side->value}")),
            );
        }

        // Per-side subtotals under the total, so the printout can be split between the families.
        $sideRows = '';
        foreach ($sideTotals as $side => $sideTotal) {
            $sideRows .= sprintf(
                '<tr class="side"><td></td><td>%s</td><td class="num">%s</td><td colspan="2"></td></tr>',
                e(self::lao("side.{$side}")),
                self::formatAmount((string) $sideTotal, $base),
            );
        }

        $html = sprintf(
            '<h1>%s</h1><p class="meta">%s · %s</p>'
            .'<table><thead><tr><th class="num">%s</th><th>%s</th><th class="num">%s</th><th>%s</th><th>%s</th></tr></thead>'
            .'<tbody>%s</tbody>'
            .'<tfoot><tr><td></td><td>%s%s</td><td class="num">%s</td><td colspan="2"></td></tr>%s</tfoot></table>',
            e($wedding->name),
            e(self::lao('gift_envelopes.title')),
            e(self::lao('gift_envelopes.meta', ['date' => now(DashboardSummaryService::TIMEZONE)->format('d/m/Y'), 'currency' => $base->value])),
            e(self::lao('gift_envelopes.headers.number')),
            e(self::lao('gift_envelopes.headers.full_name')),
            e(self::lao('gift_envelopes.headers.amount', ['currency' => $base->value])),
            e(self::lao('gift_envelopes.headers.guest_group')),
            e(self::lao('gift_envelopes.headers.side')),
            $rows,
            e(self::lao('gift_envelopes.total', ['count' => $count - $drafts])),
            $drafts > 0 ? e(self::lao('gift_envelopes.drafts_not_counted', ['count' => $drafts])) : '',
            self::formatAmount((string) $total, $base),
            $sideRows,
        );

        return response($this->renderPdf($wedding, $html), 200, $this->headers($wedding, ExportFormat::Pdf));
    }

    private function renderPdf(Wedding $wedding, string $html): string
    {
        // mPDF's default temp dir is inside vendor/, which is read-only in the Docker image.
        $tempDir = storage_path('framework/cache/mpdf');
        File::ensureDirectoryExists($tempDir);

        $pdf = new Mpdf([
            'mode' => 'utf-8',
            'format' => 'A4',
            'tempDir' => $tempDir,
            // Phetsarath OT (resources/fonts/phetsarath-ot, the app's Lao font) is added to
            // mPDF's own fonts and set in every style the list uses. useOTL turns on OpenType
            // shaping, without which Lao vowels and tone marks sit in the wrong place.
            'fontDir' => [...(new ConfigVariables)->getDefaults()['fontDir'], self::PDF_FONT_DIR],
            'fontdata' => (new FontVariables)->getDefaults()['fontdata'] + [
                PhetsarathLanguageToFont::FONT => [
                    'R' => 'PhetsarathOT-Regular.ttf',
                    'B' => 'PhetsarathOT-Bold.ttf',
                    'I' => 'PhetsarathOT-Italic.ttf',
                    'BI' => 'PhetsarathOT-BoldItalic.ttf',
                    'useOTL' => 0xFF,
                ],
            ],
            'default_font' => PhetsarathLanguageToFont::FONT,
            // Script detection still runs, so Lao goes to Phetsarath OT (PhetsarathLanguageToFont)
            // and a name in another script (Thai, Chinese) gets an mPDF font that has its glyphs.
            'autoScriptToLang' => true,
            'autoLangToFont' => true,
            'languageToFont' => new PhetsarathLanguageToFont,
            // A symbol missing from Phetsarath OT is drawn from another font, not as a box.
            'useSubstitutions' => true,
            // The Lao word-break dictionary inserts zero-width spaces between syllables, which
            // show as gaps ("ໄຊ ບຸນ ນໍາ") and end up in copied text. Names break at spaces instead.
            'useDictionaryLBR' => false,
            'margin_top' => 14,
            'margin_bottom' => 16,
            'margin_left' => 12,
            'margin_right' => 12,
        ]);
        $pdf->SetTitle($wedding->name.' – '.self::lao('gift_envelopes.title'));
        $pdf->SetFooter('{PAGENO} / {nbpg}');

        // mPDF parses the HTML with regular expressions; a long list can pass PCRE's default
        // backtrack limit and silently render nothing.
        ini_set('pcre.backtrack_limit', (string) max((int) ini_get('pcre.backtrack_limit'), strlen($html) * 2));

        $pdf->WriteHTML(<<<'CSS'
            body { font-size: 9pt; color: #111; }
            h1 { font-size: 15pt; margin: 0 0 2mm; }
            .meta { color: #555; margin: 0 0 4mm; }
            table { width: 100%; border-collapse: collapse; }
            th { background: #eee; text-align: left; font-weight: bold; }
            th, td { padding: 1.5mm 2mm; border-bottom: 0.2mm solid #ccc; vertical-align: top; }
            .num { text-align: right; white-space: nowrap; }
            tr.draft td { color: #777; }
            .tag { font-size: 7pt; color: #a16207; }
            tfoot td { font-weight: bold; border-top: 0.4mm solid #333; border-bottom: none; }
            tfoot tr.side td { font-weight: normal; border-top: none; color: #333; }
            CSS, HTMLParserMode::HEADER_CSS);
        $pdf->WriteHTML($html, HTMLParserMode::HTML_BODY);

        return $pdf->Output('', Destination::STRING_RETURN);
    }

    /**
     * @return HasMany<GiftEnvelope, Wedding>
     */
    private function envelopes(Wedding $wedding, string $sortColumn, string $sortDirection): HasMany
    {
        // Same ORDER BY as ListGiftEnvelopes, id as tie-breaker: lazy() reads in offset chunks,
        // and equal sort values without it could repeat or skip rows between chunks.
        // Groups eager loaded per chunk: one extra query per chunk, not per row.
        return $wedding->giftEnvelopes()
            ->with('guestGroup')
            ->orderBy($sortColumn, $sortDirection)
            ->orderBy('id', $sortDirection);
    }

    /**
     * Always a text cell: OpenSpout's Cell::fromValue() turns a string starting with "=" into a
     * formula, so a name like "=HYPERLINK(...)" would run in Excel.
     */
    private static function text(?string $value, ?Style $style = null): Cell
    {
        return $value === null || $value === '' ? new EmptyCell(null, $style) : new StringCell($value, $style);
    }

    /**
     * @param  array<string, string>  $replace
     */
    private static function lao(string $key, array $replace = []): string
    {
        return trans("exports.{$key}", $replace, self::EXPORT_LOCALE);
    }

    /**
     * A default group (stored in English) in Lao; a renamed or custom group exactly as typed.
     */
    private static function laoGroupName(?string $name): ?string
    {
        if ($name === null) {
            return null;
        }

        $translations = trans('exports.guest_groups', [], self::EXPORT_LOCALE);

        return is_array($translations) && isset($translations[$name]) ? $translations[$name] : $name;
    }

    /**
     * A number cell so Excel can sum it; the format only changes what is shown, not the value.
     * An amount too long for a double stays text rather than be silently altered.
     */
    private static function amount(?string $amount, Style $style): Cell
    {
        if ($amount === null) {
            return new EmptyCell(null);
        }

        return strlen(ltrim(str_replace('.', '', $amount), '0')) > self::EXACT_DIGITS
            ? new StringCell($amount, $style)
            : new NumericCell((float) $amount, $style);
    }

    /**
     * Stored amount with thousands separators ("1234567.00" → "1,234,567.00"), never rounded:
     * display rounding belongs to the frontend (docs/business-rules.md, "Rounding"). For a
     * currency shown without decimals (LAK), a zero fraction is left out ("500,000").
     */
    public static function formatAmount(string $amount, Currency $currency): string
    {
        [$integer, $fraction] = array_pad(explode('.', $amount, 2), 2, '');
        $integer = preg_replace('/\B(?=(\d{3})+(?!\d))/', ',', $integer) ?? $integer;

        if ($fraction === '' || ($currency->displayDecimals() === 0 && trim($fraction, '0') === '')) {
            return $integer;
        }

        return $integer.'.'.$fraction;
    }

    /**
     * @return array<string, string>
     */
    private function headers(Wedding $wedding, ExportFormat $format): array
    {
        $suffix = sprintf('-gift-envelopes-%s.%s', now(DashboardSummaryService::TIMEZONE)->format('Y-m-d'), $format->value);

        return [
            'Content-Disposition' => HeaderUtils::makeDisposition(
                HeaderUtils::DISPOSITION_ATTACHMENT,
                RecordsCsvExporter::fileNamePart($wedding->name, $wedding->getKey()).$suffix,
                RecordsCsvExporter::asciiFileNamePart($wedding->name, $wedding->getKey()).$suffix,
            ),
            'Content-Type' => $format->contentType(),
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ];
    }
}
