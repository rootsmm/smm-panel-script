<?php
// Copy this file to config.php and change the values. Keep config.php and the data folder outside the public folder.
return [
    'name' => 'My SMM Panel',

    // Any provider with the standard API v2. This one is a practice server: it answers like a real panel and nothing is ordered.
    'provider_url' => 'https://rootsmm.com/api/test',
    'provider_key' => 'test',

    'markup' => 1.5, // you sell at 1.5 times the provider's price

    'admin_password' => '', // at least 12 characters. The admin page stays closed until you set it
    'admin_totp' => '',     // optional second factor for the admin page: "php cron.php totp" prints a new secret

    'payment_note' => 'Write here how customers pay you. You add the amount to their balance on the admin page.',

    'database' => __DIR__ . '/data/panel.sqlite',
];
