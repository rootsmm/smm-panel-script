<?php
// The panel without any HTML: users, money, orders and the provider. web.php shows it, cron.php keeps it up to date.
namespace SmmPanel;

use SmmApiV2\{SmmApi, SmmError, UnknownResult};

require_once __DIR__ . '/SmmApi.php';

/** Something the customer can fix or has to know. The message is safe to show. */
class Problem extends \RuntimeException {}

final class Panel
{
    private const ENDED = "('Completed','Partial','Canceled')";
    private \PDO $db;

    public function __construct(public readonly array $config, private ?SmmApi $api = null)
    {
        if (!is_dir(dirname($config['database']))) mkdir(dirname($config['database']), 0700, true);
        $this->db = new \PDO('sqlite:' . $config['database'], null, null, [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION, \PDO::ATTR_DEFAULT_FETCH_MODE => \PDO::FETCH_ASSOC]);
        $this->db->exec('PRAGMA busy_timeout=8000; PRAGMA foreign_keys=ON;');
        $this->db->exec(file_get_contents(__DIR__ . '/../schema.sql'));
        $this->api ??= new SmmApi($config['provider_url'], $config['provider_key']);
    }

    private function q(string $sql, array $values = []): \PDOStatement
    {
        $s = $this->db->prepare($sql);
        $s->execute($values);
        return $s;
    }

    private function rows(string $sql, array $values = []): array { return $this->q($sql, $values)->fetchAll(); }
    private function row(string $sql, array $values = []): ?array { return $this->rows($sql, $values)[0] ?? null; }

    /** Everything in $work happens, or nothing does. */
    private function together(callable $work): mixed
    {
        $this->db->exec('BEGIN IMMEDIATE');
        try {
            $result = $work();
            $this->db->exec('COMMIT');
            return $result;
        } catch (\Throwable $e) {
            $this->db->exec('ROLLBACK');
            throw $e;
        }
    }

    // ---------- money ----------

    public static function usd(int $micro): string { return ($micro < 0 ? '-$' : '$') . number_format(abs($micro) / 1e6, $micro % 10000 ? 4 : 2); }
    private static function plain(int $micro): string { return number_format($micro / 1e6, 6, '.', ''); }

    /** "12.50" to 12500000, without floating point. */
    public static function micro(string $amount): int
    {
        if (!preg_match('/^(-?)(\d{1,7})(?:\.(\d{1,6}))?$/', trim($amount), $m)) throw new Problem('Write the amount like 12.50');
        return (int) ($m[1] . $m[2] . str_pad($m[3] ?? '', 6, '0'));
    }

    /** The only code that changes a balance. Call it inside together(). */
    private function change(int $user, int $micro, string $note): void
    {
        $this->q('UPDATE users SET balance=balance+? WHERE id=?', [$micro, $user]); // the table refuses a balance below zero
        $this->q('INSERT INTO ledger(user_id,delta,note,created_at) VALUES(?,?,?,?)', [$user, $micro, $note, time()]);
    }

    public function credit(int $user, string $amount, string $note): void
    {
        $micro = self::micro($amount);
        try {
            $this->together(fn () => $this->change($user, $micro, $note ?: 'Added by the admin'));
        } catch (\PDOException $e) {
            throw str_contains($e->getMessage(), 'constraint') ? new Problem('Unknown customer, or the balance would go below zero') : $e;
        }
    }

    public function ledger(int $user): array { return $this->rows('SELECT * FROM ledger WHERE user_id=? ORDER BY id DESC LIMIT 100', [$user]); }

    // ---------- customers ----------

    public function register(string $email, string $password): int
    {
        if (strlen($email) > 200 || !filter_var($email, FILTER_VALIDATE_EMAIL)) throw new Problem('This email address does not look right');
        if (strlen($password) < 8) throw new Problem('The password needs at least 8 characters');
        try {
            $this->q('INSERT INTO users(email,password,created_at) VALUES(?,?,?)', [$email, password_hash($password, PASSWORD_DEFAULT), time()]);
        } catch (\PDOException $e) {
            throw str_contains($e->getMessage(), 'UNIQUE') ? new Problem('This email is already registered') : $e;
        }
        return (int) $this->db->lastInsertId();
    }

    /** At most 10 tries in 15 minutes for each address and for each account. */
    public function limit(string ...$who): void
    {
        $this->q('DELETE FROM attempts WHERE at<?', [time() - 900]);
        foreach ($who as $w) {
            if ($this->row('SELECT COUNT(*) n FROM attempts WHERE who=?', [$w])['n'] >= 10) throw new Problem('Too many tries. Wait 15 minutes');
            $this->q('INSERT INTO attempts(who,at) VALUES(?,?)', [$w, time()]);
        }
    }

    public function login(string $email, string $password, string $ip): int
    {
        $this->limit("ip $ip", 'mail ' . strtolower($email));
        $u = $this->row('SELECT id,password FROM users WHERE email=?', [$email]);
        // an unknown address costs the same time as a wrong password
        if (!password_verify($password, $u['password'] ?? password_hash('x', PASSWORD_DEFAULT)) || !$u) throw new Problem('Wrong email or password');
        $this->q('DELETE FROM attempts WHERE who=?', ['mail ' . strtolower($email)]);
        return $u['id'];
    }

    public function user(int $id): ?array { return $this->row('SELECT * FROM users WHERE id=?', [$id]); }
    public function users(string $search = ''): array { return $this->rows("SELECT * FROM users WHERE email LIKE ? ESCAPE '\\' ORDER BY id DESC LIMIT 100", ['%' . addcslashes($search, '%_\\') . '%']); }

    /** Makes a new API key and returns it. Only its hash is stored, so it can be shown once. */
    public function newKey(int $user): string
    {
        $key = bin2hex(random_bytes(20));
        $this->q('UPDATE users SET key_hash=? WHERE id=?', [hash('sha256', $key), $user]);
        return $key;
    }

    // ---------- admin ----------

    public function admin(string $password, string $code, string $ip): void
    {
        $want = (string) $this->config['admin_password'];
        if (strlen($want) < 12) throw new Problem('Set an admin_password of at least 12 characters in config.php first');
        $this->limit("admin $ip");
        $ok = hash_equals($want, $password);
        if ($secret = $this->config['admin_totp'] ?? '') {
            $step = intdiv(time(), 30);
            $ok = array_filter([-1, 0, 1], fn ($d) => hash_equals(self::totp($secret, $step + $d), trim($code))) && $ok;
        }
        if (!$ok) throw new Problem('Wrong password or code');
    }

    /** Six digits of RFC 6238, the kind every authenticator app shows. */
    public static function totp(string $secret, int $step): string
    {
        $bits = '';
        foreach (str_split(strtoupper(rtrim($secret, '= '))) as $c) $bits .= sprintf('%05b', strpos('ABCDEFGHIJKLMNOPQRSTUVWXYZ234567', $c));
        $key = implode('', array_map(fn ($b) => strlen($b) === 8 ? chr(bindec($b)) : '', str_split($bits, 8)));
        $hash = hash_hmac('sha1', pack('J', $step), $key, true);
        return sprintf('%06d', (unpack('N', substr($hash, ord($hash[19]) & 15, 4))[1] & 0x7fffffff) % 1000000);
    }

    public function overview(): array
    {
        try { $provider = $this->api->balance()['balance'] ?? '?'; } catch (SmmError $e) { $provider = 'no answer: ' . $e->getMessage(); }
        return ['provider' => $provider, 'synced' => (int) $this->meta('synced_at'), 'services' => $this->row('SELECT COUNT(*) n FROM services WHERE active=1')['n'],
            'open' => $this->row('SELECT COUNT(*) n FROM orders WHERE status NOT IN ' . self::ENDED)['n'],
            'check' => $this->rows("SELECT * FROM orders WHERE status='Check' OR (status='New' AND created_at<?) ORDER BY id", [time() - 120])];
    }

    /** An order without a clear answer: either it exists at the provider under $ref, or it does not and is paid back. */
    public function resolve(int $id, string $ref): void
    {
        $o = $this->row("SELECT * FROM orders WHERE id=? AND status IN ('Check','New') AND provider_order IS NULL", [$id]) ?? throw new Problem('This order is not waiting for a check');
        if ($ref !== '') $this->q("UPDATE orders SET provider_order=?, status='Pending' WHERE id=?", [$ref, $id]);
        else $this->end($o, 'Canceled', $o['charge'], $o['quantity']);
    }

    // ---------- services ----------

    public function rate(array $service): int { return (int) ceil($service['cost'] * $this->config['markup']); } // price per 1,000

    public function services(string $search = ''): array
    {
        return $this->rows("SELECT * FROM services WHERE active=1 AND (name LIKE :q ESCAPE '\\' OR category LIKE :q ESCAPE '\\') ORDER BY category, cost", ['q' => '%' . addcslashes($search, '%_\\') . '%']);
    }

    public function service(int $id): ?array { return $this->row('SELECT * FROM services WHERE id=? AND active=1', [$id]); }

    /** Copies the provider's list. Only services that are ordered by quantity: this script has no form for the other types. */
    public function syncServices(): int
    {
        $list = array_filter($this->api->services(), fn ($s) => is_array($s) && ($s['type'] ?? 'Default') === 'Default' && (float) ($s['rate'] ?? 0) > 0
            && (int) ($s['service'] ?? 0) > 0 && (int) ($s['min'] ?? 0) > 0 && (int) ($s['max'] ?? 0) >= (int) $s['min']);
        if (!$list) throw new \RuntimeException('The provider sent no service that can be sold. The old list stays.');
        $this->together(function () use ($list) {
            $this->q('UPDATE services SET active=0');
            foreach ($list as $s) {
                $this->q('INSERT INTO services(id,name,category,cost,min,max,refill,cancel,active) VALUES(?,?,?,?,?,?,?,?,1) ON CONFLICT(id) DO UPDATE SET name=excluded.name,
                    category=excluded.category, cost=excluded.cost, min=excluded.min, max=excluded.max, refill=excluded.refill, cancel=excluded.cancel, active=1',
                    [(int) $s['service'], (string) $s['name'], (string) ($s['category'] ?? 'Other'), (int) ceil($s['rate'] * 1e6 - 1e-6), (int) $s['min'], (int) $s['max'], (int) !empty($s['refill']), (int) !empty($s['cancel'])]);
            }
            $this->meta('synced_at', (string) time());
        });
        return count($list);
    }

    // ---------- orders ----------

    public static function validLink(string $link): bool
    {
        return strlen($link) <= 500 && (preg_match('~^https?://[^\s/]+\.[^\s]+$~i', $link) || preg_match('/^@?[A-Za-z0-9._]{2,40}$/', $link));
    }

    /** Takes the money first, then asks the provider. Returns our order ID. */
    public function order(int $user, int $service, string $link, string $quantity): int
    {
        $s = $this->service($service) ?? throw new Problem('Incorrect service ID');
        $n = filter_var($quantity, FILTER_VALIDATE_INT, ['options' => ['min_range' => $s['min'], 'max_range' => $s['max']]]);
        if ($n === false) throw new Problem("The quantity must be between {$s['min']} and {$s['max']}");
        if (!self::validLink($link = trim($link))) throw new Problem('Incorrect link');
        $charge = (int) ceil($this->rate($s) * $n / 1000);
        try {
            $id = $this->together(function () use ($user, $service, $link, $n, $charge) {
                $this->q('INSERT INTO orders(user_id,service_id,link,quantity,charge,created_at) VALUES(?,?,?,?,?,?)', [$user, $service, $link, $n, $charge, time()]);
                $id = (int) $this->db->lastInsertId();
                $this->change($user, -$charge, "Order $id");
                return $id;
            });
        } catch (\PDOException $e) {
            throw str_contains($e->getMessage(), 'CHECK') ? new Problem('Not enough funds on balance') : $e;
        }
        try {
            $this->q("UPDATE orders SET provider_order=?, status='Pending' WHERE id=?", [(string) $this->api->add($service, $link, $n), $id]);
        } catch (\Throwable $e) {
            if ($e instanceof SmmError && !$e instanceof UnknownResult) { // a clear no
                $this->end(['id' => $id, 'user_id' => $user], 'Canceled', $charge, $n, $e->getMessage());
                throw new Problem('This service is not available right now. You were not charged');
            }
            // no readable answer: the provider may have the order, so it is never sent again. The admin page lists it
            $this->q("UPDATE orders SET status='Check', note=? WHERE id=?", [$e->getMessage(), $id]);
        }
        return $id;
    }

    /** Ends an order and pays back what was not delivered. A second call finds it ended and changes nothing. */
    private function end(array $order, string $status, int $refund, int $remains, string $note = ''): void
    {
        $this->together(function () use ($order, $status, $refund, $remains, $note) {
            $first = $this->q('UPDATE orders SET status=?, refunded=?, remains=?, note=? WHERE id=? AND status NOT IN ' . self::ENDED, [$status, $refund, $remains, $note, $order['id']])->rowCount();
            if ($first && $refund > 0) $this->change($order['user_id'], $refund, "Refund for order {$order['id']}");
        });
    }

    /** Asks the provider about every open order, 100 at a time. */
    public function updateOrders(): int
    {
        $open = array_column($this->rows('SELECT * FROM orders WHERE provider_order IS NOT NULL AND status NOT IN ' . self::ENDED), null, 'provider_order');
        foreach ($open ? $this->api->statuses(array_keys($open)) : [] as $ref => $answer) {
            $o = $open[$ref] ?? null;
            $status = is_array($answer) ? ucfirst(strtolower((string) ($answer['status'] ?? ''))) : '';
            if (!$o || $status === '') continue;
            $remains = min(max((int) ($answer['remains'] ?? 0), 0), $o['quantity']);
            match ($status) {
                'Completed' => $this->end($o, 'Completed', 0, 0),
                'Partial' => $this->end($o, 'Partial', (int) floor($o['charge'] / $o['quantity'] * $remains), $remains),
                'Canceled', 'Cancelled', 'Refunded', 'Failed', 'Fail' => $this->end($o, 'Canceled', $o['charge'], $o['quantity']),
                default => $this->q('UPDATE orders SET status=?, start_count=?, remains=? WHERE id=?', [in_array($status, ['Pending', 'Processing']) ? $status : 'In progress', (int) ($answer['start_count'] ?? 0), $remains, $o['id']]),
            };
        }
        return count($open);
    }

    public function orders(int $user): array { return $this->rows('SELECT o.*, s.name FROM orders o JOIN services s ON s.id=o.service_id WHERE o.user_id=? ORDER BY o.id DESC LIMIT 200', [$user]); }

    // ---------- API v2 for your own resellers ----------

    public function api(array $in): array
    {
        $u = is_string($in['key'] ?? null) ? $this->row('SELECT * FROM users WHERE key_hash=?', [hash('sha256', $in['key'])]) : null;
        if (!$u) return ['error' => 'Invalid API key'];
        $text = fn (string $k) => is_scalar($in[$k] ?? null) ? (string) $in[$k] : '';
        try {
            return match ($text('action')) {
                'services' => array_map(fn ($s) => ['service' => $s['id'], 'name' => $s['name'], 'type' => 'Default', 'category' => $s['category'], 'rate' => self::plain($this->rate($s)),
                    'min' => (string) $s['min'], 'max' => (string) $s['max'], 'refill' => false, 'cancel' => false], $this->services()),
                'balance' => ['balance' => self::plain($u['balance']), 'currency' => 'USD'],
                'add' => ['order' => $this->order($u['id'], (int) $text('service'), $text('link'), $text('quantity'))],
                'status' => $text('orders') !== '' ? $this->apiStatuses($u['id'], array_slice(explode(',', $text('orders')), 0, 100)) : ($this->apiStatuses($u['id'], [$text('order')])[(int) $text('order')] ?? ['error' => 'Incorrect order ID']),
                default => ['error' => 'Incorrect request'],
            };
        } catch (Problem $e) {
            return ['error' => $e->getMessage()];
        }
    }

    private function apiStatuses(int $user, array $ids): array
    {
        $out = [];
        foreach ($ids as $id) {
            $o = $this->row('SELECT * FROM orders WHERE id=? AND user_id=?', [(int) $id, $user]);
            $out[(int) $id] = $o ? ['charge' => self::plain($o['charge'] - $o['refunded']), 'start_count' => (string) $o['start_count'], 'status' => self::shown($o['status']), 'remains' => (string) ($o['remains'] ?? $o['quantity']), 'currency' => 'USD'] : ['error' => 'Incorrect order ID'];
        }
        return $out;
    }

    /** "New" and "Check" are our own words. Customers see an order that is waiting. */
    public static function shown(string $status): string { return in_array($status, ['New', 'Check']) ? 'Pending' : $status; }

    // ---------- upkeep ----------

    public function meta(string $k, ?string $v = null): string
    {
        if ($v !== null) $this->q('INSERT OR REPLACE INTO meta(k,v) VALUES(?,?)', [$k, $v]);
        return (string) ($this->row('SELECT v FROM meta WHERE k=?', [$k])['v'] ?? '');
    }

    /** One copy for each day of the week, next to the database. Nobody can write while the file is copied. */
    public function backup(): void
    {
        $this->db->exec('BEGIN IMMEDIATE');
        try { copy($this->config['database'], $this->config['database'] . '.' . strtolower(date('D')) . '.bak'); } finally { $this->db->exec('ROLLBACK'); }
        $this->meta('backup_day', date('Y-m-d'));
    }
}
