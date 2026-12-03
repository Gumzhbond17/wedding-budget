import type { Receipt } from '~/types/api'

/**
 * Payment receipt rules, mirroring StoreReceiptRequest and ManageExpensePayment::MAX_RECEIPTS on
 * the API (which checks again, by content). Checked in the browser first so a wrong file fails at
 * once, not after the upload.
 */
export const RECEIPT_MAX_BYTES = 5 * 1024 * 1024
export const RECEIPT_MAX_FILES = 5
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

/**
 * Why these files cannot all be added to a payment that already holds `existing` receipts:
 * the first file problem, or too many files. Null when they can.
 */
export function receiptFilesProblem(files: File[], existing: number):
  | { key: 'receipts.wrongType' }
  | { key: 'receipts.tooBig', size: string }
  | { key: 'receipts.tooMany', max: number, remaining: number }
  | null {
  if (existing + files.length > RECEIPT_MAX_FILES) {
    return { key: 'receipts.tooMany', max: RECEIPT_MAX_FILES, remaining: Math.max(0, RECEIPT_MAX_FILES - existing) }
  }

  for (const file of files) {
    const problem = receiptFileProblem(file)

    if (problem) {
      return problem
    }
  }

  return null
}

/** PDFs are downloaded (the API sends them as attachments); images open in the gallery. */
export function isPdfReceipt(receipt: Receipt): boolean {
  return receipt.mime_type === 'application/pdf'
}

/** Collection URL: POST adds one file. */
export function receiptsUrl(weddingId: number, expenseId: number, paymentId: number): string {
  return `/weddings/${weddingId}/expenses/${expenseId}/payments/${paymentId}/receipts`
}

/** One file: GET issues a short-lived signed URL, DELETE removes it. */
export function receiptUrl(weddingId: number, expenseId: number, paymentId: number, receiptId: number): string {
  return `${receiptsUrl(weddingId, expenseId, paymentId)}/${receiptId}`
}
