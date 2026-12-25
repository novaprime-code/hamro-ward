# Hamro Ward — Portfolio Write-up

Everything below is drawn from the repository as of `fb6ffbb` (23 Dec 2026).
Pick the sections you need; the short blurbs at the top are ready to paste.

---

## 1. The one-liners

**Tagline (Nepali/English, as the product uses it):**
> तपाईंको वडा। तपाईंको जानकारी। तपाईंको आवाज।
> *Your ward. Your information. Your voice.*

**12 words:**
> A neutral civic-information platform for Nepal, organised by local level and ward.

**One sentence:**
> Hamro Ward tells a Nepali citizen who represents their ward, what is actually
> known about them and on whose authority — and lets them report a local problem
> and follow it to resolution.

**Two sentences, for a project card:**
> Hamro Ward is a civic-information platform for Nepal built around the one unit
> of government people actually live in: the ward. It shows who holds each seat,
> which source says so, and says "not yet verified" when nobody can prove it —
> then lets a signed-in citizen file a local issue report that a moderator works
> through a conflict-of-interest-aware queue.

---

## 2. Project card (short version for a grid or list)

| | |
|---|---|
| **Name** | Hamro Ward (हाम्रो वडा) |
| **Type** | Civic-tech platform · multi-tenant SaaS architecture |
| **Role** | Lead developer & architect (product, schema, API, frontend, infra) |
| **Team** | 3 — lead plus two part-time contributors, ~15 h/week each |
| **Timeline** | Sep 2026 → ongoing · v0.1 shipped Nov 2026, v0.2 Dec 2026 |
| **Stack** | Laravel 12 · PostgreSQL 17 + PostGIS · Next.js 15 (App Router, RSC) · TypeScript · Tailwind v4 · shadcn/ui · Docker · GitHub Actions · Cloudflare |
| **Scale constraints** | One Oracle A1 server, **under €20/month** total running cost |
| **Status** | Staging live with a demonstration dataset; production not yet provisioned |

---

## 3. The problem

Nepal has 753 local governments and 6,743 wards. The ward is the layer of
government a citizen actually deals with — but for most of them there is no
single reliable place that answers four basic questions:

1. Who represents my ward right now?
2. What are they supposed to do, and what have they promised?
3. Where did that information come from, and can I check it?
4. How do I report that the street light has been out for three months — and
   then see what happened to that report?

Existing answers are scattered across municipality notice boards, Facebook
pages, PDF gazettes and news articles, with no provenance and no way to tell a
rumour from an Election Commission record.

The second problem is harder than the first: **anything that publishes claims
about politicians in an election year becomes a political object itself.** Local
terms expire 13 May 2027. A platform that ranked, scored or ordered
representatives would be read as a campaign. So neutrality is not a value
statement in the README — it is a set of architectural constraints the code has
to satisfy.

---

## 4. What it does today

### For a citizen
- **Find your ward** — province → district → local level → ward, by slug path
  (`/ne/palika/koshi/sunsari/koshara`), in Nepali or English.
- **See every seat**, including the ones nobody can confirm. A seat is `held`,
  `vacant`, or `not_verified`, and all three render with equal weight.
- **Check the evidence** — every claim carries a provenance badge that opens an
  evidence page listing each source by authority rank, with conflicts between
  sources shown side by side rather than silently resolved.
- **Report a local issue** — a four-step form (ward → category → details →
  review), with up to three photographs, a Turnstile challenge, and a tracking
  code on the receipt.
- **Follow it** — a public page per report at its tracking code, a public status
  timeline, and a private "My reports" list spanning every municipality the
  citizen has ever reported in.
- **Save wards** — permanent address, temporary address, workplace — and set a
  main ward.
- **Leave** — a one-click JSON export of everything held about the account, and
  a deletion that actually propagates across every tenant database.

### For staff (separate admin host)
- **Moderation queue** per municipality, filtered by state, assignment, ward and
  age, with turnaround targets.
- **A review screen** that offers exactly the decisions the API says this
  moderator is allowed to make, and explains why one is blocked before anything
  is typed.
- **An audit trail** per municipality, cursor-paged, append-only.
- **Runtime settings** — including a platform-wide and per-municipality kill
  switch for report submissions, and per-municipality reporting scope rules.

### For operators
- `hw:tenant:create`, `hw:tenant:migrate`, `hw:tenant:sync-reference` — onboard a
  new municipality as its own database.
- `hw:import` — load nine CSV files of real geography, people and sources, with a
  dry run, row-level errors, idempotent re-runs, and two named verifiers.
- `hw:doctor`, `hw:outbox:dispatch`, `hw:issues:reindex`, `hw:accounts:purge`.

---

## 5. Architecture

**In one line:** a modular monolith in Laravel, one PostgreSQL database per
municipality plus one central database, rendered by a Next.js app that talks to
it over a versioned REST API.

```
Citizens (mobile, low bandwidth)            Staff (moderators, verifiers)
            │                                          │
            ▼                                          ▼
┌────────────────────── Cloudflare (free tier) ──────────────────────┐
│  DNS · TLS · CDN cache · WAF · Turnstile                            │
└────┬──────────────────────────────┬─────────────────────────────────┘
  hamroward.<tld>            admin.hamroward.<tld>
  pages cached               everything no-store
┌────▼──────────── Single VPS · Docker Compose ───────▼──────────────┐
│  caddy (reverse proxy, origin TLS)                                 │
│   ├─ web:  Next.js 15 — public site + staff UI, host-based routing │
│   └─ api:  Laravel 12 — REST /api/v1                               │
│  worker: queue · scheduler: cron                                   │
│  db: PostgreSQL 17 + PostGIS — hw_central + hw_t_<key> per tenant   │
└────────────────────────────────────────────────────────────────────┘
          │ S3 API
  ┌───────▼────────────┐
  │ Cloudflare R2 /    │  photographs (private + public buckets)
  │ MinIO              │  backups
  └────────────────────┘
```

### The modular monolith
14 modules inside one Laravel application, with boundaries enforced by Pest
architecture tests rather than by convention:

`Tenancy` · `Accounts` · `Geography` · `Provenance` · `Offices` · `Imports` ·
`Issues` · `Media` · `Moderation` · `Staff` · `Publishing` · `Audit` · `Demo` ·
`Support`

The rules the tests enforce:
1. A controller validates, calls **one** action or query, and returns a resource.
2. Actions are single-purpose classes that own their transaction, dispatch their
   events, and write their audit entries.
3. A module may read another module's actions, queries, resources and models —
   never write to another module's tables.
4. `Audit`, `Provenance` and `Support` are foundation modules and may not depend
   on feature modules.
5. **No module names a specific local level, ward number, party or person.**

### Database-per-tenant
Each municipality gets its own PostgreSQL database in the same cluster, plus one
central database for national data and accounts. Built as a thin in-house layer
(~no third-party tenancy package) after a deliberate spike:

- `TenantManager`, `CreateTenantDatabase`, `MigrateTenant`, `DropTenantDatabase`,
  `SyncTenantReferenceData`
- A `tenants` registry in central, and `ResolveTenant` middleware that turns a
  slug path in the URL into a database connection
- Four PostgreSQL roles with different grants: `hw_owner` (migrations only),
  `hw_app` (DML, no UPDATE/DELETE on append-only tables), `hw_provisioner`
  (CREATEDB, CLI only), `hw_backup` (read-only, and granted nothing at all on
  the encrypted affiliation tables)
- A municipality whose schema is behind the deployed code answers 503 **on its
  own**, without taking the others down

### Why not one database with a `tenant_id` column
Because the failure mode of a forgotten `where tenant_id = ?` is "one
municipality's unapproved reports leak into another's page", and in a civic
platform during an election year that is not a bug, it is the end of the
project. Separate databases make the mistake impossible rather than
test-detectable.

### Cross-tenant reads without cross-tenant queries
Looping over tenant databases inside a request handler is prohibited. So:
- Every change to an office holding or an issue writes a **tenant outbox event
  in the same transaction**.
- A queued job drains the outbox idempotently into central's `public_entities`
  and `user_issue_index`.
- "My reports", the sitemap, and published-path generation are therefore one
  query against central, however many municipalities a person has reported in.
- Those indexes are treated as caches — `hw:issues:reindex` and
  `hw:index:rebuild` rebuild them from the tenants, and the detail endpoint
  always re-checks ownership in the municipality that owns the record.

### Caching
Public pages are prerendered and served from Cloudflare — **a normal page view
never touches Laravel.** Imports, outbox drains and deploys send HMAC-signed
cache-tag signals to the web tier's `/api/revalidate`, so a changed page
refreshes on its next request rather than when a timer expires.

---

## 6. The engineering problems worth talking about

These are the parts that make good interview material.

### 6.1 Provenance as a schema, not a disclaimer
Eight source types with authority ranks 1–10. A `source_links` table records
which source asserts which *field* (`field_path`, `asserted_value`), not just
which source relates to which record. When two sources disagree, a
`fact_conflicts` row preserves **both** sides and the evidence page renders them
both. A candidate's own statement is never stored as though it were an
independently verified fact — it is stored as a claim with an authority rank of
its own.

### 6.2 "We don't know" as a first-class state
A ward page that shows three of seven representatives tells a citizen something
false about their own ward. So:
- `v_current_seats` is a view that returns `held`, `vacant` **or**
  `not_verified`, never a missing row.
- A vacancy and an unverified seat get different card treatments, and neither
  pretends to be a person.
- The demonstration dataset is designed as the product argument: wards 1, 5, 9…
  are fully verified; 2, 6, 10… have a *verifiably vacant* reserved seat; 3, 7,
  11… have names with no source; 4, 8, 12… have nothing entered at all. Walking
  wards 1→4 in order is the whole pitch.

### 6.3 Conflict-of-interest enforcement in the database
The hardest requirement in the project is a governance one: *volunteers in Nepal
will be politically active, and that must not be a bar to contributing, but it
must change what they can do alone.*

- A staff member declares their own affiliation. Nobody declares for anyone
  else. An operator admin records having read it; re-declaring clears that
  review.
- Recusals in three scopes — party, person, admin unit. Anyone may add one to
  themselves; only an operator admin may lift one.
- The moderator and verifier roles require a declaration on file — **either
  answer**. Declaring an affiliation is not disqualifying; it makes your
  approvals require cross-affiliation confirmation from somebody of a different
  affiliation or none.
- `RecordModerationDecision` applies five rules in order, and is the only way a
  report's moderation state can change. An affiliated actor *proposes*, with
  what they propose written down; declining goes through the same gate.
- Recusals reach a report through the ward's current seats — because a report
  names nobody, the system has to infer the conflict from geography.
- Declaration details and recusal reasons are encrypted, hidden from model
  serialisation, absent from the audit trail, and the backup role has no grant
  on either table.
- `ModerationAuthority` holds those predicates and is read by *both* the state
  machine and the API, so the UI can never offer a decision the action would
  refuse.

### 6.4 Photographs that cannot leak before approval
- Upload is validated by **magic bytes**, never by filename or declared MIME.
  SVG is not in the allowed list.
- The browser downscales to 2,000 px before upload (`lib/downscale.ts`) — which
  saves the citizen's data *and* means GPS coordinates never leave the phone in
  the first place.
- `ProcessImage` re-encodes to WebP at two sizes and deletes the original, which
  is what actually removes EXIF.
- Everything lands on a **private** S3 disk and stays there. `PublishIssueMedia`
  copies variants to the public disk only when a moderator approves; a rejection
  deletes the public copies and keeps the private ones.
- Before approval, exactly two people may look: the moderator deciding it, and
  the citizen who sent it — each through a **streaming route that re-checks the
  session on every request**, rather than a signed URL that would outlive the
  decision.
- Both buckets are plain S3 disks, so R2 and MinIO differ only by environment
  variable, and local filesystem is the default in development.

### 6.5 Account enumeration, taken seriously
Sign-up is the application's own route rather than Fortify's, because Fortify's
422 on a taken address *is* the disclosure. The route:
- answers a taken address exactly as it answers a free one,
- emails the existing owner instead of telling the person asking,
- and **signs nobody in** — because a session cookie answers the question the
  identical 201 was there to avoid.

`POST /forgot-password` does the same. The behaviour is asserted three times
over in tests.

### 6.6 Deleting an account across N databases without distributed transactions
Deletion is a two-phase ledger, not a cascade:
1. One central transaction disables the account, drops its sessions, remember
   token, saved wards, reset tokens and index entries, and writes one row per
   municipality into `account_deletion_tenants`.
2. `EraseDeletedAccounts` works the ledger every five minutes and stamps a row
   only once that municipality's transaction has committed — so a crash
   **repeats** work rather than losing it, and one unreachable municipality does
   not hold up the others.
3. `hw:accounts:purge` removes the ledger row seven days later, and only once
   every municipality has reported back.

What happens to a report turns on whether anyone has ruled on it, not on its
state: nobody has → the citizen's text is erased in place and the report
archived (`issue_status_events` is append-only and no report can be deleted at
all); somebody has, or it is published → the reporter link goes and the text
stays.

And the retention rule has a second half most implementations would miss: a
reporter link is removed **90 days after the problem is resolved**, whether or
not its reporter ever asks to leave. `RecordLifecycleChange` sets
`reporter_link_purge_after` on a move to `resolved` and clears it on a move away,
so a report resolved → reopened → resolved again is measured from the *latest*
resolution.

### 6.7 Rate limiting at four levels
A report submission is checked against: 3 per ward per day (in the
municipality's own database), 5/hour and 20/day per person, and 15/40 per client
fingerprint (central cache) — plus a platform kill switch OR'd with a
per-municipality one, such that a municipality cannot undo a platform-wide
pause.

### 6.8 Tenant isolation as an executable test, not a review checklist
`TenantIsolationTest` runs every public endpoint, every queued job and the
importer against **two** municipalities in both directions and fails on any
cross-tenant data. It also fails on **any new route that nobody has
classified** as tenant-scoped or central — so you cannot merge a route without
deciding which it is.

### 6.9 Devanagari is not an afterthought
- Body text is 17px/1.65 because matras and conjuncts need the vertical room.
- Numbers render as Devanagari digits in Nepali content (वडा नं. ४), and BS
  dates appear alongside AD where people expect them.
- Devanagari and Latin are separate font faces with their own `unicode-range`,
  so an English page pulls ~69 KB of fonts and a Nepali one ~370 KB — and that
  cost is documented honestly rather than hidden.
- PostgreSQL has no Nepali stemmer, so search uses `pg_trgm` trigram GIN indexes
  over normalised alias columns, with NFC normalisation, nukta/chandrabindu
  stripping and romanisation variants (`aa` → `a`).

### 6.10 Neutrality as CSS
- `tokens.css` is the only file in the frontend that contains a colour value.
- Five switchable palettes (`himal`, `sal`, `aaba`, `raat`, `kagaj`), chosen by
  one environment variable, applied as `data-theme`.
- **Deliberately not** red, green, saffron or royal blue as an accent in any
  palette, because those read as party or flag colours.
- Identical templates for everyone: no party colours, no ordering advantage, no
  emphasis that depends on who a person is.
- Accessibility is checked twice: axe over 17 pages × 5 palettes in headless
  Chromium, *and* a browser-free unit test that computes the contrast of every
  text pair in `tokens.css`.

### 6.11 A security review that was allowed to find things
A full v0.2 security review walked both threat checklists row by row —
and treated **"a control that was only ever an intention" as a finding**, on the
grounds that a checklist listing controls nobody built is worse than no
checklist, because it reads as assurance. Five findings, four fixed in the same
release:

- `F-01` the public site had no CSP at all (the admin host did) — fixed, with a
  documented deviation: `script-src 'unsafe-inline'` instead of a nonce, because
  asking Next.js for a nonce makes all 19 prerendered public pages dynamic, and
  prerendering is what makes the site usable on a slow phone connection. The
  cheap directives are all tight (`object-src 'none'`, `base-uri 'none'`,
  `frame-ancestors 'none'`).
- `F-02` no test asserted staff routes were authorised. Authorisation was sound —
  all 22 staff routes refused the wrong caller — but it lived in three different
  layers depending on the route. The fix is deliberately *not* "assert every
  route has a policy object" (which passes for a policy returning `true`), but a
  classification test that calls each route as somebody lacking that authority.
- `F-03` audit events lacked request IDs. `F-04` Dependabot was missing.
- `F-05` per-ward report velocity alerting — the one brigading control the spec
  documents and nothing implements. Ticketed, open, and listed as open.

---

## 7. Tech stack

**Backend** — PHP 8.4, Laravel 12, Fortify (auth + TOTP), Sanctum (cookie
sessions), `pragmarx/google2fa`, Pest 3, Larastan, Pint

**Database** — PostgreSQL 17 with PostGIS, `pg_trgm`, `btree_gist`, `citext`;
48 tables across central and tenant schemas; 32 migrations; expand → migrate →
contract

**Frontend** — Next.js 15 (App Router, React Server Components), React 19,
TypeScript strict, Tailwind CSS v4 (CSS-first `@theme`), shadcn/ui + Radix,
Vitest, Playwright + axe-core

**Infrastructure** — Docker Compose, Portainer CE on a single Oracle A1 server,
Caddy, GitHub Actions, GHCR, Cloudflare (CDN/WAF/Turnstile), Cloudflare R2 or
MinIO, Mailpit, Sentry

**Practices** — build-once-promote-the-artifact (staging and production from one
image), conventional commits, branch-per-task with requirement IDs in every PR,
ADR log, CODEOWNERS, Dependabot, `composer audit` + `pnpm audit` in CI

---

## 8. Numbers

| | |
|---|---|
| Commits | 173 |
| Contributors | 3 |
| Backend PHP | ~33,000 lines across 373 files |
| Backend tests | **567 test cases** in 61 files (~13,500 lines) |
| Frontend | ~17,000 lines of TypeScript/TSX across 150 files |
| Frontend tests | 196 cases in 23 files, plus an axe pass over 17 pages × 5 palettes |
| REST endpoints | 45 under `/api/v1` |
| Next.js routes | 29 pages (22 public/account, 7 staff) |
| Database tables | 48 · 32 migrations · central + per-tenant |
| Laravel modules | 14, with boundaries enforced by architecture tests |
| Artisan commands | 16 operational commands |
| Specification | ~12,300 lines of numbered docs, 146 requirement IDs, 93 decision records |
| Running cost target | **under €20/month** |

*(Test counts are `it(`/`test(` declarations, so dataset-driven tests run more
cases than that.)*

---

## 9. Process

This is worth a paragraph on its own, because the documentation *is* part of the
engineering:

- **16 numbered specification documents** — constraints, civic domain research,
  SRS, data model, architecture, roadmap, UX spec, tenancy & identity, demo
  dataset, current state, security review.
- **93 decision records**, newest last, each stating the decision, the
  alternatives and the revisit trigger. "Boring technology" is enforced:
  anything that would add a service must show its revisit trigger before it is
  introduced (e.g. Meilisearch only at >50 published local levels or p95 search
  latency >300 ms).
- **A `14_CURRENT_STATE.md` that is updated every release** and says plainly what
  is *not* built. There is no real data. There is no production environment. The
  Nepali UI copy is a draft pending a native speaker. The licence is undecided.
  That honesty is the point: the same instinct that puts `not_verified` on a ward
  page puts "not built" in the status doc.
- **A generated backlog** (`tools/backlog/build_backlog.py`) — not hand-edited —
  with task IDs that appear in branch names, commit messages and PR descriptions.
- **Festival-aware planning.** The delivery calendar moves around Dashain and
  Tihar, because the team and the users are in Nepal.
- **AI-assisted development** — a meaningful share of the implementation was
  driven through Claude Code against the specification documents, with the specs,
  the architecture tests and the isolation suite acting as the contract. The
  documentation-first workflow is what made that tractable.

---

## 10. Status and roadmap

**Shipped:** v0.1 Ward Pages (Nov 2026) · v0.2 Citizen Accounts & Issue
Reporting (Dec 2026)

**Running:** staging at `hw.jayshyampatel.com.np`, demonstration dataset seeded —
four invented municipalities inside real provinces and districts, 63 wards, all
four seat states. Nothing in the codebase names a real local level, because the
pilot municipality is deliberately still unchosen.

**Next:** v0.3 map & stabilisation · v0.4 data tools & second municipality ·
v0.5 incumbent promise tracker · v0.6 elections & candidate readiness ·
**v1.0 Election MVP, targeted ~9 weeks before local terms expire on 13 May
2027** · v1.2 a retrieval-based civic assistant, funding-gated.

**Open and stated as open:** no real geography imported yet, no production
environment, no transactional mail provider, Nepali copy unreviewed, licence
undecided, and the per-ward brigading alert from the security review.

---

## 11. What I'd tell an interviewer I learned

- **Writing the specification first is what made the build fast, not what slowed
  it.** 12,000 lines of numbered docs sound like overhead for a three-person
  team; in practice the requirement IDs are what let work be handed between
  people (and to an AI agent) without re-deriving context every session.
- **Put invariants in the database.** An exclusion constraint on
  `office_holdings` makes two simultaneous holders of one seat *impossible*; an
  application check makes it *unlikely*. Several of those constraints caught real
  mistakes during development.
- **Separate databases beat a `tenant_id` column** when the cost of a leak is
  existential rather than embarrassing.
- **Design the honest state.** `not_verified` was more product work than any
  feature, and it is the thing that makes the platform defensible.
- **A checklist of controls nobody built is worse than no checklist.** Auditing
  my own threat model and recording the gaps as findings was the most useful
  single day of the project.
- **Constraints clarify.** €20/month, one server, 45 person-hours a week and an
  election deadline removed every argument about microservices before it started.

---

## 12. Copy variants for the site

**Meta description (155 chars):**
> Hamro Ward — a neutral civic-information platform for Nepal. Who represents
> your ward, on whose authority, and what happens when you report a problem.

**Skills to tag:** Laravel · PHP · PostgreSQL · PostGIS · Multi-tenancy ·
Next.js · React · TypeScript · Tailwind · Docker · CI/CD · REST API design ·
Database design · Security · Accessibility (WCAG 2.1 AA) · i18n/l10n · Civic tech

**Résumé bullets:**
- Architected and led a civic-information platform for Nepal: Laravel 12 modular
  monolith, Next.js 15 RSC frontend, **database-per-tenant PostgreSQL** across
  48 tables — 567 backend and 196 frontend tests, built to run on one server for
  under €20/month.
- Designed a provenance model (8 source types with authority ranks, field-level
  source links, preserved source conflicts) and a three-state seat model that
  renders "not yet verified" with the same weight as a confirmed fact.
- Implemented conflict-of-interest governance in the database: self-declared
  affiliations, three-scope recusals, and a moderation state machine requiring
  cross-affiliation confirmation, with the same predicates read by both the API
  and the UI so no screen can offer a decision the action would refuse.
- Built a privacy-first media pipeline — magic-byte validation, client-side
  downscaling so GPS never leaves the device, server-side re-encode to strip
  EXIF, private-until-approved storage, session-checked streaming instead of
  signed URLs.
- Ran a full threat-model review of my own release, treating unimplemented
  documented controls as findings; fixed a missing public CSP, added an
  authorisation-coverage test over 22 staff routes, and shipped the remaining gap
  as a tracked, publicly stated issue.
- Achieved WCAG 2.1 AA with Devanagari-first typography, verified by axe across
  17 pages × 5 palettes plus a browser-free contrast test over every token pair.

---

## 13. Suggested screenshots

In this order, they tell the story without a word of explanation:

1. A ward page with every seat held and verified.
2. The same layout with a **verifiably vacant** reserved seat.
3. The same layout reading **"not yet verified"** — the shot that explains the
   whole project.
4. The evidence page showing two sources that disagree, both preserved.
5. The four-step report form, mid-flow, in Nepali.
6. The moderation review screen with a decision blocked and the reason shown.
7. The same ward page in `raat` and `kagaj` — one environment variable apart.
