<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const COLUMNS = ['cost_price', 'depot_price', 'dealer_price', 'retail_seller_price'];

    public function up(): void
    {
        // Nullable for legacy catalog rows. No backfill or stock/journal updates.
        // Recover safely if a previous MySQL DDL attempt finished only one table.
        foreach (['products', 'product_variants'] as $name) {
            $missing = array_filter(self::COLUMNS, fn ($column) => ! Schema::hasColumn($name, $column));
            if ($missing !== []) {
                Schema::table($name, function (Blueprint $table) use ($missing): void {
                    foreach ($missing as $column) {
                        $table->decimal($column, 18, 2)->nullable();
                    }
                });
            }
        }
    }

    public function down(): void
    {
        // Production rollback restores code only, never drops entered prices.
        throw new \RuntimeException('Product pricing data is retained. Restore code only or use a reviewed database backup.');
    }
};
