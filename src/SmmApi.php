<?php
// Client for the form-based "API v2" that most SMM panels speak. PHP 8.1 or newer with ext-curl.
namespace SmmApiV2;

/** The panel answered with an error. */
class SmmError extends \RuntimeException {}

/** An order was sent but no readable answer came back. It may exist: check the panel before sending it again. */
class UnknownResult extends SmmError {}

class SmmApi
{
    public function __construct(private string $url, private string $key, private int $timeout = 30, private int $retries = 2, private int $pause = 2) {}

    private function call(string $action, array $fields = [], bool $safe = true): array
    {
        $body = http_build_query(['key' => $this->key, 'action' => $action] + array_filter($fields, fn ($v) => $v !== null));
        for ($attempt = 0; ; $attempt++) {
            $ch = curl_init($this->url);
            curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => $body, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => $this->timeout, CURLOPT_USERAGENT => 'smm-api-v2-php']);
            $raw = curl_exec($ch);
            $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
            $data = is_string($raw) ? json_decode($raw, true) : null; // null: timeout, dropped connection, or a page that is not JSON
            $error = is_array($data) ? ($data['error'] ?? null) : null;
            if (is_array($data) && $status < 400 && $error === null) return $data;
            if ($safe && $attempt < $this->retries && (!is_array($data) || $status === 429 || $status >= 500)) {
                sleep($this->pause * 2 ** $attempt);
                continue;
            }
            if ($error !== null) throw new SmmError(is_string($error) ? $error : json_encode($error));
            $reason = $raw === false ? curl_error($ch) : "HTTP $status";
            if (!$safe && (!is_array($data) || $status >= 500)) throw new UnknownResult($reason);
            throw new SmmError($reason);
        }
    }

    public function services(): array { return $this->call('services'); }
    public function balance(): array { return $this->call('balance'); }

    /** Places an order and returns its ID. Never retried, so one call can never create two orders. */
    public function add(int|string $service, string $link, ?int $quantity = null, string|array|null $comments = null, array $extra = []): int|string
    {
        return $this->call('add', ['service' => $service, 'link' => $link, 'quantity' => $quantity, 'comments' => is_array($comments) ? implode("\n", $comments) : $comments] + $extra, false)['order'];
    }

    public function status(int|string $order): array { return $this->call('status', ['order' => $order]); }

    /** Any number of orders, asked 100 at a time. Returns [orderId => status]. */
    public function statuses(array $orders): array
    {
        $out = [];
        foreach (array_chunk($orders, 100) as $ids) $out += $this->call('status', ['orders' => implode(',', $ids)]);
        return $out;
    }

    public function refill(int|string $order): int|string { return $this->call('refill', ['order' => $order], false)['refill']; }
    public function refillStatus(int|string $refill): string { return $this->call('refill_status', ['refill' => $refill])['status']; }

    /** Up to 100 orders. Each row says whether the panel accepted that cancel. */
    public function cancel(array $orders): array { return $this->call('cancel', ['orders' => implode(',', $orders)], false); }
}
