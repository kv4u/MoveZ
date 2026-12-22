<?php
declare(strict_types=1);

namespace App\Support;

use App\Contracts\ParserInterface;
use App\Contracts\WriterInterface;
use App\DTOs\SessionDTO;
use Illuminate\Support\Collection;

/**
 * Keeps an import from replacing a conversation that has moved on.
 *
 * Bundles hold text turns only, so writing one over a tool's own session loses
 * its tool calls, and writing an old copy over a continued one loses the new
 * turns. A session already in the target tool is therefore kept when it has
 * more turns than the incoming one, or as many and it is the tool's own.
 */
final class OverwriteGuard
{
    /**
     * @param  Collection<int, SessionDTO> $sessions
     * @return array{0: Collection<int, SessionDTO>, 1: int} Sessions to write, and how many were kept as they are
     */
    public static function filter(ParserInterface $parser, WriterInterface $writer, Collection $sessions): array
    {
        $existing = [];
        foreach ($parser->parseMetadata('') as $session) {
            $existing[$session->id] = max($existing[$session->id] ?? 0, $session->turnCount());
        }

        $write = $sessions->filter(function (SessionDTO $session) use ($existing, $writer): bool {
            $current = $existing[$writer->targetId($session->id)] ?? null;
            if ($current === null) {
                return true;
            }

            $own = $session->sourceTool === $writer->toolName();

            return $own ? $session->turnCount() > $current : $session->turnCount() >= $current;
        })->values();

        return [$write, $sessions->count() - $write->count()];
    }
}
