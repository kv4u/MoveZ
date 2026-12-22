<?php
declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\SyncEvent;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class DashboardController extends Controller
{
    public function index(Request $request): Response
    {
        $user = $request->user();

        // Sessions are encrypted before they get here, so counts, sizes and times are all this server knows
        $blob   = $user->syncBlob()->select(['session_count', 'updated_at'])->selectRaw('LENGTH(payload) as bytes')->first();
        $events = SyncEvent::where('user_id', $user->id)->latest('created_at')->latest('id')
            ->limit(8)->get(['id', 'event_type', 'session_count', 'source_tool', 'created_at']);

        return Inertia::render('Dashboard', [
            'stats' => [
                'total_sessions' => $blob?->session_count ?? 0,
                'stored_bytes'   => (int) ($blob?->bytes ?? 0),
                'last_sync'      => $events->first()?->created_at,
            ],
            'activity' => $events,
        ]);
    }
}
