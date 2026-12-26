'use client';

import { Toggle } from '@workspace/ui/components/toggle';
import { iconFor } from '@/components/civic/category-icon';
import type { Locale } from '@/i18n/config';
import { type Category, type CategoryKey, named } from '@/lib/report';

/**
 * Step 2 — what kind of problem (09 §5.5).
 *
 * One tap, fourteen choices, icon and text together. The icon is never the
 * only signal (project instructions §3): every tile carries its label, and an
 * icon the catalogue names but this build does not ship simply renders as the
 * label alone rather than as a gap.
 *
 * The list and its order come from the API, which reads the municipality's own
 * catalogue. "Other" is last because it is last there, not because this
 * component puts it there.
 */
export function CategoryGrid({
  copy,
  locale,
  categories,
  chosen,
  onChoose,
}: {
  copy: Record<string, string>;
  locale: Locale;
  categories: Category[];
  chosen: CategoryKey | null;
  onChoose: (key: CategoryKey) => void;
}) {
  return (
    <div className="space-y-3">
      <h2 className="font-display text-[20px] font-bold">{copy['category.title']}</h2>
      <p className="text-sm text-muted-foreground">{copy['category.help']}</p>
      <ul className="grid grid-cols-2 gap-2 sm:grid-cols-3">
        {categories.map((category) => {
          const Icon = iconFor(category.icon);

          return (
            <li key={category.key}>
              <Toggle
                variant="outline"
                pressed={chosen === category.key}
                onPressedChange={() => onChoose(category.key)}
                className="size-full min-h-24 flex-col p-3 text-center"
              >
                {Icon === null ? null : <Icon aria-hidden="true" className="size-6" />}
                <span>{named(category.label, locale)}</span>
              </Toggle>
            </li>
          );
        })}
      </ul>
    </div>
  );
}
