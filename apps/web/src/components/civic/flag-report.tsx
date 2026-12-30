'use client';

import { Flag } from 'lucide-react';
import dynamic from 'next/dynamic';
import { useState } from 'react';

import { Button } from '@workspace/ui/components/button';
import type { Locale } from '@/i18n/config';

/*
 * Loaded when somebody opens it (`D-112`). Almost nobody who reads a report
 * flags it, and the form is most of what flagging weighs.
 */
const FlagForm = dynamic(() => import('@/components/civic/flag-form').then((module) => module.FlagForm));

/** The way in to the flag form (HW-E11-F03-T02, FR-ISS-13). */
export function FlagReport(props: {
  code: string;
  locale: Locale;
  copy: Record<string, string>;
  turnstileSiteKey: string | null;
}) {
  const [open, setOpen] = useState(false);

  return (
    <div className="space-y-3">
      <Button
        type="button"
        variant="ghost"
        size="sm"
        aria-expanded={open}
        aria-controls="flag-form"
        onClick={() => setOpen((current) => !current)}
      >
        <Flag aria-hidden="true" />
        {props.copy['issue.flag.open']}
      </Button>
      <div id="flag-form" hidden={!open}>
        {open ? <FlagForm {...props} /> : null}
      </div>
    </div>
  );
}
