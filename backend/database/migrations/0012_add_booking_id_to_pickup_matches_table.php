<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('pickup_matches', 'booking_id')) {
            Schema::table('pickup_matches', function (Blueprint $table) {
                $table->unsignedBigInteger('booking_id')->nullable()->after('chat_room_id');
                $table->foreign('booking_id')->references('id')->on('bookings')->onDelete('set null');
                $table->index('booking_id', 'ix_pickup_matches_booking_id');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('pickup_matches', 'booking_id')) {
            Schema::table('pickup_matches', function (Blueprint $table) {
                $table->dropForeign(['booking_id']);
                $table->dropIndex('ix_pickup_matches_booking_id');
                $table->dropColumn('booking_id');
            });
        }
    }
};
