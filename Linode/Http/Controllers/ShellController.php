<?php

namespace Modules\Servers\Linode\Http\Controllers;

use App\Http\Controllers\Concerns\ResolvesClient;
use App\Http\Controllers\Controller;
use App\Models\Service;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Modules\Servers\Linode\LinodeShell;

class ShellController extends Controller
{
    use ResolvesClient;

    public function exec(Request $request, Service $service): JsonResponse
    {
        abort_if((int) $service->client_id !== $this->getClientId(), 403);

        if (strtolower((string) $service->status) !== 'active') {
            return response()->json([
                'ok' => false,
                'message' => 'Management actions are available while the service is active.',
            ], 409);
        }

        abort_unless(
            strtolower((string) $service->product?->server_type) === 'linode'
            && strtolower((string) $service->server?->type) === 'linode',
            403
        );

        $validated = $request->validate([
            'command' => 'nullable|string|max:4000',
            'cwd' => 'nullable|string|max:255',
            'confirm_host_key' => 'nullable|boolean',
        ]);

        $result = app(LinodeShell::class)->exec(
            $service,
            (string) ($validated['command'] ?? ''),
            (string) ($validated['cwd'] ?? ''),
            (bool) ($validated['confirm_host_key'] ?? false)
        );

        return response()->json($result, $result['ok'] ? 200 : 422);
    }
}
