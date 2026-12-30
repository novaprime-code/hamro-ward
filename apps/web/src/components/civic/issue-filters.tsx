import Link from 'next/link';

import { Button } from '@workspace/ui/components/button';
import { NativeSelect, NativeSelectOption } from '@workspace/ui/components/native-select';

import { FormField } from '@/components/form/form-field';
import type { Locale } from '@/i18n/config';
import { pick } from '@/lib/api';
import { type IssueFilters, type IssueFilterOptions, isFiltered, statusLabel } from '@/lib/issues';

/**
 * Category and status, for a ward's list of reports (FR-ISS-11).
 *
 * A plain GET form: it works before any JavaScript arrives, adds none, and
 * leaves an address that can be shared. It has no `page` field, so changing a
 * filter always starts again at page one.
 */
export function IssueFilterForm({
  action,
  filters,
  options,
  locale,
  copy,
}: {
  action: string;
  filters: IssueFilters;
  options: IssueFilterOptions;
  locale: Locale;
  copy: Record<string, string>;
}) {
  return (
    <form
      method="get"
      action={action}
      // The selects are uncontrolled, and "show all" is a client navigation
      // that keeps them mounted; the key is what makes them follow the URL.
      key={`${filters.category ?? ''}|${filters.status ?? ''}`}
      className="grid gap-3 sm:grid-cols-[1fr_1fr_auto] sm:items-end"
    >
      <FormField label={copy['ward.issuesFilterCategory']} htmlFor="issue-category">
        <NativeSelect id="issue-category" name="category" defaultValue={filters.category ?? ''}>
          <NativeSelectOption value="">{copy['ward.issuesFilterAllCategories']}</NativeSelectOption>
          {options.categories.map((category) => (
            <NativeSelectOption key={category.key} value={category.key}>
              {pick(category.label, locale)}
            </NativeSelectOption>
          ))}
        </NativeSelect>
      </FormField>

      <FormField label={copy['ward.issuesFilterStatus']} htmlFor="issue-status">
        <NativeSelect id="issue-status" name="status" defaultValue={filters.status ?? ''}>
          <NativeSelectOption value="">{copy['ward.issuesFilterAllStatuses']}</NativeSelectOption>
          {options.statuses.map((status) => (
            <NativeSelectOption key={status} value={status}>
              {statusLabel(status, copy)}
            </NativeSelectOption>
          ))}
        </NativeSelect>
      </FormField>

      <div className="flex flex-wrap items-center gap-3">
        <Button type="submit" variant="outline" className="h-12">
          {copy['ward.issuesFilterApply']}
        </Button>
        {isFiltered(filters) ? (
          <Link className="inline-flex min-h-11 items-center underline" href={action}>
            {copy['ward.issuesFilterClear']}
          </Link>
        ) : null}
      </div>
    </form>
  );
}
