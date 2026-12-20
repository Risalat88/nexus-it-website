<?php

namespace App\Services;

use Generator;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** Full business data out as CSV or plain PDF so the client owns their data, whatever the licence status. */
class OwnerExportService
{
    public const DATASETS = ['orders', 'customers', 'menu_bom', 'ledger'];

    public function download(string $dataset, string $format): StreamedResponse
    {
        $name = "{$dataset}-".now()->format('Ymd-His').".{$format}";

        return $format === 'pdf'
            ? response()->streamDownload(fn () => print ($this->pdf($dataset)), $name, ['Content-Type' => 'application/pdf'])
            : response()->streamDownload(function () use ($dataset) {
                $out = fopen('php://output', 'w');
                foreach ($this->rows($dataset) as $row) {
                    fputcsv($out, array_map($this->safeCell(...), $row));
                }
                fclose($out);
            }, $name, ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    /** Header row first, then data rows streamed with a cursor. */
    public function rows(string $dataset): Generator
    {
        $query = match ($dataset) {
            // Pickup PINs and delivery OTPs are secrets, not business records.
            'orders' => DB::table('orders')->leftJoin('virtual_brands', 'virtual_brands.id', '=', 'orders.virtual_brand_id')
                ->orderBy('orders.id')->select('orders.id', 'orders.created_at', 'virtual_brands.name as brand', 'orders.mode', 'orders.status',
                    'orders.payment_method', 'orders.customer_id', 'orders.delivery_zone_id', 'orders.subtotal', 'orders.delivery_fee',
                    'orders.vat_amount', 'orders.total', 'orders.sla_minutes', 'orders.sla_result', 'orders.picked_up_at', 'orders.delivered_at'),
            'customers' => DB::table('users')->where('role', 'customer')->orderBy('id')
                ->select('id', 'name', 'phone', 'email', 'phone_verified_at', 'created_at'),
            'menu_bom' => DB::table('menu_items')->join('virtual_brands', 'virtual_brands.id', '=', 'menu_items.virtual_brand_id')
                ->leftJoin('recipe_bom_lines', 'recipe_bom_lines.menu_item_id', '=', 'menu_items.id')
                ->leftJoin('raw_ingredients', 'raw_ingredients.id', '=', 'recipe_bom_lines.raw_ingredient_id')
                ->orderBy('menu_items.id')->orderBy('recipe_bom_lines.id')
                ->select('virtual_brands.name as brand', 'menu_items.id as item_id', 'menu_items.name as item', 'menu_items.price',
                    'menu_items.is_active', 'raw_ingredients.name as ingredient', 'recipe_bom_lines.qty', 'raw_ingredients.unit',
                    'recipe_bom_lines.wastage_pct', 'raw_ingredients.avg_cost'),
            'ledger' => DB::table('journal_lines')->join('journal_entries', 'journal_entries.id', '=', 'journal_lines.journal_entry_id')
                ->orderBy('journal_entries.id')->orderBy('journal_lines.id')
                ->select('journal_entries.id as entry_id', 'journal_entries.posted_at', 'journal_entries.event',
                    'journal_entries.reverses_entry_id', 'journal_lines.account_code', 'journal_lines.cost_center_brand_id',
                    'journal_lines.debit', 'journal_lines.credit', 'journal_entries.hash'),
        };

        $header = false;
        foreach ($query->cursor() as $row) {
            $row = (array) $row;
            if (! $header) {
                $header = true;
                yield array_keys($row);
            }
            yield array_values($row);
        }
        if (! $header) {
            yield array_map(fn ($c) => preg_replace('/^.* as /', '', last(explode('.', $c))), $query->columns);
        }
    }

    // Stop spreadsheet formula injection from customer-typed names.
    private function safeCell(mixed $v): mixed
    {
        return is_string($v) && $v !== '' && str_contains('=+-@', $v[0]) && ! is_numeric($v) ? "'".$v : $v;
    }

    /** Minimal text PDF (Courier, A4 landscape), no extra dependency. */
    public function pdf(string $dataset): string
    {
        // shortcut: whole PDF built in memory; for very large ledgers use CSV.
        $lines = [strtoupper($dataset).' export '.now()->toDateTimeString(), ''];
        foreach ($this->rows($dataset) as $row) {
            $lines[] = implode(' | ', array_map(fn ($v) => (string) $v, $row));
        }

        $pages = array_chunk($lines, 60);
        $objects = [1 => '<< /Type /Catalog /Pages 2 0 R >>', 3 => '<< /Type /Font /Subtype /Type1 /BaseFont /Courier >>'];
        $kids = [];
        foreach ($pages as $i => $chunk) {
            $text = '';
            foreach ($chunk as $line) {
                $line = substr(preg_replace('/[^\x20-\x7E]/', '?', $line), 0, 190);
                $text .= '('.strtr($line, ['\\' => '\\\\', '(' => '\\(', ')' => '\\)']).') Tj T* ';
            }
            $stream = "BT /F1 7 Tf 9 TL 20 575 Td {$text}ET";
            $content = 4 + $i * 2;
            $objects[$content] = '<< /Length '.strlen($stream)." >>\nstream\n{$stream}\nendstream";
            $objects[$content + 1] = "<< /Type /Page /Parent 2 0 R /MediaBox [0 0 842 595] /Resources << /Font << /F1 3 0 R >> >> /Contents {$content} 0 R >>";
            $kids[] = ($content + 1).' 0 R';
        }
        $objects[2] = '<< /Type /Pages /Kids ['.implode(' ', $kids).'] /Count '.count($kids).' >>';
        ksort($objects);

        $pdf = "%PDF-1.4\n";
        $offsets = [];
        foreach ($objects as $n => $body) {
            $offsets[$n] = strlen($pdf);
            $pdf .= "{$n} 0 obj\n{$body}\nendobj\n";
        }
        $xref = strlen($pdf);
        $pdf .= 'xref
0 '.(count($objects) + 1)."\n0000000000 65535 f \n";
        foreach ($offsets as $offset) {
            $pdf .= sprintf("%010d 00000 n \n", $offset);
        }

        return $pdf.'trailer << /Size '.(count($objects) + 1)." /Root 1 0 R >>\nstartxref\n{$xref}\n%%EOF";
    }
}
