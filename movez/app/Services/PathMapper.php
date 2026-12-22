<?php
declare(strict_types=1);

namespace App\Services;

use App\DTOs\FileDiffDTO;
use App\DTOs\SessionDTO;
use App\DTOs\TurnDTO;
use App\Support\PlatformPaths;
use Illuminate\Support\Collection;

final class PathMapper
{
    /**
     * Remap all file paths within sessions from one base path to another.
     * Returns a new Collection — original sessions are never mutated.
     *
     * @param  Collection<int, SessionDTO> $sessions
     * @return Collection<int, SessionDTO>
     */
    public function remap(string $from, string $to, Collection $sessions): Collection
    {
        return $sessions->map(function (SessionDTO $session) use ($from, $to): SessionDTO {
            $projectPath = $session->projectPath !== '' ? $this->mapPath($from, $to, $session->projectPath) : '';

            return new SessionDTO(
                id:               $session->id,
                title:            $session->title,
                sourceTool:       $session->sourceTool,
                sourceMachineSha: $session->sourceMachineSha,
                createdAt:        $session->createdAt,
                lastActiveAt:     $session->lastActiveAt,
                project:          $projectPath !== $session->projectPath ? basename($projectPath) : $session->project,
                projectPath:      $projectPath,
                turnCount:        $session->turnCount,
                turns:            $session->turns->map(
                    fn(TurnDTO $turn) => new TurnDTO(
                        role:            $turn->role,
                        content:         $turn->content,
                        timestamp:       $turn->timestamp,
                        filesReferenced: array_map(
                            fn(string $p) => $this->mapPath($from, $to, $p),
                            $turn->filesReferenced,
                        ),
                        fileDiffs: $turn->fileDiffs->map(
                            fn(FileDiffDTO $d) => new FileDiffDTO(
                                file: $this->mapPath($from, $to, $d->file),
                                diff: $d->diff,
                            )
                        ),
                        reasoningTrace: $turn->reasoningTrace,
                        toolCalls:      $turn->toolCalls,
                    )
                ),
            );
        });
    }

    /**
     * Map one path. Only whole folders match ("D:/Projects" is not a prefix of
     * "D:/Projects-old"), Windows paths match in any case, and a leading "~" in
     * either base is the home folder: quoted arguments reach us unexpanded.
     */
    public function mapPath(string $from, string $to, string $path): string
    {
        $normPath = str_replace('\\', '/', $path);
        $normFrom = $this->normaliseBase($from);
        $normTo   = $this->normaliseBase($to);

        [$haystack, $needle] = preg_match('#^[A-Za-z]:#', $normFrom) === 1
            ? [strtolower($normPath), strtolower($normFrom)]
            : [$normPath, $normFrom];

        if ($haystack !== $needle && !str_starts_with($haystack, $needle . '/')) {
            return $path;
        }

        $mapped = $normTo . substr($normPath, strlen($normFrom));

        return $mapped !== '' ? $mapped : '/';
    }

    private function normaliseBase(string $path): string
    {
        return rtrim(str_replace('\\', '/', PlatformPaths::expandHome(trim($path))), '/');
    }
}
