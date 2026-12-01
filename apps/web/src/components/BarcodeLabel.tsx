'use client';

import { CODE128_QUIET_ZONE_MODULES, code128Bars, code128ModuleCount, isCode128Encodable } from '@/lib/code128';

type Props = {
  value: string;
  /** Product name and SKU printed above/below the bars. */
  name?: string;
  sku?: string;
  /** Show the print action (label only; the rest of the page is hidden while printing). */
  printable?: boolean;
};

const BAR_HEIGHT = 56;
/** Natural on-screen size per module; the preview shrinks to fit narrow containers instead of being clipped. */
const SCREEN_MODULE_PX = 2;
/** Printed bar width (X-dimension). 0.33 mm is a common, reliably scannable size for thermal and laser labels. */
const PRINT_X_DIMENSION_MM = 0.33;
/** A4 printable width minus margins; longer codes are scaled down to this rather than running off the page. */
const PRINT_MAX_WIDTH_MM = 190;

/**
 * Code 128 label preview. The value is rendered exactly as stored (leading zeros kept).
 *
 * Sizing: on screen the SVG is `width: 100%` capped at its natural size, so a long barcode shrinks to fit its
 * container and the stop pattern / quiet zone are never cut off. When printed, the bars get a fixed physical
 * size (capped to the page width), and printing hides everything except `#barcode-label`.
 */
export default function BarcodeLabel({ value, name, sku, printable = true }: Props) {
  const code = value.trim();
  if (!code) return null;
  if (!isCode128Encodable(code)) {
    return <p role="status" className="text-xs text-warning-700">Barcode memuat karakter yang tidak dapat dicetak sebagai Code 128.</p>;
  }

  const modules = code128ModuleCount(code) + CODE128_QUIET_ZONE_MODULES * 2;
  const screenWidth = modules * SCREEN_MODULE_PX;
  const printWidthMm = Math.min(modules * PRINT_X_DIMENSION_MM, PRINT_MAX_WIDTH_MM).toFixed(1);

  return (
    <div className="max-w-full rounded-lg border border-gray-200 p-3">
      <style>{`@media print {
        @page { margin: 5mm; }
        body * { visibility: hidden !important; }
        #barcode-label, #barcode-label * { visibility: visible !important; }
        /* fixed: not clipped by an overflow:auto ancestor such as a modal body */
        #barcode-label { position: fixed !important; left: 0; top: 0; max-width: none !important; }
        #barcode-label svg { width: ${printWidthMm}mm !important; max-width: none !important; height: auto !important; }
      }`}</style>
      <div id="barcode-label" className="inline-block max-w-full bg-white p-2 text-center font-mono text-[11px] leading-tight text-gray-900">
        {name && <div className="mx-auto max-w-[260px] truncate font-semibold">{name}</div>}
        <svg
          role="img"
          aria-label={`Barcode ${code}`}
          viewBox={`0 0 ${modules} ${BAR_HEIGHT}`}
          preserveAspectRatio="none"
          style={{ display: 'block', width: '100%', maxWidth: `${screenWidth}px`, aspectRatio: `${modules} / ${BAR_HEIGHT}`, height: 'auto' }}
        >
          <rect width={modules} height={BAR_HEIGHT} fill="#fff" />
          {code128Bars(code).map(([x, barWidth]) => (
            <rect key={x} x={x + CODE128_QUIET_ZONE_MODULES} y={0} width={barWidth} height={BAR_HEIGHT} fill="#000" />
          ))}
        </svg>
        <div className="break-all tracking-widest">{code}</div>
        {sku && <div className="text-gray-600">{sku}</div>}
      </div>
      {printable && (
        <div className="mt-2 print:hidden">
          <button type="button" onClick={() => window.print()} className="rounded-lg border border-gray-200 px-3 py-1.5 text-sm text-gray-700 hover:bg-gray-50">Cetak label</button>
        </div>
      )}
    </div>
  );
}
