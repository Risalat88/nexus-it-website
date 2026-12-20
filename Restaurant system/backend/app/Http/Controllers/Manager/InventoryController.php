<?php

namespace App\Http\Controllers\Manager;

use App\Http\Controllers\Controller;
use App\Models\Order;
use App\Services\InventoryQuotaService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class InventoryController extends Controller
{
    public function __construct(private InventoryQuotaService $inventory) {}

    public function restock(Request $request): JsonResponse
    {
        $data = $request->validate([
            'paid_via' => ['required', Rule::in(['cash', 'mfs_sim', 'supplier_payable'])],
            'mfs_personal_sim_id' => ['nullable', 'required_if:paid_via,mfs_sim', 'integer', 'exists:mfs_personal_sims,id'],
            'supplier_name' => ['nullable', 'string', 'max:255'],
            'invoice_no' => ['nullable', 'string', 'max:64'],
            'lines' => ['required', 'array', 'min:1'],
            'lines.*.raw_ingredient_id' => ['required', 'integer', 'distinct', 'exists:raw_ingredients,id'],
            'lines.*.qty' => ['required', 'numeric', 'gt:0'],
            'lines.*.unit_cost' => ['required', 'numeric', 'gte:0'],
        ]);

        return response()->json(['capacity' => $this->inventory->logPantryRestock($data, $request->user())], 201);
    }

    public function wastage(Request $request): JsonResponse
    {
        $data = $request->validate([
            'raw_ingredient_id' => ['required', 'integer', 'exists:raw_ingredients,id'],
            'qty' => ['required', 'numeric', 'gt:0'],
            'reason' => ['required', 'string', 'max:255'],
        ]);

        $log = $this->inventory->logWastage($data['raw_ingredient_id'], (float) $data['qty'], $data['reason'], $request->user());

        return response()->json(['id' => $log->id, 'cost' => number_format((float) $log->cost, 2, '.', '')], 201);
    }

    public function capacity(Request $request): JsonResponse
    {
        $date = $request->validate(['date' => ['nullable', 'date_format:Y-m-d']])['date'] ?? null;

        return response()->json(['items' => $this->inventory->estimateCapacity($date)]);
    }

    public function publish(Request $request): JsonResponse
    {
        $data = $request->validate([
            'date' => ['required', 'date_format:Y-m-d', 'after_or_equal:today'],
            'items' => ['required', 'array', 'min:1'],
            'items.*.menu_item_id' => ['required', 'integer', 'distinct', 'exists:menu_items,id'],
            'items.*.on_demand_qty' => ['required', 'integer', 'min:0'],
        ]);

        $this->inventory->publishQuotas($data['date'], collect($data['items'])->pluck('on_demand_qty', 'menu_item_id')->all());

        return response()->json(status: 204);
    }

    public function commitQuota(Order $order): JsonResponse
    {
        $this->inventory->commitQuota($order);

        return response()->json(status: 204);
    }

    public function deductBom(Order $order): JsonResponse
    {
        $this->inventory->deductBomForOrder($order);

        return response()->json(status: 204);
    }
}
