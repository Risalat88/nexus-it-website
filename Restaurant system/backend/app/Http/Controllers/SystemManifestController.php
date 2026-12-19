<?php

namespace App\Http\Controllers;

use Illuminate\Http\JsonResponse;

class SystemManifestController extends Controller
{
    public function __invoke(): JsonResponse
    {
        $active = config('system.active_verticals');

        return response()->json([
            'setup_type' => config('system.setup_type'),
            'verticals' => collect(config('system.verticals'))
                ->mapWithKeys(fn (string $v) => [$v => in_array($v, $active, true)]),
            'mfs_mode' => config('payments.mfs_mode'),
            'vat_rate' => config('system.vat_rate'),
        ]);
    }
}
