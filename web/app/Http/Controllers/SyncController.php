<?php
declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\SyncBlob;
use App\Models\SyncEvent;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class SyncController extends Controller
{
    /**
     * POST /api/sync/push — body: { sessions: <encrypted blob>, count?: int, base_hash?: sha256 }
     *
     * base_hash is the hash of the blob the client merged into (of "" when there was
     * none). If the stored blob has changed since, the push would undo another
     * machine's, so it gets a 409 and the client merges again.
     */
    public function push(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'sessions'    => ['required', 'string'],
            'count'       => ['nullable', 'integer', 'min:0'],
            'source_tool' => ['nullable', 'string', 'max:50'],
            'base_hash'   => ['nullable', 'string', 'size:64'],
        ]);

        $user  = $request->user();
        $count = (int) ($validated['count'] ?? 0);

        $stored = DB::transaction(function () use ($validated, $user, $count): bool {
            // Lock the user rather than the blob, which may not exist yet
            User::whereKey($user->id)->lockForUpdate()->first();
            $current = SyncBlob::where('user_id', $user->id)->value('payload');

            if (isset($validated['base_hash']) && !hash_equals(hash('sha256', (string) $current), $validated['base_hash'])) {
                return false;
            }

            // Stored as-is: the payload stays encrypted at rest
            SyncBlob::updateOrCreate(
                ['user_id' => $user->id],
                ['payload' => $validated['sessions'], 'session_count' => $count],
            );

            return true;
        });

        if (!$stored) {
            return response()->json(['error' => 'The stored sessions changed since they were read'], 409);
        }

        SyncEvent::create([
            'user_id'       => $user->id,
            'event_type'    => 'push',
            'session_count' => $count,
            'source_tool'   => $validated['source_tool'] ?? null,
        ]);

        return response()->json(['status' => 'ok', 'count' => $count]);
    }

    /**
     * GET /api/sync/pull — returns { sessions: <encrypted blob>|null, count: int }
     *
     * ?for=merge marks the read a push starts with, which isn't a pull of its own.
     */
    public function pull(Request $request): JsonResponse
    {
        $user = $request->user();
        $blob = SyncBlob::where('user_id', $user->id)->first();

        if ($blob === null) {
            return response()->json(['sessions' => null, 'count' => 0]);
        }

        if ($request->query('for') !== 'merge') {
            SyncEvent::create([
                'user_id'       => $user->id,
                'event_type'    => 'pull',
                'session_count' => $blob->session_count,
            ]);
        }

        return response()->json(['sessions' => $blob->payload, 'count' => $blob->session_count]);
    }
}
