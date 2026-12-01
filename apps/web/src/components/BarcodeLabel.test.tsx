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
});
