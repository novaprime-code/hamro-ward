# Hamro Ward — 09 UX/UI Specification

> **Status:** v0.2, describing what is built
> **Date:** 2026-12-16
> **Implements:** `03` FR-OFF, FR-SRC, FR-ISS, FR-ACC, FR-SHR, FR-L10N; NFR-ACC, NFR-PERF, NFR-NEU; `12` §11–15
> **Review needed:** Native Nepali UX writer for all copy (B7)
>
> **How to read this.** Until 2026-12-16 this document described a design that
> was never built: a single ink-and-brass palette that was replaced by five
> switchable ones (`D-017`), and about a third of the screens as they were
> sketched rather than as they shipped. It has been rewritten against the code.
>
> A screen described here in the present tense exists and can be opened.
> Anything still ahead is marked with the version it belongs to, or with the
> task that has to land first. Where this document and the code disagree, the
> code is right and this is a bug in the document — say so rather than building
> to the sketch.

---

## 1. Design brief

| Item | Definition |
|---|---|
| Subject | The citizen's own ward: the local government unit closest to daily life |
| Audience | Nepali adults on mid-range Android phones, often on mobile data, many unfamiliar with civic terms |
| Primary job | Answer "Who represents my ward, what's happening here, and how do I know it's true?" in under two minutes |
| Emotional target | Calm, official-feeling but human, trustworthy. **Never** partisan, alarmist, or campaign-like |

**Visual source material.** The design draws on the real objects of local government in Nepal:

* the painted **ward office signboard**, where the ward number is the most prominent thing
* notice boards (सूचना पाटी) with stamped, dated notices
* the ballot's fixed ordering of seats

It does not borrow from party campaign material, news-site layouts, or SaaS dashboards.

**The one memorable element: the ward plate.** A signboard-like block with the ward number set very large in Devanagari numerals (वडा नं. ४), and the local level and district beneath. Everything else stays quiet.

---

## 2. Principles

1. **Answer first.** The ward page shows who holds each seat before anything else. There is no hero marketing.
2. **Every fact shows its footing.** A provenance badge sits next to facts and links to the evidence page (§5.4). "Not yet verified" is a visible, respectable state, not an error, and a page says how much of a ward it has confirmed rather than quietly omitting the rest.
3. **Order is neutral.** Seats follow ballot order and people are never sorted by party. The "Why this order?" explanation is not built yet.
4. **Lists before maps, text before images.** These are cheap to load. Heavy features are opt-in (maps, photos at full size).
5. **One idea per screen on mobile.** No dense tables; comparisons stack vertically.
6. **Plain Nepali.** Everyday words first, official terms in parentheses when needed.
7. **Structure carries meaning.** Borders, dashes and numbering encode information (for example, a dashed outline means unverified, and numbering is used only for real sequences like report steps).

---

## 3. Design tokens

### 3.1 Colour

Deliberately **not** red, green, saffron or royal blue as the accent, in any
palette: those read as party or flag colours. The rule holds; the single
ink-and-brass palette this document used to specify does not. The site ships
**five palettes**, chosen by one environment variable (`HW_THEME`, default
`himal`) and applied as `data-theme` on `<html>`. Nothing is rebuilt to switch.

`apps/web/src/styles/tokens.css` is the only file in the application that
contains a colour value. Every component refers to semantic names, so a palette
is a block in that file plus a name in `src/lib/theme.ts`.

| Palette | What it is | Accent |
|---|---|---|
| `himal` | cool slate with deep teal — the default | `#0f6e70` |
| `sal` | walnut and amber, like a wooden notice board | `#9b6624` |
| `aaba` | plum, quiet and unusual | `#6b3a5b` |
| `raat` | night, for phones after dark | `#67d6b5` |
| `kagaj` | newsprint black and white, one violet | `#5b21b6` |

Every palette defines the same names. A component never names a colour.

| Token | Use |
|---|---|
| `--bg` / `--surface` / `--surface-2` | page, card, raised card |
| `--text` / `--text-muted` | body text, secondary text |
| `--line` | dividers and borders |
| `--accent` / `--accent-ink` / `--on-accent` / `--accent-wash` | the one accent, its darker text form, what sits on it, its tint |
| `--plate-bg` / `--plate-number` | the ward plate and its numeral |
| `--state-verified` / `--state-pending` / `--state-vacant` | the three seat and report states |
| `--danger` / `--on-danger` | form errors only; never used for people or parties |

Rules that hold in every palette, and are written at the head of `tokens.css`
so they are read before one is added:

* body text on `--surface` reaches 4.5:1, large text and icons 3:1;
* colour never carries meaning alone — every state also has an icon and words
  (NFR-ACC-01);
* the accent is never a party or flag colour.

**Focus** is one treatment for the whole site, in `globals.css`: a 3 px
`outline` in `--accent` with 2 px offset, not a ring. An outline is drawn
outside the element and cannot be clipped by an ancestor's `overflow`, which a
ring can; the shadcn components therefore ship with their ring classes removed,
which is deliberate rather than an omission.

**Dark mode** arrived early, as `raat`, rather than in v1.0: it is a palette
like the others, with `color-scheme: dark`. There is no automatic switch on
`prefers-color-scheme` — the operator chooses.

**Neutrality check:** before launch, compare every palette's accent against
current major party flags and symbols (NFR-NEU-04). Still outstanding.

### 3.2 Typography

| Role | Typeface | Why |
|---|---|---|
| Display: ward numeral, page titles | **Anek Devanagari** (variable width and weight; Devanagari + Latin) | Its condensed widths echo painted signboard lettering; one variable file covers every display size |
| Body and UI | **Noto Sans Devanagari** + **Noto Sans** (Latin) | Most reliable conjunct and matra rendering on Android; neutral |

Both are **vendored** into `apps/web/src/fonts/` and loaded with
`next/font/local`, not `next/font/google`. The Google loader downloads the
files during `next build`, and that request failed intermittently in CI; a
civic site's deploy should not depend on a third party answering at the moment
an image is built. The files are the same ones Google serves — the Fontsource
variable-weight subsets, SIL OFL 1.1, licences beside them.

Devanagari and Latin are separate faces with their own `unicode-range`, so a
page downloads a subset only when it uses a character from it.
`font-display: swap` throughout.

| File | Size |
|---|---|
| Anek Devanagari — Devanagari | 252 KB |
| Anek Devanagari — Latin | 44 KB |
| Noto Sans Devanagari — Devanagari | 118 KB |
| Noto Sans Devanagari — Latin | 25 KB |

A Nepali page therefore pulls **441 KB of font** — all four subsets, the two
Latin ones included, for the digits and Latin fragments any Nepali page
contains. The 370 KB this section used to give counted only the Devanagari
pair.

An English page pulls 189 KB, and **71 KB on a device with its own
Devanagari**, which is what the "about 69 KB" here always meant. Until `D-109`
it pulled the whole 441 KB: next/font preloads by default, and a preload is
fetched without consulting `unicode-range`, so the subsets arrived whether or
not a glyph needed them. `preload: false` fixed that, and `scripts/weight.mjs`
now measures it on every push.

Variable-weight Devanagari is simply large, and 441 KB on a Nepali page is
real. Dropping to two or three static weights, or subsetting further, is the
lever if it has to come down. **The measurement that decision was waiting on
now exists** (§9); nobody has yet set a target for it to be judged against.

Anek's **width axis is not included** in the vendored file. The ward plate asks
for `wdth 78` and gets the default width; the numeral is large enough that the
difference is invisible, but the type scale below says what is asked for rather
than what arrives.

| Step | Size / line height | Use |
|---|---|---|
| `plate` | clamp(64px, 19vw, 104px) / 0.95, Anek, wdth 78 (unavailable), wght 800 | Ward number |
| `h1` | 28px / 1.25, Anek, wght 700 | Page title |
| `h2` | 21px / 1.25, Anek, wght 600 | Section title |
| `h3` | 19px / 1.25, Anek, wght 600 | Sub-section |
| `body` | 17px / 1.65 | Default (NFR-ACC-02) |
| `small` | 15px / 1.55 | Meta: dates, source publisher |

Headings get `--font-display` and `--leading-heading` from one rule in
`globals.css`; sizes are set per use with Tailwind's arbitrary values, which is
why they are written in pixels above.

**Rules:**

* No all-caps labels; Devanagari has no case anyway, so keep English consistent with it.
* Line length ≤ 70 characters.
* Headings are left-aligned; nothing is centred except the ward plate numeral.

### 3.3 Space, shape, motion

| Token | Value |
|---|---|
| Space scale | Tailwind's, in 4 px steps |
| Page gutter | 16 px mobile, 24 px tablet; `--content-width: 720px` |
| Line length | `--measure: 70ch` |
| Radius | `--radius-control: 6px` (inputs, buttons), `--radius-card: 8px`, `--radius-sheet: 14px`; `0` on the ward plate, which is a plate and not a card |
| Elevation | None on lists or cards; cards are separated by `--line` |
| Motion | Only on user action. `prefers-reduced-motion: reduce` sets every animation and transition to 0.01 ms and disables smooth scrolling, in one global rule |
| Touch targets | `--tap-target: 44px`, applied by a global rule to `button`, `a[role="button"]` and `input[type="submit"]` |

### 3.4 Numerals and dates

| Context | Rule |
|---|---|
| `ne` locale, content numbers | Devanagari digits (वडा नं. ४, २०७९) |
| Phone numbers, codes, tracking IDs, URLs | Latin digits (copyable, dialable) |
| Dates, as built | **Relative** ("३ दिन पहिले"), with an exact date and time only where one is actionable — a cooldown's "available from", a decision's timestamp in the audit log |
| Dates, intended | BS primary ("२०७९ जेठ १३"); AD secondary in small text on detail views ("27 May 2022") |
| Money (v0.5+) | Lakh/crore: "रु. १२ करोड ५० लाख" / "Rs 12.5 crore" |

**Why relative dates, for now (`D-054`).** Converting an AD timestamp to
Bikram Sambat needs a per-year month-length table, which this project does not
have and should not invent. A relative date is the same sentence in either
calendar, so it is correct rather than approximate. When the calendar table
exists, the BS rule above is what to build; `formatRelative` is the one place
to change.

**Digits are converted in our own code, not by `Intl`.** `formatNumber` in
`src/i18n/config.ts` maps digits to Devanagari itself, and `relativeTime` in
`src/lib/issues.ts` checks `Intl.RelativeTimeFormat.supportedLocalesOf(['ne'])`
and falls back to a small Nepali table when the engine has no `ne` data
(`D-064`). Node has that data; browsers do not always, so a page rendered on
the server was right and the same component rendered in the browser was not.

---

## 4. Information architecture

Every public route is under a locale segment, `ne` or `en`. `{place}` below
stands for `{province}/{district}/{localLevel}`, the slug path a municipality
is addressed by.

```
Home (/ne)                                     municipality picker + search
├─ Municipality ──────────────── /ne/palika/{place}
│   └─ Ward N ────────────────── /ne/ward/{place}/{n}
│       ├─ Ward seats (roster)
│       ├─ Seats for the whole municipality (mayor, deputy)
│       ├─ Ward office
│       ├─ Newest reports (3) ── /ne/ward/{place}/{n}/issues   full list
│       └─ Report a problem ──── /ne/report?at={place}&ward={n}
├─ Person ────────────────────── /ne/person/{place}/{slug}
├─ Evidence ──────────────────── /ne/source/{place}/{subjectType}/{subjectId}
├─ A report ──────────────────── /ne/issue/{code}        no municipality in the path
├─ Search ────────────────────── /ne/search
├─ Account
│   ├─ Sign in / Register ────── /ne/account/sign-in, /ne/account/register
│   ├─ Verify email ─────────── /ne/account/verify
│   ├─ Forgot / Reset password ─ /ne/account/forgot-password, …/reset-password
│   ├─ My wards ─────────────── /ne/account/wards
│   └─ My reports ───────────── /ne/account/reports, …/reports/{code}
├─ How sources work ──────────── /ne/sources
├─ About ─────────────────────── /ne/about
└─ Privacy ───────────────────── /ne/privacy

Staff (admin host; the middleware rewrites every page into /staff/*)
├─ Sign in → two-factor challenge, or first-time enrolment
├─ Municipality switcher (only the memberships this account holds)
├─ Queue ─────────────────────── /moderation, /moderation/{tenant}
│   └─ Review item ───────────── /moderation/{tenant}/items/{item}
├─ Audit log ─────────────────── /audit/{tenant}
└─ Settings ──────────────────── /settings, /settings/{tenant}
```

**Differences from the sketch this replaces**, each deliberate:

* **A municipality page exists** (`/palika/{place}`) and the home page is a
  **searchable picker**, not a ward grid. Four municipalities are published,
  not one, so "the pilot local level" was never a real shape.
* **A person's path carries their municipality.** A bare `/person/{slug}` would
  have to be unique across the country; slugs are only unique within a place.
* **Sources are a page, not a bottom sheet** — see §5.4.
* **`/ne/beta` does not exist**; the beta notice is a banner on every page.
  `/ne/account/settings` now does (`D-083`): an earlier version of this list
  said it was blocked on `HW-E30-F02-T01`, which was wrong — that task is the
  saved-wards API and was already built, and `HW-E30-F01` is authentication,
  not settings.

**Global navigation (mobile):**

* Top bar: wordmark "हाम्रो वडा", search, locale switch (ने | EN), account area.
* Account area: "Sign in" when signed out; the display name with **My reports**,
  **My wards**, a verify-your-email link when that is still pending, and
  **Sign out** when signed in. Rendered client-side after page load so cached
  pages stay identical for everyone (`12` §11.4), with a fixed-size placeholder
  so nothing shifts.
* Settings is absent from the menu because the screen does not exist yet.
* **No bottom tab bar**: too few destinations.

---

## 5. Public screens

### 5.1 Home (v0.1)

**Purpose:** get to a municipality, and from there a ward, in two or three taps.

```
┌──────────────────────────────┐
│ This is a beta. …            │  beta banner, every page
├──────────────────────────────┤
│ हाम्रो वडा      🔍 ने|EN  ▸    │  wordmark · search · locale · account
├──────────────────────────────┤
│ [home.title]                 │  h1
│ [home.intro]                 │  body (short)
│                              │
│ Choose a municipality        │  h2
│ ┌──────────────────────────┐ │
│ │ 🔍 Search                │ │  filters the list in the browser
│ └──────────────────────────┘ │
│ हिमतारा महानगरपालिका      ›  │  name, then "२५ wards"
│ २५ वडा                       │
│ कोशारा उपमहानगरपालिका     ›  │
│ …                            │
│──────────────────────────────│
│ Not listed? …                │  StateNotice, tone "paused"
│──────────────────────────────│
│ About · Sources · Privacy ·  │  footer
│ Found a mistake?             │
└──────────────────────────────┘
```

**Rules:**

* **Filtering happens in the browser**, because a search box that waits on the
  network feels broken on mobile data. The list itself arrives with the page
  here on the home screen, where it is the reason anyone opened it.
  "Four municipalities is not a server round trip" is how this rule used to
  justify itself, and that premise is gone: there are 753 local levels, and
  the report page now asks for them after its sign-in gate opens rather than
  sending them to a visitor who cannot use them (`D-119`, §9.2). Where a
  picker is the point of the page the list still travels with it; where the
  picker is behind a gate, it does not.
* **The type is not printed under the name** when the name already ends in it:
  "कोशारा उपमहानगरपालिका" *is* the name and the type, and repeating it reads
  as a stutter. It is printed only when the name does not contain it.
* Two failures are distinguished: "we could not ask" (`error.unavailable`) and
  "nothing is published yet" (`picker.none`). A single empty state would tell
  a citizen the site has no data when the API is simply down.
* The page is rendered on demand with `revalidate = 300`, not prerendered:
  one image serves several environments (`D-015`), and a baked list would
  freeze at build time.

**Not built:** "Last visited" from local storage, and province/district
pickers for when there are hundreds of municipalities (v0.4).

### 5.2 Ward profile (v0.1, extended in v0.2)

```
┌──────────────────────────────┐
│ ‹ [Municipality]       Share │
│┏━━━━━━━━━━━━━━━━━━━━━━━━━━━━┓│
│┃ वडा नं.                    ┃│  ward plate: --plate-bg,
│┃  ४                         ┃│  --plate-number, square
│┃ [Municipality], [District] ┃│  corners, inset hairline
│┃ [Province]                 ┃│
│┗━━━━━━━━━━━━━━━━━━━━━━━━━━━━┛│
│ Your representatives         │  h2
│ ४ of ७ seats confirmed       │  coverage line — no icon, no colour
│──────────────────────────────│
│ Ward chair (वडाध्यक्ष)        │  seat label
│ [Name in Nepali]         ›   │  person row
│ [Party or Independent]       │
│ ◉ Official source            │  provenance badge → evidence page
│──────────────────────────────│
│ Woman member                 │
│ ┆ Not yet verified ┆         │  .state-unverified: dashed border
│ …                            │
│──────────────────────────────│
│ For the whole municipality   │  h2, clearly separated
│ Mayor · Deputy mayor rows    │
│──────────────────────────────│
│ Ward office                  │
│ [address] · 📞 025-580003     │  Latin digits for phone
│──────────────────────────────│
│ Reports from this ward       │  h2 — newest three
│ [category] [title] [status]  │
│ See all reports ›            │
│──────────────────────────────│
│ Report a problem             │  h3
│ [availability notice]        │  fetched after the page is served
│ [ Report a problem ]         │
│──────────────────────────────│
│ All wards of [municipality]  │
└──────────────────────────────┘
```

**Rules:**

* **Seat order** is fixed by `positions.ballot_order` (FR-OFF-01).
* **The coverage line** ("4 of 7 seats confirmed", FR-OFF-04) is set as a
  statement, not a caption, and deliberately carries **no icon and no colour**:
  a tick beside "4/7" would imply the other three are fine. A page that shows
  four confirmed seats and silently omits three unconfirmed ones is more
  misleading than one that counts them.
* **The party line** is plain text, the same weight for everyone, no logo.
* **Share** uses the Web Share API with a pre-filled localized title, falling
  back to copy-link with a live-region "Link copied".
* **The page is cached and must not vary by reader.** The report-availability
  notice is therefore fetched client-side: the municipality's rule depends on
  nobody, so the page stays cacheable and the notice stays live (`D-070`). It
  says nothing until it knows, rather than guessing and correcting itself.

**Not built:** the "Why this order?" sheet, and a per-page "Report an error"
link (the footer carries one for the whole site).

### 5.3 Person (v0.1)

At `/{locale}/person/{place}/{slug}` — the municipality is in the path because
a slug is only unique within a place.

```
┌──────────────────────────────┐
│ ‹ Ward 4                     │
│ [Full name — Nepali]         │  h1
│ [Full name — English]        │  small
│                              │
│ Current seats                │  h2
│ Only seats in [municipality] │  scope note
│ Ward chair, Ward 4           │
│ [Party / Independent]        │
│ ◉ Official source            │  → evidence page
│──────────────────────────────│
│ Earlier roles (v0.4)         │
│──────────────────────────────│
│ Promises (v0.5)              │
└──────────────────────────────┘
```

**The scope note is load-bearing.** A person page is served from one
municipality's database, so it can only show seats held there. Without the
note, a person who also sits elsewhere would appear to hold less than they do,
which is a silent falsehood rather than a missing feature (`D-028`).

No photo unless a usable official photo is sourced. When there is none, show
**no placeholder silhouette** — it reads as missing data.

### 5.4 Evidence (v0.1) — a page, not a bottom sheet

A provenance badge is a **link** to `/{locale}/source/{place}/{subjectType}/{subjectId}`,
not a button that opens a dialog. The evidence page is a real address: it can
be shared, linked to from a correction, opened in a new tab and cited. A sheet
can be none of those, and "show me where this came from" is exactly the thing
a reader wants to be able to pass on.

```
┌──────────────────────────────┐
│ Where this comes from        │  h1
│ [intro]                      │
│──────────────────────────────│
│ The whole record             │  sources about the subject itself
│ ◉ Official                   │  provenance type
│ Local election results 2079  │  title
│ Election Commission Nepal    │  publisher
│ Published २०७९ जेठ १५         │
│ Open source ↗                │
│──────────────────────────────│
│ [Field name]                 │  one section per field
│ ┆ Sources disagree ┆         │  StateNotice, unverified tone
│  …both sources, in full      │
│──────────────────────────────│
│ How we check things          │
└──────────────────────────────┘
```

**Rules:**

* **It does not resolve a disagreement.** Where two sources conflict, both are
  shown with their publisher and date and the page says they disagree. Picking
  a winner here would hide the one fact a reader most needs.
* **An empty record is a state, not an error:** "we have no source for this
  yet", in the unverified tone, with the dashed edge.
* The badge keeps a legacy in-page-sheet hook, unused; `href` is the path.

### 5.5 Report a problem (v0.2) — a real sequence, so the steps are numbered

**Four steps, not five**, at `/{locale}/report`, arriving prefilled from a ward
page as `?at={place}&ward={n}`. The draft lives in component state and is never
persisted: a half-written complaint about a neighbour is not something to leave
in a browser.

**Before step 1**, a *gatehouse* rather than a form. Signed-out visitors see
"Sign in to report a problem…" with **Sign in** and **Create account**; the
sign-in link carries `?next=` back to the flow, including the ward it was
opened for, so signing in returns to where they were. An account whose email
is unverified sees the verify prompt in the same place. One `GET …/issues/new`
answers all of this — whether reporting is paused here, which categories this
municipality accepts, what lengths to enforce, and the reporting scope — in one
request, made when a ward is chosen.

| Step | Screen | Notes |
|---|---|---|
| 1 | **Which ward?** Saved wards first, each labelled with its relationship ("स्थायी ठेगाना · वडा १, हिमतारा महानगरपालिका"), then **Another ward**: a municipality select and a ward select. Then location: "Use my location" or "Describe the place" | Prefilled from a ward page. A municipality that is not open shows "Reporting isn't open in this municipality yet" and its row is not selectable. Location permission only on tap. Three public precisions: ward only, approximate (rounded in SQL to three decimal places, about 100 m) and exact, which the reporter has to choose |
| 2 | **What kind of problem?** A grid of icon + text, one tap | 14 categories, "Other" last. **Choosing one advances by itself** — a Continue button after a single tap is a tap for nothing |
| 3 | **Tell us about it.** Title, description, and the language this report is written in | Live "N characters left" counters, not "N/120". Guidance: "Describe the problem, not a person." Up to three photographs, each shrunk in the browser before it is sent, uploading as it is chosen and showing its own state |
| 4 | **Check and send.** Every answer with a **Change** link beside it, the note "Your name is never shown publicly", Turnstile, and **Send report** | Each Change link returns to that step and back |
| — | **Receipt.** "Report sent. It will appear after review, usually within 24 hours." The tracking code in Latin digits, **Copy code**, **See my reports**, **Report another** | Same verb as the button |

**Why "Another ward" is two selects and not a search box.** A citizen who is
reporting is not browsing; they know which ward they mean. The picker on the
home page searches because there a reader is looking for a place.

**Reporting limited to saved wards** (when an operator has turned it on,
`12` §12.4 — see §6):

* Step 1 opens with a notice naming the municipality and its rule, shown only
  once a ward has been chosen, because the rule belongs to a municipality and
  the form does not know which one until then.
* A saved ward **still in cooldown is greyed with "Available from [date,
  time]"** — the date, not "later": a citizen told to come back at some point
  does not come back. The time is written numerically (`२०२६-१२-१९, ००:०२`)
  rather than with a month name, because the month name would be the one piece
  of the sentence still in the wrong calendar (§3.4).
* A ward **not saved at all** is blocked with "this ward is not in My wards"
  and an **Add to My wards** link.
* Continue stays disabled while the chosen ward is blocked, and the location
  block is hidden — there is nothing to locate yet.
* **Only the municipality whose rule is in hand is greyed** (`D-067`). A saved
  ward in another municipality stays selectable until it is picked, because
  applying this municipality's rule to it would grey a perfectly reportable
  ward.
* Wording never implies the citizen did something wrong.

The former optional contact step is removed: the account email is used for
status emails.

**Submissions paused state:** the gatehouse again — "New reports are paused for
now. Existing reports are still visible." No form is shown.

**Errors are specific** rather than replaced with a generic sentence: "आज यस
वडाबारे तपाईंले ३ वटा उजुरी पठाइसक्नुभयो, जुन सीमा हो। करिब ८ घण्टामा अर्को
पठाउन सक्नुहुन्छ।" The API sends a code (`reason`) and the numbers, and the
screen writes the sentence in the language of the page (`D-106`), with the
numbers in the page's own script (`D-108`). A refusal this build has no copy
for falls back to the API's English, which says more than "something went
wrong" would (`D-107`).

Laravel's per-field validation messages are still English on a Nepali page; see
§8 and docs/14 §7.

Photographs are accepted in step 3 (up to three, downscaled in the browser, and
uploaded as chosen). The public issue page shows them only after approval;
moderators and reporters see pending photographs through authenticated routes.

### 5.6 Account screens (v0.2)

| Screen | Content | Rules |
|---|---|---|
| Register | Display name, email, password (show/hide), preferred language, Turnstile, link to the privacy notice | "We ask for an email so reports stay accountable. Your name is never shown on public pages." |
| Sign in | Email, password, "Forgot password?" | Throttle message states the wait. Carries `?next=` back to wherever sign-in was asked for |
| Verify email | "Check your inbox", with resend (limited) and a change-email link | Reporting stays closed until verified, and says so as the reason |
| Forgot / Reset password | Request a link; set a new password from it | The request answers the same way whether or not the address is known |
| My wards | Saved wards (up to 5): ward, municipality, relationship badge, primary marker; **Add ward** → municipality + ward selects → relationship | Relationships: स्थायी ठेगाना / Permanent address, अस्थायी ठेगाना / Temporary address, काम गर्ने ठाउँ / Where I work, अन्य / Other. Only the ward is saved, never a street address. At most three added in any rolling 30 days. A ward in a municipality that is not open shows "Not open yet" |
| My reports | Rows **grouped by municipality**, newest activity first: title, ward, moderation state and lifecycle state as icon + word. Detail at `…/reports/{code}` | Empty state: "You haven't reported anything yet", with Report a problem. A refused report shows the **reason** and never the moderator's note (`D-062`). Signed-out, it offers sign-in with `?next=` back here |
| Settings | Two cards: **Take your data with you** (one button, downloads a JSON file of the profile, saved wards and every report) and **Close your account** (what will happen, then a button, then — only once pressed — the password box) | The password is asked for again: a session cookie on a borrowed phone is enough to read the account, not to end it. The screen names the date the deletion completes, because it takes seven days (`docs/12` §15) and "your account will be deleted" followed by a week of still existing reads as a request ignored. Once it is under way the screen is that message alone, with no buttons left to press |

**My reports crosses municipalities, and that shapes it.** The list is answered
from a central index so one query covers every municipality a person has
reported in (`docs/12` §14); the detail opens the one municipality the code
names and checks ownership there, in the database that maintains it, because
the index is a cache and must not be what decides who may read a report
(`D-059`). Both responses are `private, no-store`: a list of what one person
has reported is as identifying as a list of where they live.

### 5.7 Issue list and issue page (v0.2)

* **List:** a ward page shows its **three newest** published reports; the full
  list is its own page at `…/{n}/issues` (`D-058`), paged. Rows show the
  category icon and label, the title, the lifecycle badge as icon + word, and a
  **relative** date (§3.4).
* **Filters** (v0.3, FR-ISS-11): category and status, as a plain GET form above
  the list, so they work without JavaScript and the address can be shared. Only
  what the ward has published reports for is offered; a ward whose reports are
  all of one kind shows no form.
* **Issue page** at `/{locale}/issue/{code}` — the address on the receipt, and
  **the one public read with no municipality in its path**, because the code's
  first four characters name one:
  * title, category, ward, lifecycle badge
  * the description as written
  * the place, if one was given, as the reporter's own words or an approximate
    area. **A coordinate is never printed as words** (`D-056`), and the
    response always carries its `precision` so a client cannot draw a pin at a
    rounded point and send a reader to the wrong house
  * the public status timeline (FR-ISS-08)
  * a "Community report" provenance label
  * a line saying photographs are not available yet
* **A report is dated from when it was reported, not when it was approved**
  (`D-053`). The moderation queue's own delay is not the citizen's.
* **An unknown tracking code answers 200 and `noindex`** (`D-057`), not 404: a
  404 would tell a guesser that a code they tried is not in use, and the page
  is not something search engines should hold either way.
* **"I see this too"** (FR-ISS-14): the count and one button, no account. The
  thanks says a connection counts once, because the number may not move
  (`D-125`).
* **Flag** (FR-ISS-13): a quiet button at the foot of the page opens the form
  — a reason, and an explanation that only `other` requires. It says first
  that a moderator decides and that the report stays public until then.
* **Not built:** the map (v0.3).

### 5.8 Report an error (v0.3, built early)

The footer of every page carries it, as it has since v0.1 — but it was a
mailto until now, and is a form at `/{locale}/corrections`.

* **The page being corrected travels in `?page=`**, put there by the footer
  link, which is a client component because a layout in the app router is not
  told its own pathname. The form shows the path, and the API resolves the
  record from it.
* **No account, and no sign-in prompt.** The reader who notices a wrong phone
  number is usually the one who rang it, and a wall is how that correction
  never arrives. Turnstile and the limits do the work instead.
* **Which municipality.** Four URL shapes carry one — `palika`, `ward`,
  `person`, `source` — and on those the question is not asked. On the rest,
  including a report page, whose code only the API can resolve, the reader
  chooses from a list (`D-094`). The chooser is a native `select`: it is the
  one control here that must work before any JavaScript settles, and it is
  the one a phone already knows how to open.
* **Fields:** the message (required, 2,000 characters, counted as a reader
  counts them and not as bytes, with the count in an `aria-live` region); a
  source URL, optional, which moves a correction up the queue; a contact,
  optional, shown to everybody and dropped by the API for anybody signed in
  (`D-096`). It is an email address, used once to say what was decided and then
  erased, and the field says so (`D-129`).
* **The receipt is a tracking code**, and there is nothing to look up with
  it — which is the point: a correction is not a public record, so the code
  is what a reader quotes in an email asking what happened.
* Not indexed, and never prerendered (`D-076`): the page it is about is in
  the query string.

## 6. Staff screens (v0.2)

On the **admin host** only. The middleware rewrites every page request there
into the `/staff` tree and answers it with a nonce CSP, `noindex` and
`no-store`; `/staff` asked for on the public host is the public 404. The
municipality a screen works in is **in the URL** (`D-048`), never in component
state: a moderator with authority in two who cannot tell which they are
looking at will approve the wrong thing.

Desktop-first, but usable on a phone for twice-daily queue checks. The staff
area is **English only** and its strings are literals in the components, not
catalogue keys — it has one audience, and a second translation of "Awaiting
confirmation" is a second thing to keep right.

| Screen | Content | Key interactions |
|---|---|---|
| Sign in | Email, password → two-factor code; first-time TOTP enrolment in three steps (confirm password, scan, confirm a code) | Lockout message states the retry time. Two-factor is required before anything else opens |
| Municipality switcher | A top-bar select listing only this account's memberships, by name, read from `/staff/me` (`D-050`). The current municipality is always visible | Switching changes the URL. An operator admin sees every municipality |
| Queue (`/moderation/{tenant}`) | Three figures across the top — Open, Past target, Awaiting confirmation. Rows: age, ward, category, a headline, a Restricted marker, who holds it | Filter by state, assignment (Anyone / Me / Nobody), ward number, and "Past target only". Overdueness is computed by the server, which is the only thing that knows what "now" is |
| Review (`/moderation/{tenant}/items/{item}`) | **Left:** the report as written, its category, ward and place. **Right:** a decision panel offering exactly the decisions the API says are available, plus a note, and the history of decisions | A/R/N on a desktop. The panel renders `authority` and `available_decisions` rather than reimplementing D-002: it says *before anything is typed* why it is blocked — "You cannot act on this item" for a recusal, "A moderator has proposed …" while a second approval is awaited |
| Audit log (`/audit/{tenant}`) | Time, actor, action, subject; paged by cursor, not offset (`D-047`) | Read-only, and readable by every role (`D-046`) |
| Settings (`/settings`, `/settings/{tenant}`) | One card per setting: what is in force, and a **Platform / Set here / Inherited** badge saying where it came from; an overridden row also shows the default it departed from. Three settings — the kill switch, **Who can report** (Any ward / Saved wards only) and the **saved-ward cooldown** in hours | Operator admin only; a moderator reads the screen and sees no controls at all rather than buttons that answer 403. A change opens a confirmation **under the setting it is about**, stating the exact effect in words, and takes a reason of at least 10 characters. Audited with the actor and the time |
| My declaration | The affiliation declaration form (private) | Required before a moderator or verifier role |

**The reporter is not shown, and this document used to say otherwise.**
`09` §6 previously asked the review screen for the reporter's display name,
their relationship to the ward, and an email reveal behind an audit event.
`docs/12` §12.3 says identity is not shown to moderators by default. `D-044`
followed `12`: the API sends no reporter, so the screen shows none. The two
documents still disagree in principle, and that is a **privacy decision for
the owner**, not something to settle by whichever document a future screen is
built from. Until it is settled, the code is what ships: no reporter.

**The brigading banner** sits above everything on the queue
(`HW-E14-F05-T01`, FR-MOD-06, docs/12 §16), because it is the one thing on the
screen nobody came looking for. It carries the numbers — "11 reports from 9
different senders in the last 6 hours, about 7.3× this ward's own recent
average of 0.15 an hour" — and leaves the conclusion open, because a jump is
not proof of a campaign and a burst water main looks identical from here. Two
answers: "I am dealing with this" and "Normal for this ward". Neither decides
anything about a report; the reports are in the list below and are judged one
at a time as ever. The escalation, if it is a campaign, is the municipality's
kill switch in Settings, and deliberately not a button here (`D-105`).

**The queue is tabbed** — Everything, Reports, Corrections, Flags (`HW-E15-F02-T01`);
tabs to look at, a group of `aria-pressed` buttons to a screen reader, because
a real tab promises a panel it controls and these control a filter over the
same list.
"Everything" is first and is the default, because a municipality is two people
and a queue each is how one of them goes unread; the tabs are for working one
kind at a time, not for dividing the work up. There is no tab for promise
evidence: nothing creates it yet, and a tab that is always empty
teaches a moderator that empty means nothing to do rather than nothing built.

**A correction on the review screen** shows the message, the page it is about
and the record the server resolved from that page — the last two separately,
because a correction whose page named no record is one to read more carefully
rather than less. A suggested source is a link, with `nofollow` and
`noreferrer` so clicking it neither endorses the destination nor tells it
which municipality's queue sent the visit. What it never shows is the
sender: not the account, not the fingerprint, and not the contact they may
have left — only whether a reply will be sent, or when it was (`D-098`, `D-129`).
Its decisions are *Accept the correction*, *Do not accept* and *Close without a
change*. Once accepted, a correction about a ward or a person offers the public
note, in both languages (`D-130`). The ward and person pages show the newest
five, and show nothing at all where there are none.

**An appealed report** opens with the reporter's argument, above the report,
and its queue row carries an *Appeal* badge. On the reporter's own page the form
says before it is sent that it can be sent once (`D-128`).

**A flag on the review screen** shows every reader's reason and words, then the
report in full. Its decisions have their own names: *Uphold: take the report
down for review*, *Dismiss: leave the report up*, *Close without ruling*.
"Publish" on a flag would read as the opposite of what it does. Dismissing
offers only the reasons that can be true of a flag.

## 7. Component inventory

Built on **shadcn/ui primitives mapped onto the palettes** (`D-017`), not on a
component library of our own. The registry's files are vendored and edited:
the focus ring is replaced by an outline (§3.1), and the `Badge` and `Alert`
variant lists are extended with this product's own vocabulary. Those are
deliberate edits, and a `npx shadcn add` that overwrites them is a regression.

### 7.1 Primitives (`packages/ui`)

| Component | Variants |
|---|---|
| `Alert` | `default`, `destructive`, `unverified` (the dashed edge), `paused` |
| `Badge` | `default`, `secondary`, `destructive`, `outline`, `verified`, `unverified`, `neutral`, `ai` |
| `Button` | the registry's set |
| `Card`, `Input`, `Textarea`, `Separator`, `Skeleton` | — |
| `NativeSelect` | `default`, `sm`. The browser's own picker, not Radix's `Select` |
| `Checkbox`, `RadioGroup` | Always inside a `Label`, which is the tap target |
| `Toggle` | `default`, `outline`; `default`, `sm` |
| `Field`, `Label`, `InputGroup` | Form layout. `components/form/form-field.tsx` is the usual arrangement |
| `DropdownMenu` | Load through `next/dynamic` on a public page (`D-112`) |

**There is no `success` variant**, and adding one would be a mistake: a second
green beside `verified` is a second answer to a settled question. `verified` is
what every palette already means by "confirmed", in all five and in the dark
one.

### 7.2 Civic (`components/civic/`)

| Component | States | Accessibility |
|---|---|---|
| `WardPlate` | ward | `.ward-plate`, square corners, inset hairline; the numeral is `aria-label`led in the locale |
| `SeatList` / `SeatRow` | held, vacant, not verified | `<section>` with a heading; the whole row is a link when held |
| `CoverageLine` | — | A statement, not a caption; deliberately no icon and no colour |
| `ProvenanceBadge` | 8 provenance types | Icon + text; a **link** to the evidence page (an unused legacy dialog hook remains) |
| `SourceCard` | one source, with publisher and dates | — |
| `StateNotice` | `unverified`, `neutral`, `paused` | Wraps `Alert`; text always present |
| `StatusBadge` | 6 lifecycle states | Icon + word. Typed as a `Record` over the union, so adding a state fails the build until it has an icon — an exhaustiveness check the compiler gives for free, and a better one than a test |
| `CategoryIcon` | 14 categories | Icon beside the label, never alone |
| `IssueList` / `IssueTimeline` | list rows; the public status timeline | Relative dates (§3.4) |
| `MunicipalityPicker` | list, filtered, empty | A `type="search"` input; filtering happens in the browser |
| `ShareButton` | native share, copy fallback | A live region announces "Link copied" |
| `ReportAvailability` | silent, paused, saved-wards-only | Fetched after the page is served; says nothing until it knows |

### 7.3 Flow, account, layout and staff

| Component | Notes |
|---|---|
| `ReportFlow` + `WardStep`, `CategoryGrid`, `DetailsStep`, `ReviewStep`, `Receipt` | **4 steps + receipt**, not 5. The step count is announced; a blocked ward disables Continue |
| `AccountArea` | loading placeholder (fixed size), signed out, signed in. A disclosure button, rendered client-side |
| `MyWards`, `MyReports`, `MyReport` | relationship badges; reports grouped by municipality |
| `SignInForm`, `RegisterForm`, `VerifyPanel`, `ForgotPasswordForm`, `ResetPasswordForm`, `AccountPanel` | `?next=` is carried through sign-in |
| `BetaBanner`, `SiteHeader`, `SiteFooter`, `ProseSection` | layout |
| `StaffShell` | the nav, the municipality switcher, and the session-ended state |
| `ModerationQueue`, `ModerationReview`, `AuditLog`, `SettingsPanel`, `MunicipalityChoice`, `StaffSignIn` | the staff screens of §6 |

`components/` holds exactly one component that is not in a subdirectory,
`not-found-body.tsx`. Flat copies of `beta-banner`, `site-header` and
`site-footer`, and an `api-status.tsx`, used to sit beside it; they had no
importers and were written against the rejected palette, so they were deleted
(`D-073`). A component that belongs to the layout goes in `layout/`.

**Provenance badge icons and labels** (Nepali labels are drafts for review):

| Type | Icon | Badge variant | EN label | NE label (draft) |
|---|---|---|---|---|
| official | Circle-check | `verified` | Official source | आधिकारिक स्रोत |
| verified_community_report | Circle-check | `verified` | Verified community report | प्रमाणित नागरिक रिपोर्ट |
| public_record | File | `neutral` | Public record | सार्वजनिक अभिलेख |
| candidate_submitted | Speech mark | `neutral` | Submitted by candidate | उम्मेदवारले पेश गरेको |
| community_report | People | `neutral` | Community report | नागरिक रिपोर्ट |
| media_report | Newspaper | `neutral` | News report | समाचार स्रोत |
| ai_generated_summary | Sparkles | `ai` | AI summary | एआई सारांश |
| unverified_claim | Dashed circle | `unverified` | Unverified claim | अप्रमाणित दाबी |

## 8. Copy rules

* **Sentence case**, active voice, and the same verb from button to confirmation ("Send report" → "Report sent").
* **Explain civic terms once, inline.** Example: "Ward chair (वडाध्यक्ष) leads the ward committee."
* **Never use evaluative words about people:** no "good", "bad", "best", "corrupt", "popular".
* **Empty and unverified states point to an action:** "Know a source? Report it."
* **Errors say what happened and how to fix it.** No apologies, no vagueness.
* **Party names** are written as officially registered, identical formatting for all.
* All public strings live in `messages/ne.json` and `messages/en.json`, flat
  key → string, the two files holding **the same key set** — a test fails when
  they drift. **Nepali is written first**, not translated from English. The
  staff area is the exception: English only, literals in the components (§6).
* **Known gap: an API refusal reaches a Nepali page in English.** Every problem
  document writes its `detail` in English and the screens show it, so a citizen
  over the daily report limit reads "You have sent 3 reports about this ward
  today" on an otherwise Nepali form. The reporting-scope refusals are the
  pattern to follow — they carry a `reason` code and the browser writes the
  sentence — but the older refusals do not. Closing it means giving every
  problem document a code the client can translate.

---

## 9. Accessibility and performance acceptance

**The "How" column used to describe checks that do not exist.** It listed four
— axe, Lighthouse CI, and budget assertions on JS and fonts — and CI ran none
of them. All four now run: axe (`D-074`), the page-weight gate (`D-109`),
which covers the JS and font budgets together by weighing what a browser
actually downloads, and the timing gate (`D-116`), which is the fourth
without being Lighthouse — §9.2 says why. The table still separates what is
enforced from what is a standing intention, because what CI can measure and
what this section wants to be true are not the same thing: the timing gate
catches a page getting slower, and nobody has yet measured whether these
pages are fast enough for the phone and the network docs/01 describes.

Weighing the pages found the fonts figure below had never been true, and why:
next/font preloads by default, and a preload link is fetched without consulting
`unicode-range`, so **every page downloaded all four subsets** — an English
page paid 441 KB for the 69 KB it used. `preload: false` returns the decision
to `unicode-range` (`D-109`).

| Check | Target | Enforced by | Standing |
|---|---|---|---|
| Contrast | Text ≥ 4.5:1, large text and icons ≥ 3:1 | **Twice, and on purpose.** `pnpm --filter web test:a11y` runs axe over 17 pages × 5 palettes in headless Chromium; `src/styles/__tests__/contrast.test.ts` computes every text pair in `tokens.css` with no browser at all | The browser pass covers only the pages that render without an API, which is what the web CI job has (§9.1) |
| Colour is never the only signal | Every state has an icon and words | Partly by construction: `StatusBadge` is typed over the state union, so a new state cannot ship without an icon | NFR-ACC-01 |
| Keyboard | All flows operable; visible focus | One global `:focus-visible` outline covers every component, including shadcn's | Manual |
| Tap targets | ≥ 44 × 44 px | A global rule on `button`, `a[role="button"]`, `input[type="submit"]` | Manual for custom hit areas |
| Landmarks and heading order | All content in a landmark; one `h1` a page | The axe step, which found both broken (`D-075`) | — |
| Screen reader | TalkBack pass on the ward page and the report flow | — | Manual, each release. Not yet run |
| Zoom | 200% without horizontal scroll | — | Manual |
| Reduced motion | No animation or smooth scrolling | One global `prefers-reduced-motion` rule | — |
| LCP / INP | ≤ 2.5 s / ≤ 200 ms (p75, mid Android, 4G) | `pnpm --filter web test:vitals` (`scripts/vitals.mjs`), in CI, under 4× CPU throttling and Slow 4G (§9.2) | **Measured in the lab; the field target is still unverified.** INP is comfortably met where it can be measured — 32-72 ms on the two forms, with four times the work to do — and 200 ms is asserted. LCP is not asserted at 2.5 s, because this gate cannot test that claim: one run in a container is not a p75 on a mid Android, and the throttling is Chrome's model of a slow network rather than one. The heaviest page measured about 2.6 s here until `HW-E11-F02-T05`; with the report page's viewer check moved to the server it is **708 ms**, and the whole set is 632-708 ms, so the ratchet is now 1000 ms (`D-120`). What the gate enforces is a ratchet against today's figures; what would settle the row is field data or a real device (`HW-E01-F05-T01`) |
| JS per page | ≤ 210 KB transferred | `pnpm --filter web test:weight` (`scripts/weight.mjs`), in CI | **Met**: the heaviest page is `/[locale]/report` at 192 KB of encoded JavaScript on Next 16. The 129 kB the section used to quote was `next build`'s first-load figure for the route, which is a different and smaller thing than what the browser fetches. Next 16 serves about 28 KB more per page than Next 15, so the Next in `node_modules` has to match the lockfile before these figures mean anything |
| Fonts per page | ≤ 450 KB transferred | The same gate | **Met, and the ceiling is set by Nepali.** A Nepali page uses all four subsets: 441 KB. An English page costs 189 KB, and 71 KB on a device with its own Devanagari — it was 441 KB until `D-109`. Static weights or a tighter subset remain the levers if the Nepali figure has to come down (§3.2); the gate is the measurement that decision was waiting on |
| Total per page | ≤ 700 KB transferred | The same gate | Catches growth in images, CSS and the document, which the two budgets above would miss |
| Devanagari rendering | Conjunct test string renders in pages and OG images | — | Checked by eye in a browser; no snapshot test |

### 9.1 What the accessibility gate covers, and what it does not

`apps/web/scripts/a11y.mjs` starts a production build, loads each page once in
headless Chromium at a 390 px viewport, runs axe's WCAG 2.1 A and AA rules plus
its best-practice set against the default palette, then swaps `data-theme` on
`<html>` and re-runs the contrast rule for each of the other four. Swapping the
attribute rather than restarting the server is only possible because the
palette is a runtime attribute (§3.1); it is the difference between 5 server
starts and none.

It reads with `prefers-reduced-motion` on. The first run of the script reported
37 contrast failures against colours that are in no palette: buttons carry
`transition-colors`, so axe was sampling the animation. The site already
collapses transitions under reduced motion, so asking for it makes the reading
settled, through the site's own code rather than injected CSS.

**It waits for `load`, not for an idle network, and it turns the request
ceiling off.** Every page carries the account area, and the account screens
fetch their own data on mount — against an API the gate deliberately does not
run. Waiting for the network to fall quiet was therefore waiting on requests
that are meant to fail, and it held as soon as the list grew: a seventeenth
page made the page after it time out, while each passed on its own. Reading at
`load` speed then tripped the middleware's own 120-requests-a-minute ceiling
and collected a 429 on the last page, so the gate's server is started with the
ceiling disabled — one client asking for every page is not the traffic that
limit is for, and `lib/__tests__/rate-limit.test.ts` is what tests it.

**The page list doubles as a smoke test.** Each entry asserts its HTTP status,
so a page that starts failing fails the gate. That is not incidental: the
report page returned 500 in production for a week — passing every test, and
working perfectly under `next dev`, which renders everything dynamically and
therefore cannot show the fault (`D-076`). This list is what would have caught
it.

**It must not be read as "the site is accessible."** The web CI job has no API,
so the gate visits only the pages that render without one: the home page,
search, the report gate, the prose pages, the account screens signed out, the
404 and the staff sign-in. The ward, municipality, person, evidence and issue
pages are not visited, and neither is anything behind a staff session. Nor can
axe judge whether alternative text is any good, whether a reading order makes
sense, or whether a Nepali sentence reads naturally. It catches the mechanical
half.

**Where the rest of the checking happens:** every batch is driven in a browser
against the seeded municipalities before it ships. That is how the two bugs no
test could have caught were found — Nepali relative times rendering in English
because this engine has no `ne` data for `Intl` (`D-064`), and a ward number
written in Latin digits inside a Nepali sentence. Neither would have failed in
CI, and neither would have been found by reading the code. §10's usability
rounds are still the thing that finds what neither a browser nor a reader of
the code can.

---

### 9.2 What the timing gate measures, and the page it cannot reach

`apps/web/scripts/vitals.mjs` starts the production server, slows the CPU 4×
and the network to Slow 4G through CDP, then loads five pages at 390 px and
reads two numbers from the browser's own observers: Largest Contentful Paint,
and — where the page has a control a visitor can use — the duration of a real
interaction, taken from the `event` timing entries carrying an
`interactionId`, which is what Chrome computes field INP from.

**It is not Lighthouse, which `HW-E01-F07-T02` asked for by name.** Lighthouse
does not measure INP and cannot: INP is defined over a real person's
interactions, and a lab run has none, so Lighthouse reports Total Blocking
Time as a proxy instead. A browser driven through an actual interaction
measures the thing this section asks for. Lighthouse also models throttling
rather than applying it, which is the right trade when scanning many sites and
the wrong one here. The backlog entry records the substitution.

**It needs data, and the other two gates do not.** Bytes do not depend on
whether a fetch succeeded; a paint does. A page whose fetch failed renders "we
cannot show this right now" (§17), so timing it would measure how fast this
project draws its error state. `scripts/fixture-api.mjs` serves the handful of
public reads these pages make — including all 753 local levels, because the
report page is handed the whole list whoever asks — so the gate times a page
with content in it rather than an apology.

**The ward and home pages are not covered, and they are the most-read pages on
the site.** Both are prerendered, so their content is settled at build time,
and a fixture that only runs when the server does cannot reach them: they
would be timed in the error state they were built in. Covering them means
building with the fixture running, which is a second production build in a job
whose other two gates are calibrated against the build CI already makes. That
is a real gap, named here rather than left to be discovered.

**The gate found something worth fixing, and fixing it found something
better.** A signed-out visitor to `/[locale]/report` was downloading a 231 KB
document — against 37 KB for sign-in — because the server component was handed
all 753 local levels before anyone knew whether the visitor could use them, and
they could not: the picker is behind the sign-in gate. `HW-E11-F02-T04` moved
the fetch into the flow (`D-119`) and the document is now **28.6 KB**, 9.3 KB on
the wire.

**LCP did not move**, and an earlier draft of this section guessed wrong about
why it would. The gate's own instrumentation settles it: the LCP element on
that page is the sign-in panel, and the panel cannot paint until the client
bundle has run and `fetchMe` has answered. TTFB is 153 ms, the DOM is ready at
603 ms, and LCP lands at about 2.6 s — roughly two seconds after a complete
document. Sign-in, whose largest element is server-rendered, paints at 640 ms
with a document of much the same size.

So the 194 KB was a real cost on a metered connection and never the cost that
LCP was measuring. That is the sort of thing the row above means when it says
the timing gate measures a ratchet rather than a target: it cannot tell anyone
a page is fast enough, but it can say which second is going where.

**`HW-E11-F02-T05` then pulled the lever the measurement pointed at**, and the
page paints at **708 ms** instead of 2632 ms. The page now asks the API who is
reading, forwarding the visitor's cookies, and renders the gatehouse itself —
so the panel is in the HTML rather than waiting for the bundle to ask the same
question over a throttled connection (`D-120`, `lib/viewer-gate.ts`).

A reporter is not shown a gate they have to watch disappear: the server says
nothing when the reader is signed in and verified, because the flow has real
work left to do that the server is not doing (their saved wards, the
municipality's form), and the flow then starts from "loading" exactly as it
always did. The server also says nothing when the API cannot be reached,
rather than claiming nobody is signed in. The session cookie is not read
directly, tempting as that would be: Laravel starts a session for guests too,
so its presence says nothing about who is signed in.

**One thing the fixture cannot do, found while fixing that.** A browser's
`/api/v1/*` calls never reach it. Next bakes `next.config.ts`'s rewrite
destinations into `routes-manifest.json` at *build* time, so those calls go
wherever `API_INTERNAL_URL` pointed when `next build` ran — in CI, the default
`127.0.0.1:8000`, where nothing answers, so the rewrite proxy returns 500. Only
server components, which read the variable per request, reach the fixture.

The gate's figures stand: `fetchMe` reads any non-200 as "nobody is signed in",
so the page it times is the sign-in gate a real visitor sees. But it arrives
there by a refused connection rather than by the fixture's 401, and the timing
gate therefore measures the signed-out page only — timing a reporter's view of
the picker needs a build whose rewrites point at the fixture, which is the same
second-build problem as the ward page below.

## 10. Usability validation

**Neither round has been run.** Both wait on a pilot municipality (`D-006`)
and on real data; the demonstration dataset is invented, and asking somebody to
find who represents their ward in a municipality that does not exist tests
nothing. They are recorded here as the acceptance they were written to be, not
as something passed.

* **v0.1:** 5 people (mixed ages, at least 2 first-time voters, at least 1
  low-literacy participant) complete "Find who represents your ward and show me
  where that information comes from." Pass: 4 of 5 within 2 minutes
  (NFR-USE-01).
* **v0.2:** 5 people report a sample issue on their own phone over mobile data.
  Pass: 4 of 5 complete without help; no one enters personal accusations after
  reading the guidance.

One thing the first round should be asked to settle, because this document
cannot: whether a greyed saved ward in the report flow reads as "not yet" or as
"you did something wrong" (§5.5), and whether the two disabled-looking buttons
on a settings card read as "this is the current value" or "this choice is
unavailable" (§6).
