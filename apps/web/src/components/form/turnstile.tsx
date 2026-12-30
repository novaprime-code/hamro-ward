'use client';

import Script from 'next/script';
import { useCallback, useEffect, useRef } from 'react';

/**
 * Cloudflare's check, for a form that appears after the page has loaded.
 *
 * The other forms put a `cf-turnstile` div in the page and let the script
 * find it. That happens once, when the script arrives, so a form opened later
 * would stay unchecked; this one asks for its widget by name.
 */
export function Turnstile({
  siteKey,
  locale,
  onToken,
}: {
  siteKey: string;
  locale: string;
  onToken: (token: string | null) => void;
}) {
  const box = useRef<HTMLDivElement>(null);
  const widget = useRef<string | null>(null);
  const report = useRef(onToken);

  useEffect(() => {
    report.current = onToken;
  }, [onToken]);

  const draw = useCallback(() => {
    if (box.current === null || widget.current !== null) {
      return;
    }

    widget.current =
      window.turnstile?.render(box.current, {
        sitekey: siteKey,
        language: locale,
        callback: (token) => report.current(token),
        'expired-callback': () => report.current(null),
      }) ?? null;
  }, [siteKey, locale]);

  useEffect(
    () => () => {
      if (widget.current !== null) {
        window.turnstile?.remove(widget.current);
        widget.current = null;
      }
    },
    [],
  );

  return (
    <>
      <div ref={box} />
      {/* onReady fires on every mount, including when the script is already here. */}
      <Script src="https://challenges.cloudflare.com/turnstile/v0/api.js?render=explicit" onReady={draw} />
    </>
  );
}
