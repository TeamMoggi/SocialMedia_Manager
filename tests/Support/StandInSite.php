<?php

namespace Tests\Support;

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

/**
 * A stand-in for a website's social post receiver (moggies-site/social-receiver.php, WEB-144 / MI-055):
 * checks the signature exactly as the receiver does (5-minute window), keeps received posts in memory,
 * and answers like the receiver. Registered through Http::fake for one host.
 */
final class StandInSite
{
    /** @var array<string, array> id => body */
    private array $held = [];

    private ?array $failNext = null;

    private bool $refuseDelete = false;

    private int $clockOffset = 0;

    /** @var list<string> "METHOD route" of every request that reached the receiver */
    public array $calls = [];

    private function __construct(private readonly string $host, private readonly string $key) {}

    public static function fake(string $host, string $key): self
    {
        $site = new self($host, $key);
        Http::fake([$host.'/*' => fn (Request $request) => $site->answer($request)]);

        return $site;
    }

    /** @return array<string, array> */
    public function held(): array
    {
        return $this->held;
    }

    public function hold(string $id, array $body = []): self
    {
        $this->held[$id] = $body + ['id' => $id];

        return $this;
    }

    public function failNext(int $status, string $message = ''): self
    {
        $this->failNext = [$status, $message];

        return $this;
    }

    public function refuseDelete(): self
    {
        $this->refuseDelete = true;

        return $this;
    }

    public function clockOffset(int $seconds): self
    {
        $this->clockOffset = $seconds;

        return $this;
    }

    private function answer(Request $request)
    {
        $path = (string) parse_url($request->url(), PHP_URL_PATH);
        $route = substr($path, strlen('/wp-json'));
        $method = strtoupper($request->method());
        $signedAs = $method;
        if ($method === 'DELETE' && $this->refuseDelete) {
            return Http::response(['code' => 'rest_no_route', 'message' => 'Method not allowed', 'data' => ['status' => 405]], 405);
        }
        if ($method === 'POST' && strtoupper((string) ($request->header('X-HTTP-Method-Override')[0] ?? '')) === 'DELETE') {
            $signedAs = 'DELETE';
        }
        $this->calls[] = $signedAs.' '.$route;

        if (! $this->signed($request, $signedAs, $route)) {
            return Http::response(['code' => 'moggies_unsigned', 'message' => 'Missing, old or wrong signature.', 'data' => ['status' => 401]], 401);
        }
        if ($this->failNext !== null) {
            [$status, $message] = $this->failNext;
            $this->failNext = null;

            return Http::response(['code' => 'moggies_test', 'message' => $message, 'data' => ['status' => $status]], $status);
        }

        if ($signedAs === 'GET') {
            // As the receivers' list_posts(): objects with id, date and link.
            $posts = array_map(fn (array $p): array => ['id' => (string) $p['id'], 'date' => $p['date'] ?? '', 'link' => $p['link'] ?? ''], array_values($this->held));

            return Http::response(['ok' => true, 'posts' => $posts]);
        }
        if ($signedAs === 'DELETE') {
            $id = basename($route);
            $found = isset($this->held[$id]);
            unset($this->held[$id]);

            return Http::response(['ok' => true, 'id' => $id, 'removed' => $found]);
        }
        $body = json_decode($request->body(), true);
        // As the receivers' validate(): caption and alt limits are counted in bytes (strlen).
        if (! is_string($body['caption'] ?? null) || $body['caption'] === '' || strlen($body['caption']) > 600) {
            return Http::response(['code' => 'moggies_invalid', 'message' => 'caption: 1 to 600 characters, plain text.', 'data' => ['status' => 400]], 400);
        }
        if (! is_string($body['alt'] ?? null) || $body['alt'] === '' || strlen($body['alt']) > 250) {
            return Http::response(['code' => 'moggies_invalid', 'message' => 'alt: 1 to 250 characters, plain text.', 'data' => ['status' => 400]], 400);
        }
        $this->held[$body['id']] = $body;

        return Http::response(['ok' => true, 'id' => $body['id'], 'held' => count($this->held)]);
    }

    private function signed(Request $request, string $method, string $route): bool
    {
        $ts = (string) ($request->header('X-Moggies-Timestamp')[0] ?? '');
        $sig = (string) ($request->header('X-Moggies-Signature')[0] ?? '');
        $now = time() + $this->clockOffset;
        if (! preg_match('/^\d{9,11}$/', $ts) || abs($now - (int) $ts) > 300 || ! preg_match('/^[0-9a-f]{64}$/', $sig)) {
            return false;
        }
        $body = $method === 'GET' ? '' : $request->body();

        return hash_equals(hash_hmac('sha256', $ts."\n".$method."\n".$route."\n".$body, $this->key), $sig);
    }
}
