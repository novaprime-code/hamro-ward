# Hamro Ward — v0.2 Security Review

`HW-E01-F06-T01` · walked 23 Dec 2026 · against `761cac3`

The two checklists this release is measured against are `06` §19.2 (controls
by threat) and `12` §16 (security additions for tenancy and identity). Every
row of both is below with what was actually found in the code, and the
findings are in §3 with a severity and what happened to each.

A row marked **holds** means a control was found working and there is a test
or a database constraint that will say so again next week. A row that only
described an intention has been treated as a finding, even where the
intention was reasonable: a checklist that lists controls nobody built is
worse than one that is honest, because it is read as assurance.

---

## 1. `06` §19.2 — controls by threat

| Threat | Control as written | Found |
|---|---|---|
| Spoofing | Staff two-factor auth | **Holds.** `AuthenticateForHost` refuses any admin-host request from an account with no `two_factor_confirmed_at`, except the enrolment routes themselves. Asserted for an operator admin in `StaffAuthorizationTest`. |
| Spoofing | No shared accounts | **Holds** by construction: a staff account is a person with a declaration (`D-002`) and memberships are per person. |
| Spoofing | HMAC on internal calls | **Holds.** `DispatchRevalidation` signs the revalidation call; the web tier verifies with a timing-safe comparison. |
| Tampering | Append-only audit tables | **Holds, in the database.** `audit_events`, `issue_status_events` and `moderation_decisions` each carry a trigger that raises on UPDATE and DELETE, at row and statement level, with `restrictOnDelete` on the parents. Not application-level: a bug cannot talk its way past it. |
| Tampering | Database constraints | **Holds.** Checked constraints on `users.status`, the paired audit subject, the approved-issue publication rule and others; several of them caught real mistakes during this release's work. |
| Tampering | Signed revalidation | **Holds**, as above. |
| Tampering | Content hash on source documents | **Holds.** Provenance stores the hash with the source. |
| Repudiation | `audit_events` with request IDs | **Was a finding — fixed.** See `F-03`. |
| Repudiation | Moderation decisions append-only | **Holds**, as above. |
| Information disclosure | Encrypted contact fields | **Holds.** |
| Information disclosure | Public resources never serialize private fields | **Holds.** The public resources are built key by key rather than from a model's attributes, and `TenantIsolationTest` calls every public endpoint against two municipalities and asserts no reporter identity in any of them. |
| Information disclosure | EXIF stripping | **Holds.** The media pipeline re-encodes and drops metadata; a test uploads a photograph with GPS in it and asserts the coordinates are gone. |
| Information disclosure | Coordinate rounding server-side | **Holds.** Rounded in SQL, in the resource, not in the client. |
| Information disclosure | `APP_DEBUG=false` | **Holds** where it counts: `config/app.php` defaults it to false, so a production environment that sets nothing is not in debug. `.env.example` sets it true, which is what a development example is for. |
| Denial of service | Cloudflare edge cache | Deployment, not code. Nineteen public pages are prerendered for it, which `F-01` had to be designed around. |
| Denial of service | Rate limits | **Holds**, in both tiers: named limiters on the API routes and a per-address limit in the web middleware. |
| Denial of service | Kill switch | **Holds.** Platform-wide and per municipality, and a paused municipality is paused whether or not it is published. |
| Denial of service | Upload size limits | **Holds**, with pixel limits beside them. |
| Denial of service | Single-concurrency heavy jobs | **Holds.** `withoutOverlapping` on the scheduled work. |
| Elevation of privilege | Policies on every staff route, **and a test that asserts it** | **Was a finding — fixed.** Authorization was sound; the test did not exist. See `F-02`. |
| Elevation of privilege | Role changes audited | **Holds.** |
| Elevation of privilege | Declaration gate | **Holds.** `ReviewAffiliationDeclaration` refuses a non-admin and refuses an admin reviewing their own declaration — the two-person rule, enforced in the action, so every caller gets it. |
| XSS | React escaping | **Holds.** |
| XSS | No `dangerouslySetInnerHTML` | **Holds.** Not one occurrence in the tree. |
| XSS | CSP with nonces | **Was a finding — fixed, with a deliberate difference.** See `F-01`. |
| Malicious files | Magic-byte validation | **Holds.** `ImageFile` decides from the bytes and never from the declared type. |
| Malicious files | Re-encoding, originals deleted | **Holds.** |
| Malicious files | No SVG uploads | **Holds.** The allowed list is JPEG, PNG, WebP and HEIC. |
| Supply chain | Lockfiles | **Holds.** |
| Supply chain | `composer audit` and `npm audit` in CI | **Holds.** Both jobs run one. `composer audit` caught a real advisory in a transitive dependency during this release. |
| Supply chain | Dependabot | **Was a finding — fixed.** See `F-04`. |
| Supply chain | Pinned base images | **Holds.** |

## 2. `12` §16 — tenancy and identity

| Threat | Control as written | Found |
|---|---|---|
| Tenant data leak via wrong connection | Architecture tests; `TenantIsolationTest` over two fixture tenants; no raw queries without a named connection | **Holds, and it is the strongest thing in the codebase.** Every `api.v1.*` route is classified as tenant-scoped or central by a test that fails when a new route is neither, and the isolation suite runs the endpoints against two municipalities in both directions. |
| Staff acting outside their tenant | Membership checked **before** switching databases | **Holds.** `ResolveStaffTenant` refuses a staff member with no live membership with a 404, so one municipality's staff cannot map another's. |
| Session confusion between citizen and staff | Host-only cookies with different names; guard per host; staff routes 404 on the public host | **Holds.** `hw_staff_session` and `hw_session`, chosen by host before any session starts, and `EnsureAdminHost` 404s the staff API elsewhere before authentication can admit it exists. |
| Credential stuffing / fake accounts | Login throttles, Turnstile on register and forgot-password, verification before reporting, per-user and per-IP limits | **Holds.** The disposable-domain blocklist `12` §16 marks optional is not built, which is what "optional" meant. |
| Account enumeration | Identical responses for register, forgot and resend | **Holds, and it is tested three times over.** A taken address gets the same 201 as a free one and the existing owner is emailed instead. |
| Mass political brigading | Per-ward report velocity alert to moderators | **Built** since this review, `HW-E14-F05-T01`. See `F-05`. |
| Provisioner credential abuse | Provisioner role only used by the CLI | **Holds.** |

## 3. Findings

### `F-01` — the public site had no Content-Security-Policy · **medium** · fixed

`06` §19.3 has specified a CSP for the public host since v0.1. The web
middleware applied `staffSecurityHeaders` on the admin host and nothing at all
anywhere else, so the site every citizen uses had no policy. The other
security headers — nosniff, referrer policy, `X-Frame-Options: DENY`, a
permissions policy — were being set for every response in `next.config.ts`,
which is why this was easy to miss: the headers looked present.

Fixed by `publicSecurityHeaders`, applied to every public branch of the
middleware, with a difference from §19.3 that is a decision and not an
oversight: `script-src` takes `'unsafe-inline'` rather than a per-request
nonce. Asking Next.js for a nonce turns every page that uses it into a
dynamically rendered page, and nineteen public pages — the landing page, every
municipality, every ward, every report — are prerendered so Cloudflare can
cache them, which is what makes the site usable on a phone on a slow
connection. The directives that cost nothing are all tight: `object-src
'none'`, `base-uri 'none'`, `form-action 'self'`, `connect-src 'self'`,
`frame-ancestors 'none'`, and `img-src` narrowed to the photograph bucket
where the deployment names one. Revisiting the nonce is `HW-E02-F07-T01`.

Verified in a browser over seven public pages: every response carries the
policy and none reports a violation or a page error. The accessibility gate,
which already walks seventeen pages, now also fails if one comes back without
a policy — the regression this finding was.

### `F-02` — no test asserted that staff routes are authorized · **medium** · fixed

§19.2 claims "a test asserts every staff route has a policy". No such test
existed. Authorization itself turned out to be sound — all twenty-two
`api.v1.staff.*` routes refuse the wrong caller — but it is enforced in three
different places depending on the route (middleware, controller, or the action
underneath), so nothing stood between a new staff route and shipping
unguarded.

Fixed by `StaffAuthorizationTest`, which is deliberately not the test that
sentence describes. Asserting that a route has a policy *object* would pass
for a policy that returns true and would fail for the places where the check
correctly lives in an action. Instead every staff route is classified by the
authority it needs and the classification is proved by calling the route as
somebody who lacks that authority. A new staff route is in no list and fails
the first assertion until somebody classifies it.

Two things the test found while being written, both now covered: the first
version took a 404 from `affiliations.review` as a refusal when an operator
admin got the same 404 — it was refusing because no declaration existed, not
because of the role — and the two tenant-settings routes turn out to have
different authority from each other, membership to read and operator admin to
write, refusing with 404 and 403 respectively. Both are correct; neither was
written down anywhere. Removing one authority check from a controller makes
the test fail, which was checked rather than assumed.

### `F-03` — `audit_events.request_id` was almost never populated · **low** · fixed

§19.2 lists request IDs on the audit trail under Repudiation. The column has
existed since v0.1, no middleware assigned an id, and two writes in the whole
application passed one — both of them imports passing a run id. Every other
audit row in the system had a null there, so "which request did this" could
not be answered for any of them.

Fixed with `AssignRequestId`, a `RequestId` singleton, and a default in
`RecordAuditEvent` so the correlation id reaches rows written several layers
below a controller without every caller remembering. The id comes back in
`X-Request-Id`. An inbound `X-Request-Id` is deliberately ignored: echoing the
caller's would let anybody write chosen text into an append-only table and
make two unrelated requests look like one. It stays null in queued jobs and
console commands, which have no request to correlate with.

### `F-04` — Dependabot was listed but not configured · **low** · fixed

§19.2 names Dependabot among the supply-chain controls. Both audit steps were
in CI; nothing was opening update pull requests for them to audit. Added
`.github/dependabot.yml` for Composer, npm and the Actions themselves, weekly
and grouped — a two-person project with thirty open update branches reviews
none of them.

### `F-05` — no per-ward report velocity alert · **medium** · **fixed 23 Dec 2026**

`12` §16 answers mass political brigading with "per-ward report velocity alert
to moderators". Nothing watches report velocity. A coordinated run of reports
against one ward arrives in the moderation queue as ordinary volume, and the
first person to notice is whoever is on the rota.

Not fixed here: it is a feature with a threshold that needs thinking about —
relative to a ward's own baseline, since a ward of 400 households and one of
9,000 do not share a number — and a place in the queue UI to surface it.
Ticketed as `HW-E14-F05-T01`. The mitigations §16 lists beside it are both
built: the relationship snapshot is on every report, and the per-tenant kill
switch is the escalation.

**Fixed on 23 December 2026**, shortly after this review and before Gate B
rather than at it. `hw:moderation:velocity` measures each ward hourly against
its own fortnight's average over a six-hour window, and open alerts arrive
with the queue itself (Phase AH). The threshold is relative, as this finding
asked, with absolute floors beneath it so that a quiet ward's second report
of the day does not wake the rota.

What this does not do: email anybody. The alert reaches a moderator when they
open the queue, which is what `HW-E14-F05-T01` asked for ("surfaced in the
moderation queue, not only by email") but means a municipality nobody opens
for a day is told nothing for a day. Out-of-band notification waits on the
rota being real (`HW-E14-F03-T02`), and is noted here so Gate B sees the
limit rather than only the fix.

At the time of this review this was the one finding that left a documented
control unbuilt at v0.2. There are now none.

## 4. What this review did not cover

Deployment-time controls are listed in `06` §19.1 and are not code: the
Cloudflare WAF and its IP ranges, the origin certificate, SSH configuration,
per-database roles and grants in production, R2 token scopes, and the
production `.env`. `HW-E02` owns those and the release checklist asserts
`APP_DEBUG=false` and no default secrets at tag time.

No penetration testing was done. This is a reading of the code against two
checklists, which is what the task asked for and is not the same thing.

## 5. Verification

Everything below was run against the reviewed tree, not reported from memory.

* API: Pint clean, PHPStan level 6 clean, full Pest suite green, `composer
  audit` reports no advisories.
* Web: ESLint clean, `tsc --noEmit` clean, Vitest green, production build
  compiles with the nineteen prerendered pages still prerendered.
* Accessibility gate: seventeen pages across five palettes, no violations, and
  every page carrying a Content-Security-Policy.
* `F-02`'s test was mutation-checked: removing the operator-admin gate from
  one controller makes it fail.
