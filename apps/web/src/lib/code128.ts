/**
 * Minimal Code 128 (subset B) encoder for printable barcode labels.
 * Subset B covers ASCII 32–126, which includes digits with their leading zeros
 * preserved (the value is encoded character by character, never as a number).
 */

/** Bar/space widths (bar first) for symbol values 0..105, then STOP at 106. */
export const CODE128_PATTERNS = [
  '212222', '222122', '222221', '121223', '121322', '131222', '122213', '122312', '132212', '221213',
  '221312', '231212', '112232', '122132', '122231', '113222', '123122', '123221', '223211', '221132',
  '221231', '213212', '223112', '312131', '311222', '321122', '321221', '312212', '322112', '322211',
  '212123', '212321', '232121', '111323', '131123', '131321', '112313', '132113', '132311', '211313',
  '231113', '231311', '112133', '112331', '132131', '113123', '113321', '133121', '313121', '211331',
  '231131', '213113', '213311', '213131', '311123', '311321', '331121', '312113', '312311', '332111',
  '314111', '221411', '431111', '111224', '111422', '121124', '121421', '141122', '141221', '112214',
  '112412', '122114', '122411', '142112', '142211', '241211', '221114', '413111', '241112', '134111',
  '111242', '121142', '121241', '114212', '124112', '124211', '411212', '421112', '421211', '212141',
  '214121', '412121', '111143', '111341', '131141', '114113', '114311', '411113', '411311', '113141',
  '114131', '311141', '411131', '211412', '211214', '211232',
  '2331112',
] as const;

const START_B = 104;
const STOP = 106;

export const CODE128_QUIET_ZONE_MODULES = 10;

/** True when every character can be encoded in subset B. */
export function isCode128Encodable(value: string): boolean {
  return value.length > 0 && value.split('').every((char) => char.charCodeAt(0) >= 32 && char.charCodeAt(0) <= 126);
}

/** Symbol values including start, data, checksum and stop. */
export function code128Symbols(value: string): number[] {
  if (!isCode128Encodable(value)) throw new Error('Barcode hanya boleh berisi karakter ASCII yang dapat dicetak.');
  const data = value.split('').map((char) => char.charCodeAt(0) - 32);
  const checksum = data.reduce((sum, symbol, index) => sum + symbol * (index + 1), START_B) % 103;
  return [START_B, ...data, checksum, STOP];
}

/** Run-length module widths, alternating bar/space starting with a bar. */
export function code128Widths(value: string): number[] {
  return code128Symbols(value).flatMap((symbol) => CODE128_PATTERNS[symbol].split('').map(Number));
}

/** Total width in modules (excluding quiet zones). */
export function code128ModuleCount(value: string): number {
  return code128Widths(value).reduce((sum, width) => sum + width, 0);
}

/** Bars as `[x, width]` module spans (quiet zone not included). */
export function code128Bars(value: string): [number, number][] {
  const bars: [number, number][] = [];
  let x = 0;
  code128Widths(value).forEach((width, index) => {
    if (index % 2 === 0) bars.push([x, width]);
    x += width;
  });
  return bars;
}
