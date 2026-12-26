import Link from 'next/link';

import { Separator } from '@workspace/ui/components/separator';
import { CorrectionsLink } from '@/components/layout/corrections-link';

/**
 * The footer, and the one place on every page that says "tell us we got it
 * wrong" (Milestone A, A7; FR-COR-01).
 *
 * Through v0.1 and v0.2 the corrections link was a mailto when an address
 * was configured and a link to the Sources page when it was not. Both are
 * gone: it is a form now (`HW-E15-F01-T02`), and a correction sent through
 * it lands in a municipality's moderation queue with a due date on it rather
 * than in an inbox somebody may or may not be reading.
 */
export function SiteFooter({
  links,
  corrections,
}: {
  links: Array<{ href: string; label: string }>;
  corrections: { locale: string; label: string };
}) {
  const className =
    'inline-flex min-h-[var(--tap-target)] items-center underline underline-offset-4';

  return (
    <footer className="mt-12 bg-card">
      <Separator />
      <nav className="mx-auto flex w-full max-w-[var(--content-width)] flex-wrap gap-x-5 px-4 py-4 text-sm text-muted-foreground">
        {links.map((link) => (
          <Link key={link.href} href={link.href} className={className}>
            {link.label}
          </Link>
        ))}

        {/* Its own component because it needs the current path, which a
            layout is not told. */}
        <CorrectionsLink locale={corrections.locale} label={corrections.label} className={className} />
      </nav>
    </footer>
  );
}
