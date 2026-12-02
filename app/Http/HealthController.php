<?php
declare(strict_types=1);

namespace App\Http;

use RouteJet\Http\Request;

final class HealthController
{
    public function show(Request $request): array
    {
        return ['status' => 'ok'];
    }

    public function echoJson(Request $request): mixed
    {
        return $request->json();
    }

    public function user(Request $request, string $id): array
    {
        return ['id' => $id];
    }
}
