<?php

return [

    /*
    | Jacob's own day. "Today" on an entry is the date where he is, not UTC.
    */
    'timezone' => env('FINANCES_TIMEZONE', 'America/Toronto'),

    /*
    | Where files linked to transactions are kept. Never a public disk: these
    | are statements and receipts, served only through a signed-in route.
    */
    'files_disk' => env('FILES_DISK', 'local'),

];
