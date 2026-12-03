import type { BudgetHealth, CurrencyCode, Dashboard, DecimalString, Money } from '~/types/api'
// Explicit import (not the Nuxt auto-import) so the unit tests can load this file.
import { CURRENCIES } from '~/utils/money'

/*
 * Dashboard helpers. The API computes every figure; nothing here adds, subtracts or rounds
 * money. Amount strings are only inspected (sign, zero) or, for drawing, turned into numbers.
 */

const DECIMAL = /^-?\d+(\.\d+)?$/

/**
 * A money string as a Chart.js data point. ONLY for bar lengths and slice angles: a double
 * holds 15–17 significant digits, plenty for a pixel, not for a label. Every label and
 * tooltip formats the original string with formatMoney().
 */
export function chartValue(amount: DecimalString): number {
  return Number(amount)
}

/**
 * Short axis tick for a plotted value: "₭150M", "₭1,5B", "$12.5K". Axis ticks are not
 * amounts from the API (Chart.js picks round steps), so this is the one place a number is
 * formatted. The currency's decimal mark is kept ("1,5" for kip, as in "₭1.500.000,5").
 */
export function compactMoney(value: number, currency: CurrencyCode): string {
  const { symbol, decimal } = CURRENCIES[currency]
  const compact = new Intl.NumberFormat('en-US', { notation: 'compact', maximumFractionDigits: 1 })
    .format(Math.abs(value))
    .replace('.', decimal)

  return (value < 0 ? '-' : '') + symbol + compact
}

/**
 * Shortens an axis label to at most `max` characters with an ellipsis ("Photography & Video"
 * → "Photography…"). Counts grapheme clusters, not UTF-16 units, so a Lao vowel or tone mark
 * is never split from its consonant. The full name stays in the tooltip.
 */
export function truncateLabel(label: string, max = 12): string {
  const graphemes = [...new Intl.Segmenter(undefined, { granularity: 'grapheme' }).segment(label)].map(part => part.segment)

  return graphemes.length <= max ? label : `${graphemes.slice(0, max - 1).join('').trimEnd()}…`
}

/** -1, 0 or 1, read from the string itself. */
export function signOf(amount: DecimalString): -1 | 0 | 1 {
  if (!DECIMAL.test(amount)) {
    throw new TypeError(`Not a decimal amount: "${amount}"`)
  }

  if (/^-?0+(\.0+)?$/.test(amount)) {
    return 0
  }

  return amount.startsWith('-') ? -1 : 1
}

export function isZero(money: Money): boolean {
  return signOf(money.amount) === 0
}

/** The same amount without its minus sign, for figures whose label carries the direction. */
export function absolute(money: Money): Money {
  return { ...money, amount: money.amount.replace(/^-/, '') }
}

export type GapState = 'needed' | 'surplus' | 'balanced'

/**
 * Funding and secured gaps are committed expenses minus revenue: positive means money is
 * still missing, negative means a surplus.
 */
export function gapState(gap: Money): GapState {
  switch (signOf(gap.amount)) {
    case 1: return 'needed'
    case -1: return 'surplus'
    default: return 'balanced'
  }
}

/**
 * Whether the wedding has any revenue or expense yet. Without any, the dashboard shows
 * getting-started guidance instead of zeros and empty charts. Revenue amounts are > 0, so
 * a revenue makes the total non-zero; an expense always has a committed or paid amount
 * (a cancelled one without payments counts as nothing, which is what it is).
 */
export function hasActivity(dashboard: Dashboard): boolean {
  const { revenue, expenses } = dashboard.summary

  return !isZero(revenue.total) || !isZero(expenses.committed) || !isZero(expenses.paid)
}

export interface ChartPalette {
  /** Categorical slots, fixed order (validated light/dark pairs from the dataviz palette). */
  series: string[]
  /** Slices past the categorical slots, and "no budget" bars. */
  neutral: string
  /** Planned-budget bars: recessive, so the coloured committed bar reads first. */
  planned: string
  health: Record<BudgetHealth, string>
  text: string
  grid: string
}

/**
 * Chart colours per colour mode. Canvas cannot read CSS variables, so both modes are spelled
 * out. Status colours are reserved for budget health and never used for a series; they are
 * always paired with an icon and a label in the page.
 */
export function chartPalette(dark: boolean): ChartPalette {
  return dark
    ? {
        series: ['#3987e5', '#d95926', '#199e70', '#c98500', '#d55181', '#0ca30c', '#9085e9', '#e66767'],
        neutral: '#6b6a65',
        planned: '#52514e',
        health: { green: '#0ca30c', amber: '#fab219', red: '#d03b3b' },
        text: '#c3c2b7',
        grid: '#2c2c2a'
      }
    : {
        series: ['#2a78d6', '#eb6834', '#1baf7a', '#eda100', '#e87ba4', '#008300', '#6250d6', '#e34948'],
        neutral: '#b5b3ab',
        planned: '#c3c2b7',
        health: { green: '#0ca30c', amber: '#fab219', red: '#d03b3b' },
        text: '#52514e',
        grid: '#e1e0d9'
      }
}

/** `#rrggbb` plus an alpha (0–1) as `rgb(r g b / a)`, for gradient stops that fade a colour out. */
export function withAlpha(hex: string, alpha: number): string {
  const value = Number.parseInt(hex.slice(1), 16)

  return `rgb(${(value >> 16) & 255} ${(value >> 8) & 255} ${value & 255} / ${alpha})`
}

/** CSS twin of the canvas gradients, for legend swatches drawn as HTML. */
export function cssGradient(hex: string): string {
  return `linear-gradient(135deg, ${hex}, ${withAlpha(hex, 0.45)})`
}

/** The slice of a Chart.js scriptable context that the gradient builders read. */
interface GradientContext {
  chart: {
    ctx: CanvasRenderingContext2D
    chartArea?: { top: number, bottom: number, left: number, right: number }
  }
}

/**
 * Bar fill: full colour at the top fading to 45% at the baseline, so tall bars glow and the
 * value end stays the strongest. Gradients need the laid-out chart area, which does not exist
 * on Chart.js's first (measuring) pass: the solid colour is returned until it does. Canvas
 * gradients are cheap to build, so one per draw beats caching and invalidating on resize.
 */
export function barGradient(hex: string) {
  return ({ chart }: GradientContext): CanvasGradient | string => {
    if (!chart.chartArea) {
      return hex
    }

    const gradient = chart.ctx.createLinearGradient(0, chart.chartArea.top, 0, chart.chartArea.bottom)
    gradient.addColorStop(0, hex)
    gradient.addColorStop(1, withAlpha(hex, 0.45))

    return gradient
  }
}

/**
 * Doughnut slice fill: radial from the hole (lighter) to the rim (full colour), so every
 * slice keeps its own hue end to end and stays tellable apart from its neighbours.
 * `cutout` is the doughnut's hole as a share of the radius (0.62 for '62%').
 */
export function arcGradient(hex: string, cutout: number) {
  return ({ chart }: GradientContext): CanvasGradient | string => {
    if (!chart.chartArea) {
      return hex
    }

    const { top, bottom, left, right } = chart.chartArea
    const x = (left + right) / 2
    const y = (top + bottom) / 2
    const outer = Math.min(right - left, bottom - top) / 2
    const gradient = chart.ctx.createRadialGradient(x, y, outer * cutout, x, y, outer)
    gradient.addColorStop(0, withAlpha(hex, 0.55))
    gradient.addColorStop(1, hex)

    return gradient
  }
}
