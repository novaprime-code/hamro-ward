'use client';

import Link from 'next/link';
import { usePathname } from 'next/navigation';

import { correctionsHref } from '@/lib/corrections';

/**
 * "Report an error", in the footer of every page (FR-COR-01).
 *
 * A client component for one reason: it needs the path of the page the
 * reader is on, so the form can show what is being corrected and the API can
 * resolve the record from it — and a layout in the app router is not told
 * its own pathname.
 *
 * It replaces the mailto link this slot carried through v0.1 and v0.2
 * (`HW-E15-F01-T02`). What changes is not the form at the other end: it is
 * that a correction now lands in a municipality's moderation queue with a
 * due date, rather than in an inbox that may or may not be read.
 */
export function CorrectionsLink({
  locale,
  label,
  className,
}: {
  locale: string;
  label: string;
  className?: string;
}) {
  const pathname = usePathname();

  return (
    <Link href={correctionsHref(locale, pathname)} className={className}>
      {label}
    </Link>
  );
}
