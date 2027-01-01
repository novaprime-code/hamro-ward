# Current state

**As of:** 2026-12-16
**Purpose:** what actually exists and runs today, so work can resume without
rereading the history. Updated whenever the answer to "what is deployed?"
changes.

---

## 1. In one paragraph

Staging is live at `https://hw.jayshyampatel.com.np` with the demonstration
dataset seeded: four invented municipalities, 63 wards, and the four ward states
the product exists to distinguish. The public read path works end to end —
Next.js → REST API → tenant resolution → per-municipality database. The
frontend runs on shadcn/ui primitives mapped onto five switchable palettes.
Person pages, evidence pages, search and the sitemap exist, and `hw:import` can
load a real sheet with an audit trail. Citizens can sign in and report an
issue through a four-step form, and a moderator can work it: a report goes
into a queue that enforces D-002 — recusals, and cross-affiliation
confirmation — the staff API serves that queue, its decisions, a report's
timeline and the municipality's audit trail, and three screens on the admin
host draw them. So the whole path now runs through people: a citizen reports
a problem, a moderator publishes it, and it appears at its own tracking code
and in its ward's list, with no `curl` anywhere in the chain — and the citizen
who filed it can see it in their own account, in every municipality they have
reported in, including while it is still waiting. A municipality that needs
to can now narrow who may report: an operator sets its reporting scope to
saved wards only, with a cooldown, and the form, the ward page and the
submission endpoint all honour it. A report can now carry photographs, and
they stay unreachable until a moderator approves it. There is still no real
data, no staff dashboard, and no production environment.

---

## 2. What is running

| | |
|---|---|
| Host | single Oracle A1 server, Docker + Portainer CE |
| Stack | `hamroward-staging` — app, queue, scheduler, redis, web, mailpit |
| Images | `ghcr.io/novaprime-code/hamro-ward-{api,web}:staging` |
| Central database | `hamroward_staging` |
| Tenant databases | four, prefixed `hw_st_` |
| Palette | `himal` via `HW_THEME` |
| Production | does not exist yet |

Branches: `staging` builds `:staging`, `main` builds `:production`. Both
pipelines build only; deployment is a button in Portainer (`D-016`).

---

## 3. What is built

**Foundations** — monorepo, both scaffolds, CI, Docker images, two Portainer
stacks, the shared PostgreSQL image with PostGIS.

**Tenancy** (`HW-E29`) — in-house layer (`D-013`): `TenantManager`,
`CreateTenantDatabase`, `MigrateTenant`, `DropTenantDatabase`,
`SyncTenantReferenceData`, the `tenants` registry, `hw:tenant:create`,
`hw:tenant:migrate`, `hw:tenant:sync-reference`, and `ResolveTenant` middleware
that turns a slug path into a database connection.

**Geography** (`HW-E03`) — `admin_units` for the whole hierarchy with a trigger
enforcing parent level, immutability, the closed-parent rule and `ancestor_ids`;
names, slug paths with history, trigram-indexed aliases, external codes;
`PublishAdminUnit`, `RefreshSlugPaths`.

**Provenance** (`HW-E04-F01`) — source types with authority ranks 1–10 in both
databases, `sources`, `source_links` with `field_path` and `asserted_value`,
`fact_conflicts`, and a trigger keeping tenant-scoped links honest.

**Offices** (`HW-E05-F01`) — the positions catalogue with a trigger keeping seat
counts in step with local-level types; central `persons` and `parties` with
aliases and merges; tenant `office_holdings` with a `btree_gist` exclusion
constraint that makes two simultaneous holders of one seat impossible;
`vacancies`; and `v_current_seats`, which returns `held` / `vacant` /
`not_verified`.

**Demonstration** (`HW-E29-F02`) — `hw:demo:seed` and `hw:demo:drop`, guarded
against production and against name collisions with real local levels.

**Public read path** (`HW-E10-F01`) — `/api/v1/local-levels`,
`/api/v1/local-levels/{province}/{district}/{localLevel}`,
`/api/v1/wards/…/{ward}`, and three pages: picker, municipality, ward.

**Design system** (`HW-E07-F02`) — shadcn/ui primitives (button, input, card,
badge, alert, separator, skeleton) with their tokens mapped onto the five
palettes, plus the civic components: ward plate, provenance badge, seat row,
seat list, state notice, coverage line, municipality picker.

**Card layouts** (`HW-E07-F03`) — every list on the three public screens is
now a shadcn `Card` with real padding rather than hand-rolled markup with
none. `Card` takes `asChild`, so a seat row, a picker row and a ward tile are
each a single anchor with the whole card as the hit target. Seat states have
their own card treatment: a vacancy is a plain card, an unverified seat a
dashed amber border, neither pretending to be a person. The local-level type
is no longer printed beside a name that already contains it.

**Person and evidence pages** (`HW-E05-F02`, `HW-E04-F02`, Phase A) — a seat
row links to the person (scoped to one municipality, `D-020`) and its badge to
an evidence page listing every source by authority, with conflicts shown
(`D-021`).

**Search, sitemap, robots** (Phase B) and the **citizen account schema** —
`users` and `user_wards` with their caps enforced in the database (Phase C,
`D-022`–`D-024`). Authentication itself is not wired (`HW-E30-F01-T01`).

**Importer** (`HW-E06-F02-T01`, Phase D) — `hw:import` loads the nine CSV files
of `05` §13: dry run with a report for the D-002 reviewer, one transaction per
database, row-level errors, idempotent re-runs, verifications by two named
people, people and parties published once verified (`D-025`–`D-027`).
Templates and a field guide in `data/templates/`.

**Audit trail** — append-only `audit_events` in central and in every tenant.
Only the importer writes to it so far.

**Tenant isolation** (`HW-E29-F03-T03`, Phase E) — a suite that runs every
public endpoint, queued jobs and the importer against two municipalities and
fails on any cross-tenant data, and on any new route nobody has classified.
Evidence for places and people is scoped to the municipality in its address
(`D-028`), and a municipality whose schema is behind the code answers 503 on
its own.

**Outbox and central index** (`HW-E29-F03-T02`, Phase F) — every change to a
holding writes a tenant outbox event in the same transaction; a job drains it
into `public_entities`, idempotently. Published paths and the sitemap now list
person pages without opening any tenant (`D-029`). CI on the API is green.

**On-demand revalidation** (`HW-E08-F01-T04`, Phase G) — imports, outbox drains
and deploys send signed cache-tag signals to the web tier's `/api/revalidate`,
so a changed page refreshes on its next request instead of when its timer
runs out.

**Share button** (`HW-E09-F01-T04`, Phase H) — native share sheet where there
is one, copy-link with a spoken "Link copied" where there is not.

**Issue schema** (`HW-E11-F01-T01`, Phase I) — categories (central, replicated),
`issues` and an append-only status timeline in every tenant, and tenant-prefixed
public ids. Nothing writes to them yet.

**Staff authority** (`HW-E13-F01-T01`, Phase J) — staff accounts, per-municipality
memberships and `StaffTenantPolicy`; operator admin as a global role (`D-032`).
No staff login yet.

**Admin host** (`HW-E13-F02-T01`, Phase K) — the staff tree is served only on
`HW_ADMIN_HOST`, with a nonce CSP, `noindex` and `no-store`; `/staff` is a 404
on the public host.

**Sign-in** (`HW-E13-F01-T02`, `T03`, Phases M–N) — Laravel Fortify with
Sanctum cookie sessions, one set of routes for both hosts (`D-034`). Staff:
mandatory TOTP (enrolment forced), recovery codes, lockout, 30-minute idle and
12-hour absolute limits. Citizens: sign-in, password reset, profile. Staff
screens on the admin host (Phase O).

**Citizen accounts** (`HW-E30-F01-T02`, `T03`, Phase P) — sign-up, email
verification, and the five screens that go with them
(`/{locale}/account/{register,sign-in,verify,forgot-password,reset-password}`,
both languages, never cached or indexed). Sign-up is this application's own
route rather than Fortify's: it answers a taken address exactly as it answers
a free one, tells the mailbox's owner instead, and signs nobody in — a session
cookie would answer the question a 422 was being avoided for. `POST
/forgot-password` now does the same. Verification works from the mailed link
without a session, signed relatively so the signature survives the web tier's
proxy. Both mails go to `FRONTEND_URL` in the account's language; the reset
mail previously threw rather than sending. Turnstile guards sign-up and is off
wherever no secret is configured.

**Photographs** (`HW-E12-F01`, Phases S and AC — the epic is done) — `POST
/api/v1/uploads/{province}/{district}/{local_level}` for a signed-in citizen
with a confirmed address, validated by magic bytes rather than by name, then
`ProcessImage` re-encodes to WebP at two sizes and deletes the original, which
is what removes EXIF and GPS. the report flow's step 3 picks up to three,
shrinking each to 2,000px in the browser first (`lib/downscale.ts`) so the
data is spared and the GPS never leaves the phone, and names their ids on
submission; `AttachMedia` claims them inside the same transaction as the
report.

Everything lands on the PRIVATE disk and stays there until a moderator
approves the report, at which point `PublishIssueMedia` copies each variant to
the public one; a rejection or an archive deletes the public copies and keeps
the private ones (FR-MED-03, `D-084`). Before that, the only two people who
may look are the moderator deciding it and the citizen who sent it, each
through a streaming route that re-checks their session on every request rather
than a signed URL that would outlive the decision (`D-085`). Both buckets are
plain S3 disks (`r2_private`, `r2_public`), so R2 and MinIO differ only by
environment variable — local storage by default.

**Saved wards and the account corner** (`HW-E30-F02-T01`, `T02`,
`HW-E30-F01-T04`, Phase Q) — `/api/v1/me/wards` (list, add, remove, set the
main ward), addressing a ward by slug path and number rather than by its id;
`/api/v1/me` also answers `can_report` and `saved_wards`. The header's account
corner renders a placeholder on the server and asks `/api/v1/me` after
hydration, so public pages stay one cached document for everyone, and the
account screens finally have something linking to them. `My wards` at
`/{locale}/account/wards`.

**Issue reporting, API side** (`HW-E11-F01-T02`…`T04`, Phase R) —
`POST /api/v1/wards/{path}/{ward}/issues` for a verified citizen, into the
municipality the URL names; `GET` the same path for a ward's approved reports
and `GET .../issues/{public_id}` for one by its tracking code. A report
snapshots the reporter's relationship to the ward and writes issue, first
status event, outbox event and audit event in one transaction. Four limits:
3 per ward per day in the municipality's database, 5 an hour and 20 a day per
person and 15/40 per client fingerprint in the central cache. Public
coordinates are rounded in SQL by the report's own precision (`FR-ISS-09`),
and no public answer carries anything about the reporter.

**Runtime settings and the kill switch** (`HW-E11-F01-T04`, Phase R) — a
`settings` table in central beside the tenant one, an allowlist of keys, and
`PUT /api/v1/staff/settings/{key}` / `.../tenants/{tenant_key}/settings/{key}`
for an operator admin, each change audited with the reason given.
`issues.submissions_paused` is the first key, and it is an OR: the platform's
pause cannot be undone by a municipality (`D-035`). Nothing caches it.

**Problem responses** (`06` §16) — `Support\Http\Problem` renders RFC 9457
`application/problem+json`, used by every refusal on the submission endpoint,
by `StaffAuthorityException`, and by `AuthenticationException` across
`/api/v1/*`.

**Affiliation declarations and recusals** (`HW-E13-F01-T04`, Phase S) — D-002
in the database at last, centrally: a member of staff declares their own
affiliation (nobody declares for anyone else), an operator admin records
having read it, and re-declaring clears that review. Recusals in three scopes
— party, person, admin unit — which anyone may add to themselves and only an
operator admin may lift (`D-036`). The moderator and verifier roles need a
declaration on file, either answer; declaring an affiliation is not a bar, it
makes approvals need cross-affiliation confirmation, which
`StaffAffiliation::mayConfirm()` answers and fails closed. Details and reasons
are encrypted, hidden from the models' own serialisation, absent from the
audit trail, and the backup role is granted nothing on either table.

**The moderation core** (`HW-E14-F01-T01`, Phase T) — `moderation_items` and
`moderation_decisions` in each municipality, and `RecordModerationDecision`,
now the only way a report's `moderation_state` changes. A report is queued by
its own submission, in that transaction, with its ward and a due date against
the queue's turnaround target. The item mirrors the subject's state; the
subject's column stays the truth. Decisions are append-only and a decided item
cannot be deleted to take them with it. Five rules, in order: the actor has
declared an affiliation; they are not recused from the item; the decision is
well formed; the item is in a state that takes it; and an affiliated actor —
or anyone on an item marked restricted — may not approve, reject or archive
alone. They propose, with what they propose written down, and somebody of a
different affiliation or none confirms; declining goes through the same gate
and sends the item back for review. Recusals reach a report through the ward's
current seats, because a report names nobody.

**The staff moderation API** (`HW-E14-F01-T03`, Phase U) — seven endpoints
under `/api/v1/staff/tenants/{tenant_key}/`, which completes `HW-E14-F01`: the
queue filtered by state, type, ward, age and assignment; one item with its
decision history and what this moderator may do; a decision endpoint; take and
release; a report's timeline step; and the municipality's audit trail. All
behind `ResolveStaffTenant`, which finds the municipality by its tenant key,
refuses a member of staff with no live membership there (404, so one
municipality's staff cannot map another's) and points the tenant connections
at that database. `ModerationAuthority` holds the D-002 predicates and is read
by both the state machine and the API, so a screen cannot offer a decision the
action would refuse. No response carries the reporter.

**The moderation screens** (`HW-E14-F02`, Phase V) — `/moderation/{tenant}`,
`/moderation/{tenant}/items/{item}` and `/audit/{tenant}` on the admin host,
which completes `HW-E14-F02`. The queue filters by state, assignment, ward and
age and carries three header figures; the review screen shows the report and a
decision panel that offers exactly the decisions the API says are available,
with A / R / N on a desktop; the audit log pages by cursor. The municipality is
in the URL and the switcher reads `/staff/me`, which now names every
municipality the account may work, by name. None of D-002 is reimplemented
here: the panel renders `authority` and `available_decisions` and says why it
is blocked before anything is typed.

**Reporting, end to end** (`HW-E11-F02`, Phase W) — `09` §5.5's four steps at
`/{locale}/report`: the sign-in gate, the ward (saved wards or any other, and
prefilled from a ward page), the category, the details with their counters,
and a review step with Turnstile. `GET …/issues/new` tells the form whether
reporting is paused here, which categories this municipality accepts and what
lengths to enforce, in one request. The draft is never persisted. A sent
report answers with a receipt and its tracking code.

**Reading a report** (`HW-E11-F02-T03`, Phase W) — `/{locale}/issue/{code}` is
the address on the receipt: title, category, ward, the lifecycle badge, the
text as written, the place if one was given, the public status timeline and a
"Community report" label. It is the one public read with no municipality in
its path, because the code's first four characters name one. A ward page shows
its three newest reports; `…/{n}/issues` pages through the rest.

**My reports** (`HW-E30-F03-T01`/`T02`, Phase X) — `GET /api/v1/me/issues` and
`…/{code}`, and the two screens at `/{locale}/account/reports`. The list reads
a central index, `user_issue_index` (`docs/12` §14), which the outbox drain
maintains from `issue.submitted`, `moderation.decided` and
`issue.lifecycle.changed`: one query however many municipalities a person has
reported in, since looping over tenant databases in a request handler is
prohibited (§4.4). The index is a cache — `hw:issues:reindex` rebuilds it — so
the detail endpoint opens the municipality the code names and checks
`reporter_user_id` there. A citizen sees their report while it waits, and the
reason if it was refused, but never the moderator's note.

**The reporting scope** (`HW-E30-F02-T03`/`T04`, Phase Y) — a municipality can
take reports only about wards the reporter has saved, after a cooldown.
`issues.reporting_scope` and `issues.saved_ward_cooldown_hours` are platform
defaults with per-municipality overrides, changed through `/settings` and
`/settings/{tenant}` on the admin host with a reason that is audited.
`ReportingScopeGate` decides in `SubmitIssue`, before the rate limits, and
refuses with `reporting-scope-restricted` carrying its reason and, for a
cooldown, the time it lifts. `GET …/issues/new` sends the municipality's rule
and never a verdict about the person asking (`D-066`), so the form can grey a
ward and say when it opens without that endpoint becoming a way to ask whether
a named account has saved a named ward.

**Leaving the platform** (`HW-E30-F03-T03`, Phase AC) — `GET /api/v1/me/export`
and `DELETE /api/v1/me`, with the screen at `/{locale}/account/settings`. The
export is the profile, the saved wards and every report, as a downloaded JSON
file built from the same resources the screens use; it opens no municipality,
reading central's index for the same reason the list does.

The deletion asks for the password again, is rate limited, and answers 202
with the date it completes. In one central transaction the account stops
working, its sessions, remember token, saved wards, reset tokens and index
entries go, and a row is written per municipality in
`account_deletion_tenants` — the outbox in the direction `outbox_events` does
not run. `EraseDeletedAccounts` works through the ledger every five minutes,
stamping a row only once that municipality's transaction has committed, so a
crash repeats the work rather than losing it and one unreachable municipality
does not hold up the others. `hw:accounts:purge` deletes the row itself, seven
days later and only once every municipality has reported back.

What happens to a report turns on whether anyone has ruled on it, not on its
state. Nobody has: everything the citizen wrote is erased in place and the
report archived, because `issue_status_events` is append-only and no report
can be deleted at all (`D-079`). Somebody has, or it is published: the
reporter link goes and the text stays (`D-080`).

**The other 90 days** (Phase AD) — §15's retention sentence has a second half:
a reporter link is removed 90 days after the problem was resolved, whether or
not its reporter ever asks to leave. `RecordLifecycleChange` writes
`issues.reporter_link_purge_after` on a move to `resolved` and clears it on a
move away, so a report resolved, reopened and resolved again is measured from
the latest resolution; `hw:accounts:purge-reporter-links` sweeps every
municipality daily and nulls the links whose date has passed, leaving the
report itself alone. Central's copy of those reports goes with them through
the outbox, which already treats a report with no reporter as a delete.

**Flags and confirmations** (Phase AQ) — `POST /api/v1/issues/{code}/flags` and
`…/confirmations`, from the report's own page, with no account. A flag puts one
item per report in the `flags` queue and hides nothing (`D-121`, `D-122`);
upholding it takes the report down and back to the reports queue (`D-123`). A
confirmation raises a public count and does nothing else (`D-124`).

**Corrections** (Phase AF) — `POST /api/v1/corrections/{province}/{district}/{local_level}`,
and `/{locale}/corrections` in front of it, reached from the footer of every
page with that page in the query string. It is the only write on the platform
with no `auth:sanctum` in front of it: Turnstile, a per-hour limit by address
and per-fingerprint and per-user caps in the central cache carry the weight an
account would have carried, and nothing a submitter sends reaches a reader
without a moderator acting on it. The record a correction is about is resolved
from the page URL **by the server** — a report from its tracking code, a ward
from its number, nothing at all for the pages that are neither — never taken
from the submitter, who could otherwise point a moderator at an unrelated
record. The receipt is a tracking code with nothing to look up behind it,
which is the point: it is what a reader quotes when they ask what happened.
The municipality comes from the page where its URL carries one, and from the
reader where it does not (`D-094`).

A moderator settles one from the same queue as a report, on its own tab
(Phase AG, `HW-E15-F02-T01`). That half was a release late: `F01` queued
corrections into a queue whose `SubjectState` threw on them, so every
decision answered 500 until Phase AG. The review screen shows the message,
the page and the record the server resolved from it, and says whether a reply
would be possible without showing the address that would make it (`D-098`).

**Answering whoever wrote in** (Phase AR) — a refused report can be appealed
once from the reporter's own page, which reopens its item; whoever refused it
cannot settle that alone (`D-126`–`D-128`). A settled correction is answered by
email once, from a queued job behind the outbox, and the address is then erased
(`D-129`): **so replies need the mail provider §6 still lists as undecided.** An
accepted correction about a ward or a person can carry a public "corrected on"
note (`D-130`).

**The page-weight gate** (Phase AJ) — `pnpm --filter web test:weight` loads
five pages in headless Chromium and counts the encoded bytes the browser
actually fetches, by kind, failing CI when a page grows past a recorded
ceiling. It found on its first run that **every page was downloading all four
font subsets** regardless of script: next/font preloads by default, and a
preload is fetched without consulting `unicode-range`. `preload: false` took an
English page from 441 KB of font to 189 — and to 71 KB on a device with its
own Devanagari, which is the figure `09` had claimed all along. A Nepali page
is unchanged at 441 KB, because it uses all four.

Calibrating it also turned up two breaks the Next 16 bump had left on `main`,
where the web job had been failing since that merge: `next lint` was removed in
Next 16, and `revalidateTag` gained a required second argument.

**The public nonce CSP is closed, not deferred** (Phase AR) — `HW-E02-F07-T01`
measured what a per-request nonce does on the public host and found it breaks
the site rather than slowing it: Next stamps the nonce from the request policy
but keeps serving the cached HTML, so every reader after the first gets script
tags on a stale nonce and no JavaScript runs at all (`D-126`). Stamping it
after the cache needs an edge worker this project has not got.
`'unsafe-inline'` stays, now on the measured reason rather than `D-091`'s
stated one, which was wrong in both halves — no public page is prerendered at
build time either. Two tests now fail if a nonce reaches the public policy, or
if `dangerouslySetInnerHTML` appears anywhere in the tree.

**The report page paints before its JavaScript runs** (Phase AP) — the viewer
check for `/[locale]/report` runs on the server, which forwards the visitor's
cookies to `/api/v1/me` and renders the sign-in or verify gatehouse itself
(`D-120`, `lib/viewer-gate.ts`). **LCP falls from 2632 ms to 708 ms**, in line
with every other page, and the timing gate's ratchet comes down from 3400 ms to
1000 ms. A signed-in reader is told nothing by the server and takes the client
path exactly as before, so nobody watches a gate they are past disappear. The
page's response now varies by cookie, which its own comment used to deny; it is
`force-dynamic` either way, so nothing was caching it.

**The report page stops sending the whole country** (Phase AO) — the list of
753 local levels is no longer handed to whoever opens `/[locale]/report`; the
flow asks for it once its sign-in gate has opened (`D-119`,
`lib/local-levels.ts`). The document went from 231 KB to 28.6 KB, 9.3 KB on the
wire, which is what a visitor who bounces at the gate now does not pay for on
mobile data.

It did not make the page paint sooner, and that is the more useful finding.
LCP did not move, because the LCP element there is the sign-in panel and the
panel waits on the client bundle and on `fetchMe`: the DOM is ready at 603 ms
and the paint lands at ~2.6 s, where sign-in's server-rendered content paints
at 640 ms from a document of much the same size. `09` §9.2 had assumed the
document was the cost and now says otherwise. Server-rendering the gate is
`HW-E11-F02-T05`.

**The timing gate** (Phase AN) — `pnpm --filter web test:vitals` is the last of
`09` §9's four checks. It slows the CPU 4× and the network to Slow 4G through
CDP, then reads LCP from the browser's own observer and, on the two pages with
a usable control, the duration of a real interaction from the `event` timing
entries Chrome computes field INP from. It is deliberately not Lighthouse,
which cannot measure INP at all and models throttling rather than applying it
(`D-116`, `09` §9.2). INP is asserted at §9's 200 ms and comes in at 32-72 ms;
LCP is only ratcheted, because a run in a container is not a p75 on a phone
(`D-117`).

It needs data where the other two gates do not — a page whose fetch failed
renders its error state, and timing that measures nothing useful — so it
serves the public reads itself from a fixture (`D-118`). That turned up a
finding on its first run: a **signed-out** visitor to the report page
downloads a 231 KB document, against sign-in's 37 KB, because the server
component is handed all 753 local levels before anyone knows the visitor
cannot reach the picker (`HW-E11-F02-T04`). The ward and home pages stay
untimed: both are prerendered, so a serve-time fixture cannot give them
content.

**Refusals in the reader's language** (Phase AI) — every problem document
carries `type`, and the rate limits now carry `reason`, `limit` and
`retry_after` besides, so the browser writes the sentence from a code instead
of showing the API's English. `lib/refusals.ts` turns a problem document into a
key, both copy helpers carry the shared `refusal.*` strings, and the numbers go
through `formatNumber`, so a Nepali reader gets "करिब ३० मिनेट" rather than
"about 30 minutes" or "करिब 30 मिनेट". The English `detail` remains the
fallback for a refusal a build has no key for. Laravel's per-field validation
text followed in Phase AM.

**A rejected field in the reader's language** (Phase AM) — a 422 under
`api/v1` keeps Laravel's shape and gains `rules`: the same facts as a rule
name, its arguments, and for the size rules which kind of value is being
measured, since "at least 10 characters" and "at least 10" are different
sentences. `lib/validation.ts` turns a rule into a catalogue key and writes the
sentence, naming the field with the label the form already shows above that
input rather than a second translation of it. Laravel's English stays the
fallback, per field, so one rule with no copy does not drag the rest of the
form into English. The whole-form `message` is still English: it is the
framework's summary of a form, and the sentences under the inputs are what a
person reads.

**The brigading watch** (Phase AH) — `hw:moderation:velocity`, hourly over a
six-hour window, measures each ward against its own fortnight's average and
counts distinct senders, so one person filing twenty times stays the rate
limits' business and twenty people filing once is what raises an alert. Open
alerts arrive with the queue's own response, so the banner above the list and
the list itself cannot disagree. This closes `15` `F-05` and leaves no control
that `12` §16 documents unbuilt. Nobody is emailed: see §5.

---

## 4. The demonstration data

Invented municipalities inside real provinces and districts. Nothing here is a
real place, person or party; `docs/13_DEMO_DATASET.md` is the full account.

| Municipality | Type | Path | Wards |
|---|---|---|---|
| हिमतारा महानगरपालिका | metropolitan | `bagmati/kathmandu/himtara` | 25 |
| कोशारा उपमहानगरपालिका | sub-metropolitan | `koshi/sunsari/koshara` | 20 |
| सोनापुर नगरपालिका | municipality | `madhesh/rautahat/sonapur` | 11 |
| साइँली गाउँपालिका | rural municipality | `sudurpashchim/baitadi/sainli` | 7 |

Seats follow ward number mod 4, and this pattern **is** the product argument:

| Ward | What it shows |
|---|---|
| 1, 5, 9… | every seat held, every holding backed by a verified official source |
| 2, 6, 10… | the same, except the reserved Dalit woman seat is *verifiably vacant* — nobody stood |
| 3, 7, 11… | names recorded with no source: every seat reads "not yet verified" |
| 4, 8, 12… | nothing entered at all, which must look different from a vacancy |

Koshara ward 1 additionally carries a source conflict: two sources disagreeing
about the holder's party, both preserved.

Demo path: `/ne` → `/ne/palika/koshi/sunsari/koshara` → wards 1 to 4 in order.

---

## 5. What is not built

Moderation guidelines and moderator onboarding (`HW-E14-F03`, the documents
that are all that remains of `HW-E14`); the map (v0.3); the privacy notice and About updated for accounts,
saved wards and
reporter links (`HW-E30-F03-T04`, the prose that is all that remains of
`HW-E30`); the staff dashboard
(`HW-E13-F03`), promises, the election module, the AI assistant, Cloudflare
cache purge alongside revalidation, and a command to publish a place. Also: no
real geography import has been run — the importer exists, the data does not.
Out-of-band notification of a velocity alert (`HW-E14-F05-T02`): the alert
itself is built, but it reaches a moderator only when they open the queue, so
a municipality nobody opens for a day is told nothing for a day. That waits on
the rota being real (`HW-E14-F03-T02`).

---

## 6. Open decisions and blockers

| | |
|---|---|
| **D-006** | the pilot local level is still unchosen. Nothing in code depends on it, and nothing should start to |
| **B7** | every Nepali string in the UI is a draft pending review by a native speaker |
| **Storage** | R2 vs MinIO for staging is no longer a blocker, only a purchase: both are S3 disks and nothing above `config/filesystems.php` knows which (`D-084`). Staging still needs buckets created and `R2_*` filled in |
| **Turnstile** | wired into sign-up (`config/turnstile.php`), but the keys are still empty, so the check is off wherever that stays true |
| **Mail** | Mailpit on staging; no transactional provider chosen for production. Sign-up now depends on mail actually arriving, so this is on the path to a pilot rather than beside it |
| **Licence** | undecided |
| **G1–G6** | operator conditions from `D-003` remain open |

---

## 7. Known debt

* **Eleven React Compiler lint findings are suppressed per line, with the
  reason at each site.** `eslint-config-next` 16 turns these rules on, and each
  of the eleven was checked rather than waved away:
  * *Eight* `react-hooks/set-state-in-effect` on the load-on-mount effects
    (`my-reports`, `my-wards`, `sign-in-form`, `report-flow`, `audit-log`,
    `moderation-queue`, `moderation-review`, `staff-sign-in`). The state is set
    after an `await`, in a later microtask, so it is not synchronous. Verified
    by writing both shapes into a scratch file: the rule reports an awaited
    `setState` identically to a bare one in an effect body.
  * *Two* `react-hooks/static-components` at the icon call sites in
    `issue/[code]/page.tsx` and `my-report.tsx`. `iconFor` looks up a
    module-level table and returns the same `LucideIcon` reference every
    render, so nothing is created and no subtree can remount. Two of its four
    call sites are reported and two are not.
  * *One* `@next/next/no-location-assign-relative-destination` on sign-out,
    which suggests `router.push`. That keeps the client router cache, which is
    the one thing a sign-out must not keep.

  They are suppressed per line rather than switched off in the config, so a
  genuine violation of either rule in new code still fails. If a later release
  teaches these rules about `await` boundaries and stable references, the
  directives will report as unused and can go.
* **`ci-api.yml` has no `docker build` smoke check.** The web workflow already
  runs `pnpm --filter web build`; the API image is only built after merge.
* **`09` §6 and `12` §12.3 disagree about the reporter on the review screen.**
  `09` asked for a display name, a relationship to the ward and an email
  reveal; `12` says identity is not shown to moderators by default. `D-044`
  followed `12` and the screen shows no reporter, because the API sends none.
  `09` now states the conflict in place rather than contradicting the code, but
  the principle is still unresolved and it is a privacy decision for the owner.
* **No page has been timed on a real phone or a real network.** All four of
  `09` §9's checks now run, the timing gate included (`D-116`), but what it
  measures is a throttled container: Chrome's model of Slow 4G and a CPU
  slowed 4×. INP survives that honestly, because the throttling it cares about
  is genuinely applied; LCP does not, so §9's 2.5 s target is measured against
  nothing and the gate only ratchets (`D-117`). `HW-E01-F05-T01` — QA on real
  low and mid Android over mobile data — is what would settle it, and it has
  not been run.
* **The timing gate cannot reach the ward or home pages**, which are the
  most-read pages on the site. Both are prerendered, so their content is
  decided at build time and the gate's serve-time fixture cannot give them
  any: they would be timed in the error state they were built in. Covering
  them means a second production build with the fixture up (`09` §9.2).
* **The accessibility gate reaches only the pages that render without an API**,
  because the web CI job has none: the home page, search, the report gate, the
  prose pages, the account screens signed out, the 404 and the staff sign-in.
  Ward, municipality, person, evidence and issue pages, and everything behind a
  staff session, are unchecked. Reaching them needs the API in the web job or a
  stub of it, and `09` §9.1 says so in place so nobody reads the green tick as
  "the site is accessible".
* **`SeedDemoData` does not recover a tenant stuck in `maintenance`** with no
  database; the row has to be deleted by hand before a re-seed.
* **Provisioner credentials sit on the `app` container**, which both serves
  requests and runs the CLI. `docs/12` §7 wants them away from request-serving
  containers; that separation is partial until provisioning moves to a one-off
  container.

---

## 8. What to do next

The demonstration data is the test data until the owner decides otherwise
(`D-030`), so work continues on v0.2 against it.

**Two epics are now code-complete and need only prose the owner writes.**
`HW-E14` needs its two operations documents (`HW-E14-F03`); `HW-E30` needs the
privacy notice and About updated for accounts, saved wards and reporter links
(`HW-E30-F03-T04`). Everything else in both is built: a citizen can register,
save wards, file a report, follow it, take a copy of everything the platform
holds about them, and close the account.

One thing is in front of the next feature:

The report flow now runs end to end, including photographs that stay
unreachable until approval. `09_UX_UI_SPEC.md` describes the screens as built,
and CI has its first accessibility gate.

`HW-E15-F01`, corrections, **is done**, both halves. "Report an error" has
been in the footer of every page since v0.1 and until now it was a mailto.
It is a form at `/{locale}/corrections` now, and a correction lands in a
municipality's moderation queue with a due date on it rather than in an
inbox. The endpoint is the only write on the platform that takes no account,
which is the feature rather than an oversight: the person who notices that a
ward office's phone number is wrong is usually the one who tried to ring it.
Turnstile and the per-fingerprint limits carry the weight an account would
have carried.

`HW-E01-F06-T01`, the v0.2 security review, **is done**: `06` §19.2 and
`12` §16 walked row by row, with the result in
`15_SECURITY_REVIEW_V0_2.md`. Four of the rows described controls that were
not there and are now built — a Content-Security-Policy on the public host,
a test that every staff route is authorized, a request id on every audit
event, and a Dependabot configuration. The fifth, the per-ward report velocity
alert that `12` §16 answers brigading with, was a feature rather than a review
fix and was ticketed as `HW-E14-F05-T01` at medium severity for Gate B to
decide on. It was built on 23 December instead (Phase AH), so **no control
that `06` §19.2 or `12` §16 documents is unbuilt at v0.2** — with one limit
Gate B should still see: the alert reaches a moderator only when they open
the queue.

That makes **`HW-E01-F06-T02` the next piece of work**: QA of the report flow
on real devices, and the Gate B go/no-go. It needs hands on phones rather
than code, so it is the owner's rather than this session's.

An earlier version of this section said the rest of the account area was
blocked on "`HW-E30-F02-T01`, the per-account settings table". That was wrong
twice over: `HW-E30-F01` is account *authentication*, which was already built,
and `HW-E30-F02-T01` is the *saved wards* API, also built. There is no
per-account settings table task in `HW-E30`, and nothing in the epic was
blocked on one. `09_UX_UI_SPEC.md` §5.6 repeated the same mistake and is
corrected with it.

Choosing a pilot municipality (`D-006`) and loading real data
(`HW-E06-F01`, `HW-E06-F02-T02`) wait for the owner's decision.

---

## 9. Recent decisions

`D-013` in-house tenancy · `D-014` persons and parties stay central ·
`D-015` environment-agnostic images · `D-016` two stacks, build-only pipelines,
manual deploy · `D-017` shadcn mapped onto the palettes · `D-020`–`D-021`
person and evidence pages · `D-022`–`D-024` saved wards · `D-025`–`D-027`
the importer · `D-028` evidence scoped to its municipality · `D-029` index
keyed by tenant · `D-034` Fortify with Sanctum cookie sessions ·
`D-035` the submission kill switch is an OR, not an override · `D-036` a
recusal is deleted, not revoked · `D-037` an item is marked restricted by a
person, never guessed from its text · `D-038` the two-person path covers
rejection and archiving, not only approval · `D-039` recusals reach a report
through its ward's current seats · `D-040` review withdraws a stuck proposal ·
`D-041` central hears about settled items only · `D-042` turnaround targets
are config, not runtime settings · `D-043` reading a queue is open to every
role, deciding is not · `D-044` a moderator is never told who reported
something · `D-045` nobody is assigned work by somebody else · `D-046` the
audit trail is readable by every role · `D-047` the trail is paged by cursor,
not offset · `D-048` the municipality a screen works is in the URL ·
`D-049` the queue row carries a headline, read a page at a time ·
`D-050` `/staff/me` answers where the screens may point · `D-051` a refusal is
shown in the server's own words · `D-052` one route opens a tenant it resolves itself, and the
isolation suite names it · `D-053` a report is dated from when it was
reported, not approved · `D-054` relative dates until there is a Bikram Sambat
calendar · `D-055` only `resolved` is drawn as settled · `D-056` a coordinate
is never printed as words · `D-057` an unknown tracking code answers 200 and
`noindex` · `D-058` the full ward report list is its own page ·
`D-059` the list is central's to answer, the detail the municipality's ·
`D-060` the index copies the title in, against the grain of `D-014` ·
`D-061` your own report does not need its municipality to be listed ·
`D-062` a refusal shows the reason, never the moderator's note ·
`D-063` every failure on the detail endpoint is the same 404 ·
`D-064` Nepali relative times do not trust `Intl` ·
`D-065` submitting a report drains that municipality's outbox ·
`D-066` the rule travels to the browser, the verdict never does ·
`D-067` the form greys only the municipality whose rule it holds ·
`D-068` the scope is checked before the rate limits ·
`D-069` the cooldown runs from the earliest save of that ward ·
`D-070` the ward page asks after it is served ·
`D-071` the settings screen names where a value came from ·
`D-072` the UX spec describes what is built, and the code wins a tie ·
`D-073` a component that belongs to the layout lives in `layout/` ·
`D-074` contrast is checked twice, in a browser and over the source ·
`D-075` a card that is the whole of a page carries the page's `h1` ·
`D-076` a page whose content depends on the query string is marked dynamic ·
`D-077` a card pays for its own padding · `D-078` "no colour outside
`tokens.css`" is a test, not a comment · `D-079` a report cannot be deleted,
so it is erased in place · `D-080` a report somebody has ruled on keeps its
text · `D-081` every municipality gets a deletion ledger row, not only the
ones central says hold a report · `D-082` the account row waits for the clock
AND for every municipality · `D-083` `/{locale}/account/settings` exists ·
`D-084` the private/public split is two buckets, not two prefixes ·
`D-085` an unapproved photograph is streamed, never signed ·
`D-086` a report carries at most three photographs, and the browser shrinks
them · `D-087` a moderator and a reporter are shown the photographs that
exist, whatever their state · `D-088` the 90 days run from resolution, not
from submission · `D-089` the reporter-link purge is its own command, not a
second job inside the account purge · `D-090` `reporter_relationship` stays
when the link goes · `D-091` the public CSP uses `'unsafe-inline'` for
scripts, not a nonce · `D-092` an inbound `X-Request-Id` is ignored ·
`D-093` the staff authorization test asserts refusals, not policy objects ·
`D-094` a correction belongs to a municipality, and the reader is asked when
the page does not say · `D-095` corrections are not stopped by the submission
kill switch · `D-096` the contact field is shown to everybody and dropped by
the API for anybody signed in · `D-097` corrections write no outbox event · `D-098` a moderator is told
whether a reply to a correction is possible, never how to reply ·
`D-099` the deciding moderator's note is copied to the correction, where the
audit event deliberately does not copy it · `D-100` no queue tab for a
subject nothing creates yet · `D-101` the velocity threshold is relative with
absolute floors beneath it · `D-102` distinct senders, not reports ·
`D-103` the window judged is excluded from its own baseline ·
`D-104` answering an alert is not a moderation decision ·
`D-105` an alert cannot pause a municipality ·
`D-106` a refusal carries a code and its numbers, and the browser writes the
sentence · `D-107` the API's English stays as the fallback ·
`D-108` a refusal's numbers go through formatNumber too ·
`D-109` page weight is measured in a browser and ratcheted, and next/font's
preload is off because it defeats unicode-range ·
`D-111` the primitives are a workspace package run through Turborepo ·
`D-112` a heavy primitive is loaded when it is needed ·
`D-116` the fourth check is not Lighthouse, which cannot measure INP ·
`D-117` INP is asserted at its target, LCP only ratcheted ·
`D-118` the timing gate gets fixture data, the other two do not ·
`D-119` a list travels with the page when the picker is the point of the page,
and not when the picker is behind a gate ·
`D-120` the report page decides its gatehouse on the server, and gives up being
cacheable to do it ·
`D-121` a flag hides nothing by itself · `D-122` many flags on one report are
one item · `D-123` an upheld flag sends the report back to review, not to
rejected · `D-124` confirmations never move the timeline · `D-125` the
reporter's own confirmation is quietly not counted ·
`D-126` an appeal reopens the report's own item · `D-127` somebody new has to
take part in answering it · `D-128` one appeal per report · `D-129` a
correction's sender is told once and the address erased · `D-130` the public
note is written after the decision, by somebody unaffiliated ·
`D-131` the public site keeps `'unsafe-inline'`, because a nonce behind the
cache serves a stale one and blocks every script.

Full text and reasoning in `DECISIONS.md` up to `D-016`; from `D-017` on, under
"Decided" in `CHANGELOG.md`.
