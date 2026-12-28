<?php
// php tests/run.php : starts a pretend provider and the panel on free ports, then checks money, orders, pages and the API.
use SmmPanel\{Panel, Problem};

$dir = sys_get_temp_dir() . '/panel-test-' . bin2hex(random_bytes(4));
mkdir($dir);
$free = function () { $s = stream_socket_server('tcp://127.0.0.1:0'); $n = (int) substr(strrchr(stream_socket_get_name($s, false), ':'), 1); fclose($s); return $n; };
[$a, $b] = [$free(), $free()];
file_put_contents("$dir/config.php", '<?php return ' . var_export(['name' => 'Test <Panel>', 'provider_url' => "http://127.0.0.1:$a/", 'provider_key' => 'secret', 'markup' => 1.5,
    'admin_password' => 'a long admin password', 'admin_totp' => 'GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ', 'payment_note' => 'Pay by hand', 'database' => "$dir/data/panel.sqlite"], true) . ';');
putenv("STATE=$dir/state.json"); putenv("PANEL_CONFIG=$dir/config.php");
$run = fn (array $cmd) => proc_open($cmd, [['pipe', 'r'], ['file', "$dir/out.log", 'a'], ['file', "$dir/out.log", 'a']], $pipes);
$servers = [$run([PHP_BINARY, '-S', "127.0.0.1:$a", __DIR__ . '/provider.php']), $run([PHP_BINARY, '-S', "127.0.0.1:$b", '-t', __DIR__ . '/../public'])];
register_shutdown_function(fn () => array_map('proc_terminate', $servers));
foreach ([$a, $b] as $port) for ($i = 0; $i < 100 && !@fsockopen('127.0.0.1', $port); $i++) usleep(50000);

$n = 0;
$same = function (mixed $got, mixed $want, string $what) use (&$n) { $n++; if ($got !== $want) { fwrite(STDERR, "FAILED: $what\n  got  " . var_export($got, true) . "\n  want " . var_export($want, true) . "\n"); exit(1); } };
$says = function (callable $f): string { try { $f(); return 'nothing'; } catch (Problem $e) { return $e->getMessage(); } };
$state = function (?array $orders = null) use ($dir) { $s = json_decode(file_get_contents("$dir/state.json"), true); if ($orders !== null) { $s['orders'] = $orders + $s['orders']; file_put_contents("$dir/state.json", json_encode($s)); } return $s; };

require __DIR__ . '/../src/Panel.php';
$panel = new Panel(require "$dir/config.php");
$balance = fn (int $u) => $panel->user($u)['balance'];
$last = fn (int $u) => $panel->orders($u)[0];

// services: other types and free rows are left out
$same($panel->syncServices(), 3, 'services imported');
$same($panel->rate($panel->service(1)), 1350000, 'price is cost times markup');

// customers
$u = $panel->register('Buyer@example.com', 'correct horse');
$same($says(fn () => $panel->register('buyer@example.com', 'something else')), 'This email is already registered', 'one account for one address');
$same($says(fn () => $panel->register('x', 'something else')), 'This email address does not look right', 'bad address');
$same($says(fn () => $panel->register('b@example.com', 'short')), 'The password needs at least 8 characters', 'short password');
$same($panel->login('buyer@example.com', 'correct horse', '1.1.1.1'), $u, 'login');
for ($i = 0; $i < 9; $i++) $same($says(fn () => $panel->login('buyer@example.com', 'wrong', "2.2.2.$i")), 'Wrong email or password', 'wrong password');
$says(fn () => $panel->login('buyer@example.com', 'wrong', '2.2.3.1'));
$same($says(fn () => $panel->login('buyer@example.com', 'correct horse', '3.3.3.3')), 'Too many tries. Wait 15 minutes', 'guessing is stopped');

// amounts
$same([Panel::micro('12.5'), Panel::micro('0.000001'), Panel::micro('-3')], [12500000, 1, -3000000], 'amounts are read exactly');
foreach (['', '1,5', '1e3', '0x10', '1.1234567'] as $bad) $same($says(fn () => Panel::micro($bad)), 'Write the amount like 12.50', "amount $bad");
$same($says(fn () => $panel->credit($u, '-1', '')), 'Unknown customer, or the balance would go below zero', 'no negative balance');
$same($says(fn () => $panel->credit(999, '1', '')), 'Unknown customer, or the balance would go below zero', 'unknown customer');
$panel->credit($u, '5', 'Paid by bank');
$same($balance($u), 5000000, 'credit');

// an order, then Partial: the missing part comes back once
$link = 'https://www.instagram.com/p/abc';
$id = $panel->order($u, 1, $link, '1000');
$same([$balance($u), $last($u)['status'], $last($u)['provider_order']], [3650000, 'Pending', '700'], 'order placed and charged');
$panel->updateOrders();
$state(['700' => ['status' => 'Partial', 'remains' => '400', 'start_count' => '10']]);
$panel->updateOrders(); $panel->updateOrders();
$same([$balance($u), $last($u)['status'], $last($u)['remains']], [4190000, 'Partial', 400], 'partial refund, once');

$panel->order($u, 1, $link, '1000');
$state(['701' => ['status' => 'In progress', 'remains' => '900', 'start_count' => '55']]); $panel->updateOrders();
$same([$last($u)['status'], $last($u)['start_count'], $last($u)['remains']], ['In progress', 55, 900], 'progress');
$state(['701' => ['status' => 'Canceled', 'remains' => '900']]); $panel->updateOrders(); $panel->updateOrders();
$same([$balance($u), $last($u)['status']], [4190000, 'Canceled'], 'canceled order is paid back in full, once');
$panel->order($u, 1, $link, '10'); $state(['702' => ['status' => 'Completed', 'remains' => '0']]); $panel->updateOrders();
$same([$balance($u), $last($u)['status']], [4176500, 'Completed'], 'completed order keeps the money');

// refused, and no answer
$same($says(fn () => $panel->order($u, 4, $link, '100')), 'This service is not available right now. You were not charged', 'refused order');
$same($balance($u), 4176500, 'a refused order costs nothing');
$adds = fn () => count(array_keys($state()['calls'], 'add'));
$before = $adds(); $id = $panel->order($u, 5, $link, '100');
$same([$adds() - $before, $last($u)['status'], $balance($u)], [1, 'Check', 4026500], 'an order without an answer is not sent twice and waits for the admin');
$same(count($panel->overview()['check']), 1, 'the admin sees it');
$panel->resolve($id, ''); $same([$balance($u), $last($u)['status']], [4176500, 'Canceled'], 'not found at the provider: paid back');
$same($says(fn () => $panel->resolve($id, '')), 'This order is not waiting for a check', 'only once');
$id = $panel->order($u, 5, $link, '100'); $panel->resolve($id, '888'); $same($last($u)['provider_order'], '888', 'found at the provider');

// bad input
foreach (['', '9', '10001', '1.5', '-10', '1e2', '10 '] as $bad) $same(str_starts_with($says(fn () => $panel->order($u, 1, $link, $bad)), 'The quantity'), $bad !== '10 ', "quantity '$bad'");
foreach (['', 'javascript:alert(1)', 'https://', 'a b', str_repeat('a', 41)] as $bad) $same($says(fn () => $panel->order($u, 1, $bad, '10')), 'Incorrect link', "link '$bad'");
$same($says(fn () => $panel->order($u, 2, $link, '10')), 'Incorrect service ID', 'a service that is not on sale');
$same($says(fn () => $panel->order($u, 1, $link, '10000')), 'Not enough funds on balance', 'not enough money');

// eight orders at the same moment, money for one
$v = $panel->register('race@example.com', 'correct horse'); $panel->credit($v, '2', '');
$code = 'require $argv[1]; $p = new SmmPanel\Panel(require $argv[2]); try { $p->order((int) $argv[3], 1, "https://a.example/x", "1000"); } catch (SmmPanel\Problem) {}';
$jobs = array_map(fn () => $run([PHP_BINARY, '-r', $code, __DIR__ . '/../src/Panel.php', "$dir/config.php", (string) $v]), range(1, 8));
foreach ($jobs as $j) while (proc_get_status($j)['running']) usleep(20000);
$same([$balance($v), count($panel->orders($v))], [650000, 1], 'only one of eight simultaneous orders goes through');

// six scheduled jobs at the same moment, one refund
$id = $panel->order($u, 1, $link, '1000'); $before = $balance($u); $state([$last($u)['provider_order'] => ['status' => 'Partial', 'remains' => '500']]);
$code = 'require $argv[1]; (new SmmPanel\Panel(require $argv[2]))->updateOrders();';
$jobs = array_map(fn () => $run([PHP_BINARY, '-r', $code, __DIR__ . '/../src/Panel.php', "$dir/config.php"]), range(1, 6));
foreach ($jobs as $j) while (proc_get_status($j)['running']) usleep(20000);
$same($balance($u) - $before, 675000, 'simultaneous jobs pay back once');

// the ledger explains every balance
foreach ([$u, $v] as $x) $same(array_sum(array_column($panel->ledger($x), 'delta')), $balance($x), 'the ledger adds up to the balance');

// second factor: the test value of RFC 6238
$same(Panel::totp('GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ', 1), '287082', 'authenticator code');
$code = Panel::totp('GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ', intdiv(time(), 30));
$same($says(fn () => $panel->admin('a long admin password', '000000', '9.9.9.1')), 'Wrong password or code', 'admin without the code');
$same($says(fn () => $panel->admin('wrong', $code, '9.9.9.1')), 'Wrong password or code', 'admin with a wrong password');
$same($says(fn () => $panel->admin('a long admin password', $code, '9.9.9.1')), 'nothing', 'admin login');
$same($says(fn () => (new Panel(['admin_password' => ''] + $panel->config))->admin('', '', '9.9.9.2')), 'Set an admin_password of at least 12 characters in config.php first', 'no password set: closed');

// pages
$jar = "$dir/cookies"; $http = function (string $path, ?array $post = null, bool $follow = true) use ($b, $jar) {
    $c = curl_init("http://127.0.0.1:$b$path");
    curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => true, CURLOPT_COOKIEJAR => $jar, CURLOPT_COOKIEFILE => $jar, CURLOPT_FOLLOWLOCATION => $follow] + ($post === null ? [] : [CURLOPT_POSTFIELDS => http_build_query($post)]));
    $body = curl_exec($c); $status = curl_getinfo($c, CURLINFO_RESPONSE_CODE); unset($c); return [$status, $body];
};
$token = function (string $path) use ($http) { preg_match('/name="csrf" value="([0-9a-f]+)"/', $http($path)[1], $m); return $m[1] ?? ''; };
[$status, $home] = $http('/'); $same([$status, str_contains($home, 'Instagram Likes'), str_contains($home, '$1.35'), str_contains($home, 'Other <b>'), str_contains($home, 'Test <Panel>')], [200, true, true, false, false], 'price list, escaped');
$same($http('/nothing')[0], 404, 'unknown page');
$same($http('/register', ['email' => 'web@example.com', 'password' => 'correct horse'])[0], 422, 'a form without its token is refused');
$t = $token('/register'); $same($http('/register', ['csrf' => $t, 'email' => 'web@example.com', 'password' => 'correct horse'])[0], 200, 'sign up');
$w = $panel->users('web@')[0]['id']; $panel->credit($w, '10', '');
$t = $token('/order?service=1'); [$status, $body] = $http('/order', ['csrf' => $t, 'service' => 1, 'link' => 'https://a.example/"><script>alert(1)</script>', 'quantity' => 100]);
$same([$status, str_contains($body, 'was placed'), str_contains($body, '<script>alert')], [200, true, false], 'order from the page, link escaped');
$same(str_contains($http('/funds')[1], '$9.865'), true, 'balance page');
$same(str_contains($http('/admin')[1], 'Orders to check'), false, 'customers do not see the admin page');
$t = $token('/admin'); $same($http('/admin', ['csrf' => $t, 'do' => 'credit', 'user' => $w, 'amount' => '100'])[0] === 200 && $balance($w) === 9865000, true, 'a customer cannot add money');
$t = $token('/admin'); $same(str_contains($http('/admin', ['csrf' => $t, 'do' => 'login', 'password' => 'a long admin password', 'code' => Panel::totp('GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ', intdiv(time(), 30))])[1], 'Provider balance: 100.50'), true, 'admin page');
$t = $token('/admin'); $http('/admin', ['csrf' => $t, 'do' => 'credit', 'user' => $w, 'amount' => '1.5', 'note' => 'bank']); $same($balance($w), 11365000, 'the admin adds money');

// API v2
$t = $token('/account'); preg_match('/<code>([0-9a-f]{40})<\/code>/', $http('/account', ['csrf' => $t])[1], $m); $key = $m[1];
$api = function (array $in) use ($http, $key) { return json_decode($http('/api/v2', $in + ['key' => $key])[1], true); };
$same($api(['key' => 'nope', 'action' => 'balance']), ['error' => 'Invalid API key'], 'wrong key');
$same($api(['action' => 'balance']), ['balance' => '11.365000', 'currency' => 'USD'], 'balance');
$same([count($s = $api(['action' => 'services'])), $s[0]['rate']], [3, '1.350000'], 'services');
$o = $api(['action' => 'add', 'service' => 1, 'link' => $link, 'quantity' => 1000])['order'];
$same($api(['action' => 'status', 'order' => $o]), ['charge' => '1.350000', 'start_count' => '', 'status' => 'Pending', 'remains' => '1000', 'currency' => 'USD'], 'status');
$same(array_keys($api(['action' => 'status', 'orders' => "$o,1"])), [$o, 1], 'several orders');
$same($api(['action' => 'status', 'order' => 1]), ['error' => 'Incorrect order ID'], "another customer's order");
$same($api(['action' => 'add', 'service' => 1, 'link' => $link, 'quantity' => 1]), ['error' => 'The quantity must be between 10 and 10000'], 'error text');

// the scheduled job
exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__DIR__ . '/../cron.php') . ' 2>&1', $out, $code);
$same([$code, $out[1], $out[2]], [0, 'services imported: not due', 'backup: done'], 'cron');
$same(count(glob("$dir/data/panel.sqlite.*.bak")), 1, 'a copy of the database');
echo "ok, $n checks\n";
