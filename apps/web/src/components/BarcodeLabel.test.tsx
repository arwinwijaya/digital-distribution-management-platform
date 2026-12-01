import React from 'react';
import '@testing-library/jest-dom';
import { render, screen } from '@testing-library/react';
import BarcodeLabel from './BarcodeLabel';

describe('BarcodeLabel', () => {
  it('renders bars for the exact value with leading zeros and the product text', () => {
    render(<BarcodeLabel value="0001234" name="Teh Botol" sku="TEH-1" />);
    const svg = screen.getByRole('img', { name: 'Barcode 0001234' });
    expect(svg.querySelectorAll('rect').length).toBeGreaterThan(10);
    expect(screen.getByText('0001234')).toBeInTheDocument();
    expect(screen.getByText('Teh Botol')).toBeInTheDocument();
    expect(screen.getByRole('button', { name: 'Cetak label' })).toBeInTheDocument();
  });

  it('renders nothing for an empty value and a notice for a value Code 128 cannot print', () => {
    const { container, rerender } = render(<BarcodeLabel value="   " />);
    expect(container).toBeEmptyDOMElement();
    rerender(<BarcodeLabel value="café" />);
    expect(screen.getByRole('status')).toHaveTextContent('tidak dapat dicetak');
  });

  it('omits the print action when not printable', () => {
    render(<BarcodeLabel value="123" printable={false} />);
    expect(screen.queryByRole('button', { name: 'Cetak label' })).not.toBeInTheDocument();
  });

  // Regression: a long barcode used to overflow its container (e.g. the product modal) and the clipped
  // stop pattern made it undecodable. Independent ZXing decoding found it; these guard the fix.
  it('shrinks to fit its container on screen instead of overflowing and being clipped', () => {
    render(<BarcodeLabel value={'9876543210'.repeat(6) + '9876'} />);
    const svg = screen.getByRole('img', { name: /^Barcode 9876/ }) as unknown as SVGElement;

    expect(svg.style.width).toBe('100%');
    expect(svg.style.maxWidth).toMatch(/^\d+px$/);               // natural size is only an upper bound
    expect(svg.getAttribute('viewBox')).toMatch(/^0 0 \d+ 56$/);  // geometry scales; bars never lose their proportions
    expect(svg.parentElement?.className).toContain('max-w-full');
  });

  it('prints at a fixed physical bar width, capped to the page, in a position an overflow ancestor cannot clip', () => {
    const { container, rerender } = render(<BarcodeLabel value="0001234" />);
    const css = () => container.querySelector('style')?.textContent ?? '';

    expect(css()).toContain('position: fixed');
    expect(css()).toContain('max-width: none');
    const shortMm = Number(/width: ([\d.]+)mm/.exec(css())?.[1]);
    expect(shortMm).toBeGreaterThan(30);
    expect(shortMm).toBeLessThan(190);

    rerender(<BarcodeLabel value={'9'.repeat(64)} />);
    expect(Number(/width: ([\d.]+)mm/.exec(css())?.[1])).toBe(190);   // a 64-character code is scaled to the page, not cut off
  });

  it('keeps the human-readable text from forcing the label wider than its container', () => {
    render(<BarcodeLabel value={'1234567890'.repeat(6)} name="Produk" sku="SKU" />);

    expect(screen.getByText('1234567890'.repeat(6)).className).toContain('break-all');
  });
});
