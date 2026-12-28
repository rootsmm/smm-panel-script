<?php
// Run this every 5 minutes: php /path/to/cron.php
// It asks the provider about open orders, imports the service list every 6 hours and copies the database once a day.
namespace SmmPanel;

if (PHP_SAPI !== 'cli') exit;
require __DIR__ . '/src/Panel.php';

if (($argv[1] ?? '') === 'totp') {
    $secret = implode('', array_map(fn () => 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567'[random_int(0, 31)], range(1, 32)));
    exit("Put this in config.php as admin_totp and add it to your authenticator app:\n$secret\n");
}

$panel = new Panel(require getenv('PANEL_CONFIG') ?: __DIR__ . '/config.php');
$lock = fopen($panel->config['database'] . '.lock', 'c');
if (!flock($lock, LOCK_EX | LOCK_NB)) exit("The last run has not finished\n");

$failed = 0;
foreach ([
    'open orders asked' => fn () => $panel->updateOrders(),
    'services imported' => fn () => (int) $panel->meta('synced_at') < time() - 6 * 3600 ? $panel->syncServices() : 'not due',
    'backup' => fn () => $panel->meta('backup_day') !== date('Y-m-d') ? ($panel->backup() ?? 'done') : 'not due',
] as $what => $job) {
    try { echo "$what: ", $job(), "\n"; } catch (\Throwable $e) { $failed = 1; fwrite(STDERR, "$what: {$e->getMessage()}\n"); }
}
exit($failed);
