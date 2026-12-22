<?php

use App\Models\Flight;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * A return flight now has two legs. The existing columns become the OUTBOUND
 * leg (departure_* / arrival_* / flight_code / baggage_type_id / meal), and these
 * new columns hold the RETURN leg. One-way flights leave them empty.
 *
 * Also adds `group_no`: a unique number per flight made from the sector's
 * initials and a running count, e.g. LAHORE-JEDDAH-LAHORE → LJL-001.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('flights', function (Blueprint $table) {
            $table->string('return_flight_code', 60)->nullable()->after('arrival_time');
            $table->date('return_departure_date')->nullable()->after('return_flight_code');
            $table->time('return_departure_time')->nullable()->after('return_departure_date');
            $table->date('return_arrival_date')->nullable()->after('return_departure_time');
            $table->time('return_arrival_time')->nullable()->after('return_arrival_date');
            $table->boolean('return_meal')->nullable()->after('meal');
            $table->foreignId('return_baggage_type_id')->nullable()->after('baggage_type_id')
                ->constrained('baggage_types')->restrictOnDelete();
            $table->string('group_no', 30)->nullable()->unique()->after('id');
        });

        // Number the existing flights in the order they were created.
        $sectors = DB::table('sectors')->pluck('name', 'id');
        $counts = [];
        DB::table('flights')->orderBy('id')->each(function ($f) use ($sectors, &$counts) {
            $prefix = Flight::groupPrefix((string) ($sectors[$f->sector_id] ?? ''));
            $counts[$prefix] = ($counts[$prefix] ?? 0) + 1;
            DB::table('flights')->where('id', $f->id)->update(['group_no' => Flight::formatGroupNo($prefix, $counts[$prefix])]);
        });

        // Existing return flights stored the return DATE in arrival_date and both
        // flight numbers in one string ("SV801 / SV800"). Split them into legs.
        // Times weren't stored per leg before, so the return leg starts with the
        // same times; admins should review those flights.
        $returnSectorIds = DB::table('sectors')->where('trip_type', 'return')->pluck('id');

        DB::table('flights')->whereIn('sector_id', $returnSectorIds)->orderBy('id')
            ->each(function ($f) {
                $codes = array_values(array_filter(array_map('trim', preg_split('/[\/,]/', (string) $f->flight_code))));

                DB::table('flights')->where('id', $f->id)->update([
                    'flight_code' => $codes[0] ?? $f->flight_code,
                    'return_flight_code' => $codes[1] ?? ($codes[0] ?? $f->flight_code),
                    'arrival_date' => $f->departure_date,
                    'return_departure_date' => $f->arrival_date,
                    'return_departure_time' => $f->departure_time,
                    'return_arrival_date' => $f->arrival_date,
                    'return_arrival_time' => $f->arrival_time,
                    'return_baggage_type_id' => $f->baggage_type_id,
                    'return_meal' => $f->meal,
                ]);
            });
    }

    public function down(): void
    {
        // Fold the return leg back into the old one-record shape.
        DB::table('flights')->whereNotNull('return_departure_date')->orderBy('id')
            ->each(function ($f) {
                DB::table('flights')->where('id', $f->id)->update([
                    'flight_code' => mb_substr(trim($f->flight_code.' / '.$f->return_flight_code, ' /'), 0, 60),
                    'arrival_date' => $f->return_departure_date,
                ]);
            });

        Schema::table('flights', function (Blueprint $table) {
            $table->dropConstrainedForeignId('return_baggage_type_id');
            $table->dropUnique(['group_no']);
            $table->dropColumn('group_no');
            $table->dropColumn(['return_flight_code', 'return_departure_date', 'return_departure_time', 'return_arrival_date', 'return_arrival_time', 'return_meal']);
        });
    }
};
