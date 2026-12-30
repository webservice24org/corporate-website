<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

return new class extends Migration {
    public function up(): void
    {
        if (!Schema::hasTable('production_receipts')) {
            Schema::create('production_receipts', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('company_id')->constrained()->restrictOnDelete();
                $table->string('number', 64)->unique();
                $table->string('batch_number', 100);
                $table->foreignId('warehouse_id')->constrained()->restrictOnDelete();
                $table->foreignId('product_id')->constrained()->restrictOnDelete();
                $table->foreignId('product_variant_id')->nullable()->constrained()->restrictOnDelete();
                $table->foreignId('unit_id')->constrained()->restrictOnDelete();
                $table->date('document_date');
                $table->string('currency_code', 3);
                $table->decimal('quantity', 18, 4);
                $table->decimal('unit_cost', 18, 4);
                $table->decimal('total_cost', 18, 4);
                $table->decimal('gl_amount', 20, 2);
                $table->string('cost_source', 20);
                $table->text('notes')->nullable();
                $table->string('status', 20)->default('draft');
                $table->foreignId('stock_movement_id')->nullable()->unique()->constrained()->restrictOnDelete();
                $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
                $table->foreignId('posted_by')->nullable()->constrained('users')->restrictOnDelete();
                $table->timestamp('posted_at')->nullable();
                $table->timestamps();
                $table->unique(['company_id', 'batch_number'], 'prod_receipt_batch_uniq');
                $table->index(['company_id', 'status', 'document_date'], 'prod_receipt_state_date_idx');
            });
        }
        foreach (['view', 'create', 'post'] as $action) {
            $permission = Permission::findOrCreate('erp.production-receipts.'.$action, 'web');
            $role = Role::query()->where('name', 'super-admin')->where('guard_name', 'web')->first();
            if ($role !== null) $role->givePermissionTo($permission);
        }
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        throw new LogicException('Production receipts are retained. Use the guarded source-only rollback before using the module.');
    }
};
