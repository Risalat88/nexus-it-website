<?php

namespace App\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;

class PublicController extends Controller
{
    public function zones(): JsonResponse
    {
        return response()->json(['zones' => DB::table('delivery_zones')->where('is_active', true)->orderBy('name')
            ->get(['id', 'name', 'base_fee', 'sla_minutes'])]);
    }

    public function vapidKey(): JsonResponse
    {
        return response()->json(['public_key' => config('system.vapid.public_key')]);
    }
}
