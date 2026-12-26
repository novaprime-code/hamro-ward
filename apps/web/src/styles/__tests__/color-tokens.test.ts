import { readdirSync, readFileSync, statSync } from 'node:fs';
import { join } from 'node:path';
import { fileURLToPath } from 'node:url';

import { describe, expect, it } from 'vitest';

/**
 * No component may name a colour. Every one comes from a token.
 *
 * `globals.css` says tokens.css is "the only file in the application that
 * contains a colour value", and that claim is what makes switching a palette a
 * one-file edit — HW_THEME repaints the whole site because nothing anywhere
 * else has an opinion. A single `bg-slate-100` or `#1f2937` in a component
 * silently makes that false: four palettes keep working, the fifth shows one
 * element that did not move.
 *
 * A sentence in a comment cannot enforce that; this can. It reads every source
 * file and fails on a Tailwind palette utility (`bg-slate-100`, `text-red-600`,
 * `border-white`) or a literal colour (`#1f2937`, `rgb(...)`, `oklch(...)`).
 * The semantic utilities — bg-card, text-muted-foreground, border-border — are
 * not colours; they are names that resolve through @theme to the active
 * palette, so they pass, as they should.
 *
 * Three files are allowed to hold colours, each for a stated reason, and the
 * list is the whole exception: adding to it should feel like a decision.
 */

const SRC = fileURLToPath(new URL('../..', import.meta.url));

/** The shared primitives. They render on every page, so the rule covers them too. */
const UI = fileURLToPath(new URL('../../../../../packages/ui/src/', import.meta.url));

/**
 * Where a colour may legitimately live.
 *
 *  - `tokens.css` is the palettes themselves.
 *  - `lib/og/palette.ts` mirrors seven of them as hex because Satori renders
 *    share cards outside the browser, with no custom properties to resolve.
 *    Its own test fails if a value drifts from tokens.css.
 *  - These two tests read colours in order to check them.
 */
const ALLOWED_FILES = [
  'styles/tokens.css',
  'lib/og/palette.ts',
  'styles/__tests__/contrast.test.ts',
  'styles/__tests__/color-tokens.test.ts',
];

/**
 * Lines allowed one named colour each, because what they colour is not UI.
 *
 *  - The QR code's quiet zone is read by a camera, not by a person, and must
 *    stay light whichever palette the person browsing has.
 *  - The downscaler's matte is the colour a transparent PNG is flattened onto
 *    before it is re-encoded as a JPEG. It is pixel data in a file, not paint
 *    on a screen, and the server's pipeline flattens onto the same white.
 */
const ALLOWED_LINES = [
  'components/staff/staff-sign-in.tsx:bg-white',
  'lib/downscale.ts:#ffffff',
];

/** Tailwind's own palette — the names that mean a fixed colour rather than a role. */
const FIXED = [
  'slate',
  'gray',
  'zinc',
  'neutral',
  'stone',
  'red',
  'orange',
  'amber',
  'yellow',
  'lime',
  'green',
  'emerald',
  'teal',
  'cyan',
  'sky',
  'blue',
  'indigo',
  'violet',
  'purple',
  'fuchsia',
  'pink',
  'rose',
  'white',
  'black',
].join('|');

const UTILITY = new RegExp(
  `\\b(?:bg|text|border|ring|outline|fill|stroke|decoration|shadow|from|via|to|divide|placeholder|caret|accent)-(?:${FIXED})\\b(?:-\\d{2,3})?`,
  'g',
);

const LITERAL = /#[0-9a-fA-F]{3,8}\b|\brgba?\(|\boklch\(|\bhsla?\(/g;

function sourceFiles(dir: string): string[] {
  return readdirSync(dir).flatMap((entry) => {
    const path = join(dir, entry);

    if (statSync(path).isDirectory()) {
      return sourceFiles(path);
    }

    return /\.(tsx?|css)$/.test(entry) ? [path] : [];
  });
}

type Offence = { file: string; line: number; found: string };

function offences(): Offence[] {
  const found: Offence[] = [];

  for (const path of [...sourceFiles(SRC), ...sourceFiles(UI)]) {
    const relative = (path.startsWith(UI) ? `packages/ui/${path.slice(UI.length)}` : path.slice(SRC.length)).replace(
      /\\/g,
      '/',
    );

    if (ALLOWED_FILES.includes(relative)) {
      continue;
    }

    readFileSync(path, 'utf8')
      .split('\n')
      .forEach((text, index) => {
        for (const match of [...text.matchAll(UTILITY), ...text.matchAll(LITERAL)]) {
          const token = match[0];

          /* A line may be allowed for one named colour, not blanket-allowed. */
          if (ALLOWED_LINES.includes(`${relative}:${token}`)) {
            continue;
          }

          found.push({ file: relative, line: index + 1, found: token });
        }
      });
  }

  return found;
}

describe('colour tokens', () => {
  it('finds no fixed colour outside the files allowed to hold one', () => {
    expect(offences()).toEqual([]);
  });

  it('reads the files it claims to read', () => {
    /*
     * A test that silently walked an empty tree would pass forever. This
     * fails if the directory layout moves out from under it.
     */
    expect(sourceFiles(SRC).length).toBeGreaterThan(50);
    expect(sourceFiles(UI).length).toBeGreaterThan(10);
  });

  it('still recognises a fixed colour when it sees one', () => {
    expect('bg-slate-100 text-red-600 border-white'.match(UTILITY)).toEqual([
      'bg-slate-100',
      'text-red-600',
      'border-white',
    ]);
    expect('#1f2937 rgb(0 0 0) oklch(0.5 0 0)'.match(LITERAL)).toEqual(['#1f2937', 'rgb(', 'oklch(']);
  });
});
