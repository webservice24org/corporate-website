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
        if (!Schema::hasTable('manufacturing_cost_accounts')) {
            Schema::create('manufacturing_cost_accounts', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('company_id')->constrained()->restrictOnDelete();
                $table->foreignId('account_id')->constrained('accounts')->restrictOnDelete();
                $table->string('bucket', 40);
                $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
                $table->timestamps();
                $table->unique(['company_id', 'account_id'], 'mca_company_account_unique');
            });
        }
        if (!Schema::hasTable('manufacturing_labour_employees')) {
            Schema::create('manufacturing_labour_employees', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('company_id')->constrained()->restrictOnDelete();
                $table->foreignId('employee_id')->constrained()->restrictOnDelete();
                $table->string('cost_centre', 20);
                $table->foreignId('updated_by')->constrained('users')->restrictOnDelete();
                $table->timestamps();
                $table->unique(['company_id', 'employee_id'], 'mle_company_employee_unique');
            });
        }
        if (!Schema::hasTable('manufacturing_cost_allocations')) {
            Schema::create('manufacturing_cost_allocations', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('company_id')->constrained()->restrictOnDelete();
                $table->foreignId('source_line_id')->constrained('journal_entry_lines')->restrictOnDelete();
                $table->foreignId('source_journal_id')->constrained('journal_entries')->restrictOnDelete();
                $table->foreignId('journal_id')->unique()->constrained('journal_entries')->restrictOnDelete();
                $table->foreignId('expense_account_id')->constrained('accounts')->restrictOnDelete();
                $table->foreignId('wip_account_id')->constrained('accounts')->restrictOnDelete();
                $table->foreignId('employee_id')->nullable()->constrained()->restrictOnDelete();
                $table->string('bucket',40);
                $table->decimal('amount',20,2);
                $table->date('accounting_date');
                $table->string('currency_code',3);
                $table->text('reason');
                $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
                $table->timestamps();
                $table->index(['company_id','source_line_id'],'mca_allocation_source_idx');
                $table->index(['company_id','source_journal_id'],'mca_allocation_source_j_idx');
                $table->index(['company_id','accounting_date'],'mca_allocation_date_idx');
            });
        }
        $permission = Permission::findOrCreate('erp.manufacturing-costs.manage', 'web');
        Role::query()->where('name','super-admin')->where('guard_name','web')->first()?->givePermissionTo($permission);
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
    public function down(): void
    {
        throw new LogicException('Costing evidence is retained. Use guarded source-only rollback before feature use.');
    }
};
