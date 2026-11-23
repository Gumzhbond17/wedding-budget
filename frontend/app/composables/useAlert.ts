import type { SweetAlertOptions } from 'sweetalert2'

/**
 * showValidationMessage() sets innerHTML and has no text-only variant, while its messages can
 * come from the API (which may echo user input), so they are escaped first.
 */
export function escapeHtml(value: string): string {
  return value.replace(/[&<>"']/g, char => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', '\'': '&#39;' })[char]!)
}

/**
 * Error statuses a confirmDestructive() action shows inside its dialog. Pass them as the
 * request's expectedStatuses so useApi does not also toast them (no error shown twice).
 */
export const DIALOG_ERROR_STATUSES = [403, 404, 409, 422, 429, 500, 503]

/**
 * CRUD alerts with SweetAlert2: a confirmation prompt before destructive actions and a short
 * success alert after a create, update or delete.
 *
 * Security: user content (a description, a name) only ever goes into titleText / text, which
 * SweetAlert2 renders as text. Never pass it as title or html: those are rendered as HTML.
 * Validation messages are HTML-escaped (escapeHtml) for the same reason.
 *
 * SweetAlert2 is loaded on first use, so it is not part of the initial bundle. The theme
 * follows the app's colour mode (light / dark), not only the OS setting.
 */
export function useAlert() {
  const { t } = useI18n()
  const colorMode = useColorMode()

  async function fire(options: SweetAlertOptions) {
    const { default: Swal } = await import('sweetalert2')

    return Swal.fire({
      theme: colorMode.value === 'dark' ? 'dark' : 'light',
      // The app's colours (Nuxt UI tokens), so buttons match the rest of the UI.
      confirmButtonColor: 'var(--ui-primary)',
      cancelButtonColor: 'var(--ui-bg-accented)',
      ...options
    })
  }

  /**
   * Short success alert that closes itself. `toast` shows it in a corner without a backdrop,
   * for batch entry ("Save and add another") where a centred popup would block the typing.
   */
  async function success(message: string, detail?: string, options: { toast?: boolean } = {}): Promise<void> {
    await fire({
      icon: 'success',
      titleText: message,
      text: detail,
      timer: 1800,
      timerProgressBar: true,
      showConfirmButton: false,
      ...(options.toast ? { toast: true, position: 'top-end' } : {})
    })
  }

  /**
   * Asks before a destructive action and runs it while the dialog shows a loader.
   *
   * `action` returns nothing on success or a message to show inside the dialog (e.g. "category
   * still in use"), which keeps it open. A thrown error is also shown inside the dialog, so the
   * user reads why it failed right where they clicked. Resolves true once the action succeeded.
   */
  async function confirmDestructive(options: {
    title: string
    text?: string
    confirmLabel: string
    action: () => Promise<string | undefined>
  }): Promise<boolean> {
    const { default: Swal } = await import('sweetalert2')

    const result = await fire({
      icon: 'warning',
      titleText: options.title,
      text: options.text,
      showCancelButton: true,
      confirmButtonText: options.confirmLabel,
      cancelButtonText: t('common.cancel'),
      confirmButtonColor: 'var(--ui-error)',
      // Cancel is focused first: Enter must never delete by accident.
      focusCancel: true,
      reverseButtons: true,
      showLoaderOnConfirm: true,
      allowOutsideClick: () => !Swal.isLoading(),
      preConfirm: async () => {
        try {
          const problem = await options.action()

          if (problem) {
            Swal.showValidationMessage(escapeHtml(problem))

            return false
          }

          return true
        } catch (error) {
          Swal.showValidationMessage(escapeHtml(error instanceof Error && error.message ? error.message : t('common.error')))

          return false
        }
      }
    })

    return result.isConfirmed
  }

  return { success, confirmDestructive }
}
