<?php

declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| Citizen reports (FR-ISS-01..10, docs/12 §12.3)
|--------------------------------------------------------------------------
|
| The numbers behind the submission endpoint: how often one person may
| report, how an anonymous client is counted, and how precisely a location is
| shown to the public.
|
| These are limits, not settings. An operator admin changes the kill switch
| and the reporting scope at runtime through the settings tables (§12.4);
| these need a deploy, because a rate limit that could be raised from a
| screen is a rate limit that will be raised during an incident.
*/

return [

    /*
    | Per-person limits (§12.3). Two windows, because they answer different
    | questions: the hourly one stops a burst, the daily one stops a campaign.
    |
    | Both count across every municipality — one person reporting a pothole
    | where they live and a streetlight where they work is one person — which
    | is why they are counted in the central cache rather than in a tenant
    | database. See IssueRateLimits for what that costs.
    */
    'per_user' => [
        'per_hour' => (int) env('ISSUES_PER_USER_PER_HOUR', 5),
        'per_day' => (int) env('ISSUES_PER_USER_PER_DAY', 20),
    ],

    /*
    | Per person, per ward, per day (§12.3). Counted in the municipality's own
    | database, where the reports are, so this one is exact and survives a
    | cache flush.
    */
    'per_ward_per_day' => (int) env('ISSUES_PER_WARD_PER_DAY', 3),

    /*
    | The backstop (§12.3, NFR-PRV-02): a limit on the client rather than the
    | account, for the case of many accounts behind one browser.
    |
    | Deliberately looser than the per-person limit. A fingerprint is IP plus
    | user agent, and in Nepal a whole office, campus or neighbourhood can sit
    | behind one address — so this must be a ceiling on abuse, not a cap on a
    | household. It cannot be the main limit; the account is.
    */
    'per_fingerprint' => [
        'per_hour' => (int) env('ISSUES_PER_FINGERPRINT_PER_HOUR', 15),
        'per_day' => (int) env('ISSUES_PER_FINGERPRINT_PER_DAY', 40),
    ],

    /*
    | The salt for client fingerprints, rotated every 30 days (NFR-PRV-02).
    |
    | A fingerprint exists to answer "is this the same client as an hour ago?"
    | and nothing else. Hashing without a salt would make it a lookup table —
    | anyone with the hash and a list of addresses could invert it — and
    | hashing with a FIXED salt would make it a permanent pseudonym for a
    | household. Rotating the salt means an old fingerprint stops matching a
    | new one, which is the point: the data ages out of usefulness on its own.
    |
    | Null falls back to APP_KEY, so there is nothing to configure for this to
    | be safe; set it only to rotate the window independently.
    */
    'fingerprint' => [
        'salt' => env('ISSUES_FINGERPRINT_SALT'),
        'rotation_days' => 30,
    ],

    /*
    | What the receipt promises (FR-ISS-04, docs/09 §5.5: "It will appear
    | after review, usually within 24 hours"). Returned by the endpoint rather
    | than written into the web tier's copy, so the promise and the moderation
    | rota can be changed in one place.
    */
    'review_hours' => (int) env('ISSUES_REVIEW_HOURS', 24),

    /*
    | How many approved reports a ward page lists at once.
    */
    'page_size' => 20,

    /*
    | Public coordinate precision (FR-ISS-09).
    |
    | `approximate` rounds to three decimal places. At Nepal's latitudes that
    | is a cell about 111 m north-south and 98 m east-west — the "about 100 m"
    | the requirement asks for — and it is a GRID, not a jitter: the same
    | point always rounds to the same cell, so repeated reads cannot be
    | averaged back to the original the way a random offset can.
    */
    'approximate_decimals' => 3,

    /*
    |--------------------------------------------------------------------------
    | What a reader may do about a published report (FR-ISS-13, FR-ISS-14)
    |--------------------------------------------------------------------------
    |
    | Neither needs an account. One client can flag or confirm one report
    | once, whatever these say; these bound how many reports it can do it to.
    |
    | `per_address_per_report` is the one that counts an address rather than
    | a client, and it is above 1 because a mobile network or an office puts
    | many real neighbours behind one address.
    |
    */

    'flags' => [
        'per_client_per_hour' => (int) env('FLAGS_PER_CLIENT_PER_HOUR', 5),
        'per_client_per_day' => (int) env('FLAGS_PER_CLIENT_PER_DAY', 15),
        'per_address_per_report' => (int) env('FLAGS_PER_ADDRESS_PER_REPORT', 5),
        'max_details_length' => 1000,
    ],

    'confirmations' => [
        'per_client_per_hour' => (int) env('CONFIRMATIONS_PER_CLIENT_PER_HOUR', 20),
        'per_client_per_day' => (int) env('CONFIRMATIONS_PER_CLIENT_PER_DAY', 60),
        'per_address_per_report' => (int) env('CONFIRMATIONS_PER_ADDRESS_PER_REPORT', 10),
    ],

];
