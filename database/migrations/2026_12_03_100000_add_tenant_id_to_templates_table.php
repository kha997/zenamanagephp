<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * OWN-2026-024 TPL-1: the work-template catalogue (`templates`, Src\WorkTemplate) gets an owning company.
 *
 * Every row is assigned the company of the user who created it. A row whose creator is unknown, deleted or has no company
 * keeps `tenant_id = NULL` and is then reachable by nobody (fail closed); the count of such rows is a read-only production
 * inventory item before release. Reversible: down() drops the column and its index, and no other data is changed.
 */
return new class () extends Migration {
    public function up(): void
    {
        if (!Schema::hasTable('templates') || Schema::hasColumn('templates', 'tenant_id')) {
            return;
        }

        Schema::table('templates', function (Blueprint $table): void {
            $table->string('tenant_id')->nullable()->after('id');
            $table->index(['tenant_id', 'deleted_at'], 'idx_templates_tenant_deleted');
        });

        DB::table('templates')
            ->whereNull('tenant_id')
            ->whereNotNull('created_by')
            ->update([
                'tenant_id' => DB::table('users')
                    ->select('users.tenant_id')
                    ->whereColumn('users.id', 'templates.created_by')
                    ->limit(1),
            ]);
    }

    public function down(): void
    {
        if (!Schema::hasTable('templates') || !Schema::hasColumn('templates', 'tenant_id')) {
            return;
        }

        Schema::table('templates', function (Blueprint $table): void {
            $table->dropIndex('idx_templates_tenant_deleted');
            $table->dropColumn('tenant_id');
        });
    }
};
