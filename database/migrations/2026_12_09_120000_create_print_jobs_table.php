<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('print_jobs', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('destination', 64);
            $table->string('type', 32);
            $table->string('format', 16);
            $table->longText('content');
            $table->unsignedSmallInteger('copies')->default(1);
            $table->string('description')->nullable();
            $table->json('meta')->nullable();
            // pending | processing | completed | failed (string, no enum: ver
            // add_validated_status_to_product_imports_table)
            $table->string('status', 16)->default('pending');
            // Idempotencia del reclamo: el request_id que mandó el agente.
            $table->string('claim_request_id', 64)->nullable()->unique();
            $table->text('error_message')->nullable();
            $table->timestamp('claimed_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamp('failed_at')->nullable();
            $table->timestamps();

            $table->index(['destination', 'status', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('print_jobs');
    }
};
