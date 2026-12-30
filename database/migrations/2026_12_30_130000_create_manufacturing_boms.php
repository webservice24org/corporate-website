<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
return new class extends Migration {
    public function up(): void {
        if(!Schema::hasTable('manufacturing_boms')) Schema::create('manufacturing_boms',function(Blueprint $t){
            $t->id();$t->foreignId('company_id')->constrained()->restrictOnDelete();
            $t->foreignId('product_id')->constrained()->restrictOnDelete();$t->foreignId('product_variant_id')->nullable()->constrained()->restrictOnDelete();
            $t->foreignId('unit_id')->constrained()->restrictOnDelete();$t->string('number',64)->unique();$t->string('title',180);
            $t->string('currency_code',3);$t->decimal('estimated_material_unit',18,4);$t->decimal('estimated_conversion_unit',18,4);$t->decimal('reference_sale_unit',18,4);
            $t->string('status',16);$t->foreignId('created_by')->constrained('users')->restrictOnDelete();$t->timestamp('published_at');$t->timestamp('archived_at')->nullable();$t->timestamps();
            $t->index(['company_id','product_id','product_variant_id','status'],'mfg_bom_product_state');
        });
        if(!Schema::hasTable('manufacturing_bom_lines')) Schema::create('manufacturing_bom_lines',function(Blueprint $t){
            $t->id();$t->foreignId('company_id')->constrained()->restrictOnDelete();$t->foreignId('bom_id')->constrained('manufacturing_boms')->restrictOnDelete();
            $t->foreignId('product_id')->constrained()->restrictOnDelete();$t->foreignId('product_variant_id')->nullable()->constrained()->restrictOnDelete();
            $t->foreignId('warehouse_id')->constrained()->restrictOnDelete();$t->foreignId('unit_id')->constrained()->restrictOnDelete();
            $t->decimal('quantity_per_unit',18,4);$t->decimal('estimated_unit_cost',18,4);$t->timestamps();$t->index(['company_id','bom_id'],'mfg_bom_lines_company');
        });
        if(!Schema::hasTable('manufacturing_order_boms')) Schema::create('manufacturing_order_boms',function(Blueprint $t){
            $t->id();$t->foreignId('company_id')->constrained()->restrictOnDelete();$t->foreignId('order_id')->unique()->constrained('manufacturing_orders')->restrictOnDelete();
            $t->foreignId('bom_id')->constrained('manufacturing_boms')->restrictOnDelete();$t->string('snapshot_hash',64);
            $t->foreignId('created_by')->constrained('users')->restrictOnDelete();$t->timestamps();
        });
        if(!Schema::hasTable('manufacturing_batch_cost_reviews')) Schema::create('manufacturing_batch_cost_reviews',function(Blueprint $t){
            $t->id();$t->foreignId('company_id')->constrained()->restrictOnDelete();$t->foreignId('receipt_id')->unique()->constrained('production_receipts')->restrictOnDelete();
            $t->text('reason');$t->foreignId('reviewed_by')->constrained('users')->restrictOnDelete();$t->timestamps();
        });
        if(!Schema::hasTable('manufacturing_batch_allocations')) Schema::create('manufacturing_batch_allocations',function(Blueprint $t){
            $t->id();$t->foreignId('company_id')->constrained()->restrictOnDelete();$t->foreignId('receipt_id')->constrained('production_receipts')->restrictOnDelete();
            $t->foreignId('allocation_id')->constrained('manufacturing_cost_allocations')->restrictOnDelete();$t->decimal('amount',20,2);$t->timestamps();
            $t->unique(['receipt_id','allocation_id'],'mfg_batch_alloc_uniq');$t->index(['company_id','allocation_id'],'mfg_batch_alloc_company');
        });
        if(!Schema::hasTable('manufacturing_material_issues')) Schema::create('manufacturing_material_issues',function(Blueprint $t){
            $t->id();$t->foreignId('company_id')->constrained()->restrictOnDelete();$t->foreignId('receipt_id')->unique()->constrained('production_receipts')->restrictOnDelete();
            $t->foreignId('order_bom_id')->constrained('manufacturing_order_boms')->restrictOnDelete();$t->string('number',64)->unique();
            $t->date('document_date');$t->string('currency_code',3);$t->string('status',16);
            $t->decimal('quantity',18,4);$t->decimal('material_source_cost',18,4);$t->decimal('gl_amount',20,2);
            $t->decimal('conversion_amount',20,2);$t->decimal('estimated_amount',20,2);$t->decimal('actual_amount',20,2);$t->decimal('reference_revenue',20,2);
            $t->string('review_hash',64);$t->foreignId('posted_by')->constrained('users')->restrictOnDelete();$t->timestamp('posted_at');$t->timestamps();
            $t->index(['company_id','document_date'],'mfg_issue_company_date');
        });
        if(!Schema::hasTable('manufacturing_material_issue_lines')) Schema::create('manufacturing_material_issue_lines',function(Blueprint $t){
            $t->id();$t->foreignId('company_id')->constrained()->restrictOnDelete();$t->foreignId('issue_id')->constrained('manufacturing_material_issues')->restrictOnDelete();
            $t->foreignId('bom_line_id')->constrained('manufacturing_bom_lines')->restrictOnDelete();$t->foreignId('stock_movement_id')->unique()->constrained()->restrictOnDelete();
            $t->decimal('quantity',18,4);$t->decimal('unit_cost',18,4);$t->decimal('total_cost',18,4);$t->timestamps();$t->unique(['issue_id','bom_line_id'],'mfg_issue_line_uniq');
        });
        foreach(['view','manage','review','report'] as $action){
            $p=Permission::findOrCreate('erp.manufacturing-boms.'.$action,'web');
            Role::query()->where('name','super-admin')->where('guard_name','web')->first()?->givePermissionTo($p);
        }
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
    public function down(): void { throw new LogicException('BOM, material issues and costing evidence must be retained.'); }
};
