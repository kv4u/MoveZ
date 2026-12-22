<?php
declare(strict_types=1);

namespace App\Support;

use App\Contracts\WriterInterface;
use App\DTOs\SessionDTO;
use Illuminate\Support\Collection;

/**
 * Decides which project each imported session is written under.
 *
 * With an explicit --project everything goes there. Otherwise each session
 * goes back to the project it came from (after any --from-path/--to-path
 * remap), as long as that place exists on this machine; the rest fall back
 * to the current directory.
 */
final class ProjectTargets
{
    /**
     * @param Collection<int, SessionDTO> $sessions
     * @return array{written: array<string, int>, fallback: int} Sessions written per project path,
     *         and how many had no usable project of their own
     */
    public static function write(WriterInterface $writer, Collection $sessions, ?string $project, ?string $fallback = null): array
    {
        if ($sessions->isEmpty()) {
            return ['written' => [], 'fallback' => 0];
        }

        if ($project !== null && trim($project) !== '') {
            $project = PlatformPaths::expandHome(trim($project));
            // "." and "../app" mean nothing to the tools that read the session later
            $project = realpath($project) ?: $project;
            $writer->write($sessions, $project);

            return ['written' => [$project => $sessions->count()], 'fallback' => 0];
        }

        $fallback ??= (string) getcwd();
        $written    = [];
        $unplaced   = 0;
        $groups     = [];

        foreach ($sessions as $session) {
            $path = self::usablePath($session, $fallback);
            $unplaced += $path === null ? 1 : 0;
            $groups[$path ?? $fallback][] = $session;
        }

        foreach ($groups as $path => $group) {
            $writer->write(collect($group), (string) $path);
            $written[$path] = count($group);
        }

        return ['written' => $written, 'fallback' => $unplaced];
    }

    private static function usablePath(SessionDTO $session, string $fallback): ?string
    {
        // The project may not be cloned yet; its parent existing is enough to know the path is meant for here
        $path = $session->projectPath;
        if (PlatformPaths::isAbsolute($path) && (is_dir($path) || is_dir(dirname($path)))) {
            return $path;
        }

        // Older bundles hold only the project's name: look for it next to, or in, the current directory
        if (preg_match('/^[^\/\\\\:]+$/', $session->project) === 1 && !in_array($session->project, ['.', '..'], true)) {
            foreach ([dirname($fallback), $fallback] as $parent) {
                $candidate = rtrim($parent, '/\\') . DIRECTORY_SEPARATOR . $session->project;
                if (is_dir($candidate)) {
                    return $candidate;
                }
            }
        }

        return null;
    }
}
