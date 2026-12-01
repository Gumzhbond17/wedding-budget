<?php

namespace App\Support\Pdf;

use Mpdf\Language\LanguageToFont;

/**
 * mPDF's script detection (autoScriptToLang) tags Lao runs as "lo" and, by default, switches
 * them to its bundled Dhyana font. Lao is sent to Phetsarath OT instead, the official Lao font
 * and the one the app shows, so the PDF reads like the screen. Other scripts (a Thai or Chinese
 * name, say) keep mPDF's own choice, so they still render rather than show empty boxes.
 */
final class PhetsarathLanguageToFont extends LanguageToFont
{
    /** mPDF font key registered in GiftEnvelopeExporter::renderPdf() (lower case, as mPDF requires). */
    public const string FONT = 'phetsarath';

    /**
     * @param  string  $llcc  language tag, e.g. "lo" or "lo-LA"
     * @param  bool  $adobeCJK
     * @return array{0: bool, 1: string|false}
     */
    public function getLanguageOptions($llcc, $adobeCJK)
    {
        $language = strtolower(strtok((string) $llcc, '-_') ?: '');

        if ($language === 'lo' || $language === 'lao') {
            return [false, self::FONT];
        }

        return parent::getLanguageOptions($llcc, $adobeCJK);
    }
}
