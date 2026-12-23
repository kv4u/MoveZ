<?php
declare(strict_types=1);

namespace App\Services;

use App\DTOs\SessionDTO;
use App\Support\Json;
use GuzzleHttp\Client;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\GuzzleException;
use Illuminate\Support\Collection;
use Psr\Http\Message\ResponseInterface;
use RuntimeException;

final class SyncClient
{
    private readonly ClientInterface $http;

    public function __construct(
        private readonly string    $baseUrl,
        private readonly Encryptor $encryptor,
        ?ClientInterface           $http = null,
    ) {
        $this->http = $http ?? new Client(['timeout' => 60, 'http_errors' => false]);
    }

    private const PUSH_ATTEMPTS = 3;

    /**
     * Add sessions to the account's copy on the sync server (encrypted client-side).
     *
     * The server holds one encrypted blob it can't read, so merging happens here:
     * fetch, decrypt, merge, encrypt, upload. The upload names the blob it was
     * based on, and the server refuses it if another machine pushed meanwhile.
     *
     * @param  Collection<int, SessionDTO> $sessions
     * @return int How many sessions the server holds afterwards
     */
    public function push(Collection $sessions, string $token, ?string $sourceTool = null, bool $replace = false): int
    {
        for ($attempt = 1; $attempt <= self::PUSH_ATTEMPTS; $attempt++) {
            $body = ['source_tool' => $sourceTool];

            if ($replace) {
                $merged = $sessions;
            } else {
                $blob              = $this->fetchBlob($token, forMerge: true);
                $merged            = $blob === null ? $sessions : $this->merge($this->decryptStored($blob), $sessions);
                $body['base_hash'] = hash('sha256', $blob ?? '');
            }

            $body['sessions'] = $this->encryptor->encrypt(
                Json::encode($merged->map(fn(SessionDTO $s) => $s->toArray())->values()->all())
            );
            $body['count']    = $merged->count();

            $response = $this->request('POST', '/api/sync/push', $token, ['json' => $body]);
            if ($response->getStatusCode() === 409 && $attempt < self::PUSH_ATTEMPTS) {
                continue;
            }

            $this->assertSuccess($response);

            return $merged->count();
        }

        throw new RuntimeException('Sync push failed');   // unreachable: the last attempt returns or throws
    }

    /** @return Collection<int, SessionDTO> */
    private function decryptStored(string $blob): Collection
    {
        try {
            return $this->decode($blob);
        } catch (RuntimeException $e) {
            throw new RuntimeException(
                'The sessions already on the server can\'t be read with this machine\'s key, so nothing was pushed. '
                . 'Import the key they were encrypted with (movez key:import), or use --replace to discard them.',
                0,
                $e,
            );
        }
    }

    /**
     * One copy of each session, the one with more turns. On a tie the one being pushed wins.
     *
     * @param  Collection<int, SessionDTO> $stored
     * @param  Collection<int, SessionDTO> $pushed
     * @return Collection<int, SessionDTO>
     */
    private function merge(Collection $stored, Collection $pushed): Collection
    {
        $byId = [];
        foreach ($stored->concat($pushed) as $session) {
            $known = $byId[$session->id] ?? null;
            if ($known === null || $session->turnCount() >= $known->turnCount()) {
                $byId[$session->id] = $session;
            }
        }

        return collect(array_values($byId));
    }

    /**
     * Pull sessions from the sync server (decrypts automatically).
     * Returns an empty collection when nothing has been pushed yet.
     *
     * @return Collection<int, SessionDTO>
     */
    public function pull(string $token): Collection
    {
        $blob = $this->fetchBlob($token);

        return $blob === null ? collect() : $this->decode($blob);
    }

    /** @param bool $forMerge Read as part of a push, so the server doesn't list it as a pull */
    private function fetchBlob(string $token, bool $forMerge = false): ?string
    {
        $response = $this->request('GET', '/api/sync/pull' . ($forMerge ? '?for=merge' : ''), $token);
        $this->assertSuccess($response);

        $body = json_decode((string) $response->getBody(), true);
        if (!is_array($body)) {
            throw new RuntimeException('Sync server returned invalid JSON');
        }

        $blob = $body['sessions'] ?? null;
        if ($blob === null || $blob === '') {
            return null;
        }

        if (!is_string($blob)) {
            throw new RuntimeException('Sync server returned an invalid payload');
        }

        return $blob;
    }

    /** @return Collection<int, SessionDTO> */
    private function decode(string $blob): Collection
    {
        $decoded = json_decode($this->encryptor->decrypt($blob), true);
        if (!is_array($decoded)) {
            throw new RuntimeException('Decrypted sync payload is not valid JSON');
        }

        return collect($decoded)->map(fn(array $s) => SessionDTO::fromArray($s));
    }

    /** @param array<string, mixed> $options */
    private function request(string $method, string $path, string $token, array $options = []): ResponseInterface
    {
        $options['headers'] = [
            'Authorization' => "Bearer {$token}",
            'Accept'        => 'application/json',
        ];

        try {
            return $this->http->request($method, rtrim($this->baseUrl, '/') . $path, $options);
        } catch (GuzzleException $e) {
            throw new RuntimeException("Cannot reach sync server: {$e->getMessage()}", 0, $e);
        }
    }

    private function assertSuccess(ResponseInterface $response): void
    {
        $status = $response->getStatusCode();

        match (true) {
            $status === 401              => throw new RuntimeException('Unauthorized — check your API token'),
            $status === 409              => throw new RuntimeException('Another machine keeps pushing at the same time. Try again in a moment'),
            $status === 413              => throw new RuntimeException('Sync server says the upload is too large (HTTP 413). Raise its upload limit, or push one --project at a time'),
            $status === 422              => throw new RuntimeException('Sync server rejected the payload (HTTP 422)'),
            $status < 200 || $status >= 300 => throw new RuntimeException("Sync server error: HTTP {$status}"),
            default                      => null,
        };
    }
}
