<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class AuditProductCatalogue extends Command
{
    protected $signature = 'catalogue:audit {--business= : Required business ID} {--since=2026-11-25 : Nairobi calendar date separating old and new products}';

    protected $description = 'Read-only catalogue and stock reconciliation; never merges products or changes balances';

    public function handle(): int
    {
        $businessId = filter_var($this->option('business'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $date = (string) $this->option('since');
        if (!$businessId || !DB::table('businesses')->where('id', $businessId)->exists()
            || !preg_match('/^\d{4}-\d{2}-\d{2}$/D', $date)
            || !checkdate((int) substr($date, 5, 2), (int) substr($date, 8, 2), (int) substr($date, 0, 4))) {
            $this->error('Supply an existing --business ID and a valid --since date (YYYY-MM-DD).');
            return self::FAILURE;
        }

        // Application timestamps are stored in config(app.timezone), currently UTC.
        $cutoff = Carbon::createFromFormat('!Y-m-d', $date, 'Africa/Nairobi')->setTimezone(config('app.timezone'))->toDateTimeString();
        $products = DB::table('products')->where('business_id', $businessId);
        $stocks = DB::table('product_stocks')->where('business_id', $businessId);
        $duplicates = [];
        foreach (['sku', 'barcode', 'serial_number', 'name'] as $column) {
            // Identical names are review candidates only; identifiers and variants must be verified.
            $groups = (clone $products)->whereNotNull($column)->whereRaw("TRIM({$column}) != ''")
                ->selectRaw("LOWER(TRIM({$column})) as identifier, COUNT(*) as records_count")
                ->groupByRaw("LOWER(TRIM({$column}))")->havingRaw('COUNT(*) > 1')->get();
            $duplicates[$column] = $groups->map(fn ($group) => [
                'product_ids' => (clone $products)->whereRaw("LOWER(TRIM({$column})) = ?", [$group->identifier])->orderBy('id')->pluck('id')->all(),
                'records' => (int) $group->records_count,
            ])->all();
        }

        $references = [];
        foreach (['sale_items', 'supplier_invoice_items', 'purchase_receipt_lines', 'stock_movements', 'stock_adjustments', 'stock_period_lines'] as $table) {
            $references[$table] = Schema::hasTable($table)
                ? DB::table($table)->whereIn('product_id', (clone $products)->select('id'))->count()
                : null;
        }

        $report = [
            'read_only' => true,
            'business_id' => $businessId,
            'connection' => DB::connection()->getDriverName(),
            'database' => DB::connection()->getDatabaseName(),
            'catalogue_table' => 'products',
            'cutoff_nairobi' => $date . ' 00:00:00',
            'cutoff_stored_timezone' => $cutoff,
            'products' => (clone $products)->count(),
            'older_products' => (clone $products)->where('created_at', '<', $cutoff)->count(),
            'newer_products' => (clone $products)->where('created_at', '>=', $cutoff)->count(),
            'undated_products' => (clone $products)->whereNull('created_at')->count(),
            'inactive_products' => (clone $products)->where('is_active', false)->count(),
            'products_without_stock_rows' => (clone $products)->whereNotExists(fn ($query) => $query->selectRaw('1')->from('product_stocks')
                ->whereColumn('product_stocks.product_id', 'products.id')->where('product_stocks.business_id', $businessId))->count(),
            'stock_by_branch_location' => (clone $stocks)->select('branch_id', 'location')->selectRaw('COUNT(*) as stock_rows, SUM(quantity) as units')
                ->groupBy('branch_id', 'location')->orderBy('branch_id')->orderBy('location')->get()->all(),
            'stock_without_branch' => (clone $stocks)->whereNull('branch_id')->count(),
            'stock_with_invalid_branch' => (clone $stocks)->whereNotNull('branch_id')->whereNotExists(fn ($query) => $query->selectRaw('1')->from('branches')
                ->whereColumn('branches.id', 'product_stocks.branch_id')->where('branches.business_id', $businessId))->count(),
            'stock_with_invalid_product_owner' => (clone $stocks)->whereNotExists(fn ($query) => $query->selectRaw('1')->from('products')
                ->whereColumn('products.id', 'product_stocks.product_id')->where('products.business_id', $businessId))->count(),
            'duplicate_candidates' => $duplicates,
            'historical_reference_counts' => $references,
            'planned_data_changes' => 0,
            'merge_policy' => 'No automatic merge. Names alone never establish identity. Verify identifiers, variants and stock provenance within this business.',
        ];
        $this->line(json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
        return self::SUCCESS;
    }
}
