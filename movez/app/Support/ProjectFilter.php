<?php
declare(strict_types=1);

namespace App\Support;

use App\DTOs\SessionDTO;
use Illuminate\Support\Collection;

/**
 * Restricts a session collection to the ones belonging to a project path.
 *
 * Sessions that record their full folder are matched on it (subfolders
 * included). The rest only have a readable project name, which is compared
 * with the requested folder's name.
 */
final class ProjectFilter
{
    /**
     * @param  Collection<int, SessionDTO> $sessions
     * @return Collection<int, SessionDTO>
     */
    public static function apply(Collection $sessions, ?string $projectPath): Collection
    {
        if ($projectPath === null || trim($projectPath) === '') {
            return $sessions;
        }

        // Resolve relative paths like "." or "../app" to a real folder
        $projectPath = PlatformPaths::expandHome(trim($projectPath));
        $resolved    = realpath($projectPath) ?: $projectPath;
        $name        = self::normaliseName(basename(self::normalisePath($resolved)));
        if ($name === '') {
            return $sessions;
        }

        // Both spellings: a tool may have recorded the path through a symlink
        $wanted   = array_unique([self::normalisePath($resolved), self::normalisePath($projectPath)]);
        $wanted   = array_filter($wanted, fn(string $p): bool => preg_match('#^([a-z]:)?/#i', $p) === 1);

        return $sessions->filter(function (SessionDTO $session) use ($wanted, $name): bool {
            if ($wanted !== [] && $session->projectPath !== '') {
                $actual = self::normalisePath($session->projectPath) . '/';
                foreach ($wanted as $path) {
                    if (str_starts_with($actual, $path . '/')) {
                        return true;
                    }
                }

                return false;
            }

            $project = self::normaliseName($session->project);

            // Cursor's guessed names can keep parent folders in front ("work-my-app")
            return $project === $name || ($session->sourceTool === 'cursor' && str_ends_with($project, '-' . $name));
        })->values();
    }

    private static function normalisePath(string $path): string
    {
        $path = rtrim(str_replace('\\', '/', $path), '/');

        // Windows and macOS file systems ignore case
        return PHP_OS_FAMILY === 'Linux' ? $path : strtolower($path);
    }

    private static function normaliseName(string $name): string
    {
        return trim((string) preg_replace('/[^a-z0-9]+/', '-', strtolower($name)), '-');
    }
}
