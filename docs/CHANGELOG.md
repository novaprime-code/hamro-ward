# Hamro Ward — Changelog

Project documentation and architecture changes. Newest first.

## 2027-01-01 — Phase AS: the public nonce would not have been slower, it would have been broken

`HW-E02-F07-T01` asked for one of two things: stamp the nonce at the edge, or
write down the measured cost of doing without the edge cache. The measurement
found a third answer, and it is the one worth keeping.

**Decision numbers start at `D-131`.**

### Found

* **A nonce on the public policy breaks the site for every reader but the
  first.** Next.js stamps the nonce from the policy on the *request*, which
  middleware sets per request, but it does **not** take the page out of the ISR
  cache for it. With a nonce on the public policy, a cached `/ne/sources`
  answered `x-nextjs-cache: HIT` with all 22 of its script tags still carrying
  the **first** render's nonce, under a response header naming a fresh one.
  Chromium refused ten scripts and the page never hydrated. It fails in the
  cruellest order: correct on the machine of whoever adds it, dead for
  everyone after.
* **No public page is prerendered at build time, and the old reason said
  otherwise.** `D-091` justified `'unsafe-inline'` as a trade against
  "nineteen public pages prerendered so Cloudflare can cache them". The build
  produces 2 prerendered HTML files, both error pages;
  `app/[locale]/layout.tsx` returns an empty `generateStaticParams` on
  purpose, because pages that fetch the API cannot be prerendered in an image
  build. The pages are rendered on first request and cached from then on. The
  conclusion `D-091` reached was right and both halves of its reason were
  wrong.
* **What the lab can and cannot price.** At the origin an ISR hit measures
  6-16 ms against 27-32 ms to render. That gap is not the cost of giving up
  the cache — the real cost is a round trip to the VPS in place of a nearby
  edge hit, which is geography, and no container in this session can measure
  it. Said plainly rather than dressed up as a number.

### Decisions

* **`D-131` — the public site keeps `'unsafe-inline'`, and the reason is now
  the measured one.** A nonce is not available here at any price in
  performance: it needs stamping *after* the cache, which means an edge worker
  this project does not have (§20's edge is Cloudflare cache rules and a WAF,
  not a Worker), or public pages that are never cached at all. `D-091`'s
  conclusion stands on new evidence; `06` §19.3 and the function's own comment
  are rewritten, because a correct conclusion resting on a wrong mechanism is
  what sends the next person to re-try the nonce.

### Built

* **Two tests, because this decision cannot defend itself.**
  `host-routing.test.ts` now fails if a nonce or `'strict-dynamic'` reaches the
  public policy — which would look fine to whoever added it — and fails if
  `dangerouslySetInnerHTML` appears anywhere under `apps/web/src`, which is the
  premise the accepted risk rests on. Both were mutation-tested: each fails
  when its thing is introduced, and a third test asserts the file sweep is
  reading real files, so the premise check cannot pass by finding nothing.
## 2026-12-30 — Phase AR: answering the person who wrote in (`HW-E15-F02`)

`FR-ISS-15` and `FR-COR-03`, and the reply `D-098` was waiting for. These
finish `HW-E15`.

**Decision numbers start at `D-126`.**

### Added

* **Appeals.** `POST /me/issues/{code}/appeal`, from the reporter's own page
  for a refused report. A new tenant table, `issue_appeals`, and an *Appeal*
  badge in the queue.
* **The reply to a correction**, by email, in the language of the page it was
  about or of the account that sent it.
* **The public "corrected on" note** on ward and person pages.
  `PUT` and `DELETE …/moderation/items/{id}/note`, and `correction_notes`.
* A correction about a person page now resolves to that person's record.

### Changed

* The contact on the corrections form is an email address. It took anything
  before, and nothing but email is ever sent. A phone number already stored is
  left alone and not written to.
* A correction on the staff screens is *accepted*, not *published*.
* Erasing an account now unlinks the corrections it sent and deletes its
  appeals. The corrections were missed when `HW-E15-F01` shipped.
* The ward page has a heading a screen reader can find.

### Decided

* **`D-126` — an appeal reopens the report's own item.** No queue of its own:
  the refusal, its reason and the argument against it are one history.
* **`D-127` — somebody new has to take part.** Whoever refused the report
  cannot settle its appeal alone, and two people who refused it together
  cannot settle it between them. It uses the propose-and-confirm step `D-002`
  already has. **The cost:** a municipality with one moderator cannot settle
  an appeal against that moderator, which is what an appeal should mean.
* **`D-128` — one appeal per report.** An appeal against the answer to an
  appeal is a loop, and the problem can always be reported again.
* **`D-129` — a correction's sender is told once, and the address is erased
  with it.** A decision changed later is not announced. The mail quotes neither
  the sender nor the moderator: anybody can type anybody's address into that
  form, and repeating the message would post strangers whatever it said.
* **`D-130` — the public note is written separately from the decision**, in
  both languages, by a moderator with no declared affiliation. Accepting says
  the reader was right; the record is changed after that, and a note written
  with the decision would announce a change the page did not show yet.

The Nepali strings, the email's included, are drafts (`B7`).

## 2026-12-30 — Phase AQ: what a reader can say about a report (`HW-E11-F03-T02`, `HW-E11-F04`)

`FR-ISS-13` and `FR-ISS-14`, which finish `HW-E11`. A reader of a published
report can flag it, or say "I see this too". Neither needs an account.

**Decision numbers start at `D-121`.**

### Added

* `POST /issues/{code}/flags` and `POST /issues/{code}/confirmations`, both
  behind Turnstile where it is configured. The code names the municipality;
  one with no published report behind it is a 404.
* Tenant tables `content_flags` and `issue_confirmations`. Neither has a user
  column.
* A Flags tab in the queue. A flag's review shows every open objection and the
  report itself.
* Staff see a report's confirmation count beside its lifecycle status.
* Limits for both, in `config/issues.php`: per client per hour and per day,
  and per address per report, because a client can claim any browser it likes.

### Decided

* **`D-121` — a flag hides nothing.** The report stays up until a moderator
  upholds the flag. If a flag alone hid a report, anybody could take one down
  by tapping a button.
* **`D-122` — many flags on one report are one item.** They join it while it is
  open and one ruling answers them all, so a campaign cannot bury the queue. A
  flag after the ruling opens a new item.
* **`D-123` — upholding a flag does not reject the report.** It becomes
  `flagged` and returns to the reports queue with a fresh target, to be
  decided on its own item (`06` §13). The step is in the report's own decision
  log too.
* **`D-124` — confirmations never move the timeline.** `community_confirmed`
  stays a step a member of staff takes. A number that needs no account to
  raise must not take it for them.
* **`D-125` — the reporter's own confirmation is not counted, and the answer
  does not say so.** The others on that connection are their household or
  office, and saying so would name them.

The Nepali strings are drafts, like the rest (`B7`).

## 2026-12-30 — Phase AP: the report page paints before the JavaScript runs

Phase AO found that the report page's slow paint was not its bytes: its largest
element is the sign-in gatehouse, and the gatehouse waited on the client bundle
to ask who was reading. The page asks on the server now (`HW-E11-F02-T05`).
**LCP falls from 2632 ms to 708 ms**, in line with every other page, and the
timing gate's ratchet comes down from 3400 ms to 1000 ms.

**Decision numbers start at `D-120`.**

### Built

* **`apps/web/src/lib/viewer-gate.ts`** — the server's viewer check: forwards
  the visitor's cookies to `/api/v1/me` and answers which gatehouse, if any,
  the page should already be showing. Eight tests.
* **The report page** renders that gatehouse itself, so a signed-out visitor
  gets a painted answer rather than an empty box.
* **The flow** starts from the server's answer instead of from "loading", and
  still asks for itself, because the answer can be stale by the time the bundle
  arrives.
* **The timing gate's LCP ratchet** is 1000 ms, about 40% over the worst figure
  either machine has produced since.

### Decisions

* **`D-120` — the report page decides its gatehouse on the server, and gives up
  being cacheable to do it.** Until now every viewer check in the web app ran
  in the browser (`D-015`'s "the browser never talks to Laravel directly" is
  about the API host, not about where the question is asked), and the report
  page said in its own comment that it "varies by nobody and the flow can be
  reached from a cached link". That is no longer true: the response varies by
  cookie. The trade is worth taking because the page is `force-dynamic`
  already — nothing was caching it — and because the cost it removes is two
  seconds on the commonest arrival at the page. The check is scoped to the two
  gatehouses that are pure copy; everything that needs a signed-in reader
  stays in the client, where it was.

  Three things it deliberately does not do. It does not read the session
  cookie to skip the call, because Laravel starts a session for guests too, so
  the cookie's presence says nothing about who is signed in. It does not claim
  "signed out" when the API is unreachable, because showing a reporter a
  sign-in button they do not need is worse than the empty box they had. And it
  does not answer for a signed-in reader at all, so nobody has to watch a gate
  they are past disappear.

### Verified

| state | what the server sends |
|---|---|
| no cookies at all | the sign-in gatehouse, without asking the API |
| cookies, API says 401 | the sign-in gatehouse |
| cookies, reader unverified | the verify gatehouse |
| cookies, reader verified | no gatehouse — the flow's own skeleton |
| cookies, API unreachable | no gatehouse — as before this change |

## 2026-12-30 — Phase AO: the report page stops sending the whole country

The timing gate shipped yesterday found its first thing: a signed-out visitor
to the report page downloaded all 753 local levels, for a picker they cannot
reach until they sign in. This fixes it (`HW-E11-F02-T04`). The document falls
from **231 KB to 28.6 KB**, 9.3 KB on the wire.

It did not make the page paint sooner, and finding out why is the more useful
half of the phase — see Found.

**Decision numbers start at `D-119`.**

### Built

* **`apps/web/src/lib/local-levels.ts`** — the list, fetched by the browser
  from the same origin, answering `null` rather than `[]` when it could not
  ask. Five tests.
* **The report flow** asks for the list once its gate has opened, and shows a
  skeleton while it waits or `error.unavailable` if it never arrives — the two
  failures `09` §5.1 already said to tell apart.
* **The report page** no longer fetches it, and no longer hands it over.

### Decisions

* **`D-119` — a list travels with the page when the picker is the point of the
  page, and not when the picker is behind a gate.** `09` §5.1 had a flat rule:
  the whole list arrives with the page, because filtering on the network feels
  broken on mobile data. The filtering half still holds. The premise of the
  other half does not — it argued that "four municipalities is not a server
  round trip", written when a pilot municipality was the whole of it, and there
  are 753. On the home screen the picker is why anyone opened the page, so the
  list still travels with it. On the report page the picker is behind a
  sign-in gate, so a visitor who bounces was paying 194 KB for rows they never
  saw. The reporter now pays one round trip the page used to save them, which
  is the §17 trade made the right way round: the person who uses the list pays
  for it.

### Found

* **The report page's slow paint is not its bytes; it is waiting to be told who
  is reading.** Removing 194 KB from the document moved LCP not at all —
  2632 ms against a 2624-2940 ms range before — and the gate's own
  instrumentation says why. The LCP element on that page is the sign-in panel,
  which cannot paint until the client bundle has run and `fetchMe` has
  answered. TTFB is 153 ms and the DOM is ready at 603 ms, so about two
  seconds pass between a complete document and the first meaningful paint;
  sign-in, whose largest element is server-rendered, paints at 640 ms from a
  document of much the same size. `09` §9.2 had guessed the document was the
  cost, and this corrects it. The bytes were worth removing for a reader on
  metered mobile data (docs/01), which is a different claim from the one the
  timing gate tests. The lever that would move LCP is `HW-E11-F02-T05`:
  render the gate on the server, since most arrivals at this page are signed
  out and so take the slow path.
* **A browser's `/api/v1/*` calls never reach the timing gate's fixture**, and
  yesterday's comment implying they do was wrong. Next bakes
  `next.config.ts`'s rewrite destinations into `routes-manifest.json` at build
  time, so those calls go wherever `API_INTERNAL_URL` pointed when
  `next build` ran — in CI the default `127.0.0.1:8000`, where nothing
  answers, so the rewrite proxy returns 500. Only server components reach the
  fixture. The gate's figures stand, because `fetchMe` reads any non-200 as
  "nobody is signed in" and the page it times is the sign-in gate a real
  visitor sees; it simply arrives there by a refused connection rather than by
  the fixture's 401. Corrected in the fixture and in `09` §9.2, because a 500
  in that job's console should have its reason written down rather than
  deduced.
* **`/[locale]/account/wards` has the same shape and a different problem.** It
  also fetches all 753 rows server-side and hands them to a client component,
  but it is a prerendered route, so the list is settled at build time: in
  production it goes stale until the next deploy, and in an API-less build it
  bakes an empty list. That is not this task's "sent to someone who cannot use
  it" — the page is behind an account — so it is `HW-E30-F02-T05` rather than
  widened into this change.

## 2026-12-29 — Phase AN: how long a page takes, not just what it weighs

`09` §9 promised four checks and CI ran none. axe came first (`D-074`), then
the page-weight gate (`D-109`). This is the fourth and last, and it is the
timing half: what the browser does, not what it downloads
(`HW-E01-F07-T02`).

**Decision numbers start at `D-116`.**

### Built

* **A timing gate**, `apps/web/scripts/vitals.mjs`, run in CI as `Page timing
  (LCP, INP)`. It starts the production server, slows the CPU 4× and the
  network to Slow 4G through CDP, then loads five pages at 390 px and reads
  Largest Contentful Paint from the browser's own observer, plus — on the two
  pages with a control a visitor can use — the duration of a real interaction.
* **A fixture API**, `apps/web/scripts/fixture-api.mjs`, serving the public
  reads these pages make, including all 753 local levels.
* **`09` §9.2**, describing what the gate measures, why it is not Lighthouse,
  and the pages it cannot reach.

### Decisions

* **`D-116` — the fourth check is not Lighthouse, and the backlog item saying
  so was wrong to name it.** Lighthouse cannot measure INP. The metric is
  defined over a real person's interactions with a page and a lab run has
  none, so Lighthouse reports Total Blocking Time, a proxy chosen because it
  correlates with interaction latency in the field. §9 asks for INP, and a
  browser driven through an actual interaction can measure the thing itself:
  the same `event` timing entries, carrying the same `interactionId`, that
  Chrome computes field INP from. Lighthouse also models throttling rather
  than applying it — it loads the page unthrottled and re-times the trace
  through a network model, which is the right trade for scanning many sites
  and the wrong one for timing this one. So the gate uses the browser the
  other two gates already use, with the same server, viewport and reporting.
* **`D-117` — INP is asserted at §9's real target; LCP is a ratchet.** The
  asymmetry is deliberate and it is about what each number is evidence for.
  INP here is mostly CPU, and the CPU is genuinely slowed 4×: interactions
  measuring 32-72 ms with four times the work to do say something about a real
  phone, so 200 ms is asserted. LCP is mostly network, and the network is
  Chrome's model of a slow one rather than a slow one; a single run in a
  container is not a p75 on a mid Android either. Asserting 2.5 s there would
  be stating a field target in a place that cannot test it — the mistake §9
  corrected when it found the fonts row had never been true. The LCP budget is
  therefore today's measurement with room, as the weight gate's budgets are,
  and §9's row keeps the field target as a standing intention.
* **`D-118` — the timing gate gets data, and the other two do not.** Bytes do
  not depend on whether a fetch succeeded; a paint does. The accessibility and
  weight gates point `API_INTERNAL_URL` at a dead port and confine themselves
  to pages that render without one, which is sound for what they measure. A
  page whose fetch failed renders "we cannot show this right now" (§17), so
  timing it measures how fast this project draws its error state. The fixture
  serves fixed shapes in-process rather than bringing Laravel and Postgres
  into the web job. It knows nothing of tenancy, provenance or publication
  rules, and its place names are generated: the seeders remain this project's
  test data (`D-030`).

### Found

* **A signed-out visitor to the report page downloads the whole country.** The
  server component is handed all 753 local levels whoever is asking, so the
  document is 231 KB against sign-in's 37 KB, and the picker those rows are
  for sits behind the sign-in gate. The same gate times sign-in — the same
  site, the same fonts, without that document — at about 670 ms, against the
  report page's 2.6 s. Deferring the list is a change to the flow rather than
  to the gate, so it is `HW-E11-F02-T04` and not part of this phase.
* **The ward and home pages cannot be timed yet, and they are the most-read
  pages on the site.** Both are prerendered, so their content is settled at
  build time and a fixture that runs only when the server does cannot reach
  them: they would be timed in the error state they were built in. Covering
  them means building with the fixture up, a second production build in a job
  whose other gates are calibrated against the build CI already makes. Named
  in `09` §9.2 rather than left to be discovered.
## 2026-12-28 — Filters on a ward's reports (`HW-E11-F03-T01`)

`FR-ISS-11`. A ward's list of reports can be narrowed by category and by
status. Flagging a report, the other half of `HW-E11-F03`, is not built.

### Added

* `GET …/wards/{…}/{ward}/issues` takes `category` and `status`, and
  `meta.total` counts what they match. `meta.filters` lists the categories and
  statuses the ward has published reports in, whatever is being filtered: a
  category known only from a pending report never appears there, and one
  retired from the catalogue still does if reports were filed under it.
* The list page has a form for both. It is a plain GET form, so it adds no
  JavaScript and works before any arrives, and paging keeps the filter.
* A filtered list is not cached by the web app: the category is whatever the
  URL says, and each spelling would be another entry.

The Nepali strings are drafts, like the rest (`B7`).

## 2026-12-28 — The staff screens, checked in a browser

The moderation decision panel, settings and audit log were only type-checked
when their controls moved to shadcn. They have now been driven at desktop and
phone widths in all five palettes, against a mock API. Two faults turned up,
both older than that move.

### Fixed

* **A hovered button in the `sal` palette fell to 3.85:1.** Hover faded the
  fill to 90%, towards the page and away from the label. It now mixes in a
  little of the text colour, which raises the contrast in every palette, and
  the contrast test covers it.
* **"Record: Propose, for a colleague to confirm" ran out of its card**, and
  pushed the review page sideways on a phone. The panel's buttons now wrap.
* The chosen decision was marked by colour alone; it carries `aria-pressed`.

## 2026-12-26 — Phase AM: a rejected field in the reader's language

Phase AI gave every refusal a code the browser could translate, and left one
thing in English: Laravel's per-field validation text. `14` §7 carried it as
debt and `06` §16 as the exception to its own rule. This closes both
(`HW-E15-F03-T02`).

**Decision numbers start at `D-113`.**

### Built

* **A 422 under `api/v1` now carries `rules`.** Alongside `errors`, which is
  Laravel's English, each rejected field names what it failed, with which
  arguments, and — for the size rules — which kind of value is being measured.
* **`lib/validation.ts`** turns a rule into a catalogue key and writes the
  sentence. The three forms with messages under their inputs use it — the
  report flow, the correction form and register — and reset password uses it
  for its form-level error, that screen having no per-field slot: a new
  password too short for the policy had been falling through to the refusal
  sentence, which for a 422 is Laravel's English.
* **30 `validation.*` keys in both catalogues**, covering the sixteen rules
  this API actually validates against, with the size rules spelled out per
  kind. Both catalogues hold 476 keys, and the key sets are identical.

### Decisions

* **`D-113` — the field is named with the label the form already shows.** Not
  with a `validation.field.*` catalogue of its own, and not with the API's
  attribute name. A sentence under an input should call that input what the
  label above it calls it; a second translation of every field name is a
  second thing to keep in step, and the one that goes stale is the one nobody
  reads. A field the form gives no label for falls back to the English.
* **`D-114` — the fallback is per field, not per form.** A rule this build has
  no copy for leaves that one field in Laravel's English and leaves the rest
  of the form in Nepali. Falling the whole form back would punish every field
  for one unknown rule.
* **`D-115` — a 422 stays Laravel's shape, and is not swept into problem+json.**
  `errors` is what every form in the web tier reads and what forty-seven tests
  assert. This adds a member and takes nothing away, so a client that has
  never heard of `rules` keeps working and keeps showing the English. Sweeping
  the API's remaining errors into problem+json is still its own task.

### Noted

* **An object rule is reported by its class name.** `Rule::enum` and friends
  come back from Laravel's `failed()` as a fully qualified class, so only the
  last segment is kept — a client should not have to know that `enum` lives in
  `Illuminate\Validation\Rules` to say something about it. The end-to-end
  test found this; the unit tests had all used string rules.
* **The whole-form `message` is still English.** It is the framework's summary
  of a form ("The given data was invalid"), and what a person reads is the
  sentence under the input.

## 2026-12-26 — Phase AL: one set of controls, in a shared package

`D-017` adopted shadcn/ui, but only seven primitives were ever added, so every
select, textarea, checkbox, radio, menu and toggle was still written by hand
where it was used — the same class string for a select existed in five places.

### Decided

* **`D-111` — the primitives are a workspace package, and Turborepo runs the
  checks.** `packages/ui` (`@workspace/ui`) follows shadcn's own monorepo
  layout. The palettes and `globals.css` stay in `apps/web`: they are the
  product's identity, and there is one app.
* **`D-112` — a heavy primitive is loaded when it is needed.** Radix's menu
  loads only for somebody signed in, and the report form's four steps load as
  one chunk after the sign-in gate. One chunk rather than four, so a dropped
  connection cannot strand somebody between steps.

### Changed

* Added from the registry, edited as `D-017` requires: `Label`, `Field`,
  `Textarea`, `NativeSelect`, `Checkbox`, `RadioGroup`, `Toggle`,
  `InputGroup`, `DropdownMenu`. Every hand-written control now uses them.
* The account menu gained arrow-key movement and focus handling, which its
  `role="menu"` had promised and not delivered.
* Staff filters now clear the 44px target; they were about 30px.

### Fixed

* The report form's Back/Continue row was a second unnamed `<nav>`. It is a
  `<div>`: those are form buttons, not navigation.
* The report form's file input was off-screen but still focusable: a second,
  unnamed tab stop beside its own button. Both of these sit behind sign-in,
  where the accessibility gate does not look.
* `apps/web/pnpm-workspace.yaml` is gone. It was a generated placeholder that
  made pnpm treat `apps/web` as its own workspace.

### Measured

JavaScript on first visit, signed out: the report page went from 193.6 to
188.7 KB, and the others rose by between 0.8 and 1.6 KB. Somebody signed in
who opens the form downloads the steps on top of that, so the whole form costs
more than it did. The gate does not see that, because it has no API.

## 2026-12-26 — Phase AK: taking the four open dependency bumps

Four Dependabot pull requests, taken together because they all rewrite
`pnpm-lock.yaml` and two of them touch the same ESLint config.

**No new decision numbers:** nothing here is a choice about the product.

### Taken

* **The minor and patch group** (293): two Radix primitives, `tailwind-merge`,
  `@tailwindcss/postcss`, `tailwindcss`, and a Playwright patch. The gates
  drive the container's pre-installed Chromium by path rather than a browser
  Playwright fetches, so 1.66.1 changes nothing for them.
* **`lucide-react` 0.454 → 1.96** (296): a major only because the library left
  `0.x`. All 24 icons this codebase imports exist under the same names,
  checked against the installed package.
* **`eslint` 9 → 10 and `eslint-config-next` 15 → 16** (294 and 295), which had
  to go together: 295 is the half of the Next 16 move that was left behind, and
  294 alone leaves `eslint-plugin-react` on a peer range that stops at 9.

### Fixed

* **`photograph-picker` wrote a ref during render.** It tracked the object URLs
  of chosen photographs so they could be revoked at unmount. A render can be
  discarded or replayed, and a ref written by one that never commits leaves
  that list naming photographs the user does not have. It syncs in an effect
  now. This was the one real finding of twelve that the new rules reported;
  `14` §7 records the other eleven and why each does not hold.

### Noted

* **`FlatCompat` is gone from `eslint.config.mjs`.** `eslint-config-next` 16
  ships native flat configs, and loading them through the compat layer fails
  outright: the eslintrc schema validator cannot serialise a config whose
  plugin reference closes a circle.
* **The weight gate recorded its first drift.** The heaviest page went from
  191.7 to 193.6 KB of JavaScript across these bumps — well inside the 210 KB
  budget, and exactly the kind of movement that was invisible before `D-109`.

## 2026-12-25 — Phase AJ: weighing what a page actually costs

`09` §9 promised four checks and, until today, ran one. This is the second:
`pnpm --filter web test:weight` loads five pages in headless Chromium and
counts the bytes the browser actually fetches, by kind, failing CI when a page
grows past a recorded ceiling.

**Decision numbers start at `D-109`.**

It earned its keep on the first run.

### Fixed

* **Every page was downloading all four font subsets, in either language.**
  next/font preloads by default, and a preload link is an instruction to fetch
  now — it does not consult `unicode-range`, which is only read when a font is
  needed for layout. So an English page fetched 441 KB of font to use 69 KB of
  it, and `lib/fonts.ts` carried a comment saying the opposite ("the browser
  downloads a subset only when the page uses a character from it"), which had
  described the intent rather than the behaviour since the fonts were
  vendored.

  `preload: false` hands the decision back to `unicode-range`. **An English
  page went from 441 KB of font to 189 KB**, and to 71 KB on a device with its
  own Devanagari — which is the "about 69 KB" `09` §3.2 had claimed all along.
  A Nepali page is unchanged at 441 KB: it genuinely uses all four.

  The trade is that nothing is preloaded now, so the real face swaps in a beat
  later than it did. `display: swap` keeps the text readable throughout, in
  next/font's metric-matched fallback. Paying 253 KB on every English page to
  save one swap was the worse half of it.

### Added

* **`scripts/weight.mjs`**, wired into `ci-web.yml` after the axe gate, whose
  browser it reuses.
* **`font-incidental`**, a stack for a word of one script on a page of
  another — the header's language switcher is the only Devanagari on an English
  page, and the device's own Devanagari renders it without a download. The
  webfonts stay at the end of that stack, so a device with none still gets
  glyphs rather than empty boxes and pays the download only then.

### Fixed, and not ours

The web CI job had been failing on `main` since the Next 16 bump, for two
reasons this phase had to fix to get a green run at all:

* **`next lint` no longer exists** in Next 16. The script now runs `eslint .`
  against the flat config that was already there.
* **`revalidateTag` takes a required second argument.** `{ expire: 0 }` is
  Next 16's spelling of what `revalidateTag(tag)` meant before, which is what
  the route has always wanted: when the API says a ward's data changed, the
  cached page should stop being served rather than keep being served while it
  refreshes. Next treats a missing profile and an `expire` of 0 identically,
  so this preserves the behaviour rather than choosing a new one.

Both were invisible locally, because `node_modules` still held Next 15 while
the lockfile pinned 16 — which also meant this gate was first calibrated about
30 KB too tight, Next 16 serving some 28 KB more JavaScript per page. The
budgets are against the pinned version.

### Decisions

* **`D-109` — the gate weighs a browser, not the build manifest, and in
  encoded bytes.** `next build`'s per-route "first load JS" is a different and
  smaller thing than what a phone fetches, and a font subset triggered by one
  glyph appears in no route's total at all. Reading `response.body()` would
  have been wrong in the other direction: it hands back the *decoded* body, and
  JavaScript is served compressed, so bodies report roughly four times what is
  paid. `encodedDataLength` from the devtools protocol is what crossed the
  wire. Fonts are woff2 and already compressed, so for them the two agree —
  which is why weighing bodies looks plausible until it is checked against a
  known figure.
* **`D-110` — the budgets are a ratchet at today's measurements, not a
  target.** Nobody has decided what this site ought to weigh, and inventing a
  number here would repeat exactly the mistake `09` §9 corrected. A ratchet
  cannot say "this is light enough"; it can say "this got heavier", which is
  the regression nothing was catching.

### Also

* `09` §3.2's font table said 370 KB for a Nepali page. It is 441: the two
  Latin subsets load as well, for the digits and Latin fragments any Nepali
  page contains. Both figures are corrected in place, with the measurement
  behind them.

---

## 2026-12-23 — Phase AI: a refusal in the language it is read in

The platform's premise is that Nepali comes first. Its refusals were in
English: a citizen who hit the daily limit on an otherwise Nepali report form
read "You have sent 3 reports about this ward today, which is the limit."

Every problem document writes its `detail` in English — RFC 9457 asks for a
human-readable sentence, and the logs and non-browser clients are better for
having one. The screens then showed that sentence, because it was the only
thing they had. A sentence cannot be translated in the browser; a code and its
numbers can.

**Decision numbers start at `D-106`.**

### Changed

* **The rate limits carry `reason` and `limit`** alongside `retry_after`, so
  the four of them stay four. A ward limit is about this ward, an account
  limit about this person, and a connection limit about neither — "the person
  at this screen may not be the person who spent it" is the case those limits
  exist for, and a sentence that accused them of it would be worse than the
  English.
* **`lib/refusals.ts`** turns a problem document into a copy key and writes the
  sentence from it, checking every member rather than trusting the shape: a
  `limit` arriving as a string must not reach a template as "NaN".
* **Both copy helpers carry `refusal.*`** under full names, as `accountCopy`
  already did for `issue.*`. A refusal lands on the report flow and the
  corrections form alike, and the sentence for "you have reached today's limit"
  should not exist twice in both languages with one copy going stale.
* **Ten screens** now write their own sentence instead of printing the API's:
  the report flow, the corrections form, and the eight account screens.

### Decisions

* **`D-106` — the API keeps its English, and the browser writes the sentence.**
  The alternative is a `Accept-Language` on every request and a translated
  `detail`, which puts the catalogue in two places and gives a non-browser
  client a sentence it did not ask for. The code and its numbers travel; the
  screen that knows the reader's language writes the words.
* **`D-107` — the English `detail` stays as the fallback.** A refusal this
  build has no key for — a newer API, or one of the refusals not yet swept
  into the pattern — shows the API's English. A sentence that says what
  happened beats a translated one that says "something went wrong".
* **`D-108` — a refusal's numbers go through `formatNumber` too.** "करिब 30
  मिनेट" is the same inconsistency as the English sentence, only smaller.

### Not done

Laravel's validator. A 422's per-field messages are the framework's own and
have no problem type to key on; a Nepali form still shows them in English.
Fixing it means translating the validator or giving each rule a code, and it is
its own piece of work (docs/14 §7).

---

## 2026-12-23 — Phase AH: somebody is watching the report rate

`HW-E14-F05-T01`, which closes the v0.2 security review's last open finding
(`15` `F-05`, medium) and leaves no documented control unbuilt at v0.2.

**Decision numbers start at `D-101`.**

docs/12 §16 has answered mass political brigading with "per-ward report
velocity alert to moderators" since it was written. Nothing watched report
velocity, so a coordinated run of reports against one ward arrived in the
moderation queue as ordinary volume and the first person to notice was
whoever was on the rota.

### Added

* **`hw:moderation:velocity`**, hourly, over a six-hour window. Per ward: how
  many reports arrived, from how many distinct senders, against that ward's
  own average over the preceding fortnight.
* **`report_velocity_alerts`**, a tenant table. A row is a statement about a
  window of time — it names no reporter and no report, so it can be kept long
  after the reporter links of the reports that caused it are let go
  (docs/12 §15).
* **A banner above the queue**, carrying the numbers rather than a verdict,
  with two answers: "I am dealing with this" and "normal for this ward".
* **`PUT …/moderation/alerts/{alert}`** to record that answer. Reading needs
  no endpoint: the open alerts ride along in the queue's own `meta`.

### Decisions

* **`D-101` — the threshold is relative, with absolute floors beneath it.** A
  ward of 400 households and one of 9,000 do not share a number of reports
  that means anything, so each ward is measured against itself. But a ward
  whose baseline is a report a fortnight is at fifty times its average on its
  second report of the day, and waking the rota for that is how the rota
  learns to ignore the alert — so six reports and four distinct senders are
  the floors, and the multiple is only consulted above them.
* **`D-102` — distinct senders, not reports.** Twenty reports from one person
  is the rate limiter's business and it already has it. Twenty reports from
  twenty people against one ward is what §16 is about, and counting senders
  is the only part of this that tells the two apart.
* **`D-103` — the window being judged is excluded from the baseline it is
  judged against.** A window counted into its own average dilutes exactly the
  signal it is being compared against, and the busier the burst the more it
  hides itself.
* **`D-104` — answering an alert is not a moderation decision.** Nothing is
  published or refused by it, so `VelocityAlertState` is not
  `ModerationState`: "approved" would read as a verdict on the reports rather
  than on the warning about them. It is open to every role that may read the
  queue, because a verifier noticing a run and saying so is the thing the
  alert exists for.
* **`D-105` — the alert cannot pause a municipality.** The kill switch is the
  escalation and stays a separate act with a reason and a confirmation behind
  it. A jump is not proof of a campaign; a burst water main looks identical
  from here.

### Not done

Nobody is emailed. The alert reaches a moderator when they open the queue,
which is what the task asked for, but a municipality nobody opens for a day is
told nothing for a day. Out-of-band notification waits on the rota being real
(`HW-E14-F03-T02`) and is `HW-E14-F05-T02`.

### Also

* An index on `issues (ward_id, submitted_at)`. The detector asks one question
  per ward — how many reports between two times — and the existing ward index
  is ordered for reading a ward's published reports, which would have made
  this a scan of every report the ward ever had.

---

## 2026-12-23 — Phase AG: a correction a moderator can actually settle

`HW-E15-F02-T01`, brought forward from W17 because Phase AF needed it and
shipped without it.

**Decision numbers start at `D-098`.**

### The bug

Phase AF queued corrections into the moderation queue. `SubjectState`, the
half that writes a decision through to the thing it was about, implemented
`issue` and threw on the other three subject types — deliberately, with a
comment saying "add it to SubjectState before queueing one", so that whoever
added a subject would be told here rather than find that decisions on it
silently changed nothing.

Nobody added it. Every decision on a correction raised
`Moderation of correction is not implemented` and answered 500. The loud
failure did exactly what it was written to do; it just did it in production
rather than in review. The first test in `CorrectionModerationTest` is a
moderator approving a correction end to end, and it fails with that same
exception if the branch is removed.

### Added

* **`SubjectState::applyToCorrection`** — the decision writes `corrections.state`
  and keeps the moderator's note in `resolution_note`. A correction has no
  public page and no status timeline, so the row is the only record of what
  was decided about it.
* **The queue reads a correction**: a row's headline is the first eighty
  characters of the message, cut on a word, counted in characters rather than
  bytes — a Devanagari message cut at eighty bytes is twenty-six characters
  and a broken one at that. The category column carries the page instead,
  which is the one thing that tells two corrections apart at a glance.
* **The review screen draws one**: the message, the page it is about, and the
  record the server resolved from that page, the last two separately.
* **A tabbed queue** — Everything, Reports, Corrections — with Everything
  first and default.

### Decisions

* **`D-098` — a moderator is told whether a reply is possible, never how to
  reply.** A signed-out reader may leave an address so somebody can ask what
  they meant. Reading the queue is open to every role in a municipality, so
  putting that address in the review body would hand it to the widest
  audience in the system to answer a question nothing is yet built to ask.
  The row keeps it encrypted; the API sends `has_contact` and `from_account`
  and nothing else. The reply path is `HW-E15-F02-T02`.
* **`D-099` — the moderator's note is copied to the correction, where the
  audit event deliberately does not copy it.** The objection to copying it
  into `audit_events` is that the table is append-only and a note in it would
  outlive the deletion of the report it was about (NFR-PRV-03).
  `corrections` is an ordinary table: deleting the correction takes the note
  with it, which is the behaviour that objection was asking for. A blank note
  on a later decision does not erase an earlier one — why a correction was
  held is worth more than the blank that let it go.
* **`D-100` — no tab for a queue nothing fills.** Flags and promise evidence
  are in the enum because the queue has to be able to hold them. A tab for
  them would always be empty, which teaches a moderator that empty means
  nothing to do rather than nothing built.

### Also

* `sendCorrection` moved from the submission suite into `tests/Pest.php`,
  beside `sendReport`: Pest helpers are plain global functions, so a second
  suite could neither borrow it nor redeclare it.

---

## 2026-12-23 — Phase AF: a correction has somewhere to go

`HW-E15-F01`, both halves. "Report an error" has been in the footer of every
page since v0.1, and until now it was a mailto — or, when no address was
configured, a link to the Sources page explaining that there was no address
yet. Either way a correction ended up in an inbox that may or may not have
been read. It now lands in a municipality's moderation queue with a due date
on it (FR-COR-02, docs/05 §8.3).

**Decision numbers start at `D-094`.**

### Added

* **`corrections`**, a tenant table, and
  `POST /api/v1/corrections/{province}/{district}/{local_level}` — the only
  write on this platform with no `auth:sanctum` in front of it. That is the
  feature rather than an oversight: the reader who notices that a ward
  office's phone number is wrong is usually the one who tried to ring it, and
  a sign-in wall is how that correction never arrives. Turnstile and the
  limits carry the weight an account would have carried, and no correction
  reaches a reader without a moderator acting on it.
* **The subject is resolved from the page URL by the server**, for the two
  shapes whose record is in the municipality's own database — a report, from
  its tracking code, and a ward, from its number. Never taken from the
  submitter: a `subject_id` a stranger could choose would point a moderator
  at an unrelated record. A code naming another municipality resolves to
  nothing rather than to a lookup there, which docs/12 §4.4 forbids anyway.
* **`/{locale}/corrections`**, reached from the footer of every page with that
  page in the query string, and from the Sources page. The receipt is a
  tracking code: there is nothing to look up with it, which is the point —
  it is what a reader quotes in an email asking what happened about something
  they cannot otherwise see.
* **Its own rate limiter**, keyed by address. The uploads limiter keys by
  account, which is the empty string for everybody who is not signed in: one
  bucket shared by every signed-out reader in the country, and the first
  person to send twenty corrections closes the form for all of them.

### Decisions

* **`D-094` — a correction belongs to a municipality, and the reader is asked
  when the page does not say.** The moderation queue is per municipality
  (FR-MOD-01), so a correction has to belong to one; there is no central
  queue and inventing one for the five pages that belong to no municipality —
  About, the privacy notice, Sources, search, the landing page — would be a
  second moderation path for a handful of pages. Most pages say which
  municipality in their own URL and the choice is already made. On the rest
  the reader chooses, which is honest rather than convenient: a correction
  about "the phone number on the Himal page" is Himal's to fix whichever page
  the reader was on when they remembered to tell us.
* **`D-095` — corrections are not stopped by the submission kill switch.**
  That switch exists for a flood of reports about a ward (FR-ISS-10,
  docs/12 §12.4). A municipality that has paused reports still wants to be
  told its ward office phone number is wrong — and a reader who cannot report
  is more likely to want to tell us something is broken, not less.
* **`D-096` — the contact field is shown to everybody and dropped by the API
  for anybody signed in.** docs/05 §8.3 keeps a contact only for signed-out
  requests, because central can already reach an account holder and a second
  copy of their address in a municipality's database is a contact detail held
  for nothing. Enforcing that in the action rather than in the form means
  the form does not have to ask the server who the reader is before it can
  decide what to draw, and the rule lives in the one place that writes rows.
* **`D-097` — no outbox event.** Central does not index corrections: there is
  no "my corrections" screen and nothing public is built from them, so an
  event central would only file away is an event worth not writing.

### Also

* The Sources page keeps the operator's address, for what it was always the
  right route for: anything that is not a correction to a record. The
  "there is no corrections address yet" notice is gone — a correction reaches
  a queue whether or not the operator has an address.
* The accessibility gate grows to nineteen pages: both shapes of the form, with
  the municipality known and with it being chosen. They are different forms to
  a screen reader, so one passing says nothing about the other.
* `FR-COR-01` and `FR-COR-02` are marked built in `03`.

---

## 2026-12-23 — Phase AE: the v0.2 security review

`HW-E01-F06-T01`. The two checklists this release is measured against —
`06` §19.2 and `12` §16 — walked row by row against the code, with the result
written down in a new `docs/15_SECURITY_REVIEW_V0_2.md`. Most of it holds, and
the tenancy isolation work holds particularly well. Four rows described
controls that were not there, and one of those turned out to be the public
site having no Content-Security-Policy at all.

**Decision numbers start at `D-091`.**

### Added

* **A Content-Security-Policy on the public host** (`F-01`, medium).
  `publicSecurityHeaders` now answers every public request. Until now the
  middleware applied a policy on the admin host and nothing anywhere else, so
  the site every citizen uses had none — easy to miss, because the other four
  security headers were being set for every response in `next.config.ts`. The
  accessibility gate, which already walks seventeen pages, now fails if one
  comes back without a policy.
* **`StaffAuthorizationTest`** (`F-02`, medium). §19.2 has claimed since v0.1
  that "a test asserts every staff route has a policy"; it did not exist.
  Authorization itself was sound — all twenty-two staff routes refuse the
  wrong caller — but it is enforced in three different places depending on the
  route, so nothing stood between a new route and shipping unguarded. Every
  staff route is now classified by the authority it needs, and the
  classification is proved by calling the route as somebody who lacks it.
* **A request id on every audit event** (`F-03`, low). `AssignRequestId`, a
  `RequestId` singleton, and a default in `RecordAuditEvent`. The column has
  been on `audit_events` since v0.1 with two writes in the whole application
  passing anything into it, so "which request did this" could not be answered
  for any of the others. The id comes back in `X-Request-Id`.
* **`.github/dependabot.yml`** (`F-04`, low). §19.2 names Dependabot among the
  supply-chain controls. Both audit steps were in CI; nothing was opening the
  updates for them to audit.

### Decisions

* **`D-091` — the public CSP uses `'unsafe-inline'` for scripts, not a
  nonce.** `06` §19.3 specified a nonce from v0.1. Asking Next.js for one
  turns every page that uses it into a dynamically rendered page, and nineteen
  public pages are prerendered so Cloudflare can cache them — which is what
  makes the site usable on a phone on a slow connection outside Kathmandu.
  What the nonce would buy back is small here: React escapes everything, there
  is no `dangerouslySetInnerHTML` in the tree, and no public screen renders
  HTML a citizen supplied. Every directive that costs nothing is tight, and
  `base-uri 'none'` and `object-src 'none'` are tighter than the original.
  `HW-E02-F07-T01` revisits it.
* **`D-092` — an inbound `X-Request-Id` is ignored.** Echoing the caller's own
  would be friendlier to tracing and would also let anybody write chosen text
  into an append-only audit table and make two unrelated requests look like
  one. Cloudflare and Caddy record ours beside theirs, which is where
  cross-tier correlation belongs.
* **`D-093` — the staff authorization test asserts refusals, not policy
  objects.** Asserting that each route has a Policy class would pass for a
  policy that returns true, and would fail for the places where the right
  check lives in an action rather than a controller — the declaration gate is
  one, and the action is the better place because every caller gets it. So the
  test asks who is refused.

### Also

* **`F-05`, medium, ticketed not fixed.** `12` §16 answers mass political
  brigading with a per-ward report velocity alert to moderators. Nothing
  watches velocity, so a coordinated run against one ward arrives in the queue
  as ordinary volume. It is a feature with a threshold that needs thinking
  about — relative to a ward's own baseline, since a ward of 400 households
  and one of 9,000 do not share a number — so it is `HW-E14-F05-T01` rather
  than something bolted on during a review. The two mitigations §16 lists
  beside it are both built.
* `06` §19.2, §19.3 and `12` §16 corrected where they described controls that
  were not there. A checklist that lists controls nobody built is worse than
  an honest one, because it is read as assurance.
* Two things `F-02`'s test found while being written: `affiliations.review`
  refuses an unauthorized caller with the same 404 it gives an operator admin
  when no declaration exists, so the first version of the test proved nothing
  there; and the two tenant-settings routes have different authority from each
  other — membership to read, operator admin to write — refusing with 404 and
  403. Both correct, neither written down anywhere.

---

## 2026-12-23 — Phase AD: the ninety days

A small addition to `docs/12` §15, whose retention sentence has two halves:
"the link is removed **90 days after resolution** or on account deletion".
Account deletion landed in Phase AC (2026-12-22); the 90 days had not. The
column they would be measured from, `issues.reporter_link_purge_after`, has
existed since the table was created with nothing writing it and nothing
reading it, so the rule was documented and not enforced.

**Decision numbers start at `D-088`.**

### Added

* **The clock is written when a report is resolved.**
  `RecordLifecycleChange` sets `reporter_link_purge_after` to 90 days ahead on
  a move to `resolved`, and clears it on a move away. A report that was
  resolved, reopened and resolved again has more than one resolution; the
  latest is the one that counts.
* **`PurgeReporterLinks`** nulls `reporter_user_id` on every report whose date
  has passed, inside the municipality it is run in. The report itself is
  untouched — it is a community record of a problem in a ward and the ward
  office acted on it; what goes is the line connecting it to a named citizen.
  Central's copy follows through the outbox, as every other tenant-side change
  does: `IndexUserIssue` already turns a report with no reporter into a delete.
* **`hw:accounts:purge-reporter-links`**, daily at 03:47, walks every
  municipality whose database is in service.

### Decisions

* **`D-088` — the 90 days run from resolution, not from submission.** A
  resolved report still needs its reporter for a while: they are the person
  who can say it was not actually fixed, and reopening is a normal thing for a
  drain in a monsoon. After three months that is no longer true, and what is
  left is a link between a named citizen and a complaint about their ward —
  the kind of record that is only ever a liability to the person in it.
* **`D-089` — its own command, not a second job inside the account purge.**
  The two answer different questions. `hw:accounts:purge` is about one person
  who asked to leave and runs until their ledger is clear; this is a sweep
  over every municipality that runs for ever, on reports whose reporters have
  asked for nothing at all. A municipality that cannot be read is reported and
  the rest are still visited: a retention deadline is not something one
  unreachable database should make every other municipality miss.
* **`D-090` — `reporter_relationship` stays when the link goes.** Same reason
  it stays on a departed account's reports: it is a snapshot of how the
  reporter described their connection to the ward, and with no account behind
  it, it describes nobody. It is a property of the report and moderation
  context for one that may still be in front of somebody.

### Also

* The axe gate was one page short of the site's own 120-requests-a-minute
  ceiling, and `waitUntil: 'networkidle'` turned the resulting 429 on a
  sixteenth page's assets into a 30-second timeout rather than a readable
  failure. Phase AC's own change to this script fixed it from the other end
  (`load`, and the limiter off for the gate's server); this batch confirmed
  the diagnosis on 17 pages.
* `composer audit` went red on an advisory published this evening against
  `spomky-labs/pki-framework` — a transitive dependency of the Fortify bump in
  `fe1572b`. Taken to 1.6.5, lockfile only.

---

## 2026-12-23 — Phase AC: a photograph, and who may see it

`HW-E12` Media Pipeline, finished. The upload endpoint and the processing job
landed months ago; what was missing was the thing that gives FR-MED-03 ("media
shall remain private until its parent record is approved") something to be
about. A photograph had no parent. It was uploaded, re-encoded, stripped of
its EXIF, written to private storage — and then belonged to nothing, so there
was no approval for it to wait for and no report it could appear on.

**Decision numbers start at `D-084`.**

### Added

* **A photograph belongs to a report.** `media` gains `issue_id` and
  `position`, a foreign key that cascades on delete, and an `Issue::photos()`
  relation. Not a pivot table: a photograph is on one report, and an
  unattached upload is a NULL the cleanup reads. The submission endpoint takes
  `media_ids` and attaches them inside the same transaction that writes the
  report, so a refused photograph refuses the report rather than quietly
  filing it with fewer pictures than its author chose.
* **Approval publishes; everything else withdraws.** `PublishIssueMedia`
  copies each variant from the private disk to the public one when a moderator
  approves, and deletes the public copies when a report is rejected, archived
  or sent back. The private copy always stays — a rejection is not a deletion,
  and an appeal needs the photograph to still exist. A photograph whose
  processing finishes *after* the approval publishes itself at the end of the
  job, which is the one ordering the moderator cannot control.
* **The two buckets.** `r2_private` and `r2_public` in
  `config/filesystems.php`, as ordinary S3 disks, plus the six `R2_*` and
  `MEDIA_*` variables in `.env.example`. Local storage still by default, so a
  clean checkout needs no cloud account.
* **Two private streaming routes**, because the private bucket has no public
  address: `/staff/tenants/{key}/media/{media}/{variant}` for the moderator
  deciding the report, and `/me/issues/{code}/photos/{media}/{variant}` for the
  citizen who sent it. Both `private, no-store`.
* **The four placeholders are gone.** The report flow has a real picker that
  downscales on the phone (FR-MED-04, `lib/downscale.ts` was written for this
  and had no caller), uploads each photograph as it is chosen and shows its own
  state; the public issue page renders the published ones; the moderation
  review and the citizen's own report render the pending ones, failures
  included.
* **14 tests in `IssuePhotographTest.php`** for the two acceptance criteria
  and the paths around them: keys under the owning municipality's prefix on
  both disks, nothing of a pending report in the public bucket or in any
  public response, approval publishing and archiving withdrawing, the staff
  and reporter routes serving one person and 404ing for anyone else, and the
  database refusing a public row by hand.

### Decided

* **`D-084` — the private/public split is two buckets, not two prefixes.**
  The rule being kept is that a photograph is unreachable until its report is
  approved. A bucket that is private as a whole keeps that rule even if an
  object is written with the wrong visibility, a policy is edited by hand, or
  a future code path forgets; one bucket with a public prefix makes the rule a
  property of every write instead. Both are plain S3 disks, so R2, MinIO or
  anything else that speaks S3 differs only by environment variable — the
  store is configuration, not code.
* **`D-085` — an unapproved photograph is streamed, never signed.** A
  pre-signed URL is shorter code and the usual answer, and it is wrong here: a
  link outlives the page it was put on, works for whoever it is forwarded to,
  and keeps working after a rejection. Streaming through the API asks "may you
  see this?" on every request, against the row, so a rejected report's
  photograph stops being readable the moment it is rejected. The cost is
  1,600-pixel WebP files passing through the application, seen by one
  moderator and one reporter, which is not a volume worth trading that for.
* **`D-086` — a report carries at most three photographs, and the browser
  shrinks each one first.** Three is FR-ISS-01's number, held in
  `media.max_per_issue` and checked in validation and again in `AttachMedia`. The downscale to 2,000 px is not a
  nicety: on a prepaid connection in a ward-office queue, three untouched
  phone photographs are minutes of waiting and a visible part of somebody's
  data allowance — and re-encoding onto a canvas leaves the GPS coordinates of
  their own street on their own phone. The server re-encodes regardless; a
  browser is not a thing to trust about what it sends.
* **`D-087` — a moderator and a reporter are shown the photographs that
  failed.** Both screens list every photograph, including the ones still
  processing and the ones that could not be read. A decision made from a
  gallery that is quietly short is a decision made on the wrong report, and a
  reporter who sent three should not be left guessing which one did not
  arrive.
## 2026-12-22 — Phase AC: a citizen can leave

The last unbuilt code in `HW-E30`. A citizen can now take everything the
platform holds about them, and end the account — which is the clause of
`docs/12` §15 that the rest of the account area has been written against
since Phase X, and the dependency `HW-E01-F06-T01`, the v0.2 security review,
has been waiting on.

**Decision numbers start at `D-079`.**

### Built

* **`DELETE /api/v1/me`** (`HW-E30-F03-T03`). Asks for the password again,
  rate limited five to the quarter hour, and answers **202** with the date it
  completes. In one central transaction: the account stops working, its
  sessions and remember token are revoked, its saved wards and password reset
  tokens are deleted, central's index of its reports is emptied, and a row is
  written per municipality for the background drain.
* **`GET /api/v1/me/export`** — the profile, the saved wards and every report,
  as a downloaded JSON file, built from the same resources the screens use.
* **`account_deletion_tenants`**, the outbox in the direction the existing one
  does not run: `outbox_events` carries a municipality's changes out to
  central, this carries one central instruction in to every municipality, with
  `completed_at` as the ledger.
* **`EraseDeletedAccounts`**, on the schedule every five minutes, and
  **`hw:accounts:purge`**, daily at 03:17.
* **`/{locale}/account/settings`** — the export and the end of the account, in
  two cards, with the password asked for only after the citizen has said yes
  to the question.

### Decided

* **`D-079` — a report cannot be deleted, so it is erased in place.**
  `docs/12` §15 says a pending report is "deleted with the issue". It cannot
  be: `FR-ISS-08` makes `issue_status_events` append-only — a trigger refuses
  UPDATE and DELETE, and the application role is not granted DELETE on that
  table at all — and its foreign key to `issues` restricts. Every report has a
  timeline event from the moment it was filed. So a withdrawn report loses the
  reporter link, the title, the description, the point on the map, the address
  typed into it and the device fingerprint, and is archived. What is left is a
  husk — a ward, a category and a date — which is not personal data, and which
  keeps the tracking code the citizen was given resolving to something rather
  than to nothing. The alternative was weakening the timeline for everybody
  else, to erase one row.
* **`D-080` — a report somebody has ruled on keeps its text.**
  `moderation_decisions` restricts deleting its item on purpose: a decision is
  the record that a person with a name made a judgement, and a citizen leaving
  does not unmake it. Such a report loses its reporter and, if it is not
  published, moves to `archived`, because a moderator must not be asked to
  rule on a report whose reporter has gone.
* **`D-081` — every municipality gets a ledger row, not only the ones central
  says hold a report.** `user_issue_index` is a cache filled by the outbox, so
  a report filed a second ago is not in it. §15's "all tenants" is a guarantee,
  not a best effort, and the demonstration data proved the point: the second
  municipality held two of the test account's reports and central's index knew
  about neither. A municipality that holds nothing costs one query to find out.
* **`D-082` — the account row waits for the clock AND for every municipality.**
  Seven days is not a cooling-off period; it is the window the erasure needs to
  reach databases that can each be down on the day. So `hw:accounts:purge`
  refuses to delete an account whose ledger still has an outstanding row, and
  says which. Deleting it on time would destroy the only record of whose
  reports still carry a reporter id, turning a slow deletion into a permanent
  leak.
* **`D-083` — `/{locale}/account/settings` exists.** `docs/09` §5.6 said it did
  not, and was kept out of the menu "rather than present and dead", blocked on
  `HW-E30-F02-T01`. That task is built, and an API a citizen cannot reach is
  not a feature.

### Fixed on the way

* **A Nepali date came out in English.** `toLocaleDateString('ne-NP')` answers
  in English on an engine with no `ne` data, which is every engine this site
  runs on: "December 29, 2026 मा पूरा हुन्छ।", on the one line that tells
  somebody when their account stops existing. The same trap as Phase X's
  relative times, and no test could have caught it, because the test engine
  has the data the browser does not. `longDate()` writes the month out, as
  `relativeTime()` already writes the units out.
* **An English refusal on a Nepali form.** The deletion endpoint sends a
  `reason` beside its English `detail`; the screen now reads the code and
  takes the words from the catalogue, as the reporting scope does. The wider
  debt — every problem document's `detail` is English — is unchanged and still
  recorded in §7 of the current-state note.
* **The accessibility gate, three ways**, all found by adding one page to its
  list. `networkidle` was the wrong wait for a site whose account screens
  fetch on mount against an API the gate deliberately does not run: a
  seventeenth page made the page after it time out while each passed alone.
  Waiting for `load` instead then ran fast enough to trip the site's own
  ceiling of 120 requests a minute and collect a 429, so the gate now asks the
  server not to apply one. And a browser that failed to launch left the server
  holding the port, because the launch sat outside the `try` whose `finally`
  kills it — which is why the first two cost as long as they did.
* **A fixture described a state the application cannot produce.** The new
  CHECK — an account in `deleted_pending` must carry a `deletion_requested_at`
  — caught `UserFactory::pendingDeletion()`, which set the status alone. Such
  an account would never come due for the hard delete: stuck between existing
  and not, and the kind of fault nobody notices because it looks like nothing
  happening.
* **Two test helpers that only worked by luck.** `reportBy()` and `drain()`
  lived in `MyIssuesTest`, and a helper declared in a sibling test file only
  exists when that file happens to have been loaded; they move to `Pest.php`
  with `wardsForAccount()`. And `issueRow()` would have been a second
  declaration of `IssueSchemaTest`'s own — a fatal redeclaration the moment
  both were loaded, caught by phpstan and not by the suite, which was being
  run one directory at a time.

### Not in this batch

* **`HW-E30-F03-T04`**, the privacy notice and About updated for accounts,
  saved wards and reporter links. Prose, `oper`-owned, and now the only
  unfinished item in `HW-E30`.
* **A screen for a deletion that is already under way.** Signing in is
  refused, so the only place that state is visible is the settings screen
  immediately after the request. A citizen who changes their mind within the
  seven days has no way to say so — and §15 does not offer one, so this is a
  question for the owner rather than an omission.

### Verified

* API: **581 tests, 3657 assertions**, `pint` clean, `phpstan` `[OK] No errors`.
* Web: **199 tests**, `tsc`, `next lint` and `next build` clean; the
  accessibility gate reports **102 checks over 17 pages × 5 palettes, no
  violations**.
* The new tests were proved to be pins, not restatements: with the purge's
  outstanding-rows check short-circuited and the reporter link left in place,
  three of them fail and the rest still pass.
* Driven end to end in a browser against the demonstration data. The test
  account held 11 reports across two municipalities, 9 of them in central's
  index. After the request: central emptied, all four ledger rows written;
  after the drain: no reporter link left anywhere, four reports erased to
  husks in one municipality and two in the other — including the two central
  had never heard of. After `hw:accounts:purge`: the row gone, the ledger
  gone, one `account.purged` event in the trail.
## 2026-12-21 — Phase AB: one card, one set of colours

Two faults with one cause: a component that did not finish a job, so every
call site finished it differently.

**Decision numbers start at `D-077`.**

### Fixed

* **A card without a header had no top padding, and nine screens each
  invented their own.** `CardContent` shipped from the registry as
  `p-4 pt-0`, which assumes a `CardHeader` above it; eight of our nine cards
  have none. The missing 16 px was patched back as `pt-6` on the report
  receipt, the report gate and the staff settings rows, as `py-4` on a report
  row, as `p-4` on a municipality row, and as `pt-2` under the two cards that
  *do* have a header — where it widened the header-to-body gap to 24 px
  instead. Five answers to one question, which is what the uneven spacing
  was. `CardContent` and `CardFooter` now drop their top padding only when
  something precedes them, and every one of those overrides is gone: 16 px on
  all four sides when the card is alone, no doubled gap when it is not.
  Measured in Chromium, not eyeballed.
* **Nine staff surfaces hand-rolled the card instead of using it.** The queue
  tiles, the filter bar, each queue row, the five review sections and each
  audit row carried `rounded-control border border-border bg-card` written
  out in full. The colours were already tokens, so no palette was broken —
  but the card surface was defined in ten places, and a change to it would
  have landed in one. They are `Card` now, which costs them 2 px of corner
  radius and is the whole visible difference.

### Added

* **`src/styles/__tests__/color-tokens.test.ts`** — `globals.css` has said
  for months that `tokens.css` is the only file in the application holding a
  colour, and nothing checked it. The test reads every `.ts`, `.tsx` and
  `.css` file under `src` and fails on a Tailwind palette utility
  (`bg-slate-100`, `text-red-600`) or a literal (`#1f2937`, `rgb(`, `oklch(`).
  Three files are allowed to hold colours and two lines are allowed one each,
  every exception carrying its reason in the file.

### Decided

* **`D-077` — a card pays for its own padding.** The call site says what is
  in the card, never how far it sits from the edge. Where a header already
  paid for the gap the body does not pay again, which is a question the card
  can answer from its own position and no call site should be asked.
* **`D-078` — "no colour outside `tokens.css`" is a test, not a comment.**
  A single hardcoded colour does not break four palettes; it breaks the
  fifth, quietly, on one element, in production. The two exceptions are not
  UI: a QR code's quiet zone is read by a camera and must stay light in
  `raat`, and the downscaler's matte is pixel data written into a JPEG.

## 2026-12-16 — Phase AA: the accessibility gate, and what it found

`docs/09` §9 claimed for months that CI ran axe. It did not, and nothing
checked accessibility at all. The gate now exists, it is not advisory, and the
three defects it found on its first run are fixed, so it lands green.

**Decision numbers start at `D-074`.**

### What was added

* **`apps/web/scripts/a11y.mjs`** — starts a production build, loads 16 pages
  once each in headless Chromium at a 390 px viewport, runs axe's WCAG 2.1 A
  and AA rules plus its best-practice set, then swaps `data-theme` on `<html>`
  and re-runs the contrast rule for each of the other four palettes. 96 checks,
  about 50 seconds. Wired into `ci-web.yml` as **Accessibility (axe)**, after
  the build it needs.
* **`src/styles/__tests__/contrast.test.ts`** — the same question asked of the
  source instead of the screen: every text pair in every palette, computed from
  `tokens.css` with no browser. It covers pairs no reachable page renders, and
  it also pins that all five palettes define the same token set, since there is
  no inheritance between them and an omitted token renders as nothing.

### Decided

* **`D-074` — contrast is checked twice, deliberately.** The browser pass sees
  what is actually on a page, in a real cascade, and so catches composition
  faults; it can only reach the pages that render without an API, which is what
  the web CI job has. The unit test sees every value in the file, exhaustively
  and in milliseconds, and fails when the bad value is written rather than when
  someone switches `HW_THEME` in production. Neither subsumes the other.
* **`D-075` — a card or alert that is the whole of a page carries the page's
  `h1`.** `CardTitle` and `AlertTitle` take `asChild`, so the screens that are
  one card promote their title and the cards inside a list do not. The
  alternative, hard-coding a heading level into the registry component, is
  wrong in one of the two places wherever it is set.
* **`D-076` — a page whose content depends on the query string is marked
  dynamic, explicitly.** Not left to inference, and not worked around by
  reordering awaits.

### Fixed on the way

Three defects, all found by the gate on its first run, none of them caught by
any existing test:

* **The `sal` palette's primary button failed WCAG AA, on every page that has
  one, which is every page.** `#fff9ef` on `#b4762a` is 3.60:1 against a
  required 4.5:1. The label could not go lighter — even pure white reaches only
  3.72:1 on that brass — so the fill moved: same hue and saturation, darkened
  to `#9b6624`, 4.64:1. **This is a visible change to one of the five
  palettes**, and the owner should say if the new brass is wrong; what is not
  an option is the old one. An exhaustive sweep of all five palettes found this
  to be the only failing pair of the 55.
* **The beta notice sat outside every landmark.** It was a sibling of
  `<header>`, `<main>` and `<footer>`, so a screen reader moving by landmark
  skipped the one line on the page that says the data may be wrong. It is now
  the first child of the header, which is where it belonged.
* **No account screen had a level-one heading**, nor the report gate, nor the
  staff sign-in. The headings were there, styled and visible, and announced as
  ordinary text, because `CardTitle` renders a `div`. Seven screens.

And one that the gate did not find but the work did:

* **`/[locale]/report` returned HTTP 500 in production.** Reproduced against a
  running API on a production build, so it was not a missing-API artefact: the
  route was inferred static from the locale layout's `generateStaticParams`,
  then hit `await searchParams` racing a cached fetch in the same `Promise.all`
  and threw `DYNAMIC_SERVER_USAGE` instead of bailing out to a dynamic render.
  `next dev` renders everything dynamically and so cannot show it; every test
  passed; the browser verification in Phase W was done in dev. **The report
  form has been broken in production since it merged.** Fixed with an explicit
  `export const dynamic = 'force-dynamic'`, which says the true thing about a
  page that reads `?at=` and `?ward=`. The page list in the gate asserts each
  page's status for exactly this reason.

### Not in this batch

* Lighthouse CI, and budget assertions on JS and fonts — the other three checks
  §9 used to claim. The JS budget is met today and the font budget is not; both
  are measured by hand off `next build`.
* The pages the gate cannot reach: ward, municipality, person, evidence, issue,
  and everything behind a staff session. Reaching them means running the API in
  the web job or maintaining a stub of it, and neither is worth doing before
  the ones it can reach are green and staying green.

### Verified

* `pnpm --filter web test:a11y`: **96 checks over 16 pages × 5 palettes, no
  violations**, exit 0.
* The gate was proved able to fail, not only to pass: reverting the `sal` brass
  and rebuilding turns 10 of the 16 pages red with the measured ratio named,
  exit 1. Restored and green again afterwards.
* The contrast unit test was proved to be a pin rather than a restatement: on
  the old brass it fails with `a primary button's label: 3.60:1 (#fff9ef on
  #b4762a), needs 4.5:1`.
* `next lint`, `tsc --noEmit`, **186 tests** and `next build` all clean.
* The report fix was checked for behaviour, not only for a 200: the HTML served
  for `?at=bagmati/kathmandu/himtara&ward=3` differs from the bare URL's, so
  the query string genuinely reaches the server render.

## 2026-12-16 — Phase Z: the UX spec describes what was built

`docs/09_UX_UI_SPEC.md` rewritten against the application, which it
had drifted away from badly enough that `14_CURRENT_STATE.md` §7 called it the
largest documentation gap in the project. It specified a single ink-and-brass
palette that was replaced by five switchable ones in Phase B, and about a
third of the screens as they were sketched rather than as they shipped. The
risk was not untidiness: the next screen gets built from whichever document
someone opens.

The rewrite also found four dead components, and they are deleted here — the
one code change in the batch, and the reason it is in this batch rather than
the next is that the search which proved them dead was the search that wrote
§7.

**Decision numbers start at `D-072`.**

### What was wrong

* **§3.1 named six hex values that are in no stylesheet.** The site ships five
  palettes — `himal`, `sal`, `aaba`, `raat`, `kagaj` — chosen with `HW_THEME`
  and applied as `data-theme`, with `tokens.css` the only file holding a
  colour. Dark mode, listed as v1.0, arrived early as `raat`.
* **§3.2 described `next/font` from Google and a 120 KB font budget.** The
  fonts are vendored and loaded with `next/font/local`, because the Google
  loader failed intermittently in CI; a Nepali page pulls about 370 KB of
  variable-weight Devanagari, an English one 69 KB. Anek's width axis, which
  the type scale asks for, is not in the vendored file at all.
* **§3.4 specified Bikram Sambat dates.** `D-054` chose relative dates until
  there is a BS calendar table, which the project does not have.
* **§4's route tree was wrong in five places**: no municipality page, a bare
  `/person/{slug}`, a ward grid for a single pilot, a `/beta` page and an
  account Settings screen, neither of which exists.
* **§5.1 and §5.4 described screens that were built differently on purpose** —
  a searchable municipality picker rather than ward tiles, and an evidence
  *page* rather than a bottom sheet, because "show me where this came from" is
  a thing a reader wants to be able to pass on.
* **§5.5 described five steps and three photographs.** Four steps shipped, and
  photographs are blocked on the storage decision.
* **§7's inventory listed components that do not exist** and omitted most of
  those that do, including the whole staff set.
* **§9's "How" column claimed four checks that CI does not run**: axe,
  Lighthouse CI, a JS budget assertion and a font budget check.

### Decided

* **`D-072` — the UX spec describes what is built, and the code wins a tie.**
  It had been read as a design brief that the application was slowly failing
  to match, which is how a third of it came to be fiction. It is now written
  in the present tense for what exists and marked with a version or a blocking
  task for what does not, with a note at the head saying that a disagreement
  with the code is a bug in the document. The intent that has not been built
  is kept, not deleted — Bikram Sambat dates, the "Why this order?" sheet, the
  Corrections and Flags tabs — because a specification that only describes the
  present cannot be built from.

* **`D-073` — a component that belongs to the layout lives in `layout/`.**
  `apps/web/src/components/` held flat copies of `beta-banner`, `site-header`
  and `site-footer` beside the live ones under `layout/`, plus an
  `api-status.tsx` whose own docblock said to remove it once real ward data
  rendered. All four are deleted. The rule that replaces them is a location,
  not a convention to remember: the only component left directly in
  `components/` is `not-found-body.tsx`, so a second copy of a layout
  component now has nowhere to hide.

### Not resolved, on purpose

* **`09` §6 and `12` §12.3 still disagree about showing the reporter to a
  moderator.** `09` asked for a display name, a relationship to the ward and
  an email reveal; `12` says identity is not shown by default, and `D-044`
  followed `12`. §6 now states the conflict in place and says the code is what
  ships, rather than quietly deleting either position: it is a privacy
  decision for the owner, and resolving it by editing the document I happened
  to have open is exactly the failure mode the conflict was recorded against.

### Fixed on the way

* **Four dead components deleted** — `api-status.tsx`, `beta-banner.tsx`,
  `site-header.tsx` and `site-footer.tsx`, directly in
  `apps/web/src/components/`. Zero importers, confirmed by searching the whole
  repository for the names and the paths, not only for the imports. They were
  also broken: they style themselves with `border-rule`, `text-brass-ink`,
  `text-slate`, `var(--color-brass)`, `var(--color-state-verified)` and
  `var(--color-danger)`, and **no stylesheet defines any of those** — they are
  the rejected ink-and-brass palette, which Phase B replaced. Wiring one up
  would have rendered it unstyled. The live `beta-banner`, `site-header` and
  `site-footer` under `layout/` are untouched and are the ones the layout
  imports; `api-status.tsx` had no live counterpart, being a development aid
  whose docblock said to remove it once `HW-E08-F01-T02` landed, which it has.
* The JS budget §9 states is in fact met today — 129 kB first load on
  `/[locale]/report`, the heaviest public route, against 150 kB. Established
  by search and now in `14_CURRENT_STATE.md` §7.

### Verified

* Every claim about colour, type, shape, routes, component names, badge
  variants, step counts and CI steps was read out of the code or a build, not
  from memory: `tokens.css`, `fonts.ts`, `globals.css`, the route list, the
  component tree, `next build`'s route table and `.github/workflows/`.
* The screens were also driven in a browser during Phase Y, which is where
  the descriptions of the report flow and the settings screen come from.
* The deletion was checked rather than assumed: `tsc --noEmit`, `next lint`,
  the test suite and `next build` were all run after it, and the build's route
  table is unchanged, which is what a genuinely unreferenced file looks like.

## 2026-12-16 — Phase Y: a municipality can narrow who may report

`HW-E30-F02-T03` and `T04` — the reporting scope setting, and the three places
a citizen or an operator meets it. Until now every municipality took reports
about any ward from anyone with a verified account. A municipality under a
brigading campaign had one lever, the kill switch, which stops everybody.

**Decision numbers start at `D-066`.**

The third clause of `T03`'s title — three ward additions in 30 days — was
already in `SaveUserWard` from Phase Q, so this batch is the other two.

### Two settings, on the shape `SettingKey` already had

`issues.reporting_scope` is `any_ward` or `saved_wards_only`;
`issues.saved_ward_cooldown_hours` is 0–720, read only while the first is
narrowed. Both are platform defaults with a per-municipality override, both
go through `ChangeSetting` with a reason, and both are audited in the database
where they apply — `docs/12` §12.4, unchanged.

`SettingKey` was a boolean allowlist with one member. It now carries each
setting's whole shape: its default, its validation rule, how a stored value
casts back, and how a cast value is written down. Adding the next setting is
one enum case.

### The gate

`ReportingScopeGate` answers one question — may this account report about this
ward, under this municipality's rule, now — and `SubmitIssue` asks it between
the ward lookup and the rate limits. A refusal is a 403 of its own type,
`reporting-scope-restricted`, carrying `reason` and, for a cooldown,
`available_from`.

### Three screens

* **The report form.** Step 1 says the municipality has narrowed reporting,
  greys a saved ward still inside its cooldown with the date and time it
  becomes available, and blocks a ward that is not saved at all with a link to
  My wards. Continue is dead while the chosen ward is blocked.
* **The ward page.** A line above the report button, fetched after the page is
  served.
* **`/settings` and `/settings/{tenant}`.** The platform defaults and one
  municipality's overrides, each row saying what is in force and whether it
  was set here or inherited. A change states its exact effect in words and
  takes a reason; a moderator reads the screen and sees no controls.

### Decided

* **`D-066` — the rule travels to the browser, the verdict never does.**
  `GET …/issues/new` is unauthenticated, so it sends the municipality's scope
  and cooldown and nothing about the person asking. A per-citizen verdict
  there would answer "has this account saved this ward?" for anyone who cared
  to ask it. The browser combines the rule with the saved-ward list it already
  holds; the gate in `SubmitIssue` is what actually decides.
* **`D-067` — the form greys only the municipality whose rule it holds.** Step
  1 lists saved wards across municipalities, and §4.4 forbids opening each one
  to ask. Applying the rule in hand to a neighbour's wards would grey a ward
  that is perfectly reportable, so a ward elsewhere stays selectable until it
  is picked, at which point its own rule arrives. Mirroring the scope onto
  central would remove the asymmetry and is the way out if it ever bites.
* **`D-068` — the scope is checked before the rate limits.** Both refuse with
  a 403 and both are about who may report, but they are different answers: a
  limit says "not so many", a scope says "not this ward, and here is what to
  do about it". Checking the scope first means a citizen in the wrong ward is
  told to save it rather than told to wait.
* **`D-069` — the cooldown runs from the earliest save of that ward.** A ward
  saved, removed and saved again starts afresh, because the row is gone; a
  ward saved twice over — a second relationship, say — does not, because the
  earliest row decides. The alternative rewards churn.
* **`D-070` — the ward page asks after it is served.** The page is cached and
  must not vary by reader. The municipality's rule varies by nobody, so a
  small client component fetches it and the page stays cacheable. It says
  nothing until it knows, rather than guessing and correcting itself.
* **`D-071` — the settings screen names where a value came from, not only
  what it is.** "Saved wards only" tells an operator nothing about whether
  this municipality chose it or inherited it, which is exactly what they need
  before changing it. Every row carries Platform / Set here / Inherited, and
  an overridden row also shows the default it departed from.

### Fixed on the way

* **`TRUSTED_PROXIES` had never been read, in any deployment.**
  `bootstrap/app.php` passed `env('TRUSTED_PROXIES', <private ranges>)` to
  `trustProxies()`, and that closure runs from
  `afterResolving(HttpKernel::class)` — before Laravel bootstraps and loads the
  `.env` file. `env()` always returned null, so the hardcoded private ranges
  always won: a stack that had deliberately narrowed the list still trusted all
  three, and one whose proxy sits outside them could not be believed. Nothing
  said so; the application worked, and only the addresses it recorded, counted
  and matched the admin host against were wrong. The value is now applied in
  `SecurityServiceProvider::boot()`, which runs after the configuration is
  loaded, and `tests/Feature/Support/TrustedProxyHeadersTest.php` pins it by
  the behaviour a forwarded host gets. Found by not being able to sign in to
  the staff dashboard, which is what the admin host is for.
* **A ward number was written in Latin digits inside a Nepali sentence.**
  `wardLabel` interpolated the raw number, so the report form's saved-ward
  rows read "वडा 2" while every other screen read "वडा २". From Phase W; found
  in a browser.

### Not in this batch

* **Mirroring the scope to central**, which `D-067` describes and nothing yet
  needs.
* **Account deletion** (`HW-E30-F03-T03`): still blocked on
  `HW-E30-F02-T01`.
* **Photographs** (`HW-E12-F01`), still undecided between R2 and MinIO.
* **`HW-E14-F03`** and **`HW-E30-F03-T04`**: prose, `oper`-owned.

### Verified

* 565 API tests, 3560 assertions. `pint` clean, `phpstan` clean.
* 178 web tests; `tsc`, `next lint` and `next build` clean. `/[locale]/report`
  is 8.48 kB (129 kB first load); the two settings pages are server shells
  over the shared staff bundle.
* The trusted-proxy test fails four ways against the old behaviour, which is
  how it was checked to be a pin rather than a restatement.
* **Driven in a browser against a seeded municipality**: the platform defaults
  screen, a moderator's read-only view, the municipality switch, the
  confirmation refusing a reason under ten characters, the override landing
  and the badge turning from Inherited to Set here; then, as a citizen, the
  ward-page line, step 1's notice, a ward saved today greyed with its date, a
  ward saved thirty days ago selectable, an unsaved ward blocked with the link
  to My wards, Continue dead in both cases, and a report that goes all the way
  to a tracking code once a ward is allowed.

## 2026-12-15 — Phase X: a citizen can see what they have reported

`HW-E30-F03-T01` and `T02` — the endpoints behind My reports, and the two
screens that draw them. A report filed in Phase W could be followed only by
its tracking code, written on a receipt a person had to keep. It can now be
found by the account that filed it.

**Decision numbers start at `D-059`.**

### The index central keeps (`docs/12` §14)

One account can report in several municipalities, and looping over tenant
databases inside a request handler is prohibited outright (`docs/12` §4.4). So
central holds `user_issue_index`: one row per report that names a reporter,
written by the outbox drain, carrying the code, the ward, the title, the
language and the two states.

It is a **cache**, not a truth. The municipality's own `issues` row is the
record; nothing here authorises anything; losing the whole table costs a
reindex and nothing else. `hw:issues:reindex [--tenant=]` rebuilds it from the
tenant databases, chunked, and reports what it read per municipality.

`DispatchTenantOutbox` now applies three event types to it —
`issue.submitted`, `moderation.decided` and `issue.lifecycle.changed` —
applying the event and recording it in the same central transaction, as the
rest of the drain already did.

### Two endpoints, two sources

* `GET /api/v1/me/issues` reads central and opens no municipality at all. One
  query, 25 to a page, newest activity first.
* `GET /api/v1/me/issues/{code}` opens the one municipality the code names and
  checks `reporter_user_id` **there**, in the database that maintains it.

Both are `private, no-store`. A list of what one person has reported is as
identifying as a list of where they live.

### The screens

`/{locale}/account/reports` groups a person's reports under the municipality
they were filed in, each row carrying its state in an icon and a word.
`/{locale}/account/reports/{code}` shows one in full: what was written, the
place if one was given, the timeline, the code itself, and — if it was refused
— why. Both are `noindex`, and both are in the account menu, which now lists
My reports above My wards. The receipt's "See my reports" button is back.

### Decided

* **`D-059` — the list is central's to answer, the detail is the
  municipality's.** Central can say *which* reports are a person's in one
  query; it must not be what decides whether they may read one. A stale index
  row — written before a retention purge unlinked a reporter, say — would
  otherwise hand a report to somebody the municipality no longer links to it.
  So the ownership check runs in the tenant database, against the column the
  tenant maintains, as a strict comparison of two ids and nothing cleverer.
* **`D-060` — the index copies the title in, against the grain of `D-014`.**
  Postgres cannot join across databases, and a list of codes is not a list of
  reports: without the title the screen would have to open every municipality
  a person has reported in to draw one page. The duplication is the price of
  §4.4, it is stated in the migration, and the reindex command is what makes a
  wrong copy a chore rather than an incident.
* **`D-061` — your own report does not need its municipality to be publicly
  listed.** The public tracking code requires a published municipality; this
  endpoint does not, and neither does it require the ward to still be
  published. A restructure that unlists a municipality would otherwise take
  reporters' own words away from them, which is a worse answer than showing
  somebody what they themselves wrote.
* **`D-062` — a refusal shows the reason, never the moderator's note.** The
  note is written for the next moderator (`D-044` keeps the reporter out of
  that screen; this keeps that screen out of the reporter's). The resource
  reads the latest `reject` or `archive` decision — a confirmation carries no
  reason — and sends the reason code alone. The screen always says *something*,
  falling back to "no reason was recorded" rather than an empty panel.
* **`D-063` — every failure on the detail endpoint is the same 404.** An
  unknown code, a well-formed code nobody used, and a report somebody else
  filed are indistinguishable. Telling them apart would make this endpoint a
  way of asking "did anyone report this, and was it them?" of any code.
* **`D-064` — Nepali relative times do not trust `Intl`.** `i18n/config.ts`
  already declines to trust it for Devanagari numerals; `relativeTime` now
  checks `supportedLocalesOf` and falls back to a small Nepali table when the
  engine has no `ne` data. Node has it, browsers do not always.
* **`D-065` — submitting a report drains that municipality's outbox.** After
  the commit, not inside it, and the job is unique per municipality, so a busy
  minute queues one drain and not a hundred. Waiting for the scheduler would
  mean a receipt whose "See my reports" button leads to a list without the
  report just filed.

### Fixed on the way

* **`issue.lifecycle.changed` had no case in the drain at all**, since Phase U
  introduced it. It stayed pending for ever, logged a warning on every pass,
  and never counted towards the revalidation signal — so a report marked
  resolved left its ward page saying otherwise until something else happened
  to drain. It has one now, and the comment says what it is for.
* **Nepali relative times rendered in English on the account screens.** This
  machine's Chromium answers `[]` to
  `Intl.RelativeTimeFormat.supportedLocalesOf(['ne'])`; Node has the data,
  which is why the server-rendered pages and the existing test were fine and
  only the client-rendered screens showed it. Found in a browser, not by a
  test — the test could not have failed.
* **The receipt's "See my reports" button led to a list without the report**
  until `SubmitIssue` was made to dispatch the drain. Also found in a browser.
* **`IssueByCodeController` was two things.** The code-to-municipality
  resolution — the prefix lookup, the schema check, the 404 and 503 rules —
  moved to `IssuePublicId`'s neighbour `TrackingCodeTenant`, which both the
  public read and this one now call with one flag between them.

### Not in this batch

* **Account deletion** (`HW-E30-F03-T03`): re-authentication, withdrawing
  pending reports, unlinking the reporter in every municipality through the
  outbox, and the JSON export. It depends on `HW-E30-F02-T01`.
* **The privacy notice and About copy** (`HW-E30-F03-T04`): prose, `oper`-owned.
* **Photographs**, still: the detail screen says so in the same words the
  report form and the public issue page use.
* **`HW-E14-F03`**, the moderation guidelines: prose, `oper`-owned.

### Verified

* 536 API tests, 3480 assertions. `pint` clean, `phpstan` clean.
* 154 web tests; `tsc`, `next lint` and `next build` clean. The list page is
  3.14 kB (123 kB first load), the detail page 5.28 kB.
* A query-count test pins the list at a fixed cost for six rows and three, so
  an N+1 reintroduced in the resource fails rather than slows.
* **Driven in a browser against a seeded municipality**, which is how both
  browser-only bugs above were found: the list grouped under two
  municipalities, the pending, refused and resolved detail screens in both
  languages, the moderator's note absent from the refused one, an unknown
  code, the empty state, the signed-out state and its `?next=` link, "See the
  public page" resolving to the published report, and a real submission whose
  receipt button leads to a list that holds it.

## 2026-12-15 — Phase W: a citizen can report a problem, and anyone can read it

`HW-E11-F02` is complete — the report flow (`T01`), the receipt and the paused
state (`T02`), and the issue list and issue page (`T03`) — along with the one
API endpoint the form needed and the one the tracking code needed.

**Decision numbers start at `D-052`.** `D-048`…`D-051` belong to Phase V, which
is still in review; leaving the gap means the two can merge in either order.

### What the form is told before it draws anything

`GET …/wards/{path}/{n}/issues/new` answers three questions in one request:
whether reporting is paused in this municipality, which categories it accepts,
and the lengths its character counters must respect. Three separate reads
would be three round trips on the connection this product is built for
(docs/09 §17), and a form that drew itself before the answer arrived would
offer a category the municipality had switched off.

It is `private, no-store`: a cached "open" would keep a form on screen after
an operator pulled the kill switch.

### The four steps (09 §5.5)

Ward, category, details, review — numbered, because it is a sequence and
pretending otherwise on a phone means a reader who cannot tell how much is
left. The ward step is prefilled from `?at=…&ward=…` when a ward page hands
over; it does **not** skip ahead, because the location question lives on that
step too.

The draft is never persisted. A half-written report about a named person is
exactly the thing this project should not leave on a shared phone.

### One report, found by its code alone

`GET /api/v1/issues/{code}` is the address on the receipt and the one a
citizen reads out at a ward office. It is the only public read with no
municipality in its path, because the code carries one: the first four
characters are the start of the tenant key, and central keeps that prefix
unique. One central row, then one tenant query — never a sweep.

It answers the whole report rather than a redirect to it. A redirect would be
tidier and would cost a second round trip to say something the first answer
already knew.

### Signing in comes back

`T01`'s acceptance criterion is that a signed-out citizen "sees a sign-in /
register prompt that returns to the flow", and sign-in landed back on itself
— so somebody who came to report a blocked drain, was asked to sign in, and
did, was left on the sign-in page to find their own way back. The gate now
carries the citizen's own address, query string included, and sign-in honours
it.

`?next=` is validated against an allowlist (`safeNext`), not sanitised: an
open redirect on the page that asks for a password is a phishing kit wearing
this project's domain, and exactly the kind of link that gets forwarded in a
group chat because the address bar looks right. Only a path beginning
`/<locale>/` is accepted; protocol-relative URLs, backslashes and another
locale are all refused.

Registering does **not** return to the flow, and that is not an oversight: a
new account verifies its email first, and that journey goes through a link in
a message rather than back through this tab.

### Decided

* **`D-052` — the tracking code resolves its own municipality, so one route
  opens a tenant with no middleware to say so.** `TenantIsolationTest`
  classified every route by whether `ResolveTenant` or `ResolveStaffTenant` was
  on it, and would have filed this one as central — "cannot leak a tenant's
  rows because it never opens one", which is exactly backwards. A fourth list,
  `SELF_RESOLVING_TENANT_ROUTES`, now names it out loud, and a test asks each
  municipality's code of the API while the other is live and holding a report
  of its own.
* **`D-053` — a report is dated from when it was reported, not from when it was
  approved.** `published_at` is a fact about the queue. A report that waited
  three days for review is three days old to the person who filed it, and
  "published 2 hours ago" would hide the wait — which is the municipality's own
  conduct, and not this site's to flatter.
* **`D-054` — relative dates, not Bikram Sambat ones.** §5.7 asks for a date in
  BS, and converting to BS needs a calendar table this project does not have.
  "३ दिन पहिले" is the same sentence in either calendar, `Intl` gets its
  plurals and Devanagari numerals right, and the exact instant is in the
  `dateTime` attribute. An absolute BS date arrives with the calendar library.
* **`D-055` — only `resolved` is drawn as settled.** Every other lifecycle
  state, "work started" included, gets the neutral badge. A citizen who sees a
  finished colour beside an unrepaired drain learns that this site cannot be
  trusted about the rest of what it says.
* **`D-056` — a coordinate is never printed as words.** An `approximate` point
  is a 100 m grid square (FR-ISS-09) and reads as a doorstep in numbers. The
  issue page shows what the reporter typed and nothing else; the map is v0.3.
* **`D-057` — a tracking code that resolves to nothing answers 200, not 404.**
  The page's job is to answer a code a person typed, and the shared 404 ("the
  address may be wrong, or that municipality may not be on Hamro Ward yet")
  would not tell them what to do. A 404 with better words would need a third
  consumer of `i18n/client-messages`, which ships *both* catalogues to the
  browser and is deliberately limited to two. The one real cost of a 200 is a
  crawler indexing junk codes, so that page is `noindex`.
* **`D-058` — the full ward list is its own page.** The ward page is the most
  visited on the site and is cached by URL; reading `?page=` there would make
  every visit dynamic for a list most readers never scroll to. It shows the
  three newest and a count; `…/{n}/issues` pages through the rest.

### Fixed on the way

* **Nothing, on the tracking code.** This branch found and fixed the same
  `IssuePublicId::normalise()` bug Phase V did — look-alikes folded across the
  random ten characters but not the hex prefix — independently and with the
  same one-line answer. Phase V merged first, so what survives here is two of
  its test cases that it did not have: an `L` in the prefix, and both halves
  misread at once.
* **The "another ward" picker could not say which ward was chosen.** Its two
  selects held the choice in their own state, so a ward the citizen had not
  typed into them was invisible: arriving from a ward page with `?at=…&ward=4`,
  or pressing Back from step 2, left both reading "Choose…" over a live
  Continue button. They read the draft now.
* **The whole of lucide was in the report route.** `import * as Icons` and a
  lookup by name defeats tree-shaking completely: 172 kB on that page against
  7 kB for the rest of the site. Fourteen named imports, about 2 kB, with a
  test pinning the names so a typo fails rather than silently dropping a tile.
  The map moved to `components/civic/category-icon` so the public issue list,
  a server component, can use it too.
* **"See My reports" led to a 404.** The receipt offers it (§5.5) but the
  screen is `HW-E30-F03-T02`, which waits on `GET /api/v1/me/issues`
  (`HW-E30-F03-T01`). The button is gone until both land; the tracking code is
  how a citizen follows a report in the meantime.

### Not in this batch

* **Photographs.** Step 3 of §5.5 and a bullet of §5.7. Object storage is
  `HW-E12-F01`, still undecided between R2 and MinIO, so the submission
  endpoint accepts none — the form and the issue page both say so rather than
  leaving a gap a reader would take for a loading failure.
* **The map on an issue page**, and **filters on the ward list**: both v0.3 in
  the spec.
* **Greyed cooldown wards** in the report flow (`HW-E30-F02-T04`): the
  reporting-scope setting it reads does not exist yet.
* **`HW-E14-F03`**, the moderation guidelines and moderator onboarding: prose,
  and `oper`-owned.

### Verified

* 517 API tests, 3367 assertions. `pint` clean, `phpstan` clean.
* 113 web tests; `tsc`, `next lint` and `next build` clean. The report route is
  9.93 kB (127 kB first load), the issue page 2.03 kB.
* **Driven in a browser against a seeded municipality**, which is how the ward
  picker and the lucide bundle were found: signed out, signed in, all four steps, a refused
  draft, a submission (`201`), the receipt, the published report at its code,
  a carelessly typed code, a code that resolves to nothing, the ward list over
  two pages, and a page past the end. And the sign-in round trip: the gate's
  link carries the ward, signing in lands back on step 1 with it still
  chosen, and `?next=https://evil.example` goes nowhere.

## 2026-12-14 — Phase V: the screens a moderator works in

### The moderation screens (`HW-E14-F02`)

Phase U put seven endpoints behind the admin host and left them reachable only
from `curl`. `HW-E14-F02` is now complete — three screens, and `HW-E14-F01` and
`F02` together mean a report filed by a citizen can be read, judged and
published by a person:

| | |
|---|---|
| `/moderation` | which municipality — skipped outright when there is only one |
| `/moderation/{tenant}` | the queue: state, assignment, ward and age filters, three header figures |
| `/moderation/{tenant}/items/{item}` | the review screen and its decision panel |
| `/audit/{tenant}` | the municipality's trail, newest first |

Reached without the `/staff` prefix: the middleware rewrites every admin-host
path into that tree, so a link a screen renders and a URL a moderator types are
the same thing.

**The screens implement none of D-002.** Which decisions are offered, whether
this moderator is recused, and whether a second approval is needed are read
from the item's own `authority` and `available_decisions`, which Laravel
computes from the same `ModerationAuthority` the state machine enforces. A
second implementation in TypeScript would be a second thing to get wrong, and
the one that mattered would still be the server's. What the screens do own is
honesty *before* the click: a panel that cannot be used says why, instead of
taking a reason and a note and then refusing them.

### Decided

* **`D-048` — the municipality a screen is working is in the URL, not in
  component state.** A moderator with authority in two municipalities who
  cannot tell which one they are looking at will approve the wrong thing. In
  the path, a reload, a bookmark and a link to a colleague all land in the
  same place, and the switcher is a plain select with the current name always
  beside it.
* **`D-049` — the queue row carries a headline, read a page at a time.** A
  queue of twenty-five rows saying "Reported issue" cannot be triaged, so a row
  shows the title, ward and category (`09` §6). It cannot come from the
  subject resource — one subject, its category and its ward is three queries,
  and a page would be seventy-five — so `ModerationQueue::previews()` reads the
  whole page in three, and a test proves six rows cost exactly what three do.
* **`D-050` — `/staff/me` answers where the screens may point, not only what
  was granted.** `memberships` is the account's record, which for an operator
  admin is usually empty; `tenants` is every municipality they may work, by
  name, with the role held there or `null` for one worked by global role
  (`D-032`). A switcher reading `memberships` alone would show an operator
  admin nothing and no way to reach a queue they are entitled to work.
* **`D-051` — a refusal is shown in the server's own words.** The endpoints
  answer RFC 9457 problem documents whose `detail` is already a sentence
  written for the person reading it. The screens prefer it to anything they
  could compose, and fall back only when the answer is not a problem document
  at all.

### Fixed on the way

**A tracking code with a 0 or a 1 in its prefix could not be typed back in.**
`IssuePublicId::normalise()` folded Crockford's look-alikes — O to 0, I and L
to 1 — across the random ten characters but not the four-character prefix,
which it only lowercased. The prefix is hexadecimal, so O, I and L can never
belong to it and folding them there is unambiguous; not folding them meant a
404 for a code read out correctly over the phone. Roughly two prefixes in five
hold a 0 or a 1, which is why the staff endpoint's own test failed about half
the times it ran — the bug was in the public tracking endpoint too, since
Phase R, and is fixed for both.

### Not in this batch

* **Guidelines and onboarding** (`HW-E14-F03`), which are documents rather than
  code. That is all that remains of `HW-E14`.
* **The reporter on the review screen.** `09` §6 asks for a display name, a
  relationship to the ward and an email reveal; `12` §12.3 says identity is not
  shown to moderators by default, and `D-044` followed `12`. The screen shows
  no reporter because the API sends none. The two documents disagree and `09`
  should be corrected, or the decision revisited deliberately — not settled by
  whichever one a screen happened to be built from.
* **Photographs**, which no report can carry until `HW-E12-F01` chooses between
  R2 and MinIO. The review screen says so rather than showing an empty frame.
* **Keyboard shortcuts beyond A, R and N**, and the desktop table layout for
  the audit log: it is stacked rows at every width for now.

### Verified

* 510 API tests, 3299 assertions, up from 505. 92 web tests, up from 71.
* The new web tests are the pure ones: what each state and decision is called,
  which decisions need a reason code and which reasons need a note, how a
  duration reads, what a blocked panel says and in what order, and that a ward
  filter of `0` is sent rather than silently dropped. The components stay thin,
  as `staff-sign-in.tsx` is thin over `staff-auth.ts`.
* On the API side: that a row carries its headline and that six rows cost the
  same queries as three; that `/staff/me` names the municipalities a screen may
  address and invents no role for an operator admin; and that an archived or
  suspended municipality is not offered, because the middleware would answer
  503 for it.
* `pint` clean. `phpstan` clean. `next lint` clean. `next build` clean.
* The three suites that touch tracking codes were run three times in a row
  after the fix above, because a test that fails two runs in three is a bug and
  not a flake. 157 tests, green each time.

## 2026-12-14 — Phase U: a moderator can actually work the queue

### The staff moderation API (`HW-E14-F01-T03`)

Phase T built the queue and the rules and left them reachable only from a
test. Seven endpoints now serve them, and `HW-E14-F01` — the moderation core —
is complete:

| | |
|---|---|
| `GET …/moderation/items` | the queue, filtered by state, type, ward, age and assignment |
| `GET …/moderation/items/{item}` | the report, its whole decision history, and what *this* moderator may do |
| `POST …/moderation/items/{item}/decisions` | one decision, through the state machine |
| `PUT`/`DELETE …/moderation/items/{item}/assignment` | take an item, or put it back |
| `POST …/issues/{public_id}/status` | move a published report along its timeline |
| `GET …/audit` | the municipality's own trail |

### `ResolveStaffTenant`

All of them sit behind one new middleware, because the three things it does
are the three a controller must never be trusted to remember: find the
municipality, refuse a member of staff who has no live membership there, and
point the tenant connections at that database.

The municipality is named by its **tenant key**, not by a slug path. Staff
work on a municipality before it is published, so an address that depended on
publication would hide exactly the municipalities that still need the work.
An unpublished or still-provisioning municipality is reachable for the same
reason; one whose schema is behind this deployment is a 503, as on the public
path, because staff *write*.

A member of staff of one municipality asking about another's queue gets a
**404**, not a 403: "forbidden" would confirm that the other municipality has
a queue. A member in the wrong role gets a 403, because they already know the
place exists and the honest answer is "not with this role".

### One truth about who may do what

`ModerationAuthority` now holds the D-002 predicates, and **both** the state
machine and the API read it. The review screen asks "may this person approve
this" to decide which buttons to draw; the action asks the same question to
refuse. A screen that offered a decision the action then refused would teach
moderators that the rules are arbitrary, and one that hid a decision the
action would have allowed would quietly shrink who can work the queue. The
item detail returns an `authority` block and an `available_decisions` list,
and a decision's response returns the refreshed version of both — so the
moderator who has just proposed something sees the buttons change without a
second request.

### The report's own timeline

`lifecycle_status` is a different question from `moderation_state` and now has
its own action and endpoint: what happened to the problem, not whether the
public may see the report. One rule only — a report the public cannot see has
no public timeline to move, which matters most for a *rejected* one, where
marking it resolved would be a municipality claiming credit for fixing
something it had refused to publish.

**Any status may follow any other, including backwards.** A municipality does
not move through "reported → acknowledged → in progress → resolved" tidily,
and a graph that insisted would be worked around by picking whatever it
accepted. A problem that was called resolved and came back is the most
important thing a public timeline can show.

### Decided

* **`D-043` — reading the queue is open to every role; deciding is not.** A
  verifier noticing a backlog is how a team of volunteers copes, and the queue
  carries no citizen's identity for them to see. The authority to act is asked
  for separately, per endpoint.
* **`D-044` — a moderator is never told who reported something.** Not the
  account, not the relationship snapshot, not the fingerprint, and not an
  opaque token standing in for any of them (`12` §12.3: identity to
  moderators, not shown by default). The decision turns on the text, the
  category and the place; knowing the reporter can only change it in ways this
  project does not want. Abuse is answered by the rate limits, which need no
  moderator to see anything.
* **`D-045` — nobody is assigned work by somebody else.** A moderator takes an
  item or puts it back. A rota of two volunteers a day needs no dispatcher,
  and an assignment made *for* somebody sits untouched while they are away —
  which looks, from the queue, exactly like an item nobody has opened. Taking
  an item somebody holds is a 409 rather than a silent reassignment: two
  people opened the same report, and the second should be told while they can
  still pick another. An operator admin may *release* another's item, the one
  case where somebody else's assignment is touched, and the least invasive one
  because it only returns work to the pool.
* **`D-046` — the audit trail is readable by every role in the municipality.**
  A trail only its keeper can read is a filing cabinet, not accountability.
* **`D-047` — the trail is paged by a cursor, not an offset.** The table only
  grows and is appended to while somebody reads it; page two of an
  offset-paged list would repeat a row for every event written in between.

### Fixed on the way

**The isolation suite was classifying these endpoints as central.** It split
tenant-scoped from central on one middleware, `ResolveTenant`, and the new
staff middleware is a different class — so seven routes that read a
municipality's unpublished reports were counted as touching no tenant at all,
by the suite that exists to catch exactly that. It now counts either
middleware, keeps the staff routes in their own list, and that list names the
tests that prove their isolation, including a new one that gives an operator
admin authority in two municipalities at once and checks that neither one's
items, tracking codes or trail are reachable through the other's address.

### Not in this batch

* **The screens** (`HW-E14-F02`): the queue, the review panel and the audit
  log. This is the API they will call.
* **Guidelines and onboarding** (`HW-E14-F03`), which are documents rather than
  code.
* **Assigning work to another person**, deliberately — see `D-045`.
* **Corrections, flags and promise evidence**: their queues are named but
  nothing creates one yet (`HW-E15-F01-T01` onwards).

### Verified

* 505 tests, 3267 assertions, up from 466. Twenty-six are new, over HTTP on
  the admin host, because what needed proving is the whole path: the host, the
  session, the membership, the tenant switch and the rules.
* Among them: that every role may read a queue and only a moderator may decide
  one; that staff of another municipality get a 404; that the endpoints are
  not served on the public host; that decided work stays out of the queue
  until asked for; that a ward the municipality does not have matches nothing
  rather than everything; that the overdue count appears once the target
  passes; that no response anywhere carries the reporter's id or address; that
  an affiliated moderator is refused and then walked through the two-person
  path with the authority block changing under them; that a recused moderator
  is told so and offered nothing; that taking an item somebody holds is
  refused; that a resolved problem can be recorded as having come back; that a
  tracking code works typed with Crockford's look-alikes; and that one
  municipality's queue, items, codes and trail are unreachable through
  another's address even for somebody with authority in both.
* `pint` clean. `phpstan` clean.

## 2026-12-13 — Phase T: the moderation queue, and what two people have to agree on

### The queue (`HW-E14-F01-T01`)

`moderation_items` and `moderation_decisions`, both tenant-resident, and the
state machine that is now the only way a report's `moderation_state` changes.
Reports have arrived `pending` since Phase R with nothing able to approve one;
they go into a queue as they arrive, in the submission's own transaction.

The item is **the work** — which queue, which ward, who has it, when it is
due, whether it needs two pairs of eyes — and its `state` mirrors the
subject's. The subject's own column stays the truth, because that is what
every read path already asks: a ward page lists `issues` where
`moderation_state = 'approved'` and knows nothing about queues. Both are
written in one transaction, or neither is.

One item per subject, enforced by a unique index as well as by the action. A
retried submission that produced two items would be a report in two states at
once, one approved and one still pending.

### `moderation_decisions` is the state

Who proposed what, and whether it is still waiting for an answer, is not a
column on the item: it is the latest `request_second_approval` row and
whatever follows it. A denormalised "awaiting approval by X" would be a second
home for the same fact, and the one that drifts. The table is append-only at
the database level, and the item cannot be deleted to take its decisions with
it — `restrictOnDelete`, because the foreign key is the half the append-only
trigger cannot cover.

A proposal records **what it proposes**. Without that column the log would not
say what the second person was asked to confirm: "approve" and "reject for
spam" are both proposals, and a bare confirmation after one could mean either.
A proposed rejection carries its reason code at proposal time, not at
confirmation — the confirmer is being asked whether *this* refusal, for *this*
reason, is right.

### What needs a second pair of eyes

Two different reasons, deliberately separate:

* **The decider is affiliated.** This is D-002 rule 3, read directly off their
  declaration. They propose; somebody of a different affiliation or none
  confirms.
* **The item was marked restricted.** A flag a person sets on an item that is
  sensitive in itself, and it applies whoever decides it, declared or not.

The rule covers **rejection and archiving as much as approval** (`D-038`). An affiliated
moderator quietly burying a report about their own party's ward is the abuse
D-002 is most worried about, and a rule that guarded only publication would
leave exactly that open. `flag` and `needs_review` are deliberately outside
it: neither ends anything, so requiring confirmation for them would mean two
people to ask for a second pair of eyes.

Declining a proposal goes through the **same** cross-affiliation gate as
confirming it. A colleague of the proposer who could not have confirmed must
not be able to kill it either; the point of the second pair of eyes is that
they are somebody else's, whichever way they vote.

A declined proposal sends the item back for review. It is not a rejection of
the report — two people disagreed, and the report has still not been decided.

### Recusal, where no name is written

A report names nobody; reports are about problems, not people (`03` §2). So
`RecusalSubjects` finds the conflict through the ward instead: a report in
ward 4 counts as touching every person **currently** holding a seat there and
every party those seats were won for, because what happens to a report about
ward 4's drainage reflects on whoever is responsible for it.

The join (`D-039`) is wide on purpose, and the cost is real — a moderator recused from
one ward councillor cannot touch that ward's queue at all. That is the
intended direction. If it bites, the answer is a narrower recusal, not a
looser join: a loose join fails by letting somebody moderate their own party's
ward while the system reports that everything was checked.

Seats held **today**, not every seat ever held. A party that held the ward two
terms ago is history, and treating history as a conflict would eventually
recuse everybody from everything.

### Decided

* **`D-037` — `is_restricted` is set by a person, never guessed from the text.**
  Matching names was the obvious alternative and was rejected: a name in Nepal
  is written several ways across Devanagari and Latin, so a matcher loose
  enough to catch the variants flags half the queue and one tight enough to be
  quiet misses the case it exists for. Either way it would look like it was
  working. The rule D-002 actually states — affiliated decider, therefore
  confirmation — needs no name matching at all, and that is the one the state
  machine enforces.
* **`D-040` — `needs_review` is the way out of a deadlock.** While a proposal waits, a
  settling decision is refused, or the proposer could simply do the thing they
  were told to propose. But in a small municipality there may be nobody of a
  different affiliation available to confirm, and an item nobody can answer
  would otherwise sit in the queue forever. Putting it back for review
  withdraws the proposal by being newer than it, settles nothing and publishes
  nothing.
* **A proposal whose proposer no longer exists cannot be confirmed.**
  "Different affiliation from whom?" has no answer, and defaulting to yes
  would make deleting an account a way to launder a proposal.
* **`published_at` is set once.** A report approved, flagged and approved
  again must not appear to have been reported this afternoon.
* **`D-041` — central hears about settled items only.** Publishing "somebody proposed
  rejecting this" would put a half-made decision about a citizen's report into
  an index. The outbox event is `moderation.decided`, and draining it is what
  refreshes the ward page.
* **The audit event does not copy the moderator's note.** It records that
  there was one. The note is somebody's own words about a citizen's report, it
  already lives in an append-only table, and a second copy in another would
  outlive the deletion of the report it was about (NFR-PRV-03).
* **`D-042` — turnaround targets are config, not settings.** `issues` is 24 hours, the
  same promise the submission receipt makes (`09` §5.5) read from the other
  end. A target that could be moved from a screen would be moved when the
  queue is behind, which is exactly when the number should stay still and be
  missed visibly.

### Not in this batch

* **The staff moderation API** (`HW-E14-F01-T03`, since done in Phase U): the
  queue listing, item detail, the decision endpoints and assignment. No new
  routes here — this batch is the schema and the rules, reachable only through
  the action.
* **Photographs** (`HW-E12-F01-T01`), still blocked on the R2-vs-MinIO
  decision, so there is nothing to moderate about an image.
* **Corrections, content flags and promise evidence.** Their queues are named
  in the enum and in the column's `CHECK` because the table has to be able to
  hold them, but none exists yet, and `SubjectState` fails loudly rather than
  silently deciding nothing.
* **Screens.** `HW-E14-F02` draws the queue.

### Verified

* 466 tests, 3006 assertions, up from 433. Among the new ones: that a report
  is queued by its own submission, with its ward and a due date; that an
  undeclared account cannot moderate at all; that a moderator recused from the
  ward, or from a party holding a seat in it, is refused, while a recusal
  about a seat that ended is ignored; that an affiliated moderator can flag
  and ask for review but cannot approve, reject or archive alone; that a
  proposal leaves the report pending and publishes only on confirmation; that
  the proposer cannot confirm their own proposal and neither can a colleague of
  the same party, while a different party and an unaffiliated moderator can;
  that declining sends it back for review rather than rejecting it; that a
  restricted item needs two people even when nobody has declared anything;
  that a settled item refuses a new decision until it is reopened; that
  `published_at` does not move on re-approval; that central hears about the
  confirmation and not the proposal; and that the audit event records the
  decision without the note.
* The database keeps its own half: one item per subject, a ward that is a ward
  of this municipality, a proposal that says what it proposes, a reason code
  on every refusal including a proposed one, and no update, delete or truncate
  of a decision.
* `pint` clean. `phpstan` clean on the locked larastan configuration.

## 2026-12-13 — Phase S: who may moderate, and what they may not touch

### Affiliation declarations (`HW-E13-F01-T04`)

D-002 was written in September and has been waiting for somewhere to put the
data ever since. `affiliation_declarations` and `recusals` are central, because
an affiliation is a fact about a person rather than about a municipality and
the checks have to hold in every tenant at once (`12` §11.5).

A member of staff declares **their own** affiliation, or declares that they
have none. There is no path by which anyone records somebody else's, not even
an operator admin's: a declaration is a statement, and one typed on your
behalf is not one. What an operator admin does is read it and record having
read it — the single part of D-002 that no code can check, made visible so
that an unreviewed declaration stands out.

Re-declaring replaces the row and **clears the review**. Somebody who joins a
party after being cleared for the queue has changed the fact the clearance was
given for.

### The part that is easy to get backwards

Declaring an affiliation is **not** a bar. D-002 does not exclude affiliated
volunteers — most student organisations in Nepal are party-affiliated and the
project expects their help — it requires their approvals to be confirmed by
someone of a different affiliation or none. So the gate on the two restricted
roles, moderator and verifier, is that a declaration **exists**, either way.
What is barred is holding one of those roles while nobody knows the answer.

`StaffAffiliation::mayConfirm()` answers the other half, and it **fails
closed**: an unaffiliated confirmer always counts, an affiliated one counts
only when both declarations name a party and the parties differ. A
declaration naming an organisation but no party, or a missing declaration,
counts as possibly the same affiliation. Being wrong in the strict direction
costs somebody a third moderator; in the other direction it is two members of
one party approving each other's work.

### Recusals

Three scopes — party, person, admin unit — matched against a subject's
related ids all at once, because that is how the question is actually asked:
this report is in ward W, about person P, of party Y, so is this person kept
away from any of those? Relatives are why this is a list rather than something
derived from the declaration: an affiliation can be inferred, a cousin
standing for office cannot (D-002 rule 4).

**Anyone may recuse themselves; only an operator admin may lift one.** The
asymmetry is the point. The person who knows the ward chair is their
brother-in-law is the person concerned, and a rule that only works from above
waits for somebody else to notice — while lifting a restriction is the move
that reaches the content D-002 kept them away from.

### Private means private

* `details` and `reason` are encrypted at rest and `$hidden` on the models, so
  a response that returns one is a response built key by key on purpose. The
  API reports that a recusal **has** a reason, never the reason: a reason
  names a relative, who has no account here and never agreed to be recorded.
* The audit trail says a declaration was made and whether it claims an
  affiliation. It never says what was declared — `audit_events` is
  append-only and read by more people than the declaration is, so copying a
  party membership into it would undo the encryption (`05` §9.1).
* **The backup role is granted nothing on either table**, the one exception to
  "the backup role can read this database". A nightly dump that carries every
  volunteer's party membership to wherever dumps are kept is the leak this was
  encrypted against, and ciphertext would survive the trip.
* There is no endpoint on which one member of staff can read another's
  declaration. The `/me/...` routes can only reach the caller's own row, which
  is the access rule written into the URL rather than hidden in a condition.

### Also

* `StaffAuthorityException` renders itself as problem+json (`06` §16) instead
  of surfacing as a 500. It had no HTTP callers until now; the new endpoints
  each carry a type a staff screen can branch on, and the operator-admin gate
  in both new controllers goes through it rather than `abort(403)`.
* The staff-session test helpers (`withAdminHost`, `operatorAdmin`,
  `plainStaff`, `asStaff`) moved from the kill-switch suite into
  `tests/Pest.php`, now that a second suite needs them.

### Decided

* **D-036: a recusal is deleted, not revoked.** Memberships are revoked and
  kept, because "who could moderate here on 3 March" must have an answer. A
  recusal is the opposite shape: nothing reads one as it stood last month, the
  audit trail holds both the adding and the lifting with who and when, and a
  table of lifted restrictions that still match on a careless query is a worse
  failure than a deleted row.

### Not in this batch

* **The moderation queue itself** (`HW-E14-F01-T01`, since done in Phase T).
  This is the half D-002 needs in place first: the schema, the declarations,
  the recusal check and the cross-affiliation rule, with no queue yet calling
  them. Reports still arrive `pending` and nothing can approve one.
* **Screens.** All of this is API only; `HW-E13-F02` and `HW-E14-F02` draw it.

### Verified

* 433 tests, up from 399. Among the new ones: that a declared affiliation is
  unreadable in the column and unsearchable by SQL; that no response and no
  audit event carries what was declared or why somebody was recused; that one
  member of staff cannot read or write another's declaration or recusals; that
  re-declaring clears the review; that an operator admin cannot review their
  own; that the moderator and verifier roles are refused without a declaration
  and granted with one, affiliated or not, while viewer and data editor need
  none; that the same-party confirmer is refused and the different-party and
  unaffiliated ones accepted; and that a subject with no related ids matches
  no recusal — the empty-`WHERE` case, which would otherwise match every row
  and block all moderation.

## 2026-12-13 — Phase R: citizens can report an issue

### The submission endpoint (`HW-E11-F01-T02`)

`POST /api/v1/wards/{province}/{district}/{local_level}/{ward}/issues`, behind
`auth:sanctum` + `auth.host` and `ResolveTenant`. Phase I built the tables and
said "nothing writes to them yet"; this is what writes to them.

The municipality is **the one the URL names**, resolved the same way every
public ward page resolves it, and the report lands in that municipality's own
database. There is no `tenant_id` on the request and no way to aim a report at
a municipality other than the one being read — which is what the isolation
suite now asserts on the write path as well as the read path.

A report is refused before it is stored, in a fixed order: the kill switch,
then the account's state, then the address verification, then the limits.
Order matters because the reasons differ in kind — a paused municipality is
nobody's fault and says so (503, `Retry-After`), an unverified address is a
step the citizen can take (403), and a limit is a wait (429 with
`retry_after`). All of them are `application/problem+json`.

`SubmitIssue` writes the issue, its first status event (`null → open`), an
outbox event and an audit event **in one tenant transaction**, then spends the
rate limits — so a report that failed to commit does not cost the citizen one
of their five. The public id is generated with five attempts inside a
savepoint, because the only honest way to handle a 1-in-millions collision on
a unique index is to try again.

The reporter's **relationship to the ward is snapshotted** at submission —
resident, worker, student, visitor — rather than read from their saved wards
later. Someone who moves away does not retroactively become a visitor on a
report they made while living there, and a moderator judging standing needs
what was true when it was written.

### What a report costs, and who pays it (`HW-E11-F01-T02`)

Four limits, in two places, for a reason:

* **3 per ward per day**, counted in the municipality's own database. Exact,
  and it survives a cache flush.
* **5 per hour / 20 per day per person**, counted in the central cache. These
  cross municipalities — one person reporting a pothole where they live and a
  streetlight where they work is one person — and PostgreSQL cannot count
  across databases, so there is nowhere else to put them. The cost is written
  down in `IssueRateLimits`: a cache flush resets them, and the floor that
  remains is the per-ward count, which is in a database.
* **15 per hour / 40 per day per client fingerprint**, the backstop for many
  accounts behind one browser. Deliberately looser than the per-person limit:
  a fingerprint is address plus user agent, and in Nepal a whole office or
  campus sits behind one address. It is a ceiling on abuse, not a cap on a
  household.

The fingerprint (`NFR-PRV-02`) is a salted hash whose salt rotates every 30
days, counted from the epoch so that two requests in one window agree. Fixed
salt would make it a permanent pseudonym for a household; no salt would make
it a lookup table. It is hidden on the model and never public.

### Reading reports without reading reporters (`HW-E11-F01-T03`)

`GET .../issues` lists a ward's **approved** reports, and
`GET .../issues/{public_id}` is one report with its status timeline. Both are
public, both serve only `moderation_state = approved`, and both are built
from an explicit column allowlist rather than a model's attributes — a
`$hidden` list protects a reporter until somebody adds a column.

Coordinates are rounded **in SQL**, before the row leaves the database, by the
report's own `location_public_precision` (`FR-ISS-09`): `exact` as stored,
`approximate` to three decimals, `ward_only` to nothing at all. Three decimals
is about 100 m at Nepal's latitudes, and it is a grid rather than a jitter —
the same point always rounds to the same cell, so repeated reads cannot be
averaged back to the original the way a random offset can.

The tracking code is read as a person typed it: `IssuePublicId::normalise`
already mapped Crockford's confusable letters, so `O` for `0` and `l` for `1`
in the body find the report, and an unparseable code is a 404 rather than a
query.

### The kill switch (`HW-E11-F01-T04`)

A `settings` table in central mirroring the tenant one, a `SettingKey`
allowlist, and `PUT /api/v1/staff/settings/{key}` and
`PUT /api/v1/staff/tenants/{tenant_key}/settings/{key}` for an operator admin.
`issues.submissions_paused` is the first key: set on the platform it pauses
every municipality, set on a municipality it pauses that one.

Nothing caches it, deliberately. A kill switch read from a cache is a kill
switch with a TTL between the decision and the effect, and `12` §12.4 asks for
submissions blocked within a minute; a settings read per submission is the
cheapest query in the request.

Every change needs a `reason` and a `confirm`, and writes an audit event in
the database it applies to — which is the whole point of a switch that stops
the public from being heard.

### Also

* **RFC 9457 problem responses** (`06` §16) finally exist, as
  `Support\Http\Problem`. `AuthenticationException` on `/api/v1/*` is now a
  401 problem document rather than a redirect to a route that does not exist.
  Each document also carries a `message` member mirroring `detail`, because
  the web tier's `fortify.ts` reads `.message`.
* `DispatchTenantOutbox` recognises `issue.submitted` and completes it with
  nothing to do centrally until the citizen's "My reports" needs it
  (`HW-E30-F03-T01`). An unrecognised event type stays pending forever and
  warns on every drain.
* `PublishedWard::numbered()` replaces the ward lookup both issue controllers
  were about to duplicate.
* `StaffUserFactory::twoFactorConfirmed()` — a staff account that can actually
  reach the admin host in a test, secret and recovery codes included, since
  the database constraint rightly refuses a confirmation without a secret.

### Decided

* **D-035: the submission kill switch is an OR, not an override.** A
  municipality's setting can pause that municipality; the platform's setting
  pauses all of them. A municipality cannot un-pause itself while the platform
  is paused, which is the opposite of how the reporting scope and the other
  tenant-overridable settings work. A platform pause exists for an incident —
  a moderation queue nobody is watching, a legal instruction — and a switch
  that 753 municipalities can each individually defeat is not a switch.

### Not in this batch

* **Photographs.** `FR-ISS-01` allows 0–3 per report, and the storage decision
  (R2 versus MinIO) is still open, so `HW-E12-F01-T01` stays unbuilt and the
  endpoint accepts no attachments. Everything else about a report works
  without them.
* **Moderation.** Every report is stored `pending` and nothing can approve
  one, so the public endpoints answer empty until `HW-E14-F01` exists. The
  tests approve rows directly.
* **The report form.** This is the API only; `09` §5.5's four-step flow is
  still to build, and the receipt wording it promises ("usually within 24
  hours") is returned by the endpoint as `review_hours` rather than written
  into the web tier twice.

### Verified

* 399 tests, up from 359. Among the new ones: that a paused platform and a
  paused municipality each refuse with 503 while the other municipality keeps
  working; that the fourth report into one ward on one day is refused; that a
  report commits exactly one issue, one status event, one outbox event and one
  audit event; that a refused report commits none of the four and spends none
  of the citizen's allowance; that an approved report's `approximate` location
  arrives rounded and its `ward_only` location arrives absent; that no public
  response carries a reporter's id, name, address or fingerprint; and that a
  tracking code from one municipality is a 404 through the other one's
  address.
* The isolation suite's route guard now classifies all five new routes, and it
  has a new test for the write path: a report POSTed through one
  municipality's address exists in that municipality's database and in no
  other.
## 2026-12-13 — Phase S: photographs for a report

### Taking one in (`HW-E12-F01-T01`)

`POST /api/v1/uploads/{province}/{district}/{local_level}`. The municipality
is in the path, not the body, so `ResolveTenant` has opened the right database
before the handler runs and the object key sits under the right prefix by
construction. `docs/06` sketched a bare `/uploads`; a photograph belongs to
exactly one municipality from the moment it exists, and every other
tenant-scoped route in this API already says so in its URL.

What a file **is** comes from its bytes — magic bytes for JPEG, PNG, WebP and
the HEIC brands — never from its name or the `Content-Type` the browser
attached, both of which are written by whoever is uploading. A PHP script or
an SVG called `photo.jpg` is refused, and refused before anything is written,
so nothing is left behind for a later bug to find and serve.

Signed in, confirmed address, Turnstile, and twenty an hour: this is the only
endpoint on the platform that writes a file.

HEIC is recognised but refused here, because GD cannot decode one and this
image carries no Imagick. Refusing at the form, with the iPhone setting that
fixes it, beats accepting and failing in a worker ten minutes later. Browsers
normally convert it while downscaling (FR-MED-04).

### Making it safe to show (`HW-E12-F01-T02`)

`ProcessImage` decodes to pixels and writes new WebP files from those pixels,
at 480 and 1600 on the long edge. Stripping the metadata is not a step in that
— it is a consequence of it. EXIF, GPS and XMP live in the container around
the pixels and are simply not carried across, so there is no "remove the GPS
tag" call for a future format to slip past.

Then the original is deleted. It is the one copy that still holds where the
photograph was taken, which on a report about someone's own street is a home
address.

Proved with a fixture that really does carry coordinates (27°42′25″N,
85°18′55″E), rather than with an image we hope has some: the upload keeps
them, and after processing `exif_read_data` finds nothing and the bytes
contain no `Exif` marker at all.

### Private, and staying that way (FR-MED-03)

Everything lands on the private disk; nothing is copied to the public one,
because nothing can approve a report yet (`HW-E14`). Both disks default to
local storage, so a developer's machine and CI need no cloud account; the R2
buckets are `HW-E12-F01-T03`.

### Shrinking it before it leaves the phone (FR-MED-04)

`lib/downscale.ts`: the browser draws the photograph onto a canvas at no more
than 2,000px on the long edge and re-encodes it as a JPEG before the upload
starts.

Cost is the obvious reason — a phone camera's eight megabytes becomes a few
hundred kilobytes, which on a prepaid connection is somebody's data budget —
but the privacy one matters more. A canvas carries pixels and nothing else, so
the coordinates of somebody's own street never leave their phone at all. The
server still re-encodes, and must: a browser is not a thing to trust about
what it sends.

A browser that cannot decode the file (HEIC anywhere but Safari) hands the
original over untouched and lets the server answer in words the person can
act on, rather than guessing on its behalf.

Measured in Chromium against a 4000×3000 photograph carrying real GPS
coordinates: 2000×1500 out, 356 KB down to 26 KB, no EXIF marker left in the
bytes, and `IMG_4821.HEIC` renamed to `IMG_4821.jpg` so the name matches what
is actually being sent.

### Also

* `gd` added to the API image. It was not there, so the job would have fataled
  in production — found by reading the Dockerfile, not by running it. CI
  already installs it.
* The whole pipeline was exercised against a real tenant database and real
  files: queued on the `media` queue, processed to two WebP sizes, original
  deleted, re-running the job a no-op, a vanished file recorded as a failure
  with its reason, and a PHP script, an SVG and an empty file each refused
  without a row being written. The table's check constraints were tested
  statement by statement, including that an original cannot be put back on a
  row once it is `ready`.
* The tenant isolation suite gained `TENANT_WRITE_ROUTES`: routes that open a
  tenant but cannot be exercised by its fetch-and-compare loop. They are not
  exempt from being proven isolated, only from being proven there, and each
  must name the test that does.


## 2026-10-15 — Phase Q: saved wards, and a way into the account

### The wards a citizen saves (`HW-E30-F02-T01`)

`GET/POST /api/v1/me/wards`, `DELETE` one, and `PUT .../primary`. The rules
were already written — `SaveUserWard`, `RemoveUserWard` and the database
constraints behind them — so this is the HTTP edge and little else: it turns a
request into an action call, and an action's refusal into something a screen
can show, keeping the action's own words rather than restating a cap in two
places.

A ward is named by **slug path and number** (`koshi/sunsari/koshara` and `4`),
never by its uuid. The id means nothing to anyone and would have to be looked
up first; the path is what the picker already holds and what the URL already
says.

`/api/v1/me` now also answers `can_report` and `saved_wards`. The first is a
rule that will gain clauses — a kill switch, a reporting scope — and every one
of them would otherwise have to be re-implemented in the header.

### A way into the account (`HW-E30-F01-T04`)

Phase P shipped five account screens with nothing linking to them. The header
now carries the account corner: a placeholder rendered on the server, then one
call to `/api/v1/me` once the page is interactive. That is what keeps every
public page a single cached document served identically to everyone
(`12` §11.4) — verified: `/ne` still answers `s-maxage=300`, and its HTML
contains no account's name.

An unconfirmed address shows as a dot beside the name, labelled for anyone not
seeing colour, with the way to fix it inside the menu.

### My wards (`HW-E30-F02-T02`)

Municipality, ward number, and what the ward is to you. The last is the part a
citizen is least likely to expect, so each option says whether it can be a main
ward rather than leaving four bare words to be guessed at. A workplace is
somewhere you have standing to report on; it is not where you are from.

The screen states what is kept — the ward and nothing finer, never a street or
a house — because a form asking where someone lives owes them that.

### Also

* The header keeps to one line on a phone: the site name was wrapping once a
  fourth control joined the row, so the account button is an icon below `sm`
  and the name appears from there up.


## 2026-10-14 — Phase P: citizens can create an account

### Sign-up, and the question it refuses to answer (`HW-E30-F01-T02`)

Registration was deliberately off until it could be done without leaking who
has an account (`config/fortify.php` said so). It is on now, as
`RegisterController` rather than Fortify's own route, because Fortify's
answers that question twice over: a 422 saying the address is taken, and a
session cookie on the way back when it is not.

So sign-up now returns the same 201 and the same words whatever the address
is. What differs is which mail goes out: a verification link to a new address,
and to one that already has an account, a note saying someone tried — which
only the person reading that mailbox ever sees. Nobody is signed in by
registering, because a cookie on the response would give the game away as
plainly as a 422 would.

`POST /forgot-password` now answers the same way for the same reason. It used
to say "We can't find a user with that email address."

### Email verification without a session

Laravel's verify route demands a signed-in session. That does not fit a
sign-up that signs nobody in, and it does not fit how people read mail: the
form is filled on a laptop and the link is opened on a phone. Verification is
ours now, and it works from the link alone, which proves what verification is
actually asking about — that the person holds the mailbox.

The link is signed **relatively**, over its path and not its host. The browser
asks the web tier, which proxies the request on to the API under a container
name, so a signature covering the host is made for one URL and checked against
another. That was found by trying it rather than by reading it.

### Mailed links arrive somewhere that exists

Both mails now point at the web tier (`FRONTEND_URL`, which until now no PHP
read) and are written in the language the account chose. The reset mail in
particular was broken, not merely misaddressed: it built its link from
`route('password.reset')`, a route this application does not register, so
`POST /forgot-password` threw instead of sending.

### Turnstile (`config/turnstile.php`)

In front of sign-up only, and off when no secret is configured, so a
developer's machine and CI still exercise the form. An unreachable Cloudflare
lets the sign-up through with a warning: an outage there should not close
registration for the country, and there are rate limits and email verification
behind it either way.

### The screens (`HW-E30-F01-T03`)

`/{locale}/account/{register,sign-in,verify,forgot-password,reset-password}`,
in both languages, never cached and never indexed. Sign-up asks for a name, an
address, a password with a show/hide toggle, and a language. The copy follows
the API's discipline: "if that address has an account, a link is on its way",
never "sent".

The same-origin plumbing that the staff dashboard already had — the XSRF
cookie, the JSON call, Laravel's error shapes — moved to `lib/fortify.ts` and
is now shared rather than written twice.

### Also

* A latent flake fixed: a staff audit assertion compared three events that
  share a timestamp without ordering them, so Postgres was free to fail the
  run at random.


## 2026-10-07 — Phase O: staff sign-in screens, and the landing page's cards

### Staff sign-in screens (`HW-E13-F02-T02`)

On the admin host, `/` (the `/staff` tree) is now one client component that
walks the states Fortify defines, all same-origin:

* **Sign in** → `POST /login`. With two-factor on, **challenge** →
  `POST /two-factor-challenge`; a code or a recovery code in the same field.
* **First sign-in** (Laravel answers 403 `two_factor_required`): confirm the
  password, then a QR code (an `<img>` from a `data:` URL, never injected
  markup, under the strict CSP) with the key printed for manual entry, then
  the first code, then the eight **recovery codes — Continue stays disabled
  until "I have saved these codes" is ticked** (acceptance criterion).
* **Lockout** shows when the next try is possible: "Try again in 15 minutes,
  at 21:20." (acceptance criterion); the per-address throttle says how long
  to wait.
* **Signed in**: name, operator-admin badge, the municipalities and roles
  from `/api/v1/staff/me`, and sign out.

The parsing and wording (`lib/staff-auth.ts`: XSRF cookie, Fortify's
answers, the lockout sentence) are plain functions with tests. The staff
layout now takes the same theme and fonts as the public site (`lib/fonts.ts`
shared by both), so the screens are recognisably the same service.

Driven end to end in Chromium on the admin host against the real API: sign
in → forced enrolment with a code computed from the shown key → recovery
codes (Continue disabled until ticked) → signed in with the right
municipality and role → sign out → sign in with a recovery code → five wrong
passwords → the lockout sentence with its time.

### The landing page's municipality list

The cards had lost their surface: stray vertical rules above and below each
name and no box around it. `Card asChild` renders the card as the link
itself, and an `<a>` is inline — with block content inside, its border and
background wrapped each line box separately. `Card` is now `block` (a no-op
for a `<div>`), which also fixes the search results without their local
workaround. The picker rows get their own padding (CardContent's `pt-0`
assumes a header above it), sit in two columns from tablet width, and the
footer stays at the bottom of short pages.

### Fonts are vendored, not fetched at build time

`next build` was failing intermittently in CI inside `next/font/google`'s
loader (`Cannot read properties of null (reading '1')`), twice in an hour on
unrelated changes: the build downloads the font files from Google, and that
request is outside our control. Anek Devanagari and Noto Sans Devanagari are now
committed under `apps/web/src/fonts/` (Fontsource's variable-weight subsets, SIL
OFL 1.1, licences alongside) and loaded with `next/font/local`, one face per
Devanagari/Latin subset with its `unicode-range`. Same files, same output, and
the build makes no network request for them.

## 2026-10-07 — Phase N: Fortify and Sanctum, for both kinds of account

At the owner's direction, sign-in moves onto **Laravel Fortify** with
**Sanctum's cookie-based SPA sessions**, replacing Phase M's hand-written
staff handlers. The rules Phase M enforced all still hold; what changed is
who implements them. This also settles the spike `12` §11.2 assigned to
`HW-E30-F01-T01`: one set of Fortify routes serves both hosts.

### How one Fortify serves two hosts

* **`ConfigureAuthForHost`** (global, after TrustProxies) sets, per request:
  session cookie (`hw_staff_session` / `hw_session`), `fortify.guard`
  (`staff` / `web`), `fortify.passwords` (`staff_users` / `users`) and
  `sanctum.guard`. Fortify resolves its guard from config per request, so its
  controllers follow.
* **`auth.host`** (`AuthenticateForHost`) is Fortify's `auth_middleware`.
  Fortify writes `auth:<guard>` into its routes when they load, which would pin
  one guard; this ignores the parameter and uses the host's. For staff it also
  enforces what Phase M did: inactive or locked → signed out; past 30 idle
  minutes or 12 hours → signed out; no confirmed two-factor → **403
  `two_factor_required`** on everything except the enrolment endpoints.
* **Sanctum** `statefulApi()`: `/api/v1/*` requests from the two first-party
  origins get a session and CSRF; the web tier's server-side reads carry no
  Origin and stay stateless, so public pages remain cacheable.
* **`EnsureAdminHost`** is now global and path-based: `/api/v1/staff/*` off the
  admin host is a 404 before session, CSRF or auth can answer 419 or 401.

### The endpoints (all same-origin through the web tier's rewrites)

* `POST /login` → `{two_factor: true}` when a challenge follows, else signed
  in; `POST /two-factor-challenge` with `code` or `recovery_code`;
  `POST /logout`.
* Enrolment (staff are forced into it): `POST /user/confirm-password`, then
  `POST /user/two-factor-authentication`, `GET /user/two-factor-qr-code`,
  `POST /user/confirmed-two-factor-authentication`,
  `GET /user/two-factor-recovery-codes`.
* `POST /forgot-password`, `POST /reset-password` (staff use their own token
  table, `staff_password_reset_tokens`); `PUT /user/password`,
  `PUT /user/profile-information`.
* `GET /api/v1/me` (citizen) and `GET /api/v1/staff/me` (staff), both
  `auth:sanctum` + `auth.host`, both `Cache-Control: private, no-store`.
* Registration stays off until citizen sign-up exists with Turnstile and an
  enumeration-safe response (`HW-E30-F01-T02`).

### Kept from Phase M

* Five failures lock a staff account for fifteen minutes (423 with
  `locked_until`), now inside `Fortify::authenticateUsing`; an unknown address
  gets Fortify's standard answer, the same as a wrong password. Fortify's own
  `login` limiter (10 a minute per address and email) and `two-factor`
  limiter (5 a minute per pending sign-in) sit on top.
* Codes are single-use (Fortify caches used codes). Recovery codes: Fortify's
  eight, encrypted.
* `hw:staff:create` for the first operator admin.

### Decided

* **D-034: sign-in is Fortify; sessions are Sanctum's cookie-based SPA mode.**
  Supersedes `D-033`. Owner's decision. One implementation for citizens and
  staff, switched by host, instead of a staff-only one now and Fortify for
  citizens later.

### Verified

* 333 tests, including both session limits, the enrolment gate, replayed
  codes, recovery codes, the lockout and its expiry, and that a staff account
  cannot sign in on the public host nor a citizen on the admin host.
* End to end through `next start` and the rewrites, on both hosts: CSRF cookie
  → login without the token 419, with it 200 → staff `/me` 403 until
  two-factor is confirmed → 200 → logout → 401; citizen login → `/api/v1/me`
  200; `/api/v1/staff/me` 404 on the public host; public pages still `HIT`
  without a cookie.

## 2026-10-06 — Phase M: staff can sign in, and only with two-factor

`HW-E13-F01-T02` and `HW-E13-F01-T03`. The staff API's front door, built on
the accounts and memberships of Phase J and the admin host of Phase K.

### Same-origin sessions (`T02`)

* **Sanctum** is installed for `/sanctum/csrf-cookie`; the browser reaches it,
  and `/api/v1/staff/*`, through the web tier's rewrites, so there is no CORS
  configuration anywhere. `SESSION_DOMAIN` stays null (host-only cookies) and
  `SANCTUM_STATEFUL_DOMAINS` lists both hosts.
* **`ConfigureSessionForHost`** (global, after TrustProxies) names the session
  cookie by host: `hw_staff_session` on the admin host, `hw_session`
  elsewhere. A citizen cookie can never be presented as a staff one.
* **The admin host** is the host part of `ADMIN_URL`, which every stack
  already sets. Staff routes are a 404 anywhere else — checked before the
  session and CSRF middleware, so even a token-less POST gets the 404 rather
  than a 419 that would admit the route exists. Unset, staff access is off.

### Sign-in (`T03`)

* `POST /api/v1/staff/login` → `{ next: "enrol" | "challenge" }`. The password
  alone signs nobody in: the session holds a pending sign-in for ten minutes.
* First sign-in **enrols** (`two-factor/enrol`: a fresh secret, QR as SVG and
  `otpauth://` URL) and **confirms** with a code, which signs in and returns
  eight recovery codes, shown once and stored hashed in the encrypted column.
  Later sign-ins answer a **challenge** with a code or a recovery code.
* Codes are accepted once — a replay inside the same 30-second window fails —
  and recovery codes once each.
* **Lockout**: five failures on one address (wrong password or wrong second
  step) lock the account for fifteen minutes, audited; the 423 response
  carries `locked_until` for the sign-in screen. An unknown address gets the
  same answer as a wrong password. Per-address throttle: 20 a minute.
* **`AuthenticateStaff`** guards every other staff route: signed in, active,
  not locked, two-factor confirmed, and inside **30 idle minutes** and
  **12 hours** from sign-in — otherwise 401 and the session ends.
* `GET /api/v1/staff/me`: name, operator-admin flag, live memberships;
  `Cache-Control: private, no-store`.
* **`hw:staff:create {email} [--operator-admin]`** makes the first operator
  admin. The password is prompted for, never an argument.

### Decided

* **D-033: staff sign-in uses its own six handlers, not Fortify.**
  *Superseded by D-034 (Phase N).* `12` §11.2
  names this as the fallback if Fortify cannot serve two guards cleanly. The
  staff flow differs from the citizen one in every rule that matters
  (mandatory TOTP, forced enrolment, lockout, timeouts, no registration), so
  the shared code would have been Fortify's controllers and nothing else.
  TOTP is pragmarx/google2fa (Fortify's own dependency) and the QR is
  bacon/bacon-qr-code. Citizen sign-in (`HW-E30-F01`) can still use Fortify.

### Verified

* 21 staff tests, including both session limits with time travel, replayed
  codes, the lockout and its expiry, and enumeration-safe answers.
* End to end through `next start` and the rewrite: CSRF cookie → a sign-in
  without the token is 419, with it continues → `/me` is 401 before
  two-factor → enrol and confirm → `/me` 200 → logout → 401. On the public
  host, staff routes are 404 and the cookie is `hw_session`.

## 2026-10-06 — Phase L: public pages are cached again

Found while building Phase K: every public page was served with
`Cache-Control: private, no-store` and rendered on every request. The
`revalidate` each page exports never took effect, so no shared cache — this
server's own full-route cache, or Cloudflare — kept a copy. The API was
spared only because Next's fetch cache still held the data.

### Two causes, both needed fixing

* **No `generateStaticParams` under `[locale]`.** Without it, Next treats every
  page beneath a dynamic segment as dynamic. The layout and each nested
  dynamic page (municipality, ward, person, source) now export one that
  returns an **empty** list: pages render on their first request and are
  cached from then on. Empty rather than the two locales, so nothing is
  rendered at image build time — the API does not run then, and a build-time
  render would also freeze environment values into the image (`D-015`).
* **`not-found.tsx` read `headers()`.** Next renders that boundary as part of
  every page in the segment, so its header read made all of them dynamic
  ("Page changed from static to dynamic at runtime … reason: headers"). The
  404 page stays a server component and renders `NotFoundBody`, a client
  component that reads the locale from the URL with `usePathname()`. The
  `x-hw-locale` request header and `i18n/locale-header.ts` had no other
  reader and are gone.

### Verified against `next start`

* Ward, municipality, home and about pages: `MISS` then `HIT`, with
  `Cache-Control: s-maxage=<revalidate>, stale-while-revalidate`.
* A signed `/api/revalidate` for the municipality's tag turns the cached ward
  page back into a `MISS`, then `HIT` with fresh content.
* Search stays uncached by design; unknown addresses and missing wards still
  404, with the heading in the right language in a browser.
* No API call during the build.

### Found, not fixed here

* The 404 response's HTML is React's empty error shell, filled in by
  JavaScript — on `main` as well. A crawler or a phone without JavaScript sees
  a blank page with the right status code.

## 2026-10-06 — Phase K: the admin host

`HW-E13-F02-T01`. One Next.js server now answers two hosts, and the staff one
is locked down before anything sensitive lives on it.

* **Routing** (`lib/host-routing.ts`, used by the middleware): on
  `HW_ADMIN_HOST`, every page path is rewritten into the `/staff` tree, so a
  public page cannot be reached there and staff URLs need no prefix. On the
  public host, anything under `/staff` is the ordinary 404. Laravel's auth
  endpoints (`/login`, `/two-factor-challenge`, `/user/*`…) pass through on
  both hosts. The host is read per request, so the image stays
  environment-agnostic (`D-015`); with no admin host configured, every host is
  public.
* **Headers on every admin-host response**: a Content-Security-Policy with a
  fresh nonce per request (`script-src 'self' 'nonce-…' 'strict-dynamic'`,
  `frame-ancestors 'none'`, `base-uri 'none'`, `object-src 'none'`), which
  Next.js stamps on its own scripts; `X-Robots-Tag: noindex, nofollow`;
  `Cache-Control: no-store`. `robots.txt` on the admin host is `Disallow: /`.
* **`/staff`**: its own root layout, rendered per request, with a placeholder
  page until staff sign-in exists (`HW-E13-F02-T02`).
* `apps/web/.env.example` now names `HW_SITE_URL` and `HW_ADMIN_HOST`; the
  `NEXT_PUBLIC_` versions were removed by `D-015` and had lingered here.

Verified against `next start` with the host set at runtime: the staff page on
the admin host with all three headers and the nonce on all eleven scripts; a
public ward path on the admin host and `/staff` on the public host both 404;
the public site unchanged.

### Found, not fixed here

* Public pages are served with `Cache-Control: private, no-store` on `main`
  too, so the 60-second ISR window never reaches a shared cache. Fixed in
  Phase L.

## 2026-10-06 — Phase J: who on staff may act where

`HW-E13-F01-T01`. Staff accounts and their authority, before any staff login
exists (`HW-E13-F01-T03`) — so that every staff endpoint built from here on is
written against the real permission model, not a placeholder.

### What exists now

* **`staff_users`**, central, separate from citizen `users` and on its own
  `staff` guard (`12` §11.1). Email is citext; two-factor columns are present,
  encrypted, and constrained (confirmed implies a secret), but enrolment comes
  with login. Secrets never serialise.
* **`staff_memberships`**: one role — `moderator`, `verifier`, `data_editor`
  or `viewer` — for one person in one municipality. A partial unique index
  allows one live membership per person per tenant. Memberships are revoked,
  never edited or deleted: a trigger refuses anything else, so "who could
  moderate here in March" always has an answer.
* **`StaffTenantPolicy`** on `Tenant`: `view` (any role), `moderate`, `verify`,
  `editData` (that role only), `manage` (operator admin only). No membership is
  a **404** — a moderator in one municipality does not learn another's queue
  exists; the wrong role is a **403**. An inactive account has no authority
  anywhere, whatever its memberships say.
* **`GrantTenantRole` / `RevokeTenantRole`**: operator admin only. A change of
  role is a revocation plus a grant in one transaction, both in the central
  audit trail with the admin as actor; granting the same role twice is a no-op.

### Decided

* **D-032: `operator_admin` is a column, not a spatie role.** `12` §11.5 names
  spatie/laravel-permission for global roles. There is exactly one global role,
  and tenant roles are deliberately not spatie roles, so the package would
  carry five tables for one flag. `staff_users.global_role` is checked against
  the known values; adopting spatie later is a data migration if global
  permissions multiply.

### Not in this batch

* Staff login, mandatory TOTP, lockout and session timeouts (`HW-E13-F01-T03`);
  affiliation declarations and recusals (`HW-E13-F01-T04`); a way to create
  the first operator admin, which belongs with login.

## 2026-10-05 — Phase I: where citizen reports will live

`HW-E11-F01-T01`, the first v0.2 task. Schema only: nothing accepts a report
yet (`HW-E11-F01-T02`), and no citizen can sign in to send one.

### What exists now

* **`issue_categories`**, central, with the fourteen keys from `05` §6.1 and
  Nepali and English labels (`IssueCategorySeeder`, run by `db:seed`). Each
  tenant gets a read-only replica through `SyncTenantReferenceData`, so
  `issues.category_key` is a real foreign key. A category is retired, never
  deleted.
* **`issues`**, per tenant, as `05` §6.2. `moderation_state` and
  `lifecycle_status` are separate columns with separate checks: whether the
  public may see a report and what happened to the problem are different
  questions, and a rejected report about a fixed drain is a legitimate state.
  The ward must be a ward (trigger), an approved report must have a
  `published_at`, and the length limits are database checks. The reporter is
  an account id with no foreign key, a relationship snapshot that is never
  public, and nothing else; the model hides both from `toArray()` and does not
  map the location at all.
* **`issue_status_events`**, the public timeline, append-only for every role
  including the owner, as `audit_events` is.
* **Public ids** look like `5f3a-7K2MQ9XW4R`: the first four characters of the
  tenant key, then ten Crockford base32 characters. The prefix routes a code
  to its municipality without a global lookup (`12` §6); the alphabet has no
  I, L, O or U, and a code typed in lowercase or with look-alikes is read back
  correctly.

### Decided

* **D-030: demonstration data is the test data until the owner says otherwise.**
  No pilot municipality and no real people are loaded or planned around for
  now; features are built and shown on the four municipalities `hw:demo:seed`
  creates. Choosing a pilot (`D-006`) stays open and no longer blocks work.
* **D-031: the first four characters of a tenant key are unique.** Issue
  public ids carry them, so two tenants sharing them would make a code
  ambiguous. `tenants_key_prefix_unique` enforces it, and key generation
  retries on a prefix clash — at most 753 tenants in 65,536 prefixes.

### Not in this batch

* `issue_media` waits for the media table (`HW-E12`); `issue_confirmations`
  (v0.4) and `content_flags` (v0.3) wait for their versions.

## 2026-10-04 — Phase H: a share button

`HW-E09-F01-T04` (FR-SHR-04). Ward, person and municipality pages carry a
Share button at the top, as `09` §5.2 draws it.

* **The phone's share sheet first** (Web Share API), with the page's localized
  title, because that is where Viber and WhatsApp are. Where there is none, the
  link is copied and "Link copied" is said in a live region (the backlog's
  acceptance criterion), so a screen reader hears what a sighted reader sees.
* **Closing the sheet is a cancel**, not a reason to copy behind the reader's
  back. Any other refusal — an in-app browser that offers `share()` and then
  rejects it — falls through to copying.
* **When neither works**, the link is shown in a selected field to copy by
  hand, rather than the button silently doing nothing.
* **The canonical link is shared**, not `location.href`: a query string or
  fragment the reader arrived with is not passed on.

The decision logic is a plain module (`lib/share.ts`) with a test per branch;
the three paths — copy, native share then cancel, and neither available in
Nepali — were also driven in Chromium against a production build.

## 2026-10-04 — Phase G: pages refresh when the data changes

`HW-E08-F01-T04`. Until now a cached page was refreshed only by its own timer
(60 s for a ward, an hour for the sitemap). Laravel now tells the web tier which
pages are stale the moment a change commits.

### How it works

* **Tags on every fetch.** Each API fetch in the web tier carries `public`,
  plus `index` (cross-municipality lists) or `place:{province/district/local}`
  (everything at one municipality's address). The names live in one module on
  each side — `lib/cache-tags.ts` and `Publishing\Support\CacheTags` — and the
  web route refuses any tag outside that grammar.
* **`POST /api/revalidate`** (web) takes `{"tags": [...]}` signed with
  HMAC-SHA256 over `{timestamp}.{body}`, the timestamp within ±5 minutes, and
  calls `revalidateTag` for each. It answers 401 for any signature failure
  without saying which, and 503 when the deployment's secret is missing or is
  still the placeholder from `.env.example` — a public placeholder is no
  secret.
* **`DispatchRevalidation`** (api) signs when it runs, not when queued, so a
  retry after backoff is still inside the window; five tries, then the page
  refreshes on its own timer anyway. With no `REVALIDATE_URL` it does nothing,
  which is how local development and the test suite run.
* **What triggers it.** A committed tenant import: that municipality and the
  lists. A committed central import: every page, since people and parties
  appear in any municipality and there is no cheap way to know which. An outbox
  drain that applied events: that municipality — this is how
  `RecordOfficeHolding` and `EndOfficeHolding` reach the web tier. Container
  boot (when migrations run on boot) queues a whole-site refresh, the
  post-deploy step `06` §17 describes; `hw:revalidate` does the same by hand.
  Repeats are harmless by design.

### Verified

* The PHP and TypeScript suites pin the same HMAC known-answer vector, so the
  two sides cannot drift on what is signed.
* End to end against a production build of the web app: unsigned, mis-signed,
  stale and wrong-secret requests get 401; Laravel's signed request is
  accepted; and a ward page that kept showing a renamed person's old name after
  the database changed showed the new one on the next render after one signal.

### Not in this batch

* Cloudflare purge. `06` §8 puts Cloudflare in front of the web tier; once its
  cache rules exist, the same tags need a purge call alongside this one.

## 2026-10-04 — Phase F: the tenant outbox and the central index of person pages

`HW-E29-F03-T02`, and the person half of `HW-E03-F02-T02`. Also the last API CI
failure.

### Fixed first

* **The API workflow passed every test and still failed.** Pest exited 255 after
  printing "280 passed": the importer tests' `sheet()` helper cleaned up its
  temporary directory in a shutdown function through the `File` facade, and
  shutdown functions run after the application is torn down. Plain PHP now.
  CI is green on #264.

### Decided

* **D-029: a page in the central index is keyed by tenant as well as entity.**
  `05` §9 keys `public_entities` on `(entity_type, entity_id)`. A person page
  lives at the address of a municipality the person sits in (`D-020`), so one
  person sitting in two municipalities has two pages; the key is
  `(entity_type, entity_id, tenant_id)`, with `NULLS NOT DISTINCT` so central
  rows (no tenant) stay unique.
* **The outbox lives in Tenancy; the index in Publishing.** Offices records
  outbox events and Publishing reads Offices to build the index — with both in
  one module, or the recorder in Publishing, the two depend on each other. An
  architecture test now keeps the direction one way.
* **Places stay out of the index for now.** Published paths already lists
  municipalities and wards from central data without opening any tenant, which
  is the acceptance criterion. Only person pages, whose existence depends on
  tenant data, needed the outbox.

### Code — api

* Tenant `outbox_events`, central `public_entities` and `processed_outbox_events`.
* Every write path for holdings — the importer, `RecordOfficeHolding`,
  `EndOfficeHolding` — writes an `office_holding.changed` event in the same
  transaction as the holding. Those two actions now own their transactions,
  as `06` §3 says actions should.
* `DispatchTenantOutbox` drains one tenant: applying an event and recording it
  in `processed_outbox_events` share one central transaction, and only then is
  the tenant row stamped. A crash in between leaves an event that is skipped,
  not applied twice. Unique per tenant, so concurrent drains cannot overlap.
  An unknown event type stays pending for newer code rather than being marked
  done.
* `IndexPersonPage` decides whether a page exists with
  `CurrentSeatsQuery::forPerson()` — the person page's own query — so the
  sitemap and the page cannot disagree. A page that stops existing is
  unpublished, not deleted, and `lastmod` moves only when something visible
  changes.
* `hw:outbox:dispatch` (every minute) and `hw:index:rebuild` (hourly, and after
  a restore). The rebuild catches what no outbox announces: a person published
  centrally, a ward published after onboarding.
* `/api/v1/published-paths` gains `people` per municipality, from one query
  over the index. The controller moved from Geography to Publishing.

### Code — web

* The sitemap lists person pages, below ward pages in priority: a reader
  looking for a representative is better served by the ward, which shows
  every seat.

### Still open

* The revalidation job (`HW-E08-F01-T04`) can now hang off the same outbox.
* `user_issue_index` will be the outbox's second consumer, with issues.

## 2026-10-04 — Phase E: tenant isolation, and the API workflow green

`HW-E29-F03-T03` (NFR-SEC-07): the automated suite the SRS makes a merge
condition, and the two fixes it produced. Before it, CI on the API had been
red on `main` for every recent run.

### Decided

* **D-028: central evidence is scoped to the municipality in its address.**
  The evidence endpoint checked tenant subjects (holdings, vacancies, ward
  offices) against the municipality named in the URL, but central ones only for
  being published. Any ward in the country could be read under any
  municipality's URL, and so could any published person. The data is public,
  but a page whose address says one municipality and whose content is
  another's is exactly the cross-tenant confusion the boundary exists to
  prevent. A place must now be in that municipality's own subtree, and a
  person must hold or have held a seat there — the rule the person page already
  applied (`D-020`). A party stays national: one party stands everywhere, and
  its evidence is the same under any address. The suite states that last case
  explicitly, so changing it is a decision rather than a regression.
* **A tenant whose schema is behind the code is in maintenance.**
  `hw:tenant:migrate` stops at the first failure, so after a failed deploy step
  every municipality after that one stayed "active" on the old schema and was
  served by code expecting columns it did not have. `ResolveTenant` now answers
  503 for that municipality alone (`HW-E29-F03-T01`, its remaining acceptance
  criterion).

### Code — api

* `tests/Feature/Tenancy/TenantIsolationTest.php`. Two municipalities, each
  loaded through `hw:import` with its own people, party, seat, vacancy, ward
  office and local document, all verified; every assertion runs in both
  directions.
  * **Every endpoint is classified.** The suite reads the router and fails when
    an `api.v1` route is neither on the tenant list nor on the central list.
    Isolation tested only for the endpoints that existed when the test was
    written stops being a property of the system the first time someone adds
    a route.
  * Each tenant endpoint answers about its own municipality and carries none of
    the other's ids, names, addresses or paths; every id of the other one 404s
    through this one's address.
  * Central endpoints open no tenant at all, the tenant ends after every
    request, queued jobs run in the municipality that dispatched them even when
    the worker was last inside the other, and an import touches only the
    tenant it named.
  * Responses are compared after re-encoding without escapes. Laravel writes
    `/` as `\/`, so a slug path can never match the raw body — a leak of the
    other municipality's path would have passed unseen.
  * Checked against the bug it was written for: with the D-028 fix reverted,
    the suite fails.

### CI

* **The API workflow passes**: Pint, PHPStan (0 errors, nothing baselined,
  `ignoreErrors` still empty), Pest (280), `composer audit`.
  * Pint: the Laravel preset applied to 30 files that predated it.
  * PHPStan, tests: a stub states what `tests/Pest.php` already does — Feature
    and Unit closures run on `Tests\TestCase` — and Pest's bundled extension is
    loaded. Call sites fixed where analysis was right: `TestResponse::collect()`
    instead of `collect($response->json())`, `arch()` in closure form, chained
    `->not` expectations split, and a typed `testCase()` helper.
  * PHPStan, app: Builder generics on 14 scopes; search results typed as one
    shape, built by one method both mappers share; nullable timestamps
    annotated as nullable; `verifiedSourceLinks()` returns the relation instead
    of relying on `__call`; dead null-safe calls removed.
* The importer's sheet helpers moved into `tests/Pest.php`, shared by both
  suites.

### Still open

* The staff endpoints NFR-SEC-07 also covers do not exist yet. When they do,
  the classification test fails until they are added to it.
* `ci-api.yml` still has no `docker build` smoke check.

## 2026-10-03 — Phase D: the importer (`hw:import`)

`HW-E06-F02-T01`, the bridge from demonstration data to real data. Until now
the only way a representative reached a ward page was `hw:demo:seed`. A pilot
sheet can now be exported to CSV, dry-run, reviewed by a second person, and
loaded — with every change in an audit trail.

### Fixed first

* **`CurrentSeatsQuery::forPerson()` was declared twice**, from both sides of
  the staging merge in `6216721`. PHP refuses that at compile time, so on
  `main` every ward, municipality and person page — and the whole test suite —
  died with a fatal error before running. Committed separately.

### Decided

* **D-025: sheet refs become ids through UUIDv5, and are global.**
  `person_ref`, `party_ref` and `source_ref` have no column of their own; the
  same ref always maps to the same id, which is what makes a re-run an update
  rather than a second copy of everyone. The cost is that `p12` in two
  municipalities' sheets is one person. The report warns whenever a re-import
  renames a person or party, which is what a reused ref looks like, and the
  template guide tells sheet authors to use refs that cannot collide. Holdings,
  vacancies and ward offices have real natural keys (`05` §13) and are found by
  them, so rows entered any other way are updated, not duplicated.
* **D-026: until staff accounts exist, a verifier's name stands in for their
  id.** `source_links.verified_by` must hold a uuid when a link is verified,
  and the people checking the pilot sheet have no `staff_users` row yet
  (`HW-E13`). The importer derives a stable uuid from the normalised name and
  records the names themselves in the `import.completed` audit event, which is
  how the id is traced back to a person. The two names must differ (`D-002`).
  Names are not written to `evidence_note`, which is public.
* **D-027: an import publishes people and parties, never places.** A person or
  party becomes public once a verified record-level source backs it
  (FR-SRC-02) — the rule the schema already stated, now applied. A place stays
  unpublished until an operator publishes it, because that is when a
  municipality goes live (`D-006`). Nothing is ever unpublished by an import.
* **Geography is never imported with `--tenant`.** A tenant knows only the
  wards that existed when its reference data was last synced. Loading new wards
  and their representatives in one run would either fail on the tenant's
  foreign keys or need a sync inside an open transaction. Two runs, with
  onboarding between them, is the order the work happens in anyway.

### Code — api

* `app/Modules/Imports`: `hw:import {directory} [--tenant=] [--dry-run]
  [--report=] [--force]`. All nine files in `05` §13.
  * **One transaction per database, held open until every row is checked.**
    Each row runs in a savepoint, so a bad row rolls back alone and is
    reported; the run then commits only if nothing was refused. A dry run is
    the same run rolled back at the end, so it exercises the database's own
    constraints and triggers — the seat exclusion, the seat-reference trigger,
    the hierarchy trigger — instead of a second validator that would drift
    from them.
  * **Commit order is central, then tenant.** A failed tenant commit leaves
    people nothing refers to yet; the other order could leave a municipality
    pointing at people who do not exist.
  * **Re-running is a no-op.** Unchanged rows are not saved, so there is no new
    `updated_at`, no audit event and no `import.completed`. Ward-office
    locations are read back as EWKT for the comparison; raw, PostGIS returns
    hex EWKB, which never equals the text written.
  * **Errors name the file, spreadsheet row and column**, in words the sheet's
    author can act on. Known constraint violations are translated ("someone
    else holds this seat over an overlapping period…"); unknown ones pass the
    database's message through without connection details.
  * **Refusals that exist because of real failure modes:** a header that is
    not exactly the documented one (a renamed column would load one field into
    another); an unrecognised file name (a typo would otherwise be skipped
    silently); a duplicate natural key in one file (which row wins would depend
    on order); a date from AD 2034 on (a BS date in an AD column); coordinates
    outside Nepal (lat and lng swapped); a central record citing a
    municipality's document; a verification of a citation that was never made.
  * Excel's byte-order mark is stripped, and every cell is normalised to NFC,
    so the same Devanagari word typed two ways is one word.
  * Two sources asserting different values for one field are both kept and
    named in the report, so the reviewer learns about the disagreement before
    the ward page shows it.
* `app/Modules/Audit` and `audit_events` in central and in every tenant
  (`05` §9.1). Append-only for every role, the owner included: a trigger
  refuses UPDATE, DELETE and TRUNCATE, and the application role is narrowed to
  INSERT and SELECT. Tenant history lives in the tenant, so a per-tenant
  restore after a bad import restores the record of what it did.
* The importer writes `{subject}.created` / `.updated`, `source_link.verified`
  and `{person,party}.published` per change, with before and after values, and
  one `import.completed` per database carrying file hashes, counts and the
  verifiers' names. All share the run id as `request_id`.

### Data and docs

* `data/templates/`: header-only CSVs for all nine files, and a field guide for
  whoever fills them in. A test fails if a template drifts from the importer.
* `05` §13 gains the rules the importer actually applies: ref scope, source
  scope, the `subject_ref` grammar, publication.

### Not in this batch

* **Outbox events and the revalidation job** named in `05` §13. The outbox
  table and its consumer arrive with the central indexes they feed; on-demand
  revalidation is `HW-E08-F01-T04`, which depends on this task.
* **Recorded `fact_conflicts`.** Disagreements are reported and remain visible
  on the evidence page, derived from the links as before. Opening conflict rows
  for the verifier queue belongs to the verification workflow (`HW-E17`).
* **A publish command.** Publishing a place is still `PublishAdminUnit` from
  tinker, then `hw:tenant:sync-reference`.

## 2026-10-01 — Phase C: citizen account schema and saved wards

The durable half of `HW-E30`. Not the authentication wiring — see "Not in this
batch", which is the more important half of this entry.

### Decided

* **D-022: the saved-ward caps are database constraints, not only action
  checks.** `12` §12.1 assigns the five-ward cap and the three-per-30-days cap
  to the action layer. They are in a trigger as well, because a cap that lives
  in one action is a cap the next code path does not have — an import, an admin
  tool, a fixture, a future bulk edit. The action stays, because a
  `QueryException` reaching a citizen as "something went wrong" is a cap that
  works attached to an interface that cannot explain itself. The trigger makes
  the rule true of the data; the action makes the refusal legible.
  * The row count in a `BEFORE INSERT` trigger is not serialisable: two
    concurrent inserts can each see four rows and proceed. Losing that race
    needs two requests in the same millisecond from one account and costs one
    extra saved ward. Noted in the migration rather than solved with row locks.
* **D-023: removing the primary ward promotes nothing.** The account is left
  with no primary. Promoting the next row would be the platform deciding where
  somebody is from, silently, on the strength of row order — and an account
  works perfectly well without a primary until its owner says.
* **D-024: only a lived-in ward can be primary.** `permanent_address` and
  `temporary_address` can; `workplace` and `other` cannot. A workplace is
  somewhere you have standing to report on, not where you are from, and
  defaulting someone's home ward to their office is wrong in a way they would
  have to notice in order to correct it.

### Code

* `users` (central): uuid key, `citext` email so one address is one account
  whatever the capitalisation, display name 2–60, locale, status
  (`active` / `locked` / `deleted_pending`), two-factor columns, and
  `password_reset_tokens` keyed by email — the request arrives before anyone is
  identified, and the response has to look the same whether or not the address
  exists (`12` §11.3).
* `user_wards` (central): relationship enum, `is_primary` with a partial unique
  index, `UNIQUE (user_id, ward_id, relationship)` so living and working in one
  ward is two legitimate rows, and a trigger enforcing that the unit is a
  **current ward** plus both caps.
  * **No published requirement, deliberately** (`12` §12.2). A ward can be saved
    before Hamro Ward opens in its municipality, and starts working on its own
    when the tenant goes live. Refusing would tell a citizen their ward does not
    exist, when the truth is that we have not got there yet.
  * A ward closed by a later restructure keeps the rows already saved against
    it; only new saves are refused. Removing them would quietly change what a
    citizen told us about themselves.
  * `created_at` is load-bearing, not bookkeeping: it is what the
    `saved_wards_only` cooldown is measured from (`12` §12.4 rule 1).
* `User` is deliberately **not** a `Person`. A Person holds or stood for office
  — public, published, sourced. A User is a member of the public who signed up.
  Separate tables with no link is what stops the platform ever quietly
  asserting that a given account belongs to a given councillor.
* **What the schema refuses to hold**, and must not grow: street, tole, house
  number, GPS home location, citizenship or national ID number, date of birth,
  phone. A ward is precise enough to route a report; anything finer turns a
  civic platform into an address registry of people who complained about their
  local government — a different and far more dangerous object, and one that a
  change of operator, a subpoena or a breach hands to somebody else.
* **Removed** Laravel's default `App\Models\User` and its factory stub, which
  had been left behind when the default users migration was dropped. They
  carried a `name` column that does not exist and sat outside
  `app/Modules/*/Models`, where the architecture test cannot see them.
  `config/auth.php` now points at the module model.

### Not in this batch

**None of the authentication.** `HW-E30-F01-T01` is a spike in the project's own
plan: running Fortify for two guards through runtime config switching, with a
documented fallback if it does not work (`12` §11.2). Fortify and Sanctum are
not installed, so `auth:sanctum` does not exist and `/api/v1/me` has no
middleware to sit behind.

That half is config — session cookie names, guard and broker switching per
host, `SANCTUM_STATEFUL_DOMAINS`, cookie scope. It fails in ways no syntax check
catches, and the failures are the kind that matter: a citizen session accepted
on the staff host, or a cookie scoped wide enough to travel. It needs someone
who can run it, which is why the spike exists. It should not be written blind
and handed over looking finished.

The schema is the part that is expensive to change once there is live data in
it, which is why it is the part that went first.

## 2026-10-01 — Phase A: the read path leads somewhere

Two dead ends on the ward page, closed. A held seat linked to an anchor on the
page the reader was already on, and the provenance badge said "official source"
without saying which one. Both were truthful placeholders; neither survives
contact with a reader who wants to check.

### Decided

* **D-020: the person page is scoped to one municipality.** Holdings live in
  per-municipality databases and PostgreSQL will not join across them, so a
  career spanning several needs a central index that does not exist yet
  (D-014). A reader always arrives from a ward, so the municipality is known.
  The page says plainly that it shows only this municipality and only current
  terms — a page that silently showed part of a career while looking complete
  would be making exactly the kind of unstated claim this platform exists to
  avoid.
* **D-021: evidence is a page, not a sheet.** `ProvenanceBadge` had reserved an
  `onOpen` hook for a dialog since `HW-E07-F03`. A page wins on every axis that
  matters here: it has an address a reader can share and a search engine can
  index (§18), it server-renders without JavaScript, and on a phone a full page
  beats a sheet anyway (§17). The `onOpen` prop stays for now but nothing uses
  it.

### Code — api

* `HW-E05-F02-T02`: `GET /api/v1/persons/{province}/{district}/{local_level}/{person}`.
  Returns the person, the seats they hold in this municipality, and the address
  of the evidence for the person record itself — which is a separate claim from
  evidence that they hold a seat, and kept separate so a verified holding cannot
  imply a verified identity. A published person who holds nothing here is a 404,
  not an empty page.
* `HW-E04-F02-T01`: `GET /api/v1/evidence/{province}/{district}/{local_level}/{subject_type}/{subject_id}`,
  and `EvidenceForSubject` behind it. Three things a naive "select source_links
  where subject" would not do:
  * **Refuses subjects not on an allowlist, and checks each one is public.**
    subject_type and subject_id arrive from a URL; without this the endpoint
    reads evidence for unpublished wards and unpublished people straight back
    out of the database, one guessed uuid at a time. The allowlist is stated
    twice — a route constraint and a const in the query — so a subject added to
    one and forgotten in the other fails closed.
  * **Resolves both scopes.** A tenant link points at a local source in the
    tenant database or a national one in central (D-014, `12` §4.1), and the two
    cannot be joined. Two lookups, not one per link.
  * **Groups by field and surfaces disagreement.** Conflict is defined narrowly
    as two or more DISTINCT asserted values for one field: corroboration dressed
    up as a dispute is its own way of misleading a reader.
* An unknown source type sorts LAST (rank 99), so a row missing from a tenant's
  replica cannot quietly outrank the Election Commission.
* An empty result is a 200, not a 404. "This record exists and nothing backs it
  yet" is the same answer the seat list already gives as `not_verified`.
* `SeatRow` carries `officeHoldingId` and `vacancyId`; `SeatResource` exposes
  them as `evidence`. The row previously carried the state a source implies but
  not the id of the thing the source is about, which is why the badge had
  nowhere to go.

### Code — web

* `/[locale]/person/…/[slug]` and `/[locale]/source/…/[subjectType]/[subjectId]`.
* The person page has no biography, no photo gallery, no achievements. The
  Person record holds no gender, caste, ethnicity, religion, date of birth or
  address, so there is nothing to render — and a page that grew those fields
  would become a profile, which invites judgement of the person rather than
  scrutiny of the record (§2).
* `SeatRow` is no longer one link wrapping everything. The row now has two
  destinations — the name goes to the person, the badge to the sources — and an
  anchor inside an anchor is invalid HTML that browsers recover from by dropping
  the inner one, which would have been precisely the badge's link.
* `SeatList` takes `localLevelPath` instead of `basePath` and builds both links
  itself, so they cannot drift out of step and send a reader to one
  municipality's person and another's sources.
* `SourceCard` orders its fields as the argument runs: source type first,
  because that is how a reader should weigh everything under it. Two dates, not
  one — `published_at` is when the document said it, `retrieved_at` is when we
  looked, and the gap is the window in which a page could have changed under us
  (§13).
* A field with no label renders "About one detail" rather than
  `evidence.field.some_column`. The translator returns the key when it has no
  entry, and a database column name on screen is not legible to a citizen.
* `messages.test.ts`: the two catalogues must carry the same keys and the same
  placeholders. `getMessages` merges Nepali underneath English, so a key missing
  from English silently renders Nepali — visible only to whoever is reading in
  the language nobody on the team is checking, which here is the language most
  readers use.

### Still open

* Term history and cross-municipality careers both need a central index.
* Recorded `fact_conflicts` rows are not read yet; conflict is derived from the
  links, which is what the demonstration dataset actually populates. Joining the
  table arrives with the verification workflow (`HW-E17`).

## 2026-09-30 — launch-visible gaps

Three things a visitor or a crawler meets before they meet anything the schema
guarantees. None of them touched the domain model.

### Decided

* **D-018: trusted proxies are named, not `*`.** `bootstrap/app.php` trusted
  every caller's `X-Forwarded-*` headers. That is harmless only while nothing
  reads the client address — and rate limiting reads it, the audit log will read
  it, and issue reports will record it against a citizen's submission (`12`
  §12). Under `*`, each of those values is chosen by whoever it identifies. The
  trusted set is now the private ranges the container network is allocated from
  (`TRUSTED_PROXIES`), Cloudflare's ranges are deliberately absent while it is
  DNS-only, and `AWS_ELB` is out of the header set because no load balancer
  exists in this deployment.
* **D-019: the per-visitor rate limit belongs in the web tier, not in Laravel.**
  The browser never reaches Laravel — server components fetch the API over the
  private network — so every request Laravel sees comes from one address. An
  IP-keyed limiter there would put every visitor into a single bucket and the
  first busy minute would take the site down for all of them. Laravel keeps two
  ceilings keyed by address (a public backstop, and a much higher runaway-loop
  ceiling for the web tier); the per-visitor limit sits in the Next middleware,
  which is the last layer that can still tell visitors apart. Deliberately not
  forwarding the visitor's address to the API instead: reading request headers
  in a server component makes the route dynamic and would switch off the ISR
  caching that shields the API from nearly all of this traffic.

### Code — web

* `not-found.tsx` and `[...rest]/page.tsx`. Every `notFound()` in the
  application, plus the three footer links to pages that did not exist,
  previously fell through to the framework's built-in 404 — unstyled, outside
  the layout, in English. A `not-found.tsx` inside a segment only renders for
  `notFound()` raised *within* that segment, so the catch-all is what puts an
  unmatched address inside the segment in the first place.
* **`not-found.tsx` must stay a server component.** A `'use client'` version
  type-checks, builds, returns the right status code, and server-renders
  nothing: the copy appears only after hydration, which on a slow Android
  connection is a blank page and to a crawler is a blank page permanently. The
  locale therefore arrives on the `x-hw-locale` request header, set by the
  middleware, because Next never passes route params to `not-found.tsx`.
* `error.tsx` for the segment. Next renders error boundaries on the client by
  design, so the status is server-side and the copy appears after hydration.
* `about`, `sources` and `privacy`. Sources is written in full — the hierarchy,
  the three seat states and the conflict rule are the platform's own policy and
  already implemented. About and Privacy render an honest "not published yet"
  state until `HW_OPERATOR_NAME`, `HW_OPERATOR_REGISTRATION` and
  `HW_CORRECTIONS_EMAIL` are set: a company name with no registration number to
  check it against is exactly the unverifiable claim this site tells readers not
  to accept (D-003 G1–G2, G5).
* Share cards (`opengraph-image`) for ward, municipality and locale root, with
  Noto Sans Devanagari subsets vendored under `public/og/fonts` (SIL OFL 1.1).
  Satori has no access to `next/font`, and without the bytes every Devanagari
  glyph renders as an empty box — a failure only the people the link was shared
  with would ever see. The card carries the coverage line and nothing else
  quantitative: it is the easiest surface on which to start optimising for
  outrage (§7, §18).
  * The Devanagari and Latin subsets are separate Satori font families. Satori
    keys a font by family, weight and style, so registering both as one family
    silently shadowed the Latin subset and every comma, hyphen and slash — the
    `7/9` in the coverage badge included — rendered as a box.
  * `lib/share-metadata.ts`, because a page's `openGraph` object **replaces**
    the layout's rather than merging: the ward page was losing `og:site_name`
    and `og:locale`, and dropping to `twitter:card=summary`, which is the small
    square preview rather than the wide card the 1200×630 image is drawn for.
  * `lib/og/palette.ts` is the second and only other file holding a colour
    value, because Satori resolves no custom properties. A test parses
    `tokens.css` and fails if the two ever disagree.
* `middleware.ts` enforces a per-address ceiling (`HW_RATE_LIMIT_PER_MINUTE`,
  default 120/min) before routing. The address is the **last** entry of
  `X-Forwarded-For` — the one the proxy observed. Everything before it is
  supplied by the caller, so a limiter keyed on the first entry is defeated by
  one forged header.
* `vitest.config.ts` declares an empty PostCSS plugin list. Vite was finding
  `postcss.config.mjs`, failing to load the Tailwind 4 plugin, and killing the
  whole run in an unhandled rejection before a single test was collected — so
  `pnpm --filter web test` had not actually been running any tests.

### Code — api

* `config/security.php`, `SecurityServiceProvider` (the `public-read` limiter),
  and `throttle:public-read` on every public route. `/api/v1/health` is
  deliberately exempt: a monitor that gets a 429 reports an outage that is not
  happening, and an orchestrator that gets one restarts a healthy container.
* `TrustedProxies` and `InternalClients` in `Modules\Support`, both tested.
* **Fixed:** `HealthController::detailAllowed()` admitted any address starting
  `172.` — that is 172.0.0.0/8, mostly public space, including ranges Google
  routes on. The private block is 172.16.0.0/12, which a dotted-string prefix
  cannot express. It now uses the same range matcher as the limiter.

### Not done

* `sitemap.ts` and `robots.ts` still do not exist; the middleware matcher
  already reserves both paths.
* RFC 9457 `problem+json` is still a comment in `bootstrap/app.php`, while `06`
  describes it as the API's error format.
* `privacy` must be **rewritten, not extended**, before v0.2 opens citizen
  accounts and issue reporting.


## 2026-09-26 (frontend)

### Decided

* **D-017:** shadcn/ui adopted, with its token names mapped onto the five palettes inside `@theme inline` rather than defined as colours. `tokens.css` remains the only file in the application containing a colour value, and an unmodified registry component renders correctly in all five palettes with no per-palette CSS. Full entry in `claude/D-017-shadcn.md`, to be pasted into `DECISIONS.md`.

### Code

* `components.json`, `src/lib/utils.ts` and seven primitives in `src/components/ui/` (button, input, card, badge, alert, separator, skeleton). `shadcn init` is never run — it would overwrite `globals.css` and flatten the palette mapping.
* `@custom-variant dark (&:is([data-theme="raat"] *))` binds shadcn's dark variant to the existing palette mechanism; no `next-themes`, no `.dark` class that can disagree with `data-theme`.
* Badge gains `verified`, `unverified`, `neutral` and `ai` variants; Alert gains `unverified` and `paused`. The registry has no vocabulary for what this product reports.
* The seven civic components and three layout components rebuilt on those primitives. Ward tiles are now `buttonVariants` on a real `<Link>`.
* `tokens.css` gains `--on-danger` per palette — `raat`'s is dark, because its danger colour is a light red.
* Token vocabulary swept across all pages: `text-muted` → `text-muted-foreground`, `border-line` → `border-border`, `bg-surface-2` → `bg-card`, `text-accent-ink` → `text-accent-foreground`.

### Documentation

* **`claude/14_CURRENT_STATE.md`** — new, and the document to read first when resuming work: what is deployed, what is not built, open decisions, known debt, what to do next.
* **`claude/DEVELOPMENT.md`** — local setup, code layout, conventions, and a "traps" section recording every failure mode this codebase has already produced.
* **`claude/SETUP.md`** — server setup end to end, with a troubleshooting table of the exact errors hit during the staging build.
* **`claude/REPO_README.md`** — the repository root README.
* `README.md` (documentation index) updated; `09_UX_UI_SPEC.md` marked out of date.

### Note

* `text-muted` now means a **background** colour. Any file still using it for text renders nearly invisible text — relevant to the duplicate components still possibly present in `apps/web/src/components/`.

## 2026-09-26 (deployment)

### Code

* `.github/workflows/image-{staging,production}.yml`: per-image build context. `apps/api` for the API, whose `COPY` paths are relative to that directory; the repository root for the web, which needs `pnpm-workspace.yaml` and the root lockfile.
* `infra/postgres/create-central-database.sh`: creates one central database per environment, copied from `template_hamroward` so it inherits PostGIS, `pg_trgm`, `btree_gist`, `citext` and the `hw_app` default privileges. A database-level ACL is **not** copied from a template, so the script also revokes `PUBLIC` and grants `CONNECT` explicitly — without it a new central database is readable by every role on a server shared with n8n.
* `90-hamroward-migrations.sh`: a failed central migration now prints the cause and the remedy after the stack trace.
* The web half of `HW-E07-F01` shipped in full after an image build found five of its modules missing from the repository.
* `persons` migration: the self-referencing foreign key moved out of `Schema::create`. Laravel appends fluent-index commands — including the primary key — after everything the closure added, so the key was emitted before the column it references and PostgreSQL rejected it.
* `Person` declares `protected $table = 'persons'`; Laravel's pluraliser produces `people`.
* `TenantAdminUnit` declares `$incrementing = false` and `$keyType = 'string'`. Without them Eloquent casts the uuid primary key to `int`, and `81014cad-…` reads back as `81014`.
* `SeedDemoTenant` writes every row with `forceFill` through one `put()` helper. `updateOrCreate` runs attributes through `fill()`, which silently drops anything outside `$fillable` — including `id` — so rows were created under generated identifiers and a later foreign key pointed at nothing.
* `SeedDemoGeography` calls `PublishAdminUnit::publish()`, not `handle()`, and writes with `forceFill` so mass assignment cannot drop names.
* Public API routes moved into `routes/api_v1.php`. `routes/api.php` was never loaded — `bootstrap/app.php` registers the former.
* `MunicipalityPicker` receives a `typeLabels` record instead of a function. Props crossing into a client component are serialised; a function fails the whole render.
* Provisioner credentials (`TENANT_PROVISIONER_*`) added to both stacks, on the `app` service only.

### Note

* `create-hamroward-db.sh` (Phase 1–2) runs once and creates **one** central database, `hamroward`. Each further environment needs `create-central-database.sh` before its stack is deployed.
* Tenant provisioning needs a role with `CREATEDB` — `hw_provisioner`, not `hw_owner`.

## 2026-10-01 — Phase C: citizen account schema and saved wards

The durable half of `HW-E30`. Not the authentication wiring — see "Not in this
batch", which is the more important half of this entry.

### Decided

* **D-022: the saved-ward caps are database constraints, not only action
  checks.** `12` §12.1 assigns the five-ward cap and the three-per-30-days cap
  to the action layer. They are in a trigger as well, because a cap that lives
  in one action is a cap the next code path does not have — an import, an admin
  tool, a fixture, a future bulk edit. The action stays, because a
  `QueryException` reaching a citizen as "something went wrong" is a cap that
  works attached to an interface that cannot explain itself. The trigger makes
  the rule true of the data; the action makes the refusal legible.
  * The row count in a `BEFORE INSERT` trigger is not serialisable: two
    concurrent inserts can each see four rows and proceed. Losing that race
    needs two requests in the same millisecond from one account and costs one
    extra saved ward. Noted in the migration rather than solved with row locks.
* **D-023: removing the primary ward promotes nothing.** The account is left
  with no primary. Promoting the next row would be the platform deciding where
  somebody is from, silently, on the strength of row order — and an account
  works perfectly well without a primary until its owner says.
* **D-024: only a lived-in ward can be primary.** `permanent_address` and
  `temporary_address` can; `workplace` and `other` cannot. A workplace is
  somewhere you have standing to report on, not where you are from, and
  defaulting someone's home ward to their office is wrong in a way they would
  have to notice in order to correct it.

### Code

* `users` (central): uuid key, `citext` email so one address is one account
  whatever the capitalisation, display name 2–60, locale, status
  (`active` / `locked` / `deleted_pending`), two-factor columns, and
  `password_reset_tokens` keyed by email — the request arrives before anyone is
  identified, and the response has to look the same whether or not the address
  exists (`12` §11.3).
* `user_wards` (central): relationship enum, `is_primary` with a partial unique
  index, `UNIQUE (user_id, ward_id, relationship)` so living and working in one
  ward is two legitimate rows, and a trigger enforcing that the unit is a
  **current ward** plus both caps.
  * **No published requirement, deliberately** (`12` §12.2). A ward can be saved
    before Hamro Ward opens in its municipality, and starts working on its own
    when the tenant goes live. Refusing would tell a citizen their ward does not
    exist, when the truth is that we have not got there yet.
  * A ward closed by a later restructure keeps the rows already saved against
    it; only new saves are refused. Removing them would quietly change what a
    citizen told us about themselves.
  * `created_at` is load-bearing, not bookkeeping: it is what the
    `saved_wards_only` cooldown is measured from (`12` §12.4 rule 1).
* `User` is deliberately **not** a `Person`. A Person holds or stood for office
  — public, published, sourced. A User is a member of the public who signed up.
  Separate tables with no link is what stops the platform ever quietly
  asserting that a given account belongs to a given councillor.
* **What the schema refuses to hold**, and must not grow: street, tole, house
  number, GPS home location, citizenship or national ID number, date of birth,
  phone. A ward is precise enough to route a report; anything finer turns a
  civic platform into an address registry of people who complained about their
  local government — a different and far more dangerous object, and one that a
  change of operator, a subpoena or a breach hands to somebody else.
* **Removed** Laravel's default `App\Models\User` and its factory stub, which
  had been left behind when the default users migration was dropped. They
  carried a `name` column that does not exist and sat outside
  `app/Modules/*/Models`, where the architecture test cannot see them.
  `config/auth.php` now points at the module model.

### Not in this batch

**None of the authentication.** `HW-E30-F01-T01` is a spike in the project's own
plan: running Fortify for two guards through runtime config switching, with a
documented fallback if it does not work (`12` §11.2). Fortify and Sanctum are
not installed, so `auth:sanctum` does not exist and `/api/v1/me` has no
middleware to sit behind.

That half is config — session cookie names, guard and broker switching per
host, `SANCTUM_STATEFUL_DOMAINS`, cookie scope. It fails in ways no syntax check
catches, and the failures are the kind that matter: a citizen session accepted
on the staff host, or a cookie scoped wide enough to travel. It needs someone
who can run it, which is why the spike exists. It should not be written blind
and handed over looking finished.

The schema is the part that is expensive to change once there is live data in
it, which is why it is the part that went first.

## 2026-10-01 — Phase A: the read path leads somewhere

Two dead ends on the ward page, closed. A held seat linked to an anchor on the
page the reader was already on, and the provenance badge said "official source"
without saying which one. Both were truthful placeholders; neither survives
contact with a reader who wants to check.

### Decided

* **D-020: the person page is scoped to one municipality.** Holdings live in
  per-municipality databases and PostgreSQL will not join across them, so a
  career spanning several needs a central index that does not exist yet
  (D-014). A reader always arrives from a ward, so the municipality is known.
  The page says plainly that it shows only this municipality and only current
  terms — a page that silently showed part of a career while looking complete
  would be making exactly the kind of unstated claim this platform exists to
  avoid.
* **D-021: evidence is a page, not a sheet.** `ProvenanceBadge` had reserved an
  `onOpen` hook for a dialog since `HW-E07-F03`. A page wins on every axis that
  matters here: it has an address a reader can share and a search engine can
  index (§18), it server-renders without JavaScript, and on a phone a full page
  beats a sheet anyway (§17). The `onOpen` prop stays for now but nothing uses
  it.

### Code — api

* `HW-E05-F02-T02`: `GET /api/v1/persons/{province}/{district}/{local_level}/{person}`.
  Returns the person, the seats they hold in this municipality, and the address
  of the evidence for the person record itself — which is a separate claim from
  evidence that they hold a seat, and kept separate so a verified holding cannot
  imply a verified identity. A published person who holds nothing here is a 404,
  not an empty page.
* `HW-E04-F02-T01`: `GET /api/v1/evidence/{province}/{district}/{local_level}/{subject_type}/{subject_id}`,
  and `EvidenceForSubject` behind it. Three things a naive "select source_links
  where subject" would not do:
  * **Refuses subjects not on an allowlist, and checks each one is public.**
    subject_type and subject_id arrive from a URL; without this the endpoint
    reads evidence for unpublished wards and unpublished people straight back
    out of the database, one guessed uuid at a time. The allowlist is stated
    twice — a route constraint and a const in the query — so a subject added to
    one and forgotten in the other fails closed.
  * **Resolves both scopes.** A tenant link points at a local source in the
    tenant database or a national one in central (D-014, `12` §4.1), and the two
    cannot be joined. Two lookups, not one per link.
  * **Groups by field and surfaces disagreement.** Conflict is defined narrowly
    as two or more DISTINCT asserted values for one field: corroboration dressed
    up as a dispute is its own way of misleading a reader.
* An unknown source type sorts LAST (rank 99), so a row missing from a tenant's
  replica cannot quietly outrank the Election Commission.
* An empty result is a 200, not a 404. "This record exists and nothing backs it
  yet" is the same answer the seat list already gives as `not_verified`.
* `SeatRow` carries `officeHoldingId` and `vacancyId`; `SeatResource` exposes
  them as `evidence`. The row previously carried the state a source implies but
  not the id of the thing the source is about, which is why the badge had
  nowhere to go.

### Code — web

* `/[locale]/person/…/[slug]` and `/[locale]/source/…/[subjectType]/[subjectId]`.
* The person page has no biography, no photo gallery, no achievements. The
  Person record holds no gender, caste, ethnicity, religion, date of birth or
  address, so there is nothing to render — and a page that grew those fields
  would become a profile, which invites judgement of the person rather than
  scrutiny of the record (§2).
* `SeatRow` is no longer one link wrapping everything. The row now has two
  destinations — the name goes to the person, the badge to the sources — and an
  anchor inside an anchor is invalid HTML that browsers recover from by dropping
  the inner one, which would have been precisely the badge's link.
* `SeatList` takes `localLevelPath` instead of `basePath` and builds both links
  itself, so they cannot drift out of step and send a reader to one
  municipality's person and another's sources.
* `SourceCard` orders its fields as the argument runs: source type first,
  because that is how a reader should weigh everything under it. Two dates, not
  one — `published_at` is when the document said it, `retrieved_at` is when we
  looked, and the gap is the window in which a page could have changed under us
  (§13).
* A field with no label renders "About one detail" rather than
  `evidence.field.some_column`. The translator returns the key when it has no
  entry, and a database column name on screen is not legible to a citizen.
* `messages.test.ts`: the two catalogues must carry the same keys and the same
  placeholders. `getMessages` merges Nepali underneath English, so a key missing
  from English silently renders Nepali — visible only to whoever is reading in
  the language nobody on the team is checking, which here is the language most
  readers use.

### Still open

* Term history and cross-municipality careers both need a central index.
* Recorded `fact_conflicts` rows are not read yet; conflict is derived from the
  links, which is what the demonstration dataset actually populates. Joining the
  table arrives with the verification workflow (`HW-E17`).

## 2026-09-30 — launch-visible gaps

Three things a visitor or a crawler meets before they meet anything the schema
guarantees. None of them touched the domain model.

### Decided

* **D-018: trusted proxies are named, not `*`.** `bootstrap/app.php` trusted
  every caller's `X-Forwarded-*` headers. That is harmless only while nothing
  reads the client address — and rate limiting reads it, the audit log will read
  it, and issue reports will record it against a citizen's submission (`12`
  §12). Under `*`, each of those values is chosen by whoever it identifies. The
  trusted set is now the private ranges the container network is allocated from
  (`TRUSTED_PROXIES`), Cloudflare's ranges are deliberately absent while it is
  DNS-only, and `AWS_ELB` is out of the header set because no load balancer
  exists in this deployment.
* **D-019: the per-visitor rate limit belongs in the web tier, not in Laravel.**
  The browser never reaches Laravel — server components fetch the API over the
  private network — so every request Laravel sees comes from one address. An
  IP-keyed limiter there would put every visitor into a single bucket and the
  first busy minute would take the site down for all of them. Laravel keeps two
  ceilings keyed by address (a public backstop, and a much higher runaway-loop
  ceiling for the web tier); the per-visitor limit sits in the Next middleware,
  which is the last layer that can still tell visitors apart. Deliberately not
  forwarding the visitor's address to the API instead: reading request headers
  in a server component makes the route dynamic and would switch off the ISR
  caching that shields the API from nearly all of this traffic.

### Code — web

* `not-found.tsx` and `[...rest]/page.tsx`. Every `notFound()` in the
  application, plus the three footer links to pages that did not exist,
  previously fell through to the framework's built-in 404 — unstyled, outside
  the layout, in English. A `not-found.tsx` inside a segment only renders for
  `notFound()` raised *within* that segment, so the catch-all is what puts an
  unmatched address inside the segment in the first place.
* **`not-found.tsx` must stay a server component.** A `'use client'` version
  type-checks, builds, returns the right status code, and server-renders
  nothing: the copy appears only after hydration, which on a slow Android
  connection is a blank page and to a crawler is a blank page permanently. The
  locale therefore arrives on the `x-hw-locale` request header, set by the
  middleware, because Next never passes route params to `not-found.tsx`.
* `error.tsx` for the segment. Next renders error boundaries on the client by
  design, so the status is server-side and the copy appears after hydration.
* `about`, `sources` and `privacy`. Sources is written in full — the hierarchy,
  the three seat states and the conflict rule are the platform's own policy and
  already implemented. About and Privacy render an honest "not published yet"
  state until `HW_OPERATOR_NAME`, `HW_OPERATOR_REGISTRATION` and
  `HW_CORRECTIONS_EMAIL` are set: a company name with no registration number to
  check it against is exactly the unverifiable claim this site tells readers not
  to accept (D-003 G1–G2, G5).
* Share cards (`opengraph-image`) for ward, municipality and locale root, with
  Noto Sans Devanagari subsets vendored under `public/og/fonts` (SIL OFL 1.1).
  Satori has no access to `next/font`, and without the bytes every Devanagari
  glyph renders as an empty box — a failure only the people the link was shared
  with would ever see. The card carries the coverage line and nothing else
  quantitative: it is the easiest surface on which to start optimising for
  outrage (§7, §18).
  * The Devanagari and Latin subsets are separate Satori font families. Satori
    keys a font by family, weight and style, so registering both as one family
    silently shadowed the Latin subset and every comma, hyphen and slash — the
    `7/9` in the coverage badge included — rendered as a box.
  * `lib/share-metadata.ts`, because a page's `openGraph` object **replaces**
    the layout's rather than merging: the ward page was losing `og:site_name`
    and `og:locale`, and dropping to `twitter:card=summary`, which is the small
    square preview rather than the wide card the 1200×630 image is drawn for.
  * `lib/og/palette.ts` is the second and only other file holding a colour
    value, because Satori resolves no custom properties. A test parses
    `tokens.css` and fails if the two ever disagree.
* `middleware.ts` enforces a per-address ceiling (`HW_RATE_LIMIT_PER_MINUTE`,
  default 120/min) before routing. The address is the **last** entry of
  `X-Forwarded-For` — the one the proxy observed. Everything before it is
  supplied by the caller, so a limiter keyed on the first entry is defeated by
  one forged header.
* `vitest.config.ts` declares an empty PostCSS plugin list. Vite was finding
  `postcss.config.mjs`, failing to load the Tailwind 4 plugin, and killing the
  whole run in an unhandled rejection before a single test was collected — so
  `pnpm --filter web test` had not actually been running any tests.

### Code — api

* `config/security.php`, `SecurityServiceProvider` (the `public-read` limiter),
  and `throttle:public-read` on every public route. `/api/v1/health` is
  deliberately exempt: a monitor that gets a 429 reports an outage that is not
  happening, and an orchestrator that gets one restarts a healthy container.
* `TrustedProxies` and `InternalClients` in `Modules\Support`, both tested.
* **Fixed:** `HealthController::detailAllowed()` admitted any address starting
  `172.` — that is 172.0.0.0/8, mostly public space, including ranges Google
  routes on. The private block is 172.16.0.0/12, which a dotted-string prefix
  cannot express. It now uses the same range matcher as the limiter.

### Not done

* `sitemap.ts` and `robots.ts` still do not exist; the middleware matcher
  already reserves both paths.
* RFC 9457 `problem+json` is still a comment in `bootstrap/app.php`, while `06`
  describes it as the API's error format.
* `privacy` must be **rewritten, not extended**, before v0.2 opens citizen
  accounts and issue reporting.


## 2026-09-26 (frontend)

### Decided

* **D-017:** shadcn/ui adopted, with its token names mapped onto the five palettes inside `@theme inline` rather than defined as colours. `tokens.css` remains the only file in the application containing a colour value, and an unmodified registry component renders correctly in all five palettes with no per-palette CSS. Full entry in `claude/D-017-shadcn.md`, to be pasted into `DECISIONS.md`.

### Code

* `components.json`, `src/lib/utils.ts` and seven primitives in `src/components/ui/` (button, input, card, badge, alert, separator, skeleton). `shadcn init` is never run — it would overwrite `globals.css` and flatten the palette mapping.
* `@custom-variant dark (&:is([data-theme="raat"] *))` binds shadcn's dark variant to the existing palette mechanism; no `next-themes`, no `.dark` class that can disagree with `data-theme`.
* Badge gains `verified`, `unverified`, `neutral` and `ai` variants; Alert gains `unverified` and `paused`. The registry has no vocabulary for what this product reports.
* The seven civic components and three layout components rebuilt on those primitives. Ward tiles are now `buttonVariants` on a real `<Link>`.
* `tokens.css` gains `--on-danger` per palette — `raat`'s is dark, because its danger colour is a light red.
* Token vocabulary swept across all pages: `text-muted` → `text-muted-foreground`, `border-line` → `border-border`, `bg-surface-2` → `bg-card`, `text-accent-ink` → `text-accent-foreground`.

### Documentation

* **`claude/14_CURRENT_STATE.md`** — new, and the document to read first when resuming work: what is deployed, what is not built, open decisions, known debt, what to do next.
* **`claude/DEVELOPMENT.md`** — local setup, code layout, conventions, and a "traps" section recording every failure mode this codebase has already produced.
* **`claude/SETUP.md`** — server setup end to end, with a troubleshooting table of the exact errors hit during the staging build.
* **`claude/REPO_README.md`** — the repository root README.
* `README.md` (documentation index) updated; `09_UX_UI_SPEC.md` marked out of date.

### Note

* `text-muted` now means a **background** colour. Any file still using it for text renders nearly invisible text — relevant to the duplicate components still possibly present in `apps/web/src/components/`.

## 2026-09-26 (deployment)

### Code

* `.github/workflows/image-{staging,production}.yml`: per-image build context. `apps/api` for the API, whose `COPY` paths are relative to that directory; the repository root for the web, which needs `pnpm-workspace.yaml` and the root lockfile.
* `infra/postgres/create-central-database.sh`: creates one central database per environment, copied from `template_hamroward` so it inherits PostGIS, `pg_trgm`, `btree_gist`, `citext` and the `hw_app` default privileges. A database-level ACL is **not** copied from a template, so the script also revokes `PUBLIC` and grants `CONNECT` explicitly — without it a new central database is readable by every role on a server shared with n8n.
* `90-hamroward-migrations.sh`: a failed central migration now prints the cause and the remedy after the stack trace.
* The web half of `HW-E07-F01` shipped in full after an image build found five of its modules missing from the repository.
* `persons` migration: the self-referencing foreign key moved out of `Schema::create`. Laravel appends fluent-index commands — including the primary key — after everything the closure added, so the key was emitted before the column it references and PostgreSQL rejected it.
* `Person` declares `protected $table = 'persons'`; Laravel's pluraliser produces `people`.
* `TenantAdminUnit` declares `$incrementing = false` and `$keyType = 'string'`. Without them Eloquent casts the uuid primary key to `int`, and `81014cad-…` reads back as `81014`.
* `SeedDemoTenant` writes every row with `forceFill` through one `put()` helper. `updateOrCreate` runs attributes through `fill()`, which silently drops anything outside `$fillable` — including `id` — so rows were created under generated identifiers and a later foreign key pointed at nothing.
* `SeedDemoGeography` calls `PublishAdminUnit::publish()`, not `handle()`, and writes with `forceFill` so mass assignment cannot drop names.
* Public API routes moved into `routes/api_v1.php`. `routes/api.php` was never loaded — `bootstrap/app.php` registers the former.
* `MunicipalityPicker` receives a `typeLabels` record instead of a function. Props crossing into a client component are serialised; a function fails the whole render.
* Provisioner credentials (`TENANT_PROVISIONER_*`) added to both stacks, on the `app` service only.

### Note

* `create-hamroward-db.sh` (Phase 1–2) runs once and creates **one** central database, `hamroward`. Each further environment needs `create-central-database.sh` before its stack is deployed.
* Tenant provisioning needs a role with `CREATEDB` — `hw_provisioner`, not `hw_owner`.

## 2026-09-30 — launch-visible gaps

Three things a visitor or a crawler meets before they meet anything the schema
guarantees. None of them touched the domain model.

### Decided

* **D-018: trusted proxies are named, not `*`.** `bootstrap/app.php` trusted
  every caller's `X-Forwarded-*` headers. That is harmless only while nothing
  reads the client address — and rate limiting reads it, the audit log will read
  it, and issue reports will record it against a citizen's submission (`12`
  §12). Under `*`, each of those values is chosen by whoever it identifies. The
  trusted set is now the private ranges the container network is allocated from
  (`TRUSTED_PROXIES`), Cloudflare's ranges are deliberately absent while it is
  DNS-only, and `AWS_ELB` is out of the header set because no load balancer
  exists in this deployment.
* **D-019: the per-visitor rate limit belongs in the web tier, not in Laravel.**
  The browser never reaches Laravel — server components fetch the API over the
  private network — so every request Laravel sees comes from one address. An
  IP-keyed limiter there would put every visitor into a single bucket and the
  first busy minute would take the site down for all of them. Laravel keeps two
  ceilings keyed by address (a public backstop, and a much higher runaway-loop
  ceiling for the web tier); the per-visitor limit sits in the Next middleware,
  which is the last layer that can still tell visitors apart. Deliberately not
  forwarding the visitor's address to the API instead: reading request headers
  in a server component makes the route dynamic and would switch off the ISR
  caching that shields the API from nearly all of this traffic.

### Code — web

* `not-found.tsx` and `[...rest]/page.tsx`. Every `notFound()` in the
  application, plus the three footer links to pages that did not exist,
  previously fell through to the framework's built-in 404 — unstyled, outside
  the layout, in English. A `not-found.tsx` inside a segment only renders for
  `notFound()` raised *within* that segment, so the catch-all is what puts an
  unmatched address inside the segment in the first place.
* **`not-found.tsx` must stay a server component.** A `'use client'` version
  type-checks, builds, returns the right status code, and server-renders
  nothing: the copy appears only after hydration, which on a slow Android
  connection is a blank page and to a crawler is a blank page permanently. The
  locale therefore arrives on the `x-hw-locale` request header, set by the
  middleware, because Next never passes route params to `not-found.tsx`.
* `error.tsx` for the segment. Next renders error boundaries on the client by
  design, so the status is server-side and the copy appears after hydration.
* `about`, `sources` and `privacy`. Sources is written in full — the hierarchy,
  the three seat states and the conflict rule are the platform's own policy and
  already implemented. About and Privacy render an honest "not published yet"
  state until `HW_OPERATOR_NAME`, `HW_OPERATOR_REGISTRATION` and
  `HW_CORRECTIONS_EMAIL` are set: a company name with no registration number to
  check it against is exactly the unverifiable claim this site tells readers not
  to accept (D-003 G1–G2, G5).
* Share cards (`opengraph-image`) for ward, municipality and locale root, with
  Noto Sans Devanagari subsets vendored under `public/og/fonts` (SIL OFL 1.1).
  Satori has no access to `next/font`, and without the bytes every Devanagari
  glyph renders as an empty box — a failure only the people the link was shared
  with would ever see. The card carries the coverage line and nothing else
  quantitative: it is the easiest surface on which to start optimising for
  outrage (§7, §18).
  * The Devanagari and Latin subsets are separate Satori font families. Satori
    keys a font by family, weight and style, so registering both as one family
    silently shadowed the Latin subset and every comma, hyphen and slash — the
    `7/9` in the coverage badge included — rendered as a box.
  * `lib/share-metadata.ts`, because a page's `openGraph` object **replaces**
    the layout's rather than merging: the ward page was losing `og:site_name`
    and `og:locale`, and dropping to `twitter:card=summary`, which is the small
    square preview rather than the wide card the 1200×630 image is drawn for.
  * `lib/og/palette.ts` is the second and only other file holding a colour
    value, because Satori resolves no custom properties. A test parses
    `tokens.css` and fails if the two ever disagree.
* `middleware.ts` enforces a per-address ceiling (`HW_RATE_LIMIT_PER_MINUTE`,
  default 120/min) before routing. The address is the **last** entry of
  `X-Forwarded-For` — the one the proxy observed. Everything before it is
  supplied by the caller, so a limiter keyed on the first entry is defeated by
  one forged header.
* `vitest.config.ts` declares an empty PostCSS plugin list. Vite was finding
  `postcss.config.mjs`, failing to load the Tailwind 4 plugin, and killing the
  whole run in an unhandled rejection before a single test was collected — so
  `pnpm --filter web test` had not actually been running any tests.

### Code — api

* `config/security.php`, `SecurityServiceProvider` (the `public-read` limiter),
  and `throttle:public-read` on every public route. `/api/v1/health` is
  deliberately exempt: a monitor that gets a 429 reports an outage that is not
  happening, and an orchestrator that gets one restarts a healthy container.
* `TrustedProxies` and `InternalClients` in `Modules\Support`, both tested.
* **Fixed:** `HealthController::detailAllowed()` admitted any address starting
  `172.` — that is 172.0.0.0/8, mostly public space, including ranges Google
  routes on. The private block is 172.16.0.0/12, which a dotted-string prefix
  cannot express. It now uses the same range matcher as the limiter.

### Not done

* `sitemap.ts` and `robots.ts` still do not exist; the middleware matcher
  already reserves both paths.
* RFC 9457 `problem+json` is still a comment in `bootstrap/app.php`, while `06`
  describes it as the API's error format.
* `privacy` must be **rewritten, not extended**, before v0.2 opens citizen
  accounts and issue reporting.

## 2026-09-25 (later)

### Decided

* **D-016:** two literal stack files, one build per branch, deployment by hand. Supersedes D-015 items 4 and 5. Portainer stack webhooks are a Business Edition feature — greyed out on this install — and the Community webhook has silently no-opped since 2.39.7, which would have produced green deploys against an unchanged server.

### Code

* `image-staging.yml` and `image-production.yml` reduced to build-and-tag. Each prints the image reference to deploy and the pinned `sha-` tag for rollback in the job summary.
* `infra/stacks/hamroward-staging/` and `infra/stacks/hamroward-production/`, each a literal compose file plus a fully commented `.env.example`. Replaces the single `HW_STACK`-parameterised file.

### Unchanged

* Environment-agnostic images and the `HW_SITE_URL` runtime read (D-015 items 1–2) stand, and are what make a `sha-` tag a valid rollback target.
* `HW_MIGRATE_ON_BOOT` stays true on staging, false on production.

## 2026-09-25

### Decided

* **D-015:** build once, promote the artifact. `staging` branch deploys staging, `main` deploys production, and `main` re-tags the already-built image when it can rather than building a second one from the same source.

### Code

* Delivery pipeline split into `image-staging.yml` and `image-production.yml`, replacing `image-api.yml` and `image-web.yml`. The production workflow promotes an existing `sha-<commit>` image without rebuilding, and marks the summary when it cannot.
* `apps/web/Dockerfile` no longer takes `NEXT_PUBLIC_SITE_URL` or `NEXT_PUBLIC_ADMIN_HOST`; the image is environment-agnostic and the build fails if an environment hostname reaches the browser bundle. `API_INTERNAL_URL` now names the Compose service rather than a container.
* `apps/web/src/lib/site.ts` reads `HW_SITE_URL` at request time.
* `docker-compose.yml` parameterised by `HW_STACK`, so staging and production can share a host without colliding on container, volume or project names.
* `90-hamroward-migrations.sh` gated behind `HW_MIGRATE_ON_BOOT` and extended with `hw:tenant:sync-reference`.

### Open

* Production host and domain are not decided.

## 2026-09-29

### Decided

* **D-014:** persons and parties stay central; `office_holdings` references them by id across databases, validated on write and batched on read. Resolves the contradiction between `05` §5.4 (foreign keys) and `05` §12 (different databases).

### Code

* `HW-E05-F01-T01`: positions catalogue. Central `positions` with a trigger that keeps `seats_per_constituency` in step with `applies_to_local_level_types`, seeded with all ten local-level positions — the seven a voter fills directly, under both urban and rural names, plus the two assembly-elected executive member categories.
* `HW-E05-F01-T02`: persons, parties, office holdings, vacancies and `v_current_seats`. Central `persons`, `person_aliases`, `person_merges`, `parties`, `party_aliases`; tenant `office_holdings` with a `btree_gist` exclusion constraint that makes two simultaneous holders of one seat impossible, `vacancies` with the mirror constraint and a cross-table check, and the derived seat view returning `held` / `vacant` / `not_verified`.
* `HW-E29-F02-T02`: tenant reference replicas. `SyncTenantReferenceData` now copies source types, the positions catalogue and each tenant's geography subtree (its local level, every ancestor, every ward) in one transaction, prunes what central no longer has, and bumps `reference_version`. Adds the tenant `admin_units` replica, `ward_offices`, and the `hw:tenant:sync-reference` command.

### Changed

* `05` §5.4: `person_id` and `party_id` documented as central references rather than foreign keys, per D-014.
* `05` §5.1: the catalogue key is the primary key, so a materially redefined position takes a new key rather than a second row; `valid_to` retires a position instead.
* `tests/Pest.php` gains `expectRejectedByTenantDatabase`, `tenantWithPublishedWards` and `tenantSeatContext`.

### Open

* Nepali position titles in `PositionSeeder` are drafts pending native review (blocker B7).
* `bs_calendar_months` and `issue_categories` replicas join `SyncTenantReferenceData` when their central tables arrive.

## 2026-09-26

### Code

* `HW-E04-F01-T01`: provenance schema in both databases. Adds `source_types` (seeded, ranks 1–10) with a read-only tenant replica, `sources`, `source_links` (with `source_scope` and a trigger for local sources in tenants), `fact_conflicts` and `fact_conflict_links`; central/tenant model pairs on shared abstract bases; the `HasSourceLinks` trait, now on `AdminUnit`; a morph map of short subject keys; and the first slice of `SyncTenantReferenceData`.

### Changed

* `05` §4: `source_scope`, the per-database `subject_type` lists, and the stricter verified-link check documented.
* Shared test helpers (`expectRejectedByDatabase`, `withTenantDatabase`) moved into `tests/Pest.php`; the architecture test now allows abstract model bases.

## 2026-09-24

### Code

* `HW-E03-F01-T01` + `T02`: administrative hierarchy. Adds `admin_units` with a hierarchy trigger (parent level, immutable level/parent, closed-parent rule, `ancestor_ids`), one current country, the ward slug = number rule, names, slug paths, trigram-indexed aliases, external codes and lineage. Also the `PublishAdminUnit` and `RefreshSlugPaths` actions, and the tenants → local level foreign key.

### Changed

* `05` §3: `ancestor_ids`, immutability and publication rules documented; `ward_offices` moved to the tenant database (arrives with the tenant geography replica, `HW-E29-F02-T02`); `admin_unit_names.source_link_id` dropped in favour of central `source_links`.
* `12` §3: `source_links` / `fact_conflicts` exist in **both** databases — central for central subjects (geography, persons, parties), tenant for tenant subjects. The earlier "all source_links are tenant" row could not provide provenance for central facts.

## 2026-09-22

### Decided

* **D-013:** tenancy spike outcome. A thin in-house tenancy layer is used instead of `stancl/tenancy`. Tenant keys are random 8-hex values, and PostgreSQL extensions are installed in `template1`.

### Changed

* `12` v0.2: the tenancy implementation row, tenant key naming, and spikes S1/S3 marked resolved.
* `08`: blocker B6 resolved.

### Code

* `HW-E29-F01-T01` + `HW-E29-F01-T02`: tenancy foundation. This adds the Tenancy module, central and tenant migration streams, the `tenants` registry, the tenant `settings` table, the `hw:tenant:migrate` command, queue tenancy, tests, the updated Postgres init script (test database, provisioner membership, template extensions), and the CI role setup.

## 2026-09-17

### Added

* `03_SRS.md` v0.1 — functional and non-functional requirements with IDs, priorities, target versions, traceability to PRD acceptance criteria.
* `05_DOMAIN_DATA_MODEL.md` v0.1 — PostgreSQL/PostGIS model for geography, provenance, offices, issues, media, moderation, staff, audit; import format.
* `06_TECHNICAL_ARCHITECTURE.md` v0.1 — **replaces** the architecture prompt previously stored under that filename.
* `08_ROADMAP_AND_DELIVERY_PLAN.md` v0.1 — versions, weeks, days, capacity scenarios, election-critical cuts, tracking setup.
* `09_UX_UI_SPEC.md` v0.1 — design direction, tokens, IA, screens, components, copy rules.
* `tools/backlog/` — backlog builder (28 epics, 84 features, 87 tasks), generated `BACKLOG.md`, `backlog.json`, `jira_import.csv`, and `github_import.py`.
* `docs/README.md` — document index.

### Changed

* `01` v0.4 — §9 launch plan superseded by `08`.
* Document numbering: 03 is now the SRS; legal context is folded into `04_EDITORIAL_AND_LEGAL.md` (planned).
* All project documents moved under `docs/`.

### Decided: configurable reporting scope (D-012)

* Citizens can report in any published ward by default; operator admins can limit a local level or the whole platform to saved wards only, with a cooldown for newly saved wards.
* Updated `12` §12.1–12.4, `03` v0.4 (FR-ACC-05, new FR-ACC-09), `05` settings keys, `09` report flow and staff settings, `08` v0.4. Backlog: tasks `HW-E30-F02-T03`, `HW-E30-F02-T04` (106 tasks).

### Decided: tenancy and citizen accounts (D-010, D-011)

* New `12_TENANCY_AND_IDENTITY.md`: tenant per local level with a separate database; central database; citizen accounts with saved wards (permanent/temporary address); Fortify + Sanctum cookie auth, same-origin API; tenant-scoped staff memberships.
* **Changed earlier decisions:** "no citizen accounts before v2.0" (old `03` NFR-PRV-01, `06` §11) and the single-database model (D-007 items 4–5) are replaced. Reason: product owner decision for isolation per local level and accountable, multi-ward reporting.
* `03` v0.3 (FR-TEN, FR-ACC, updated FR-ISS/STF and privacy), `05` v0.2 (central/tenant placement, reporter fields, memberships, migration streams), `06` v0.2 (auth, API, deploy, backups, diagram), `09` v0.2 (account screens, report flow, staff tenant switcher), `01` v0.6.
* Backlog: epics HW-E29 Multi-Tenancy and HW-E30 Citizen Accounts; 104 tasks. Dates: v0.1 Tue 3 Nov 2026, v0.2 Tue 8 Dec 2026, v1.0 Tue 9 Mar 2027. `08` v0.3 rewritten.

### Replanned (normal pace, D-009)

* Backlog switched to normal-pace, festival-aware dates: v0.1 Tue 13 Oct 2026, v0.2 Tue 17 Nov 2026, v1.0 Tue 23 Feb 2027.
* AI assistant and OCR moved from v0.7 to v1.2 (proposed). `03`, `05`, `06` version references updated.
* Corrections form moved to v0.3; slug redirects to v0.4; several tasks reassigned to balance Nova's load.
* Pilot decision deadline is now Fri 25 Sep 2026.
* `08` v0.2 rewritten; sprint scenario removed.

### Proposed (awaiting approval)

* D-007 — architecture baseline.
* D-008 — planning and tracking method.

### Known gaps

* `04_EDITORIAL_AND_LEGAL.md`, `07_DATA_SOURCES.md`, `10_AI_EVALUATION.md`, `11_THREAT_MODEL.md` not yet written.
* Dashain (11–25 Oct) and Tihar (8–11 Nov) dates checked against published 2026 calendars; TU Dresden exam dates and Chhath still need verification.
* Nepali copy in `09` needs native review.

## 2026-09-15

### Added

* `02_NEPAL_CIVIC_DOMAIN.md` v0.1:
  * administrative hierarchy
  * local government structure
  * local election positions
  * Itahari pilot facts, with source conflicts
  * date, number and language rules
  * terminology glossary
  * domain rules R1–R16
  * verification backlog
* `01_CONSTRAINTS_AND_TEAM.md` v0.1, then v0.2
* `DECISIONS.md` with entries D-001 to D-005
* `CHANGELOG.md`

### Decided

* **D-001:** Next.js + Laravel confirmed. The single Laravel + Filament proposal was rejected.
* **D-002:** Volunteer affiliation rules.
* **D-003:** A friend's company acts as operator.

### Reopened

* **D-006:** Pilot local level is open; Nova will choose. Decision needed by Thu 17 Sep for the 22 Sep launch. `01` updated to v0.3.

### Proposed (awaiting approval)

* **D-004:** Two-milestone v0 launch — 22 Sep (read-only) and 29 Sep (participation).
* **D-005:** Infrastructure simplifications P3–P8.

### Known gaps

* `06_TECHNICAL_ARCHITECTURE.md` is still a prompt, not an architecture. Generate it after D-004 and D-005 are resolved.
* `05_DOMAIN_DATA_MODEL.md` is not yet written. It must implement `02` rules R1–R16 and the D-002 data requirements.
