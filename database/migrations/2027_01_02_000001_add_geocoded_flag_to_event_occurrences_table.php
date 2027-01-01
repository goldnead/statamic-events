<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Whether the coordinates came from a lookup. Only those may be replaced when the
 * address changes; existing rows are false, so what somebody typed stays.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('event_occurrences', function (Blueprint $table) {
            $table->boolean('venue_geocoded')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('event_occurrences', function (Blueprint $table) {
            $table->dropColumn('venue_geocoded');
        });
    }
};
