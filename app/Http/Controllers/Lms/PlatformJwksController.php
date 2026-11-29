<?php

namespace App\Http\Controllers\Lms;

use App\Domain\Lms\Connectors\Support\BrightspaceKeys;
use App\Domain\Lms\Enums\LmsDriver;
use App\Models\Lms\LmsPlatform;
use Illuminate\Http\JsonResponse;

/**
 * The public key a platform verifies our client assertions with (D2L Brightspace JWKS URL).
 * Public by nature; only platforms whose driver signs assertions have one.
 */
class PlatformJwksController
{
    public function __invoke(string $code): JsonResponse
    {
        $platform = LmsPlatform::query()->where('code', $code)->where('driver', LmsDriver::Brightspace->value)->first();
        $jwks = $platform === null ? null : BrightspaceKeys::jwks($platform);
        abort_if($jwks === null, 404);

        return response()->json($jwks)->header('Cache-Control', 'public, max-age=300');
    }
}
