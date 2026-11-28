<?php

use App\Lottery\EventDecoder;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The indexer's tables. Each event table is append-only and every row carries the position of
 * the log it came from, so undoing a chain reorganisation is a delete of rows from the fork
 * block on, and replaying a block range is idempotent.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('indexer_state', function (Blueprint $table) {
            $table->unsignedTinyInteger('id')->primary();
            $table->unsignedBigInteger('last_block');
            $table->timestamp('updated_at')->nullable();
        });

        Schema::create('scanned_blocks', function (Blueprint $table) {
            $table->unsignedBigInteger('number')->primary();
            $table->string('hash', 66);
            $table->unsignedBigInteger('timestamp');
        });

        $log = function (Blueprint $table) {
            $table->id();
            $table->string('tx_hash', 66);
            $table->unsignedInteger('log_index');
            $table->unsignedBigInteger('block_number')->index();
            $table->unsignedBigInteger('block_time');
            $table->unique(['tx_hash', 'log_index']);
        };

        Schema::create('ticket_claims', function (Blueprint $table) use ($log) {
            $log($table);
            $table->unsignedInteger('round')->index();
            $table->string('holder', 42)->index();
            $table->unsignedBigInteger('first_ticket');
            $table->unsignedBigInteger('count');
        });

        Schema::create('round_fundings', function (Blueprint $table) use ($log) {
            $log($table);
            $table->unsignedInteger('round')->index();
            $table->string('funder', 42);
            $table->decimal('amount', 78, 0);
        });

        Schema::create('round_closes', function (Blueprint $table) use ($log) {
            $log($table);
            $table->unsignedInteger('round')->unique();
            $table->unsignedBigInteger('total_tickets');
            $table->unsignedBigInteger('target_block');
        });

        Schema::create('round_draws', function (Blueprint $table) use ($log) {
            $log($table);
            $table->unsignedInteger('round')->unique();
            $table->string('secret', 66);
            $table->string('target_hash', 66);
            $table->string('seed', 66);
        });

        Schema::create('winners', function (Blueprint $table) use ($log) {
            $log($table);
            $table->unsignedInteger('round')->index();
            $table->unsignedTinyInteger('tier');
            $table->string('holder', 42)->index();
            $table->unsignedBigInteger('ticket');
            $table->decimal('prize', 78, 0);
            $table->unique(['round', 'tier']);
        });

        Schema::create('round_voids', function (Blueprint $table) use ($log) {
            $log($table);
            $table->unsignedInteger('round')->unique();
        });

        Schema::create('carry_overs', function (Blueprint $table) use ($log) {
            $log($table);
            $table->unsignedInteger('from_round')->unique();
            $table->unsignedInteger('to_round')->index();
            $table->decimal('amount', 78, 0);
        });

        Schema::create('prize_claims', function (Blueprint $table) use ($log) {
            $log($table);
            $table->unsignedInteger('round');
            $table->string('holder', 42)->index();
            $table->decimal('amount', 78, 0);
            $table->unique(['round', 'holder']);
        });

        Schema::create('commitment_rotations', function (Blueprint $table) use ($log) {
            $log($table);
            $table->string('commitment', 66);
        });
    }

    public function down(): void
    {
        foreach ([...EventDecoder::TABLES, 'scanned_blocks', 'indexer_state'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
