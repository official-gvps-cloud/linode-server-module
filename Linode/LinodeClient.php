<?php

namespace Modules\Servers\Linode;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Thin client for the Linode (Akamai) API v4.
 *
 * Every call returns a small result array instead of throwing, so the module
 * can turn a provider error into a message the customer or the admin queue
 * understands. The token is never logged and never part of a result.
 */
final class LinodeClient
{
    public const BASE_URL = 'https://api.linode.com/v4';

    public function __construct(
        private readonly string $token,
        private readonly string $baseUrl = self::BASE_URL,
        private readonly int $timeout = 60,
    ) {
    }

    public function configured(): bool
    {
        return trim($this->token) !== '';
    }

    /**
     * @return array{ok: bool, status: int, data: array, error: string, errors: array}
     */
    public function call(string $method, string $path, array $body = [], array $query = [], array $headers = []): array
    {
        if (! $this->configured()) {
            return $this->failure(0, 'No API token is configured for this server.');
        }

        $url = rtrim($this->baseUrl, '/').'/'.ltrim($path, '/');

        try {
            $request = Http::withToken($this->token)
                ->acceptJson()
                ->asJson()
                ->timeout($this->timeout);
            if ($headers !== []) {
                $request = $request->withHeaders($headers);
            }

            $response = $this->send($request, $method, $url, $body, $query);

            // One retry on a rate limit: Linode answers 429 with a Retry-After
            // header, and an impatient retry only deepens the limit.
            if ($response->status() === 429) {
                $header = $response->header('Retry-After');
                $wait = is_numeric($header) ? (int) $header : 1;
                if ($wait > 0 && $wait <= 5) {
                    sleep($wait);
                }
                $response = $this->send($request, $method, $url, $body, $query);
            }

            $json = $response->json();
            $json = is_array($json) ? $json : [];

            if ($response->successful()) {
                return ['ok' => true, 'status' => $response->status(), 'data' => $json, 'error' => '', 'errors' => []];
            }

            $errors = is_array($json['errors'] ?? null) ? $json['errors'] : [];

            // The queue can honour Linode's own wait time on a rate limit.
            $retryAfter = null;
            if ($response->status() === 429) {
                $header = $response->header('Retry-After');
                $retryAfter = is_numeric($header) ? max(1, (int) $header) : null;
            }

            return $this->failure($response->status(), $this->messageFor($response->status(), $errors), $errors, $retryAfter);
        } catch (ConnectionException $e) {
            Log::warning('Linode API connection failed', ['path' => $path, 'reason' => $e->getMessage()]);

            return $this->failure(0, 'Could not reach the API. Check the server connection and try again.');
        } catch (\Throwable $e) {
            Log::error('Linode API request failed', ['path' => $path, 'reason' => $e->getMessage()]);

            return $this->failure(0, $e->getMessage());
        }
    }

    /**
     * @return array{ok: bool, status: int, data: array, error: string, errors: array}
     */
    public function get(string $path, array $query = [], array $headers = []): array
    {
        return $this->call('GET', $path, [], $query, $headers);
    }

    /**
     * @return array{ok: bool, status: int, data: array, error: string, errors: array}
     */
    public function post(string $path, array $body = []): array
    {
        return $this->call('POST', $path, $body);
    }

    /**
     * @return array{ok: bool, status: int, data: array, error: string, errors: array}
     */
    public function delete(string $path): array
    {
        return $this->call('DELETE', $path);
    }

    /**
     * Every page of a paginated collection, concatenated.
     *
     * Linode collections answer {data, page, pages, results}; a caller that
     * read only the first page saw the first 100 instances of a bigger account.
     *
     * @return array{ok: bool, data: array<int, array>, error: string, count: int}
     */
    public function all(string $path, array $query = [], int $pageSize = 500, int $maxPages = 25, array $headers = []): array
    {
        $items = [];
        $page = 1;
        $pages = 1;

        do {
            $result = $this->get($path, $query + ['page' => $page, 'page_size' => $pageSize], $headers);

            if (! $result['ok']) {
                // A partial listing is better than none for display, but the
                // caller must know it is partial.
                return ['ok' => $items !== [], 'data' => $items, 'error' => $result['error'], 'count' => count($items)];
            }

            $data = is_array($result['data']['data'] ?? null) ? $result['data']['data'] : [];
            $items = array_merge($items, $data);
            $pages = max(1, (int) ($result['data']['pages'] ?? 1));
            $page++;
        } while ($page <= $pages && $page <= $maxPages && $data !== []);

        return ['ok' => true, 'data' => $items, 'error' => '', 'count' => count($items)];
    }

    private function send($request, string $method, string $url, array $body, array $query)
    {
        return match (strtoupper($method)) {
            // An empty PHP array encodes as [] (a JSON array); the API's
            // object-bodied endpoints answer that with "Invalid JSON".
            'POST' => $request->post($url, $body === [] ? (object) [] : $body),
            'PUT' => $request->put($url, $body),
            'PATCH' => $request->patch($url, $body),
            'DELETE' => $request->delete($url, $body),
            default => $request->get($url, $query),
        };
    }

    /**
     * @param  array<int, array{field?: string, reason?: string}>  $errors
     */
    private function messageFor(int $status, array $errors): string
    {
        $reason = collect($errors)
            ->map(function ($error) {
                $field = trim((string) ($error['field'] ?? ''));
                $text = trim((string) ($error['reason'] ?? ''));

                return $field !== '' && $text !== '' ? "{$field}: {$text}" : $text;
            })
            ->filter()
            ->implode('; ');

        if ($reason !== '') {
            // The provider's own error text can name the provider; the
            // customer sees this message, so it is said neutrally.
            return preg_replace('/\b(?:linode|akamai)\b/i', 'server', $reason) ?? $reason;
        }

        return match ($status) {
            401 => 'The API token is invalid or expired.',
            403 => 'The API token does not have permission for this action.',
            404 => 'The resource was not found.',
            429 => 'The API rate limit was reached. Try again shortly.',
            default => "The API returned HTTP {$status}.",
        };
    }

    /**
     * @return array{ok: bool, status: int, data: array, error: string, errors: array, retry_after: int|null}
     */
    private function failure(int $status, string $message, array $errors = [], ?int $retryAfter = null): array
    {
        return ['ok' => false, 'status' => $status, 'data' => [], 'error' => $message, 'errors' => $errors, 'retry_after' => $retryAfter];
    }
}
