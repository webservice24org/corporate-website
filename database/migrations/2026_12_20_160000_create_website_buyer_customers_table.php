<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('website_buyer_customers', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('company_id')->constrained()->restrictOnDelete();
            $table->string('buyer_type', 24);
            $table->unsignedBigInteger('buyer_id');
            $table->foreignId('customer_id')->unique()->constrained()->restrictOnDelete();
            $table->foreignId('linked_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->unique(['company_id', 'buyer_type', 'buyer_id'], 'website_buyer_identity_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('website_buyer_customers');
    }
};
