<?php
// Every page of the panel. public/index.php loads this file and nothing else.
namespace SmmPanel;

require __DIR__ . '/Panel.php';

function e(mixed $s): string { return htmlspecialchars((string) $s, ENT_QUOTES); }

$file = getenv('PANEL_CONFIG') ?: __DIR__ . '/../config.php';
if (!is_file($file)) { http_response_code(500); exit('Copy config.sample.php to config.php first.'); }
$panel = new Panel(require $file);

$base = rtrim(str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'])), '/');
$path = '/' . trim(substr((string) parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH), strlen($base)), '/');
$post = $_SERVER['REQUEST_METHOD'] === 'POST';
$in = fn (string $k): string => is_string($v = ($post ? $_POST : $_GET)[$k] ?? '') ? trim($v) : '';
$ip = $_SERVER['REMOTE_ADDR'] ?? '';

if ($path === '/api/v2') { // for programs: a key instead of a session
    header('Content-Type: application/json');
    echo json_encode($post ? $panel->api($_POST) : ['error' => 'Send a POST request'], JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
    return;
}

$https = ($_SERVER['HTTPS'] ?? 'off') !== 'off';
session_name('panel');
session_set_cookie_params(['httponly' => true, 'samesite' => 'Lax', 'secure' => $https, 'path' => $base . '/']);
session_start();
$_SESSION['csrf'] ??= bin2hex(random_bytes(16));
header("Content-Security-Policy: default-src 'self'; form-action 'self'; frame-ancestors 'none'; base-uri 'none'");
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: same-origin');

$user = isset($_SESSION['user']) ? $panel->user($_SESSION['user']) : null;
$token = '<input type="hidden" name="csrf" value="' . $_SESSION['csrf'] . '">';

$go = function (string $to, string $say = '') use ($base): never {
    if ($say !== '') $_SESSION['say'] = $say;
    header("Location: $base$to", true, 303);
    exit;
};
$page = function (string $title, string $html, int $status = 200) use ($panel, $base, $user, $token): void {
    http_response_code($status);
    $name = e($panel->config['name']);
    $say = isset($_SESSION['say']) ? '<p class="say" role="status">' . e($_SESSION['say']) . '</p>' : '';
    unset($_SESSION['say']);
    $link = fn ($to, $text) => "<a href=\"$base$to\">$text</a>";
    $menu = $link('/', 'Services') . ($user
        ? $link('/orders', 'Orders') . $link('/funds', 'Balance ' . Panel::usd($user['balance'])) . $link('/account', 'API') . "<form method=\"post\" action=\"$base/logout\">$token<button class=\"plain\">Log out</button></form>"
        : $link('/login', 'Log in') . $link('/register', 'Sign up'));
    echo "<!doctype html><html lang=\"en\"><head><meta charset=\"utf-8\"><meta name=\"viewport\" content=\"width=device-width, initial-scale=1\"><title>" . e($title) . " | $name</title><link rel=\"stylesheet\" href=\"$base/style.css\"></head>"
        . "<body><header><a class=\"name\" href=\"$base/\">$name</a><nav>$menu</nav></header><main><h1>" . e($title) . "</h1>$say$html</main></body></html>";
};
$form = fn (string $action, string $fields, string $button): string => "<form class=\"box\" method=\"post\" action=\"$base$action\">$token$fields<button>$button</button></form>";
$field = fn (string $name, string $label, string $attributes = ''): string => "<label>$label<input name=\"$name\" $attributes></label>";
$table = fn (array $head, array $rows): string => '<div class="table"><table><thead><tr><th>' . implode('</th><th>', $head) . '</th></tr></thead><tbody>'
    . implode('', array_map(fn ($r) => '<tr><td>' . implode('</td><td>', $r) . '</td></tr>', $rows)) . '</tbody></table></div>';
$date = fn (int $t): string => gmdate('Y-m-d H:i', $t);

try {
    if ($post && !hash_equals($_SESSION['csrf'], $in('csrf'))) throw new Problem('This page was open for too long. Try again');
    $mine = fn () => $user ?? $go('/login', 'Log in first');

    switch ($path) {
        case '/':
            $list = $panel->services($q = $in('q'));
            $rows = array_map(fn ($s) => [$s['id'], e($s['name']) . '<small>' . e($s['category']) . '</small>', Panel::usd($panel->rate($s)), number_format($s['min']) . ' to ' . number_format($s['max']), "<a class=\"button\" href=\"$base/order?service={$s['id']}\">Order</a>"], array_slice($list, 0, 300));
            $page('Services and prices', "<form class=\"search\" action=\"$base/\"><label>Search<input type=\"search\" name=\"q\" value=\"" . e($q) . "\"></label><button>Search</button></form>"
                . ($rows ? $table(['ID', 'Service', 'Price per 1,000', 'Quantity', ''], $rows) : '<p>No services found.</p>') . (count($list) > 300 ? '<p>The first 300 of ' . count($list) . ' services. Search to see others.</p>' : ''));
            break;

        case '/register':
        case '/login':
            $new = $path === '/register';
            if ($post) {
                if ($new) $panel->limit("ip $ip");
                $id = $new ? $panel->register($in('email'), (string) ($_POST['password'] ?? '')) : $panel->login($in('email'), (string) ($_POST['password'] ?? ''), $ip);
                session_regenerate_id(true);
                $_SESSION['user'] = $id;
                $go('/', $new ? 'Your account is ready' : '');
            }
            $page($new ? 'Sign up' : 'Log in', $form($path, $field('email', 'Email', 'type="email" autocomplete="email" required') . $field('password', $new ? 'Password, at least 8 characters' : 'Password', 'type="password" required ' . ($new ? 'minlength="8" autocomplete="new-password"' : 'autocomplete="current-password"')), $new ? 'Create account' : 'Log in'));
            break;

        case '/logout':
            if ($post) { $_SESSION = []; session_regenerate_id(true); }
            $go('/');

        case '/order':
            $u = $mine();
            $s = $panel->service((int) $in('service')) ?? throw new Problem('Incorrect service ID');
            if ($post) $go('/orders', 'Order ' . $panel->order($u['id'], $s['id'], $in('link'), $in('quantity')) . ' was placed');
            $page('New order', '<p><b>' . e($s['name']) . '</b></p><p>' . Panel::usd($panel->rate($s)) . ' per 1,000. From ' . number_format($s['min']) . ' to ' . number_format($s['max']) . '.</p>'
                . $form('/order', "<input type=\"hidden\" name=\"service\" value=\"{$s['id']}\">" . $field('link', 'Link', 'required maxlength="500"') . $field('quantity', 'Quantity', "type=\"number\" required min=\"{$s['min']}\" max=\"{$s['max']}\" data-rate=\"" . $panel->rate($s) . '"') . '<p id="total"></p>', 'Place order') . "<script src=\"$base/app.js\"></script>");
            break;

        case '/orders':
            $rows = array_map(fn ($o) => [$o['id'], $date($o['created_at']), e($o['name']) . '<small>' . e($o['link']) . '</small>', number_format($o['quantity']), Panel::usd($o['charge'] - $o['refunded']), Panel::shown($o['status']) . ($o['remains'] ? '<small>' . number_format($o['remains']) . ' left</small>' : '')], $panel->orders($mine()['id']));
            $page('Your orders', $rows ? $table(['ID', 'Date (UTC)', 'Service', 'Quantity', 'Charge', 'Status'], $rows) : '<p>No orders yet.</p>');
            break;

        case '/funds':
            $u = $mine();
            $page('Balance', '<p class="big">' . Panel::usd($u['balance']) . '</p><p>' . nl2br(e($panel->config['payment_note'])) . '</p>'
                . $table(['Date (UTC)', 'What', 'Amount'], array_map(fn ($l) => [$date($l['created_at']), e($l['note']), Panel::usd($l['delta'])], $panel->ledger($u['id']))));
            break;

        case '/account':
            $u = $mine();
            $made = $post ? '<p class="say" role="status">Your new API key. Copy it now, it is shown only once:<br><code>' . $panel->newKey($u['id']) . '</code></p>' : '';
            $address = ($https ? 'https' : 'http') . '://' . e($_SERVER['HTTP_HOST'] ?? '') . $base . '/api/v2';
            $page('API', $made . "<p>Other panels and programs can order here through the standard API v2.</p><p>Address: <code>$address</code></p><p>Actions: <code>services</code>, <code>add</code>, <code>status</code>, <code>balance</code></p>"
                . $form('/account', '', $u['key_hash'] ? 'Replace my API key' : 'Create an API key'));
            break;

        case '/admin':
            if ($post && $in('do') === 'login') { $panel->admin((string) ($_POST['password'] ?? ''), $in('code'), $ip); session_regenerate_id(true); $_SESSION['admin'] = true; $go('/admin'); }
            if (!($_SESSION['admin'] ?? false)) {
                $page('Admin', $form('/admin', '<input type="hidden" name="do" value="login">' . $field('password', 'Admin password', 'type="password" required autocomplete="current-password"') . (($panel->config['admin_totp'] ?? '') ? $field('code', 'Code from your authenticator app', 'inputmode="numeric" autocomplete="one-time-code" required') : ''), 'Log in'));
                break;
            }
            if ($post) {
                $said = match ($in('do')) {
                    'credit' => (function () use ($panel, $in) { $panel->credit((int) $in('user'), $in('amount'), $in('note')); return 'Balance changed'; })(),
                    'resolve' => (function () use ($panel, $in) { $panel->resolve((int) $in('order'), $in('ref')); return 'Order ' . (int) $in('order') . ' updated'; })(),
                    'sync' => $panel->syncServices() . ' services imported',
                    'logout' => (function () { unset($_SESSION['admin']); return 'Logged out'; })(),
                    default => throw new Problem('Unknown action'),
                };
                $go('/admin', $said);
            }
            $v = $panel->overview();
            $do = fn (string $what, string $fields, string $button) => str_replace('class="box"', 'class="row"', $form('/admin', "<input type=\"hidden\" name=\"do\" value=\"$what\">$fields", $button));
            $page('Admin', '<p>Provider balance: ' . e($v['provider']) . '. Open orders: ' . $v['open'] . '. Services on sale: ' . $v['services'] . ($v['synced'] ? ', imported ' . $date($v['synced']) . ' UTC' : '') . '.</p>'
                . '<div class="row">' . $do('sync', '', 'Import services now') . $do('logout', '', 'Leave admin') . '</div>'
                . '<h2>Orders to check</h2><p>The provider gave no clear answer to these. Look for the link in your account there. Found: enter the provider\'s order ID. Not found: leave the field empty and the customer is paid back.</p>'
                . ($v['check'] ? $table(['Order', 'Link', 'Quantity', 'Answer', ''], array_map(fn ($o) => [$o['id'], e($o['link']), $o['quantity'], e($o['note'] ?: 'stopped before an answer came'), $do('resolve', "<input type=\"hidden\" name=\"order\" value=\"{$o['id']}\">" . $field('ref', 'Provider order ID'), 'Save')], $v['check'])) : '<p>None.</p>')
                . "<h2>Customers</h2><form class=\"search\" action=\"$base/admin\"><label>Email<input name=\"q\" value=\"" . e($in('q')) . '"></label><button>Search</button></form>'
                . $table(['ID', 'Email', 'Balance', 'Add to balance'], array_map(fn ($c) => [$c['id'], e($c['email']), Panel::usd($c['balance']), $do('credit', "<input type=\"hidden\" name=\"user\" value=\"{$c['id']}\">" . $field('amount', 'Dollars', 'required inputmode="decimal"') . $field('note', 'Note'), 'Add')], $panel->users($in('q')))));
            break;

        default:
            $page('Page not found', '<p>There is nothing at this address.</p>', 404);
    }
} catch (Problem $problem) {
    $page('That did not work', '<p class="say" role="alert">' . e($problem->getMessage()) . "</p><p><a href=\"$base/\">Back to the services</a></p>", 422);
}
