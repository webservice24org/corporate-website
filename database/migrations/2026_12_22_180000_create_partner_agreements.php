<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('partner_agreement_templates', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->restrictOnDelete();
            $table->string('partner_type', 10);
            $table->json('content');
            $table->unsignedInteger('revision')->default(1);
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->unique(['company_id','partner_type'], 'partner_agreement_template_company_type');
        });
        Schema::create('partner_agreements', function (Blueprint $table) {
            $table->id();
            $table->string('number',50)->nullable()->unique();
            $table->foreignId('company_id')->constrained()->restrictOnDelete();
            $table->foreignId('depot_id')->nullable()->constrained('depots')->restrictOnDelete();
            $table->foreignId('dealer_id')->nullable()->constrained('dealers')->restrictOnDelete();
            $table->string('partner_type',10);
            $table->string('company_name');
            $table->string('recipient_name');
            $table->json('parties');
            $table->date('effective_from');
            $table->date('effective_until')->nullable();
            $table->json('content');
            $table->string('status',15)->default('draft');
            $table->unsignedInteger('revision')->default(1);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('published_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('published_at')->nullable();
            $table->timestamps();
            $table->index(['company_id','status'],'partner_agreement_company_status');
            $table->index(['depot_id','status'],'partner_agreement_depot_status');
            $table->index(['dealer_id','status'],'partner_agreement_dealer_status');
        });
    }
    public function down(): void
    {
        Schema::dropIfExists('partner_agreements');
        Schema::dropIfExists('partner_agreement_templates');
    }
};
