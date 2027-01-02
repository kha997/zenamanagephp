<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * OWN-2026-024 S0.33: photos of a site diary, an inspection or a defect (NCR). Their own table, so they never reach the
 * general document list; the files live on the private disk and are served only through their record's routes.
 */
return new class () extends Migration {
    public function up(): void
    {
        Schema::create('site_photos', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->ulid('tenant_id');
            $table->string('subject_type', 20);
            $table->ulid('subject_id');
            $table->string('original_name', 255);
            $table->string('file_path', 500);
            $table->string('mime_type', 50);
            $table->unsignedBigInteger('file_size');
            $table->char('file_hash', 64);
            $table->string('caption', 200)->nullable();
            $table->ulid('uploaded_by');
            $table->timestamps();

            $table->foreign('tenant_id', 'site_photos_tenant_fk')->references('id')->on('tenants')->cascadeOnDelete();
            $table->unique(['subject_type', 'subject_id', 'file_hash'], 'site_photos_subject_hash_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('site_photos');
    }
};
