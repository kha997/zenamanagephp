<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * OWN-2026-024 S0.47: remembers whether the advance recovery of a certificate was typed by hand. Without it, a suggested amount
 * could not be told from a typed one once the contract's settings changed. Existing rows count as suggested; no amount changes.
 */
return new class () extends Migration {
    public function up(): void
    {
        if (!Schema::hasTable('payment_certificates') || Schema::hasColumn('payment_certificates', 'advance_deduction_manual')) {
            return;
        }

        Schema::table('payment_certificates', function (Blueprint $table): void {
            $table->boolean('advance_deduction_manual')->default(false);
        });
    }

    public function down(): void
    {
        if (!Schema::hasTable('payment_certificates') || !Schema::hasColumn('payment_certificates', 'advance_deduction_manual')) {
            return;
        }

        Schema::table('payment_certificates', function (Blueprint $table): void {
            $table->dropColumn('advance_deduction_manual');
        });
    }
};
