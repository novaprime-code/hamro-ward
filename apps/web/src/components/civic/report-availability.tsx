'use client';

import { useEffect, useState } from 'react';

import { Alert, AlertDescription } from '@workspace/ui/components/alert';
import { fetchReportForm, type ReportForm } from '@/lib/report';

/**
 * What a ward page says above its report button when reporting there is
 * restricted (HW-E30-F02-T04; 12 §12.4 rule 5, 09 §5.5).
 *
 * A client component on an otherwise static page, and that is the whole
 * design. The ward page is cached by URL and revalidated when a report
 * moves; the kill switch and the reporting scope are settings, changed by an
 * operator and revalidated by nothing, so a server-rendered notice would keep
 * saying whatever was true when the page was built. Fetching it in the
 * browser means the notice is live and the page stays cacheable.
 *
 * It says only what is true of the MUNICIPALITY — paused, or saved wards
 * only. Nothing here depends on who is reading, so the page still does not
 * vary by citizen, and the flow is still where a particular person is told
 * about their particular ward.
 *
 * Silent until it knows: a notice that flashes "reporting is restricted" and
 * then disappears is worse than one that arrives a moment late.
 */
export function ReportAvailability({
  slugPath,
  wardNumber,
  paused,
  savedWardsOnly,
}: {
  slugPath: string;
  wardNumber: number;
  /** "New reports are paused here for now…" */
  paused: string;
  /** "This municipality accepts reports only about wards saved to your account." */
  savedWardsOnly: string;
}) {
  const [form, setForm] = useState<ReportForm | null>(null);

  useEffect(() => {
    let live = true;

    void fetchReportForm(slugPath, wardNumber).then((response) => {
      if (live && response.status === 200) {
        setForm((response.body as { data: ReportForm }).data);
      }
    });

    return () => {
      live = false;
    };
  }, [slugPath, wardNumber]);

  if (form === null) {
    return null;
  }

  const notice = form.submissions_paused
    ? paused
    : form.reporting?.requires_saved_ward === true
      ? savedWardsOnly
      : null;

  if (notice === null) {
    return null;
  }

  return (
    <Alert>
      <AlertDescription>{notice}</AlertDescription>
    </Alert>
  );
}
