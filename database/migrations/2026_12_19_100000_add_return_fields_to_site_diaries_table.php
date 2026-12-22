<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * OWN-2026-024 S0.18: a submitted site diary can be returned to its project for correction. Three nullable columns hold the
 * current return (why, who, when) until the diary is submitted again; every return is also logged in audit_logs. `edited_by`
 * lists the people other than the author who changed the content: none of them may approve it.
 * No existing row is changed. down() drops the four columns.
 */
return new class () extends Migration {
    private const COLUMNS = ['return_reason', 'returned_by', 'returned_at', 'edited_by'];

    public function up(): void
    {
        if (!Schema::hasTable('site_diaries') || Schema::hasColumn('site_diaries', 'return_reason')) {
            return;
        }

        Schema::table('site_diaries', function (Blueprint $table): void {
            $table->text('return_reason')->nullable();
            $table->ulid('returned_by')->nullable();
            $table->timestamp('returned_at')->nullable();
            $table->json('edited_by')->nullable();
        });
    }

    public function down(): void
    {
        if (!Schema::hasTable('site_diaries') || !Schema::hasColumn('site_diaries', 'return_reason')) {
            return;
        }

        Schema::table('site_diaries', function (Blueprint $table): void {
            $table->dropColumn(self::COLUMNS);
        });
    }
};
