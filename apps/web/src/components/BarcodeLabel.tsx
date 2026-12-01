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

const MODULE_PX = 2;
const BAR_HEIGHT = 56;

/**
 * Code 128 label preview. The value is rendered exactly as stored (leading zeros kept).
 * Printing hides everything except `#barcode-label`, so the browser prints one label.
 */
export default function BarcodeLabel({ value, name, sku, printable = true }: Props) {
  const code = value.trim();
  if (!code) return null;
  if (!isCode128Encodable(code)) {
    return <p role="status" className="text-xs text-warning-700">Barcode memuat karakter yang tidak dapat dicetak sebagai Code 128.</p>;
  }

  const modules = code128ModuleCount(code) + CODE128_QUIET_ZONE_MODULES * 2;
  const width = modules * MODULE_PX;

  return (
    <div className="rounded-lg border border-gray-200 p-3">
      <style>{`@media print { body * { visibility: hidden !important; } #barcode-label, #barcode-label * { visibility: visible !important; } #barcode-label { position: absolute; left: 0; top: 0; } }`}</style>
      <div id="barcode-label" className="inline-block bg-white p-2 text-center font-mono text-[11px] leading-tight text-gray-900">
        {name && <div className="max-w-[260px] truncate font-semibold">{name}</div>}
        <svg role="img" aria-label={`Barcode ${code}`} width={width} height={BAR_HEIGHT} viewBox={`0 0 ${modules} ${BAR_HEIGHT}`} preserveAspectRatio="none" shapeRendering="crispEdges">
          <rect width={modules} height={BAR_HEIGHT} fill="#fff" />
          {code128Bars(code).map(([x, barWidth]) => (
            <rect key={x} x={x + CODE128_QUIET_ZONE_MODULES} y={0} width={barWidth} height={BAR_HEIGHT} fill="#000" />
          ))}
        </svg>
        <div className="tracking-widest">{code}</div>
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
