<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;
use MongoDB\Laravel\Schema\Blueprint;

return new class extends Migration
{
    /**
     * The database connection that should be used by the migration.
     *
     * @var string
     */
    protected $connection = 'mongodb';

    /**
     * Run the migrations.
     *
     * The TTL index deletes a payload retention_days after it was received. Its expiry is fixed when it is
     * made: after changing retention_days, roll back and run this migration again, or change the index with
     * collMod.
     */
    public function up(): void
    {
        Schema::connection('mongodb')->table('payloads', function (Blueprint $collection) {
            $collection->expire('received_at', config('gateway.retention_days') * 86_400);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::connection('mongodb')->drop('payloads');
    }
};
