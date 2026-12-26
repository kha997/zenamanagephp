<?php

declare(strict_types=1);

namespace Tests\Feature\Recovery;

use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;

/**
 * OWN-2026-024 follow-up (owner: "làm tiếp các việc còn mở"): App\Services\EnhancedMimeValidationService was a stale copy of
 * the upload validator. No application code used it, it could not run (it type-hinted an unimported UploadedFile), and it still
 * carried the pre-UPL-1 rule that rejected real PDFs. It is removed so nobody wires the broken copy back in; uploads keep using
 * Src\Foundation\Services\EnhancedMimeValidationService (UPL-1, UatRecovery11).
 */
#[Group('uat-recovery-14')]
class UatRecovery14cDeadMimeValidatorRemovedTest extends TestCase
{
    public function test_the_stale_app_copy_of_the_upload_validator_is_gone(): void
    {
        $this->assertFileDoesNotExist(base_path('app/Services/EnhancedMimeValidationService.php'));
        $this->assertFalse(class_exists('App\\Services\\EnhancedMimeValidationService'));
    }

    public function test_both_file_storage_services_use_the_upl1_validator(): void
    {
        foreach (['app/Services/FileStorageService.php', 'src/Foundation/Services/FileStorageService.php'] as $path) {
            $source = (string) file_get_contents(base_path($path));
            $this->assertStringContainsString('use Src\\Foundation\\Services\\EnhancedMimeValidationService;', $source, $path);
            $this->assertStringContainsString('new EnhancedMimeValidationService()', $source, $path);
        }
        $this->assertTrue(class_exists(\Src\Foundation\Services\EnhancedMimeValidationService::class));
    }
}
