<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

/** Notes which app build last called the API (X-App-Version: rider/1.2.0+7) and its printer heartbeat, with throttled writes. */
class RecordAppVersion
{
    public function handle(Request $request, Closure $next): Response
    {
        $header = (string) $request->header('X-App-Version');
        $m = [];
        if (preg_match('#^(customer|rider|manager|kitchen|client-pc)/(\d+\.\d+\.\d+(?:\+\d+)?)$#', $header, $m) && Cache::add("appver:{$header}", 1, 600)) {
            DB::table('system_status')->upsert([['key' => "app_version:{$m[1]}", 'value' => $m[2], 'updated_at' => now()]], ['key'], ['value', 'updated_at']);
        }

        // Manager app's Bluetooth KOT printer heartbeat (X-Printer-Status: ok|paper_out|offline|error).
        $printer = (string) $request->header('X-Printer-Status');
        if (isset($m[1]) && in_array($printer, ['ok', 'paper_out', 'offline', 'error'], true) && Cache::add("btprinter:{$m[1]}:{$printer}", 1, 60)) {
            DB::table('system_status')->upsert([['key' => "bt_printer:{$m[1]}", 'value' => $printer, 'updated_at' => now()]], ['key'], ['value', 'updated_at']);
        }

        return $next($request);
    }
}
