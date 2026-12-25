<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('events', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignId('team_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('source_id')->constrained()->noActionOnDelete();
            $table->string('idempotency_key');
            $table->string('method', 10);
            $table->json('headers');
            $table->text('body');
            $table->string('content_type')->nullable();
            $table->unsignedInteger('size_bytes');
            $table->ipAddress('source_ip')->nullable();
            $table->string('payload_ref')->nullable();
            $table->timestamp('received_at');

            $table->unique(['source_id', 'idempotency_key']);
            $table->index(['team_id', 'received_at']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('events');
    }
};
