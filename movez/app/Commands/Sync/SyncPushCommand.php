<?php
declare(strict_types=1);

namespace App\Commands\Sync;

use App\Services\Encryptor;
use App\Services\SyncClient;
use App\Services\ToolDetector;
use App\Support\ProjectFilter;
use LaravelZero\Framework\Commands\Command;

class SyncPushCommand extends Command
{
    use ResolvesSyncCredentials;

    protected $signature = 'sync:push
                            {--token= : API token (or MOVEZ_TOKEN env var, or ~/.movez/token)}
                            {--server= : Sync server base URL (or MOVEZ_SERVER_URL env var)}
                            {--tool=auto : Tool to push sessions from; comma-separate several, or "all" for every tool detected}
                            {--project= : Only push sessions belonging to this project path}
                            {--replace : Discard what the server holds instead of adding to it}';

    protected $description = 'Push encrypted sessions to the MoveZ sync server';

    public function handle(ToolDetector $detector, Encryptor $encryptor): int
    {
        $token    = $this->resolveToken();
        $baseUrl  = $this->resolveServer();
        $toolName = (string) $this->option('tool');
        $project  = $this->option('project');

        if ($this->missingCredentials($token, $baseUrl)) {
            return self::FAILURE;
        }

        if ($toolName === 'auto') {
            $detected = $detector->detect();
            if (empty($detected)) {
                $this->error('No supported AI coding tools detected');
                return self::FAILURE;
            }
            $toolName = $detected[0];
        }

        try {
            $tools    = $toolName === 'all' ? $detector->detect() : array_filter(array_map('trim', explode(',', $toolName)));
            $sessions = collect();
            foreach ($tools as $tool) {
                $sessions = $sessions->concat($detector->getParser($tool)->parse((string) ($project ?? getcwd())));
            }
            $sessions = ProjectFilter::apply($sessions->values(), $project);

            if ($sessions->isEmpty()) {
                $this->warn("No sessions to push from {$toolName}; the server's copy is unchanged.");
                return self::SUCCESS;
            }

            $total = (new SyncClient((string) $baseUrl, $encryptor))
                ->push($sessions, (string) $token, count($tools) === 1 ? reset($tools) : 'several tools', (bool) $this->option('replace'));
        } catch (\Throwable $e) {
            $this->error('Push failed: ' . $e->getMessage());
            return self::FAILURE;
        }

        $this->info("Pushed {$sessions->count()} session(s) from {$toolName} to {$baseUrl} (it now holds {$total})");
        $this->line("Pulling on another machine needs the same key: run `movez key:export` here and `movez key:import` there (fingerprint {$encryptor->fingerprint()}).");
        return self::SUCCESS;
    }
}
