/**
 * The seeded default guest group names (backend GuestGroup::DEFAULT_NAMES) mapped to their
 * translation keys under `guestGroup` in the locale files.
 *
 * Same approach as default categories (useCategoryName): each wedding owns editable copies
 * saved in English, and the display translates them while the name is unchanged. A renamed or
 * custom group shows exactly as the user typed it.
 */
export const DEFAULT_GUEST_GROUP_KEYS: Record<string, string> = {
  'Groom\'s family': 'groom_family',
  'Bride\'s family': 'bride_family',
  'Relatives': 'relatives',
  'Friends': 'friends',
  'Colleagues': 'colleagues',
  'Neighbors': 'neighbors',
  'Other': 'other'
}

/** Select value for "no group yet": Reka UI selects cannot hold an empty value. */
export const NO_GROUP = 'none'
