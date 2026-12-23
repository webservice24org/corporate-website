<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Models\Role;

return new class extends Migration
{
    public function up(): void
    {
        // Reuse existing web roles without modifying anyone's permissions or assignments.
        foreach (['general-customer', 'depot', 'dealer'] as $name) {
            $role = Role::query()->where('guard_name', 'web')->whereRaw('LOWER(name) = ?', [$name])->first()
                ?? Role::findOrCreate($name, 'web');
            if ($name === 'general-customer' && $role->permissions()->exists()) {
                throw new RuntimeException('The public general-customer role must have no staff permissions. Review it before installing.');
            }
        }

        Schema::create('website_orders', function (Blueprint $table): void {
            $table->id();
            $table->string('reference', 32)->unique();
            $table->uuid('submission_id');
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->unique(['user_id', 'submission_id']);
            $table->foreignId('company_id')->constrained()->restrictOnDelete();
            $table->string('buyer_type', 24);
            $table->string('buyer_name');
            $table->string('buyer_email');
            $table->foreignId('depot_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('dealer_id')->nullable()->constrained()->nullOnDelete();
            $table->unsignedBigInteger('section_id');
            $table->unsignedBigInteger('product_id');
            $table->unsignedBigInteger('variant_id')->nullable();
            $table->unsignedBigInteger('unit_id');
            $table->string('product_name');
            $table->string('variant_name')->nullable();
            $table->string('unit_name');
            $table->decimal('quantity', 14, 4);
            $table->string('currency_code', 12);
            $table->decimal('unit_price', 18, 2);
            $table->decimal('subtotal', 18, 2);
            $table->boolean('price_visible');
            $table->string('recipient');
            $table->string('phone', 30);
            foreach (['division', 'district', 'upazila'] as $area) {
                $table->unsignedBigInteger($area.'_id');
                $table->string($area.'_name');
            }
            $table->text('address');
            $table->text('notes')->nullable();
            $table->string('status', 24)->default('pending');
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('reviewed_at')->nullable();
            $table->foreignId('sales_quotation_id')->nullable()->unique()->constrained()->restrictOnDelete();
            $table->timestamps();
            $table->index(['company_id', 'status', 'id']);
            $table->index(['user_id', 'id']);
        });
    }

    public function down(): void
    {
        // Roles may predate this migration. Never remove them or their assignments.
        Schema::dropIfExists('website_orders');
    }
};
