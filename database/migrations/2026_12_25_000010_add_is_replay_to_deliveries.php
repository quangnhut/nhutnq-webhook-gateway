<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A replay to another destination repeats no delivery, so replay_of_id cannot tell
     * replays apart. Only routing must be limited to one delivery per event and destination.
     */
    public function up(): void
    {
        Schema::table('deliveries', function (Blueprint $table) {
            $table->boolean('is_replay')->default(false);
        });

        DB::table('deliveries')->whereNotNull('replay_of_id')->update(['is_replay' => true]);

        DB::statement('drop index deliveries_event_id_destination_id_unique');
        DB::statement('create unique index deliveries_event_id_destination_id_unique on deliveries (event_id, destination_id) where not is_replay');
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        DB::statement('drop index deliveries_event_id_destination_id_unique');
        DB::statement('create unique index deliveries_event_id_destination_id_unique on deliveries (event_id, destination_id) where replay_of_id is null');

        Schema::table('deliveries', function (Blueprint $table) {
            $table->dropColumn('is_replay');
        });
    }
};
