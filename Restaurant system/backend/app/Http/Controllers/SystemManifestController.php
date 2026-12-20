<?php

namespace App\Http\Controllers;

use App\Models\TenantLicense;
use Illuminate\Http\JsonResponse;

class SystemManifestController extends Controller
{
    public function __invoke(): JsonResponse
    {
        $active = config('system.active_verticals');
        $license = TenantLicense::current();

        return response()->json([
            'setup_type' => config('system.setup_type'),
            'verticals' => collect(config('system.verticals'))
                ->mapWithKeys(fn (string $v) => [$v => in_array($v, $active, true)]),
            'mfs_mode' => config('payments.mfs_mode'),
            'vat_rate' => config('system.vat_rate'),
            'plan_tier' => $license->plan_tier,
            'license_status' => $license->status,
            'paid_until' => $license->paid_until?->toDateString(),
            'maps_provider' => $license->maps_provider,
        ]);
    }
}
