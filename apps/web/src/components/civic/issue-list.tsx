import Link from 'next/link';

import { iconFor } from '@/components/civic/category-icon';
import { StatusBadge } from '@/components/civic/status-badge';
import type { Locale } from '@/i18n/config';
import { pick } from '@/lib/api';
import { type IssueRow, relativeTime, reportedAt } from '@/lib/issues';

/**
 * A ward's published reports (09 §5.7).
 *
 * Each row: the category's icon and label, the title, the lifecycle badge, and
 * how long ago it was reported. Filters arrive in v0.3, so there is nothing
 * here to choose from yet — which is why there is no empty toolbar pretending
 * otherwise.
 *
 * The whole row is one link. A report's title is the only thing on it worth
 * reading first, and splitting the tap target between a title link and a
 * chevron costs a thumb on a small screen for nothing.
 */
export function IssueList({
  issues,
  locale,
  copy,
}: {
  issues: IssueRow[];
  locale: Locale;
  copy: Record<string, string>;
}) {
  return (
    <ul className="divide-y divide-border rounded-control border border-border bg-card">
      {issues.map((issue) => {
        const Icon = iconFor(issue.category.icon);
        const at = reportedAt(issue);

        return (
          <li key={issue.public_id}>
            <Link
              href={`/${locale}/issue/${issue.public_id}`}
              className="flex flex-col gap-2 p-3 hover:bg-muted focus-visible:bg-muted"
            >
              <div className="flex items-center gap-2 text-sm text-muted-foreground">
                {Icon === null ? null : <Icon aria-hidden="true" className="size-4 shrink-0" />}
                <span>{pick(issue.category.label, locale)}</span>
                <span aria-hidden="true">·</span>
                {/*
                  The instant is in the attribute and the human reading of it
                  in the text, so a screen reader and a hover both get the
                  exact time without the page printing a date nobody asked for.
                */}
                <time dateTime={at}>{relativeTime(at, locale)}</time>
              </div>

              {/*
                `lang` on the title and not on the row: a report written in
                Nepali on an English page is still Nepali text, and saying so
                is what lets a screen reader pronounce it and the right font
                subset load for it (§16).
              */}
              <p className="font-medium" lang={issue.language}>
                {issue.title}
              </p>

              <StatusBadge status={issue.lifecycle_status} copy={copy} locale={locale} />
            </Link>
          </li>
        );
      })}
    </ul>
  );
}
