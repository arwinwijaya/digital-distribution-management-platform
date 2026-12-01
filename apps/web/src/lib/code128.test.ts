import { CODE128_PATTERNS, code128Bars, code128ModuleCount, code128Symbols, code128Widths, isCode128Encodable } from './code128';

describe('code128 subset B encoder', () => {
  it('adds start B, data symbols, a mod-103 checksum and stop', () => {
    // "A" = 33; checksum = (104 + 33*1) % 103 = 34.
    expect(code128Symbols('A')).toEqual([104, 33, 34, 106]);
    // "Hi" = 'H'(40), 'i'(73): (104 + 40 + 73*2) % 103 = 84.
    expect(code128Symbols('Hi')).toEqual([104, 40, 73, 84, 106]);
  });

  it('preserves leading zeros (digits are characters, not a number)', () => {
    expect(code128Symbols('0001234')).toEqual([104, 16, 16, 16, 17, 18, 19, 20, expect.any(Number), 106]);
    expect(code128Symbols('0001234')).not.toEqual(code128Symbols('1234'));
  });

  it('every table pattern is 11 modules wide (stop is 13) and patterns are unique', () => {
    expect(CODE128_PATTERNS).toHaveLength(107);
    CODE128_PATTERNS.forEach((pattern, symbol) => {
      const modules = pattern.split('').reduce((sum, width) => sum + Number(width), 0);
      expect(modules).toBe(symbol === 106 ? 13 : 11);
    });
    expect(new Set(CODE128_PATTERNS).size).toBe(107);
    for (const value of ['A', '0001234', 'SKU-1/2 x', '8999999012345']) {
      expect(code128ModuleCount(value)).toBe(11 * (code128Symbols(value).length - 1) + 13);
    }
  });

  it('starts with a bar, so bars begin at module 0, and spans never overlap', () => {
    const bars = code128Bars('0001234');
    expect(bars[0][0]).toBe(0);
    bars.slice(1).forEach(([x], index) => expect(x).toBeGreaterThan(bars[index][0] + bars[index][1]));
  });

  it('rejects empty and non-ASCII values', () => {
    expect(isCode128Encodable('')).toBe(false);
    expect(isCode128Encodable('café')).toBe(false);
    expect(isCode128Encodable('ABC 123')).toBe(true);
    expect(() => code128Symbols('café')).toThrow();
  });
});
