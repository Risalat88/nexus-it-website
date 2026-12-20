<?php

namespace App\Http\Controllers\Owner;

use App\Http\Controllers\Controller;
use App\Services\OwnerExportService;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ExportController extends Controller
{
    public function __invoke(Request $request, OwnerExportService $exports, string $dataset): StreamedResponse
    {
        $format = $request->validate(['format' => ['nullable', 'in:csv,pdf']])['format'] ?? 'csv';

        return $exports->download($dataset, $format);
    }
}
