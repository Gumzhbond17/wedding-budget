export type CsvExportType = 'revenues' | 'expenses' | 'gift-envelopes' | 'report'

/** csv for revenues, expenses and the report; xlsx or pdf for gift envelopes (?format=). */
export type ExportExtension = 'csv' | 'xlsx' | 'pdf'

/**
 * File exports of a wedding's revenues, expenses, report or gift envelopes. The file is fetched
 * with the session cookie (a plain link would lose the error toasts) and saved under the name
 * the API gives: "<wedding name>-revenues-<date>.csv", with Lao text kept.
 */
export function useCsvExport(weddingId: Ref<number>) {
  const api = useApi()
  const toast = useToast()
  const { t } = useI18n()
  const exporting = ref<CsvExportType | null>(null)

  /**
   * query: e.g. the report's period, { date_from, date_to }, or { format: 'pdf' }.
   * extension: only used when the response has no file name.
   */
  async function exportCsv(type: CsvExportType, query?: Record<string, string>, extension: ExportExtension = 'csv'): Promise<void> {
    exporting.value = type
    // A PDF is previewed in a new tab before it is saved. The tab is opened now, inside the
    // click, because popup blockers stop a window.open() that runs after the fetch. No
    // "noopener": the app must write the preview into the tab. If the tab is blocked anyway,
    // the PDF is downloaded as before.
    const preview = extension === 'pdf' ? window.open('', '_blank') : null
    if (preview) {
      preview.document.title = t('exports.preparing')
      preview.document.body.textContent = t('exports.preparing')
    }

    try {
      const { blob, fileName } = await api.download(`/weddings/${weddingId.value}/exports/${type}`, { query })
      const name = fileName ?? `wedding-${weddingId.value}-${type}-${todayInAppTimezone()}.${extension}`

      if (preview && !preview.closed) {
        previewPdf(preview, blob, name, t('exports.download'))
        toast.add({ title: t('exports.previewOpened'), color: 'success', icon: 'i-lucide-file-check' })
      } else {
        saveBlob(blob, name)
        toast.add({ title: t('exports.done'), color: 'success', icon: 'i-lucide-file-check' })
      }
    } catch {
      // Toasted by useApi (e.g. 429 when exporting too often); the empty preview tab goes.
      preview?.close()
    } finally {
      exporting.value = null
    }
  }

  return { exporting, exportCsv }
}
