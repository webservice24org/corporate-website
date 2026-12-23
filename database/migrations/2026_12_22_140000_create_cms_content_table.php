<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('cms_content', function(Blueprint $table) {
            $table->id();
            $table->string('kind', 12);
            $table->string('title', 200);
            $table->string('slug', 180);
            $table->longText('description')->nullable();
            $table->string('excerpt', 500)->nullable();
            $table->string('featured_image')->nullable();
            $table->string('featured_alt', 200)->nullable();
            $table->string('status', 12)->default('draft');
            $table->dateTime('published_at')->nullable();
            $table->dateTime('event_start')->nullable();
            $table->dateTime('event_end')->nullable();
            $table->string('venue', 255)->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->unique(['kind','slug']);
            $table->index(['kind','status','published_at']);
            $table->index(['kind','status','event_start']);
        });
    }
    public function down(): void
    {
        throw new RuntimeException('CMS content is retained. Use a reviewed database backup or explicit data migration for removal.');
    }
};
