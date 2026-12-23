<?php

declare(strict_types=1);

return [

    /*
    |--------------------------------------------------------------------------
    | How often one client may send a correction (FR-COR-02)
    |--------------------------------------------------------------------------
    |
    | Lower than the report limits, and counted mainly by fingerprint rather
    | than by account, because a correction does not need an account at all
    | (docs/05 §8.3) — so the connection is usually the only thing there is to
    | count. Somebody reading a municipality's pages and finding several real
    | mistakes in one sitting is exactly who this feature is for, which is why
    | the hourly figure is not 1.
    |
    | The per-day figure for a signed-in person is separate and higher: an
    | account is a weaker thing to borrow than a connection, and a reader who
    | has made one has already told us who they are.
    |
    */

    'per_fingerprint' => [
        'per_hour' => (int) env('CORRECTIONS_PER_CLIENT_PER_HOUR', 5),
        'per_day' => (int) env('CORRECTIONS_PER_CLIENT_PER_DAY', 15),
    ],

    'per_user' => [
        'per_day' => (int) env('CORRECTIONS_PER_USER_PER_DAY', 30),
    ],

    /*
    |--------------------------------------------------------------------------
    | The longest a correction may be
    |--------------------------------------------------------------------------
    |
    | docs/05 §8.3 says 2,000 characters, and the database CHECK says the
    | same. This is here so the validation message and the form's counter can
    | agree with both without a third number written somewhere.
    |
    */

    'max_message_length' => 2000,

];
