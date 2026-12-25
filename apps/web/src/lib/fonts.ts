import localFont from 'next/font/local';

/*
 * The site's two typefaces, vendored rather than fetched from Google at build
 * time.
 *
 * `next/font/google` downloads the files during `next build`. The browser
 * never asks Google, but the build does, and in CI that request failed
 * intermittently (a TypeError inside next/font's Google loader, twice in an
 * hour on unrelated changes). A civic site's deploy should not depend on a
 * third party answering at the moment the image is built.
 *
 * These are the same files Google serves: the Fontsource variable-weight
 * subsets of Anek Devanagari and Noto Sans Devanagari (SIL Open Font License
 * 1.1, copies in src/fonts/). Devanagari and Latin are separate files, so each
 * is its own face with its unicode-range, and the CSS stacks the pair
 * (--font-display, --font-sans in globals.css): the browser downloads a subset
 * only when the page uses a character from it.
 *
 * That last sentence was not true until `D-109`. next/font preloads by
 * default, and a preload link is an instruction to fetch now — it does not
 * consult unicode-range, which is only consulted when the font is needed for
 * layout. So every page, in either language, fetched all four subsets up
 * front: 441 KB, of which an English page used 69 KB. The page-weight gate
 * (scripts/weight.mjs) is what found it; docs/09 had recorded an English page
 * as ~69 KB, a figure that described the intent rather than the behaviour.
 *
 * `preload: false` hands the decision back to unicode-range, and an English
 * page now costs 189 KB of font rather than 441 (measured; a device with its
 * own Devanagari drops that to 71 KB, which is the figure docs/09 always
 * claimed). A Nepali page is unchanged at 441 KB: it genuinely uses all four.
 *
 * THE TRADE: nothing is preloaded now, so a font is discovered when the CSS
 * that needs it is parsed rather than from the document head, and the real
 * face swaps in a beat later. `display: swap` means the text is readable
 * throughout, in the metric-matched fallback next/font generates. Preloading
 * only what a given locale needs would avoid even that, but next/font
 * declares fonts at module level, where the locale is not known, and exposes
 * no URL for the layout — which does know it — to preload by hand. Paying
 * 253 KB on every English page to save one swap was the worse half of that
 * trade.
 *
 * Anek's width axis is not included; nothing requested it from Google either.
 */

/* next/font requires literal arguments, so the unicode ranges are written out in each call. */

export const anekDevanagari = localFont({
  src: '../fonts/anek-devanagari-devanagari-wght-normal.woff2',
  weight: '100 900',
  variable: '--font-anek-deva',
  display: 'swap',
  preload: false,
  declarations: [
    {
      prop: 'unicode-range',
      value:
        'U+0900-097F, U+1CD0-1CF9, U+200C-200D, U+20A8, U+20B9, U+20F0, U+25CC, U+A830-A839, U+A8E0-A8FF, U+11B00-11B09',
    },
  ],
});

export const anekLatin = localFont({
  src: '../fonts/anek-devanagari-latin-wght-normal.woff2',
  weight: '100 900',
  variable: '--font-anek-latin',
  display: 'swap',
  preload: false,
  declarations: [
    {
      prop: 'unicode-range',
      value:
        'U+0000-00FF, U+0131, U+0152-0153, U+02BB-02BC, U+02C6, U+02DA, U+02DC, U+0304, U+0308, U+0329, U+2000-206F, U+20AC, U+2122, U+2191, U+2193, U+2212, U+2215, U+FEFF, U+FFFD',
    },
  ],
});

export const notoDevanagari = localFont({
  src: '../fonts/noto-sans-devanagari-devanagari-wght-normal.woff2',
  weight: '100 900',
  variable: '--font-noto-deva',
  display: 'swap',
  preload: false,
  declarations: [
    {
      prop: 'unicode-range',
      value:
        'U+0900-097F, U+1CD0-1CF9, U+200C-200D, U+20A8, U+20B9, U+20F0, U+25CC, U+A830-A839, U+A8E0-A8FF, U+11B00-11B09',
    },
  ],
});

export const notoLatin = localFont({
  src: '../fonts/noto-sans-devanagari-latin-wght-normal.woff2',
  weight: '100 900',
  variable: '--font-noto-latin',
  display: 'swap',
  preload: false,
  declarations: [
    {
      prop: 'unicode-range',
      value:
        'U+0000-00FF, U+0131, U+0152-0153, U+02BB-02BC, U+02C6, U+02DA, U+02DC, U+0304, U+0308, U+0329, U+2000-206F, U+20AC, U+2122, U+2191, U+2193, U+2212, U+2215, U+FEFF, U+FFFD',
    },
  ],
});

/** Every font variable, for the root <html> of each layout. */
export const fontVariables = [
  anekDevanagari,
  anekLatin,
  notoDevanagari,
  notoLatin,
]
  .map((font) => font.variable)
  .join(' ');
