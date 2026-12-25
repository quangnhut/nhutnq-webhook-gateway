<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Routing an event twice must not deliver it twice. Replays are extra deliveries, so they are left out.
     */
    public function up(): void
    {
        DB::statement('create unique index deliveries_event_id_destination_id_unique on deliveries (event_id, destination_id) where replay_of_id is null');
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        DB::statement('drop index deliveries_event_id_destination_id_unique');
    }
};
