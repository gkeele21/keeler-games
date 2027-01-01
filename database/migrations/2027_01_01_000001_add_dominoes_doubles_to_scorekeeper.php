<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Dominoes: each round starts with a double. A template says which doubles
 * are in the set (0 up to highest_double; null = not a dominoes game) and how
 * the rounds work through them, and every round records the one it started with.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('game_templates', function (Blueprint $table) {
            $table->unsignedTinyInteger('highest_double')->nullable()->after('max_rounds');
            $table->string('doubles_order', 10)->nullable()->after('highest_double');
        });
        Schema::table('games', function (Blueprint $table) {
            // Snapshotted from the template at game start.
            $table->unsignedTinyInteger('highest_double')->nullable()->after('max_rounds');
            $table->string('doubles_order', 10)->nullable()->after('highest_double');
        });
        Schema::table('rounds', function (Blueprint $table) {
            $table->unsignedTinyInteger('starting_double')->nullable()->after('round_number');
            // A double is only played once per game (nulls don't collide).
            $table->unique(['scored_game_id', 'starting_double']);
        });

        $this->addSystemTemplate();
    }

    /** A ready-made Dominoes template for every household. */
    private function addSystemTemplate(): void
    {
        $gameTypeId = DB::table('game_types')
            ->where('kind', 'scorekeeper')->whereNull('household_id')->where('name', 'Dominoes')
            ->value('id')
            ?? DB::table('game_types')->insertGetId([
                'name' => 'Dominoes', 'slug' => 'dominoes', 'kind' => 'scorekeeper',
                'household_id' => null, 'is_global' => false,
                'created_at' => now(), 'updated_at' => now(),
            ]);

        DB::table('game_templates')->insert([
            'name'           => 'Dominoes',
            'game_type_id'   => $gameTypeId,
            'low_score_wins' => true,
            'highest_double' => 12,
            'doubles_order'  => 'down',
            'score_fields'   => json_encode([
                ['key' => 'score', 'label' => 'Score', 'counts_toward_total' => true, 'color' => null],
            ]),
            'is_system'      => true,
            'created_at'     => now(),
            'updated_at'     => now(),
        ]);
    }

    public function down(): void
    {
        DB::table('game_templates')->where('is_system', true)->where('name', 'Dominoes')->delete();

        Schema::table('rounds', function (Blueprint $table) {
            // MySQL needs an index for the foreign key; (scored_game_id,
            // round_number) still covers it once this one goes.
            $table->dropUnique(['scored_game_id', 'starting_double']);
            $table->dropColumn('starting_double');
        });
        Schema::table('games', function (Blueprint $table) {
            $table->dropColumn(['highest_double', 'doubles_order']);
        });
        Schema::table('game_templates', function (Blueprint $table) {
            $table->dropColumn(['highest_double', 'doubles_order']);
        });
    }
};
