/**
 * Payment receipt rules, mirroring StoreReceiptRequest on the API (which checks again by
 * content). Checked in the browser first so a wrong file fails at once, not after the upload.
 */
export const RECEIPT_MAX_BYTES = 5 * 1024 * 1024
export const RECEIPT_TYPES = ['image/jpeg', 'image/png', 'image/webp', 'application/pdf'] as const

export function formatFileSize(bytes: number): string {
  return bytes >= 1024 * 1024 ? `${(bytes / 1024 / 1024).toFixed(1)} MB` : `${Math.max(1, Math.round(bytes / 1024))} KB`
}

/** Why the file cannot be a receipt, as a translation key and params; null when it can. */
export function receiptFileProblem(file: File): { key: 'receipts.wrongType' } | { key: 'receipts.tooBig', size: string } | null {
  if (!(RECEIPT_TYPES as readonly string[]).includes(file.type)) {
    return { key: 'receipts.wrongType' }
  }

  if (file.size > RECEIPT_MAX_BYTES) {
    return { key: 'receipts.tooBig', size: formatFileSize(file.size) }
  }

  return null
}

export function receiptUrl(weddingId: number, expenseId: number, paymentId: number): string {
  return `/weddings/${weddingId}/expenses/${expenseId}/payments/${paymentId}/receipt`
}
