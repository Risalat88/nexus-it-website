<?php

namespace App\Http\Controllers;

use App\Services\InventoryQuotaService;
use Illuminate\Http\JsonResponse;

class MenuAvailabilityController extends Controller
{
    public function __invoke(InventoryQuotaService $inventory): JsonResponse
    {
        return response()->json(['items' => $inventory->availability()]);
    }
}
