<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Adds Luvale (Zambia, Angola) to the language list.
 *
 * Luvale has no ISO 639-1 or 639-2 code, so it is keyed by its ISO 639-3 code, 'lue'.
 */
return new class extends Migration
{
    private const CODE = 'lue';

    /**
     * Run the migrations.
     */
    public function up(): void
    {
        if(DB::table('languages')->where('code', self::CODE)->exists()) {
            return;
        }

        DB::table('languages')->insert([
            'code'          => self::CODE,
            'name'          => 'Luvale',
            'iso_name'      => 'Luvale',
            'native_name'   => 'Chiluvale',
            'family'        => 'Niger–Congo',
            'rtl'           => 0,
            'iso_639_3'     => self::CODE,
            'iso_639_3_raw' => self::CODE,
        ]);
    }

    /**
     * Reverse the migrations.
     *
     * Deliberately leaves the row in place: up() skips an installation that already had Luvale
     * (seeded or added by hand), so deleting it here could remove a row this migration didn't
     * create. An extra language row is harmless.
     */
    public function down(): void
    {
        //
    }
};
