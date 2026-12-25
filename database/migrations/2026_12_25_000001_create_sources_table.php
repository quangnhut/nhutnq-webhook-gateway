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
        Schema::create('sources', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignId('team_id')->index()->constrained()->cascadeOnDelete();
            $table->string('name');
            $table->string('ingest_token', 64)->unique();
            $table->string('verifier')->default('none');
            $table->text('verifier_secret')->nullable();
            $table->string('idempotency_header')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('sources');
    }
};
