import { describe, expect, it } from 'vitest'
import { RECEIPT_MAX_FILES, receiptFilesProblem } from '~/utils/receipts'

function file(name: string, type: string, bytes = 10): File {
  return new File([new Uint8Array(bytes)], name, { type })
}

describe('receiptFilesProblem', () => {
  it('accepts up to the limit, counting files already on the payment', () => {
    const files = [file('a.jpg', 'image/jpeg'), file('b.pdf', 'application/pdf')]

    expect(receiptFilesProblem(files, RECEIPT_MAX_FILES - 2)).toBeNull()
    expect(receiptFilesProblem([], RECEIPT_MAX_FILES)).toBeNull()
  })

  it('refuses more files than the payment has room for, saying how many still fit', () => {
    const files = [file('a.jpg', 'image/jpeg'), file('b.jpg', 'image/jpeg')]

    expect(receiptFilesProblem(files, RECEIPT_MAX_FILES - 1)).toEqual({ key: 'receipts.tooMany', max: RECEIPT_MAX_FILES, remaining: 1 })
  })

  it('reports the first file that is not a receipt', () => {
    expect(receiptFilesProblem([file('a.jpg', 'image/jpeg'), file('x.svg', 'image/svg+xml')], 0)).toEqual({ key: 'receipts.wrongType' })
    expect(receiptFilesProblem([file('big.png', 'image/png', 6 * 1024 * 1024)], 0)).toEqual({ key: 'receipts.tooBig', size: '6.0 MB' })
  })
})
