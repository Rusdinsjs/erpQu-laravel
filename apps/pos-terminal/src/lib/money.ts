/**
 * Integer-scaled fixed-point monetary helpers (scale = 100 / 2 decimal cents)
 * to eliminate IEEE-754 floating-point drift in offline POS calculations.
 */

export function toMinorUnits(amount: number | string): number {
  const num = typeof amount === 'string' ? Number(amount) : amount;
  if (!Number.isFinite(num)) return 0;
  return Math.round(num * 100);
}

export function fromMinorUnits(minor: number): number {
  return minor / 100;
}

export function formatDecimal4(minor: number): string {
  const sign = minor < 0 ? '-' : '';
  const abs = Math.abs(Math.round(minor));
  const whole = Math.floor(abs / 100);
  const frac = String(abs % 100).padStart(2, '0');
  return `${sign}${whole}.${frac}00`;
}

export function formatIdr(minor: number): string {
  return `Rp ${Math.round(minor / 100).toLocaleString('id-ID')}`;
}

export interface LineCalcResult {
  grossMinor: number;
  discountMinor: number;
  dppMinor: number;
  taxMinor: number;
  lineTotalMinor: number;
}

/**
 * Computes tax-inclusive retail line totals dynamically from `taxRatePct`
 * (`0` for NON_PPN, `11` for PPN_11, `12` for PPN_12, etc.).
 */
export function calculatePosLine(
  qty: number,
  unitPriceMinor: number,
  discountMinor: number,
  taxRatePct: number,
): LineCalcResult {
  const grossMinor = Math.round(qty * unitPriceMinor);
  const safeDisc = Math.max(0, Math.min(grossMinor, Math.round(discountMinor)));
  const netInclusive = grossMinor - safeDisc;

  if (!Number.isFinite(taxRatePct) || taxRatePct <= 0) {
    return {
      grossMinor,
      discountMinor: safeDisc,
      dppMinor: netInclusive,
      taxMinor: 0,
      lineTotalMinor: netInclusive,
    };
  }

  // Exact tax-inclusive DPP = round(netInclusive * 10000 / (10000 + rateBps))
  const rateBps = Math.round(taxRatePct * 100);
  const dppMinor = Math.round((netInclusive * 10000) / (10000 + rateBps));
  const taxMinor = netInclusive - dppMinor;

  return {
    grossMinor,
    discountMinor: safeDisc,
    dppMinor,
    taxMinor,
    lineTotalMinor: netInclusive,
  };
}
