import { describe, expect, it } from 'vitest'
import { escapeHtml } from '../../app/composables/useAlert'

// SweetAlert2's showValidationMessage() sets innerHTML: API messages that echo user input
// must reach it as text.
describe('escapeHtml', () => {
  it('escapes markup so it is shown, never run', () => {
    expect(escapeHtml('<img src=x onerror="alert(1)">')).toBe('&lt;img src=x onerror=&quot;alert(1)&quot;&gt;')
    expect(escapeHtml('Tom & Jerry\'s')).toBe('Tom &amp; Jerry&#39;s')
  })

  it('leaves plain and Lao text unchanged', () => {
    expect(escapeHtml('ໝວດໝູ່ "ສະຖານທີ່" ຍັງມີລາຍການ')).toBe('ໝວດໝູ່ &quot;ສະຖານທີ່&quot; ຍັງມີລາຍການ')
    expect(escapeHtml('Category still in use')).toBe('Category still in use')
  })
})
