import { readFileSync } from 'node:fs';
import { fileURLToPath } from 'node:url';

import { describe, expect, it } from 'vitest';

import { THEMES } from '@/lib/theme';

/**
 * Every palette's text pairs, against WCAG AA (docs/09 §9, NFR-ACC-01).
 *
 * This is the companion to scripts/a11y.mjs, not a duplicate of it, and the
 * division of labour is deliberate:
 *
 *   - The browser gate checks what is ON a page, in a real cascade, and so
 *     catches composition faults. It can only check the pages it can reach,
 *     and the web CI job has no API, so most civic screens are out of its
 *     reach.
 *   - This checks the SOURCE of colour exhaustively — every pair in every
 *     palette, including pairs no reachable page happens to render. It runs in
 *     milliseconds with no browser, and it fails the moment a bad value is
 *     written rather than when someone switches HW_THEME in production.
 *
 * Reading tokens.css as text rather than importing it is the point: it is the
 * only file in the project that holds a colour, so the test and the thing it
 * tests cannot drift apart.
 */

const CSS = readFileSync(fileURLToPath(new URL('../tokens.css', import.meta.url)), 'utf8');

/** sRGB relative luminance, per WCAG 2.1. */
function luminance(hex: string): number {
  const channel = (value: number) => {
    const c = value / 255;

    return c <= 0.04045 ? c / 12.92 : ((c + 0.055) / 1.055) ** 2.4;
  };

  const [r, g, b] = [1, 3, 5].map((i) => Number.parseInt(hex.slice(i, i + 2), 16));

  return 0.2126 * channel(r) + 0.7152 * channel(g) + 0.0722 * channel(b);
}

export function contrast(foreground: string, background: string): number {
  const [a, b] = [luminance(foreground), luminance(background)];

  return (Math.max(a, b) + 0.05) / (Math.min(a, b) + 0.05);
}

/**
 * The colour tokens of one palette.
 *
 * Every palette, the default included, is a self-contained
 * `[data-theme="…"]` block: `:root` holds only shape and type. So there is no
 * inheritance to fall back on, and a palette that forgets a token renders that
 * token as nothing at all — which is why the token sets are compared below.
 */
function palette(name: string): Record<string, string> {
  const block = new RegExp(`\\[data-theme="${name}"\\]\\s*\\{([^}]*)\\}`).exec(CSS);

  if (block === null) {
    throw new Error(`tokens.css has no block for the ${name} palette`);
  }

  const tokens: Record<string, string> = {};
  for (const [, key, value] of block[1].matchAll(/--([\w-]+):\s*(#[0-9a-f]{6})/gi)) {
    tokens[key] = value.toLowerCase();
  }

  return tokens;
}

/**
 * Pairs that carry text, so each needs 4.5:1. Written as "what a reader sees"
 * rather than as token names, because a failure should say which screen is
 * wrong, not which variable is.
 */
const TEXT_PAIRS: Array<[fg: string, bg: string, what: string]> = [
  ['text', 'bg', 'body text on the page'],
  ['text', 'surface', 'body text on a card'],
  ['text-muted', 'bg', 'muted text on the page'],
  ['text-muted', 'surface', 'muted text on a card'],
  ['on-accent', 'accent', "a primary button's label"],
  ['on-danger', 'danger', "a destructive button's label"],
  ['accent-ink', 'accent-wash', 'accent text on its own wash'],
  ['state-verified', 'surface', 'a verified badge on a card'],
  ['state-pending', 'surface', 'a pending badge on a card'],
  ['state-vacant', 'surface', 'a vacant seat on a card'],
  ['plate-number', 'plate-bg', 'the ward numeral on its plate'],
];

describe('palette contrast', () => {
  it.each(THEMES)('%s meets WCAG AA wherever it carries text', (theme) => {
    const tokens = palette(theme);

    const failures = TEXT_PAIRS.flatMap(([fg, bg, what]) => {
      const ratio = contrast(tokens[fg], tokens[bg]);

      return ratio >= 4.5
        ? []
        : [`${what}: ${ratio.toFixed(2)}:1 (${tokens[fg]} on ${tokens[bg]}), needs 4.5:1`];
    });

    expect(failures).toEqual([]);
  });

  it.each(THEMES)('%s keeps a filled button readable while it is hovered', (theme) => {
    // Button's hover: 90% of its own colour, 10% of the text colour, in sRGB.
    const tokens = palette(theme);
    const mix = (colour: string) =>
      `#${[1, 3, 5]
        .map((at) => {
          const part = (hex: string) => parseInt(hex.slice(at, at + 2), 16);

          return Math.round(part(colour) * 0.9 + part(tokens.text) * 0.1)
            .toString(16)
            .padStart(2, '0');
        })
        .join('')}`;

    expect(contrast(tokens['on-accent'], mix(tokens.accent))).toBeGreaterThanOrEqual(4.5);
    expect(contrast(tokens['on-danger'], mix(tokens.danger))).toBeGreaterThanOrEqual(4.5);
  });

  it('has a block for every palette the code offers, and no more', () => {
    const declared = [...CSS.matchAll(/\[data-theme="(\w+)"\]\s*\{/g)].map(([, name]) => name);

    expect(new Set(declared)).toEqual(new Set(THEMES));
  });

  it('defines the same tokens in every palette', () => {
    // A palette that omits one renders it as nothing, since there is no
    // inheritance between them — an unstyled element rather than a wrong
    // colour, and only in the palette nobody is currently looking at.
    const reference = Object.keys(palette('himal')).sort();

    THEMES.forEach((theme) => {
      expect({ [theme]: Object.keys(palette(theme)).sort() }).toEqual({ [theme]: reference });
    });
  });

  it('measures a known pair correctly', () => {
    // Sanity on the formula itself: black on white is 21:1 exactly.
    expect(contrast('#000000', '#ffffff')).toBeCloseTo(21, 5);
    expect(contrast('#ffffff', '#ffffff')).toBeCloseTo(1, 5);
  });
});
