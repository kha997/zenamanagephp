<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * OWN-2026-024 S0.47: the form of a change request asks for a reason and the alternatives, and the approval takes a cost and a
 * number of days, but the table had no column for any of the four: they were dropped without a word. Nullable columns, no
 * existing row is changed (what was dropped before cannot be brought back). down() drops the four columns.
 */
return new class () extends Migration {
    private const COLUMNS = ['justification', 'alternatives_considered', 'approved_cost', 'approved_schedule_days'];

    public function up(): void
    {
        if (!Schema::hasTable('change_requests') || Schema::hasColumn('change_requests', 'justification')) {
            return;
        }

        Schema::table('change_requests', function (Blueprint $table): void {
            $table->text('justification')->nullable();
            $table->text('alternatives_considered')->nullable();
            $table->decimal('approved_cost', 15, 2)->nullable();
            $table->integer('approved_schedule_days')->nullable();
        });
    }

    public function down(): void
    {
        if (!Schema::hasTable('change_requests') || !Schema::hasColumn('change_requests', 'justification')) {
            return;
        }

        Schema::table('change_requests', function (Blueprint $table): void {
            $table->dropColumn(self::COLUMNS);
        });
    }
};
