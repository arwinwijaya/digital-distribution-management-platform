import type { ReactNode } from 'react';
import { Card, PageHeader } from '@/components/ui';

type Props = {
  title: string;
  description: string;
  /** What is missing and why this page does not offer the feature yet. */
  blocker: string;
  /** Existing working routes that cover part of this need. */
  alternatives?: readonly { href: string; label: string }[];
  children?: ReactNode;
};

/**
 * Explicit "not implemented" state for navigation targets whose capability is
 * blocked. It never fakes data or controls (see SYSTEM_DESIGN.md → Navigation contract).
 */
export default function FeatureUnavailable({ title, description, blocker, alternatives = [], children }: Props) {
  return (
    <div className="mx-auto max-w-3xl" data-testid="feature-unavailable">
      <PageHeader title={title} description={description} />
      <Card className="p-6">
        <span className="inline-block rounded bg-warning-50 px-2 py-0.5 text-xs font-medium text-warning-700">Belum tersedia</span>
        <p className="mt-3 text-sm text-gray-700">{blocker}</p>
        {alternatives.length > 0 && (
          <div className="mt-4">
            <p className="text-xs font-semibold uppercase tracking-wide text-gray-500">Yang sudah tersedia</p>
            <ul className="mt-2 list-disc pl-5 text-sm text-primary-700">
              {alternatives.map((alt) => <li key={alt.href}><a className="hover:underline" href={alt.href}>{alt.label}</a></li>)}
            </ul>
          </div>
        )}
        {children}
      </Card>
    </div>
  );
}
