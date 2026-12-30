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
        if (!Schema::hasTable('production_plans')) {
            Schema::create('production_plans', function (Blueprint $t): void {
                $t->id();
                $t->foreignId('company_id')->constrained()->restrictOnDelete();
                $t->string('number',64)->unique();
                $t->string('title',180);
                $t->date('starts_on');
                $t->date('ends_on');
                $t->string('status',20)->default('draft');
                $t->unsignedInteger('revision')->default(1);
                $t->text('notes')->nullable();
                $t->foreignId('created_by')->constrained('users')->restrictOnDelete();
                $t->foreignId('released_by')->nullable()->constrained('users')->restrictOnDelete();
                $t->timestamp('released_at')->nullable();
                $t->foreignId('closed_by')->nullable()->constrained('users')->restrictOnDelete();
                $t->timestamp('closed_at')->nullable();
                $t->text('closure_reason')->nullable();
                $t->timestamps();
                $t->index(['company_id','status','starts_on'],'prod_plans_company_state_date');
            });
        }
        if (!Schema::hasTable('production_plan_lines')) {
            Schema::create('production_plan_lines', function (Blueprint $t): void {
                $t->id();
                $t->foreignId('company_id')->constrained()->restrictOnDelete();
                $t->foreignId('plan_id')->constrained('production_plans')->restrictOnDelete();
                $t->foreignId('warehouse_id')->constrained()->restrictOnDelete();
                $t->foreignId('product_id')->constrained()->restrictOnDelete();
                $t->foreignId('product_variant_id')->nullable()->constrained()->restrictOnDelete();
                $t->foreignId('unit_id')->constrained()->restrictOnDelete();
                $t->decimal('target_quantity',18,4);
                $t->timestamps();
                $t->index(['company_id','plan_id'],'prod_plan_lines_company_plan');
            });
        }
        if (!Schema::hasTable('manufacturing_orders')) {
            Schema::create('manufacturing_orders', function (Blueprint $t): void {
                $t->id();
                $t->foreignId('company_id')->constrained()->restrictOnDelete();
                $t->foreignId('plan_id')->constrained('production_plans')->restrictOnDelete();
                $t->foreignId('plan_line_id')->constrained('production_plan_lines')->restrictOnDelete();
                $t->string('number',64)->unique();
                $t->decimal('target_quantity',18,4);
                $t->date('starts_on');
                $t->date('ends_on');
                $t->string('priority',16)->default('normal');
                $t->string('work_centre',120)->nullable();
                $t->foreignId('supervisor_id')->nullable()->constrained('employees')->restrictOnDelete();
                $t->text('notes')->nullable();
                $t->string('status',20)->default('draft');
                $t->unsignedInteger('revision')->default(1);
                $t->foreignId('created_by')->constrained('users')->restrictOnDelete();
                $t->foreignId('released_by')->nullable()->constrained('users')->restrictOnDelete();
                $t->timestamp('released_at')->nullable();
                $t->foreignId('started_by')->nullable()->constrained('users')->restrictOnDelete();
                $t->timestamp('started_at')->nullable();
                $t->foreignId('closed_by')->nullable()->constrained('users')->restrictOnDelete();
                $t->timestamp('closed_at')->nullable();
                $t->text('closure_reason')->nullable();
                $t->timestamps();
                $t->index(['company_id','status','starts_on'],'mfg_orders_company_state_date');
                $t->index(['company_id','plan_line_id'],'mfg_orders_company_line');
            });
        }
        if (!Schema::hasTable('manufacturing_order_receipts')) {
            Schema::create('manufacturing_order_receipts', function (Blueprint $t): void {
                $t->id();
                $t->foreignId('company_id')->constrained()->restrictOnDelete();
                $t->foreignId('order_id')->constrained('manufacturing_orders')->restrictOnDelete();
                $t->foreignId('receipt_id')->unique()->constrained('production_receipts')->restrictOnDelete();
                $t->foreignId('created_by')->constrained('users')->restrictOnDelete();
                $t->timestamps();
                $t->index(['company_id','order_id'],'mfg_order_receipt_order');
            });
        }
        if (!Schema::hasTable('manufacturing_planning_logs')) {
            Schema::create('manufacturing_planning_logs', function (Blueprint $t): void {
                $t->id();
                $t->foreignId('company_id')->constrained()->restrictOnDelete();
                $t->foreignId('plan_id')->constrained('production_plans')->restrictOnDelete();
                $t->foreignId('order_id')->nullable()->constrained('manufacturing_orders')->restrictOnDelete();
                $t->foreignId('actor_id')->constrained('users')->restrictOnDelete();
                $t->string('action',40);
                $t->text('reason')->nullable();
                $t->json('details')->nullable();
                $t->timestamp('created_at');
                $t->index(['company_id','plan_id','id'],'mfg_planning_log_plan');
            });
        }
        foreach (['view','manage','release','receive'] as $action) {
            $permission=Permission::findOrCreate('erp.production-planning.'.$action,'web');
            Role::query()->where('name','super-admin')->where('guard_name','web')->first()?->givePermissionTo($permission);
        }
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        throw new LogicException('Production planning history is retained. Use the guarded source-only rollback before feature use.');
    }
};
