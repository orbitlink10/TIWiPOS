<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private function hasIndex(string $name): bool
    {
        // Schema inspection is read-only and must also work during migrate --pretend.
        return DB::connection()->withoutPretending(fn () => Schema::hasIndex('product_stocks', $name));
    }

    public function up(): void
    {
        // Keep product_id first so this index also supports its foreign key on MySQL.
        if (!$this->hasIndex('product_stocks_product_branch_location_unique')) {
            Schema::table('product_stocks', function (Blueprint $table) {
                $table->unique(['product_id', 'branch_id', 'location'], 'product_stocks_product_branch_location_unique');
            });
        }
        if ($this->hasIndex('product_stocks_product_id_location_unique')) {
            Schema::table('product_stocks', function (Blueprint $table) {
                $table->dropUnique('product_stocks_product_id_location_unique');
            });
        }
    }

    public function down(): void
    {
        // Never collapse valid balances in separate branches just to restore the old index.
        if (DB::connection()->withoutPretending(fn () => DB::table('product_stocks')->select('product_id', 'location')
            ->groupBy('product_id', 'location')->havingRaw('COUNT(*) > 1')->exists())) {
            throw new RuntimeException('Cannot restore branch-blind stock uniqueness while separate branch balances exist. Keep this schema or restore a verified backup; no balances were changed.');
        }
        if (!$this->hasIndex('product_stocks_product_id_location_unique')) {
            Schema::table('product_stocks', function (Blueprint $table) {
                $table->unique(['product_id', 'location']);
            });
        }
        if ($this->hasIndex('product_stocks_product_branch_location_unique')) {
            Schema::table('product_stocks', function (Blueprint $table) {
                $table->dropUnique('product_stocks_product_branch_location_unique');
            });
        }
    }
};
