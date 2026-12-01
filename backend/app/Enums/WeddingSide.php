<?php

namespace App\Enums;

/**
 * Which side of the couple a gift envelope came from (decided 2026-11-30), so the envelopes
 * can be reported per side. A fixed pair, unlike guest groups: a wedding always has exactly
 * these two sides, and the report needs stable codes to translate. Null means not specified.
 */
enum WeddingSide: string
{
    case Groom = 'groom';
    case Bride = 'bride';
}
