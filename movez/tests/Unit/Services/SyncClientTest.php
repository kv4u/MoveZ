<?php
declare(strict_types=1);

use App\DTOs\SessionDTO;
use App\DTOs\TurnDTO;
use App\Services\Encryptor;
use App\Services\SyncClient;
use Carbon\Carbon;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;

/** @param array<int, array<string, mixed>> $history */
function syncClientWith(Encryptor $enc, array $responses, array &$history = []): SyncClient
{
    $stack = HandlerStack::create(new MockHandler($responses));
    $stack->push(Middleware::history($history));

    return new SyncClient('https://sync.test/', $enc, new Client(['handler' => $stack, 'http_errors' => false]));
}

function syncSession(string $id = 's1', int $turns = 1, string $tool = 'cursor'): SessionDTO
{
    return new SessionDTO(
        id: $id, title: 'Synced', sourceTool: $tool, sourceMachineSha: 'abc',
        createdAt: Carbon::parse('2026-01-15'), lastActiveAt: Carbon::parse('2026-01-15'),
        turns: collect(range(1, $turns))->map(fn(int $n) => new TurnDTO('user', 'hello', Carbon::parse('2026-01-15'))),
    );
}

it('push sends an encrypted sessions blob with a bearer token', function (): void {
    withTempDir(function (string $dir): void {
        $enc     = new Encryptor($dir . '/key');
        $history = [];
        $client  = syncClientWith($enc, [
            new Response(200, [], '{"sessions":null,"count":0}'),
            new Response(200, [], '{"status":"ok"}'),
        ], $history);

        $client->push(collect([syncSession()]), 'tok123');

        $request = $history[1]['request'];
        $body    = json_decode((string) $request->getBody(), true);

        expect((string) $request->getUri())->toBe('https://sync.test/api/sync/push')
            ->and($request->getHeaderLine('Authorization'))->toBe('Bearer tok123')
            ->and($body['count'])->toBe(1)
            ->and($body['sessions'])->not->toContain('hello')
            ->and(json_decode($enc->decrypt($body['sessions']), true)[0]['id'])->toBe('s1');
    });
});

it('pull decrypts the sessions returned by the server', function (): void {
    withTempDir(function (string $dir): void {
        $enc  = new Encryptor($dir . '/key');
        $blob = $enc->encrypt((string) json_encode([syncSession()->toArray()]));

        $sessions = syncClientWith($enc, [new Response(200, [], (string) json_encode(['sessions' => $blob, 'count' => 1]))])
            ->pull('tok');

        expect($sessions)->toHaveCount(1)
            ->and($sessions->first()->title)->toBe('Synced');
    });
});

it('pull returns an empty collection when nothing has been pushed', function (): void {
    withTempDir(function (string $dir): void {
        $sessions = syncClientWith(new Encryptor($dir . '/key'), [new Response(200, [], '{"sessions":null,"count":0}')])
            ->pull('tok');

        expect($sessions)->toBeEmpty();
    });
});

it('throws a readable error on 401', function (): void {
    withTempDir(function (string $dir): void {
        $client = syncClientWith(new Encryptor($dir . '/key'), [new Response(401)]);

        expect(fn() => $client->pull('bad'))->toThrow(RuntimeException::class, 'Unauthorized');
    });
});

function storedBlob(Encryptor $enc, SessionDTO ...$sessions): string
{
    return $enc->encrypt((string) json_encode(array_map(fn(SessionDTO $s) => $s->toArray(), $sessions)));
}

function pulls(string $blob): Response
{
    return new Response(200, [], (string) json_encode(['sessions' => $blob, 'count' => 1]));
}

it('push adds to what the server holds, keeping the longer copy of each session', function (): void {
    withTempDir(function (string $dir): void {
        $enc     = new Encryptor($dir . '/key');
        $blob    = storedBlob($enc, syncSession('other-tool', 3, 'claude-code'), syncSession('continued-elsewhere', 5), syncSession('continued-here', 1));
        $history = [];
        $client  = syncClientWith($enc, [pulls($blob), new Response(200)], $history);

        $total = $client->push(collect([syncSession('continued-elsewhere', 2), syncSession('continued-here', 4), syncSession('new')]), 'tok', 'cursor');

        $body   = json_decode((string) $history[1]['request']->getBody(), true);
        $turns  = array_column(json_decode($enc->decrypt($body['sessions']), true), 'turn_count', 'id');
        expect($total)->toBe(4)
            ->and($turns)->toBe(['other-tool' => 3, 'continued-elsewhere' => 5, 'continued-here' => 4, 'new' => 1])
            ->and($body['base_hash'])->toBe(hash('sha256', $blob))
            ->and($body['source_tool'])->toBe('cursor')
            ->and($history[0]['request']->getUri()->getQuery())->toBe('for=merge');
    });
});

it('push merges again when another machine pushed in between', function (): void {
    withTempDir(function (string $dir): void {
        $enc     = new Encryptor($dir . '/key');
        $history = [];
        $client  = syncClientWith($enc, [
            pulls(storedBlob($enc, syncSession('a'))), new Response(409),
            pulls(storedBlob($enc, syncSession('a'), syncSession('b'))), new Response(200),
        ], $history);

        expect($client->push(collect([syncSession('c')]), 'tok'))->toBe(3)
            ->and($history)->toHaveCount(4);
    });
});

it("push refuses to discard sessions it can't decrypt, unless told to", function (): void {
    withTempDir(function (string $dir): void {
        $blob    = storedBlob(new Encryptor($dir . '/other-key'), syncSession('a'));
        $enc     = new Encryptor($dir . '/key');
        $enc->getOrCreateKey();
        $history = [];
        $client  = syncClientWith($enc, [pulls($blob), new Response(200)], $history);

        expect(fn() => $client->push(collect([syncSession('b')]), 'tok'))->toThrow(RuntimeException::class, 'nothing was pushed')
            ->and($history)->toHaveCount(1)
            ->and($client->push(collect([syncSession('b')]), 'tok', null, replace: true))->toBe(1);
    });
});
