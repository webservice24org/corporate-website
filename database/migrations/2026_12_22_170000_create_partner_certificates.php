<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('partner_certificate_templates', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->restrictOnDelete();
            $table->string('partner_type', 10);
            $table->json('design');
            $table->unsignedInteger('revision')->default(1);
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->unique(['company_id', 'partner_type'], 'partner_cert_template_company_type');
        });
        Schema::create('partner_certificates', function (Blueprint $table) {
            $table->id();
            $table->string('number', 50)->nullable()->unique();
            $table->foreignId('company_id')->constrained()->restrictOnDelete();
            $table->foreignId('depot_id')->nullable()->constrained('depots')->restrictOnDelete();
            $table->foreignId('dealer_id')->nullable()->constrained('dealers')->restrictOnDelete();
            $table->string('partner_type', 10);
            $table->string('recipient_name');
            $table->string('company_name');
            $table->date('valid_from');
            $table->date('valid_until');
            $table->string('status', 15)->default('draft');
            $table->json('design');
            $table->unsignedInteger('revision')->default(1);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('confirmed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('confirmed_at')->nullable();
            $table->foreignId('revoked_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('revoked_at')->nullable();
            $table->string('revocation_reason', 1000)->nullable();
            $table->timestamps();
            $table->index(['company_id', 'status'], 'partner_cert_company_status');
            $table->index(['depot_id', 'status'], 'partner_cert_depot_status');
            $table->index(['dealer_id', 'status'], 'partner_cert_dealer_status');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('partner_certificates');
        Schema::dropIfExists('partner_certificate_templates');
    }
};
