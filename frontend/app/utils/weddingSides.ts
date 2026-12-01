import type { WeddingSide } from '~/types/api'

/** The two sides of the couple, in display order (backend App\Enums\WeddingSide). */
export const WEDDING_SIDES: readonly WeddingSide[] = ['groom', 'bride']

/**
 * Form and filter value for "side not specified": Reka UI selects and radio groups cannot hold
 * an empty value. Same string the API uses for the `side=none` filter and summary key.
 */
export const NO_SIDE = 'none'

export type SideOption = WeddingSide | typeof NO_SIDE

/** Every choice of a side picker or filter: both sides, then "not specified". */
export const SIDE_OPTIONS: readonly SideOption[] = [...WEDDING_SIDES, NO_SIDE]

/** i18n key of a side label; null (not specified) included. */
export function sideLabelKey(side: SideOption | null): string {
  return `weddingSide.${side ?? NO_SIDE}`
}
