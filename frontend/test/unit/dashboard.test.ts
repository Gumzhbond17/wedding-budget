import { describe, expect, it } from 'vitest'
import type { Dashboard, Money } from '~/types/api'
import { absolute, barGradient, compactMoney, cssGradient, gapState, hasActivity, signOf, truncateLabel, withAlpha } from '~/utils/dashboard'

describe('chart gradients', () => {
  it('turns a hex colour into rgb with alpha', () => {
    expect(withAlpha('#2a78d6', 0.45)).toBe('rgb(42 120 214 / 0.45)')
    expect(withAlpha('#000000', 1)).toBe('rgb(0 0 0 / 1)')
  })

  it('builds the matching CSS gradient for legend swatches', () => {
    expect(cssGradient('#ffffff')).toBe('linear-gradient(135deg, #ffffff, rgb(255 255 255 / 0.45))')
  })

  it('falls back to the solid colour before the chart is laid out', () => {
    const chart = { ctx: {} as CanvasRenderingContext2D }

    expect(barGradient('#2a78d6')({ chart })).toBe('#2a78d6')
  })
})

const lak = (amount: string): Money => ({ amount, currency: 'LAK' })

describe('compactMoney (axis ticks only)', () => {
  it.each([
    [150_000_000, 'LAK', '₭150M'],
    [1_500_000_000, 'LAK', '₭1,5B'],
    [999_999_999_999, 'LAK', '₭1T'],
    [0, 'LAK', '₭0'],
    [-25_000_000, 'LAK', '-₭25M'],
    [12_500, 'USD', '$12.5K'],
    [800, 'THB', '฿800']
  ] as const)('%d %s → %s', (value, currency, expected) => {
    expect(compactMoney(value, currency)).toBe(expected)
  })
})

describe('truncateLabel', () => {
  it.each([
    ['Venue', 'Venue'],
    ['Twelve chars', 'Twelve chars'],
    ['Photography & Video', 'Photography…'],
    ['Music & Entertainment', 'Music & Ent…'],
    // Counted in grapheme clusters: "ດົ" and "ຕີ" are one character each.
    ['ດົນຕີ ແລະ ຄວາມບັນເທີງ', 'ດົນຕີ ແລະ ຄວາ…']
  ])('%s → %s', (label, expected) => {
    expect(truncateLabel(label)).toBe(expected)
  })

  it('never splits a Lao consonant from its tone mark', () => {
    // Each "ຕ່" is 2 UTF-16 units: cutting by units would strand the tone mark.
    const label = 'ຕ່'.repeat(13)

    expect(truncateLabel(label)).toBe(`${'ຕ່'.repeat(11)}…`)
  })
})

describe('signOf', () => {
  it.each([
    ['150000000.00', 1],
    ['0.01', 1],
    ['-0.01', -1],
    ['-123456789012345678.99', -1],
    ['0.00', 0],
    ['-0.00', 0],
    ['0', 0]
  ] as const)('%s → %d', (amount, sign) => {
    expect(signOf(amount)).toBe(sign)
  })

  it('refuses anything that is not a decimal string', () => {
    expect(() => signOf('1,000')).toThrow(TypeError)
  })
})

describe('gaps', () => {
  it.each([
    ['25000000.00', 'needed'],
    ['-25000000.00', 'surplus'],
    ['0.00', 'balanced']
  ] as const)('%s is %s', (amount, state) => {
    expect(gapState(lak(amount))).toBe(state)
  })

  it('shows the amount without its sign, keeping every digit', () => {
    expect(absolute(lak('-123456789012345678.49'))).toEqual(lak('123456789012345678.49'))
    expect(absolute(lak('5.00'))).toEqual(lak('5.00'))
  })
})

describe('hasActivity', () => {
  function dashboard(total: string, committed: string, paid: string): Dashboard {
    return {
      summary: {
        revenue: { expected: lak('0.00'), received: lak('0.00'), total: lak(total) },
        expenses: { estimated: lak('0.00'), actual: lak('0.00'), paid: lak(paid), committed: lak(committed) }
      }
    } as Dashboard
  }

  it.each([
    ['0.00', '0.00', '0.00', false],
    ['1000.00', '0.00', '0.00', true],
    ['0.00', '1000.00', '0.00', true],
    // Cancelled expense whose deposit was forfeited.
    ['0.00', '0.00', '1000.00', true]
  ] as const)('revenue %s, committed %s, paid %s → %s', (total, committed, paid, expected) => {
    expect(hasActivity(dashboard(total, committed, paid))).toBe(expected)
  })
})
