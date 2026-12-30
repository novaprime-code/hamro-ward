/**
 * The sliver of Cloudflare's widget API this codebase touches
 * (the account, report and corrections forms, and components/form/turnstile). The script is loaded only where a
 * site key is configured, so every use has to tolerate its absence.
 */
declare global {
  interface Window {
    turnstile?: {
      reset: (widget?: string) => void;
      render: (
        box: HTMLElement,
        options: {
          sitekey: string;
          language: string;
          callback: (token: string) => void;
          'expired-callback': () => void;
        },
      ) => string | undefined;
      remove: (widget: string) => void;
    };
  }
}

export {};
