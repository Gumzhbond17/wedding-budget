/**
 * Returns a function giving a guest group's display name in the current locale: seeded
 * defaults are translated, renamed and custom groups shown as typed, and no group as
 * "Not specified".
 */
export function useGuestGroupName(): (name: string | null | undefined) => string {
  const { t } = useI18n()

  return (name) => {
    if (!name) {
      return t('giftEnvelopes.noGroup')
    }

    const key = DEFAULT_GUEST_GROUP_KEYS[name]

    return key ? t(`guestGroup.${key}`) : name
  }
}
