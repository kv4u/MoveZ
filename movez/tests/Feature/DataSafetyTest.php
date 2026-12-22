<?php
declare(strict_types=1);

use App\DTOs\SessionDTO;
use App\DTOs\TurnDTO;
use App\Services\PathMapper;
use App\Support\PlatformPaths;
use App\Support\ProjectFilter;
use App\Writers\ClaudeCodeWriter;
use App\Writers\CursorWriter;
use Carbon\Carbon;

function safetySession(string $id, int $turns = 2, string $tool = 'cursor', string $project = '', string $path = ''): SessionDTO
{
    $at = Carbon::parse('2026-01-15T10:00:00Z');

    return new SessionDTO(
        id: $id, title: "Session {$id}", sourceTool: $tool, sourceMachineSha: 'abc',
        createdAt: $at, lastActiveAt: $at,
        turns: collect(range(1, $turns))->map(fn(int $n) => new TurnDTO($n % 2 ? 'user' : 'assistant', "{$id} turn {$n}", $at)),
        project: $project, projectPath: $path,
    );
}

function toolPath(string $tool, string $key, string $path): void
{
    config(["movez.tools.{$tool}.{$key}." . PlatformPaths::configKey() => $path]);
}

function writeJsonBundle(string $file, SessionDTO ...$sessions): void
{
    file_put_contents($file, json_encode(array_map(fn(SessionDTO $s) => $s->toArray(), $sessions)));
}

/** @return PDO an empty database with the one table MoveZ writes to */
function cursorDb(string $file, string $table): PDO
{
    $db = new PDO('sqlite:' . $file);
    $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $db->exec("CREATE TABLE {$table} (key TEXT UNIQUE ON CONFLICT REPLACE, value BLOB)");

    return $db;
}

it('import never replaces a conversation that has continued since the export', function (): void {
    withTempDir(function (string $dir): void {
        toolPath('claude-code', 'storage', $dir . '/claude');
        writeJsonBundle($dir . '/old.json', safetySession('s1', 2));
        writeJsonBundle($dir . '/new.json', safetySession('s1', 6));

        $this->artisan('import', ['--input' => $dir . '/new.json', '--tool' => 'claude-code', '--project' => $dir])
            ->expectsOutputToContain('Imported 1 session(s)');
        $file   = glob($dir . '/claude/*/s1.jsonl')[0];
        $before = file_get_contents($file);

        $this->artisan('import', ['--input' => $dir . '/old.json', '--tool' => 'claude-code', '--project' => $dir])
            ->expectsOutputToContain('Imported 0 session(s)')
            ->expectsOutputToContain('1 session(s) already there are as new or newer')
            ->assertExitCode(0);
        expect(file_get_contents($file))->toBe($before);

        $this->artisan('import', ['--input' => $dir . '/old.json', '--tool' => 'claude-code', '--project' => $dir, '--overwrite' => true])
            ->expectsOutputToContain('Imported 1 session(s)');
        expect(file_get_contents($file))->not->toContain('s1 turn 6');
    });
});

it("import leaves a tool's own session alone when the bundle has nothing newer", function (): void {
    withTempDir(function (string $dir): void {
        // A native transcript with a tool call, which bundles don't carry
        mkdir($dir . '/claude/proj', 0755, true);
        $native = $dir . '/claude/proj/s1.jsonl';
        file_put_contents($native, implode("\n", [
            '{"type":"user","cwd":"/work","timestamp":"2026-01-15T10:00:00Z","message":{"role":"user","content":"hi"}}',
            '{"type":"assistant","timestamp":"2026-01-15T10:00:01Z","message":{"role":"assistant","content":[{"type":"text","text":"ok"},{"type":"tool_use","name":"Edit"}]}}',
        ]) . "\n");
        $before = file_get_contents($native);

        toolPath('claude-code', 'storage', $dir . '/claude');
        writeJsonBundle($dir . '/b.json', safetySession('s1', 2, 'claude-code'));

        $this->artisan('import', ['--input' => $dir . '/b.json', '--tool' => 'claude-code', '--project' => $dir])->assertExitCode(0);

        expect(file_get_contents($native))->toBe($before)
            ->and(glob($dir . '/claude/*/s1.jsonl'))->toHaveCount(1);
    });
});

it('remaps whole folders only, in any case on Windows paths, and expands ~', function (): void {
    $mapper = new PathMapper();
    $home   = str_replace('\\', '/', PlatformPaths::expandHome('~'));

    expect($mapper->mapPath('D:/Projects', '/w', 'D:\\Projects\\app'))->toBe('/w/app')
        ->and($mapper->mapPath('D:/Projects', '/w', 'D:/Projects-old/app'))->toBe('D:/Projects-old/app')
        ->and($mapper->mapPath('D:/Projects/', '/w', 'd:/projects/app'))->toBe('/w/app')
        ->and($mapper->mapPath('/home/a', '/home/b/', '/home/a'))->toBe('/home/b')
        ->and($mapper->mapPath('/Home/a', '/x', '/home/a/app'))->toBe('/home/a/app')
        ->and($mapper->mapPath('D:/Projects', '~/work', 'D:/Projects/app'))->toBe($home . '/work/app');
});

it('--project matches the folder, not names that end the same way', function (): void {
    $sessions = collect([
        safetySession('app', path: '/work/app', project: 'app'),
        safetySession('sub', path: '/work/app/api', project: 'api'),
        safetySession('mobile', path: '/work/mobile-app', project: 'mobile-app'),
        safetySession('twin', path: '/other/app', project: 'app'),
        safetySession('nopath', project: 'app', tool: 'codex'),
        safetySession('nopath2', project: 'mobile-app', tool: 'codex'),
    ]);

    expect(ProjectFilter::apply($sessions, '/work/app')->pluck('id')->all())->toBe(['app', 'sub', 'nopath']);
});

it('writes everything under an explicit project, whatever the session was called', function (): void {
    withTempDir(function (string $dir): void {
        toolPath('claude-code', 'storage', $dir . '/claude');
        toolPath('cursor', 'storage', $dir . '/cursor');
        $session = safetySession('s1', project: 'storefront');

        (new ClaudeCodeWriter())->write(collect([$session]), '/work/my_api.v2');
        (new CursorWriter())->write(collect([$session]), '/work/api');

        // Claude Code turns every character that isn't a letter or digit into "-"
        expect(array_map('basename', glob($dir . '/claude/*')))->toBe(['-work-my-api-v2'])
            ->and(array_map('basename', glob($dir . '/cursor/*')))->toBe(['work-api']);
    });
});

it('does not switch on auto-accepted edits for imported Claude sessions', function (): void {
    withTempDir(function (string $dir): void {
        mkdir($dir . '/registry/machine/install', 0755, true);
        toolPath('claude-code', 'storage', $dir . '/claude');
        toolPath('claude-code', 'desktop_registry', $dir . '/registry');

        (new ClaudeCodeWriter())->write(collect([safetySession('s1')]), '/work/api');

        $entry = json_decode((string) file_get_contents(glob($dir . '/registry/machine/install/local_*.json')[0]), true);
        expect($entry['permissionMode'])->toBe('default');
    });
});

it("adds to Cursor's databases without disturbing what's there", function (): void {
    withTempDir(function (string $dir): void {
        mkdir($dir . '/ws/hash1', 0755, true);
        mkdir($dir . '/work/api', 0755, true);
        toolPath('cursor', 'storage', $dir . '/cursor');
        toolPath('cursor', 'global_db', $dir . '/global.vscdb');
        toolPath('cursor', 'workspace_storage', $dir . '/ws');

        $path = str_replace('\\', '/', $dir) . '/work/api';
        $uri  = 'file://' . (str_starts_with($path, '/') ? '' : '/') . str_replace(':', '%3A', $path);
        file_put_contents($dir . '/ws/hash1/workspace.json', json_encode(['folder' => $uri]));

        $global = cursorDb($dir . '/global.vscdb', 'cursorDiskKV');
        // "s_1" as a LIKE pattern also matches "sX1"
        $global->exec("INSERT INTO cursorDiskKV VALUES ('bubbleId:sX1:b', 'other session')");
        $local = cursorDb($dir . '/ws/hash1/state.vscdb', 'ItemTable');
        $local->exec("INSERT INTO ItemTable VALUES ('composer.composerData', '{\"allComposers\":[{\"composerId\":\"mine\",\"meta\":{}}],\"settings\":{}}')");

        $writer = new CursorWriter();
        $writer->write(collect([safetySession('s_1')]), $dir . '/work/api');
        $writer->write(collect([safetySession('s_1')]), $dir . '/work/api');

        $count = fn(string $like) => (int) $global->query("SELECT COUNT(*) FROM cursorDiskKV WHERE key LIKE '{$like}'")->fetchColumn();
        $state = (string) $local->query("SELECT value FROM ItemTable WHERE key = 'composer.composerData'")->fetchColumn();
        unset($global, $local, $writer);
        gc_collect_cycles();

        expect($count('bubbleId:sX1:%'))->toBe(1)
            ->and($count('bubbleId:s\\_1:%'))->toBe(0)
            ->and($count('composerData:s_1'))->toBe(1)
            ->and($state)->toContain('"meta":{}')->toContain('"settings":{}')
            ->and(array_column(json_decode($state, true)['allComposers'], 'composerId'))->toBe(['s_1', 'mine']);
        unset($count);
        gc_collect_cycles();
    });
})->skip(!extension_loaded('pdo_sqlite'), 'needs pdo_sqlite');

it("leaves a Cursor list it can't read untouched", function (): void {
    withTempDir(function (string $dir): void {
        mkdir($dir . '/ws/hash1', 0755, true);
        toolPath('cursor', 'storage', $dir . '/cursor');
        toolPath('cursor', 'workspace_storage', $dir . '/ws');
        file_put_contents($dir . '/ws/hash1/workspace.json', json_encode(['folder' => 'file:///work/api']));
        $local = cursorDb($dir . '/ws/hash1/state.vscdb', 'ItemTable');
        $local->exec("INSERT INTO ItemTable VALUES ('composer.composerData', '{broken')");

        (new CursorWriter())->write(collect([safetySession('s1')]), '/work/api');

        $value = $local->query('SELECT value FROM ItemTable')->fetchColumn();
        unset($local);
        gc_collect_cycles();
        expect($value)->toBe('{broken');
    });
})->skip(!extension_loaded('pdo_sqlite'), 'needs pdo_sqlite');

it('a failed export keeps the previous bundle', function (): void {
    withTempDir(function (string $dir): void {
        $packager = app(App\Services\Packager::class);
        $packager->pack(collect([safetySession('s1')]), $dir . '/a.cbz');
        expect(glob($dir . '/*'))->toHaveCount(1);

        expect(fn() => $packager->pack(collect([safetySession('s1')]), $dir . '/missing/a.cbz'))
            ->toThrow(RuntimeException::class, 'Folder does not exist');
        expect($packager->unpack($dir . '/a.cbz'))->toHaveCount(1);
    });
});
