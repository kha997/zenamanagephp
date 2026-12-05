<?php

declare(strict_types=1);

namespace Tests\Feature\Recovery;

use App\Http\Middleware\VerifyCsrfToken;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;
use Tests\Traits\RecoveryTenantFixtures;

/**
 * OWN-2026-024 Design Pilot v0.1 — UPL-1: a valid PDF drawing must upload.
 *
 * Root cause: EnhancedMimeValidationService::validateSecurity looked for 'MZ', 'PE', 'ELF' and '#!/bin/' as case-insensitive
 * substrings ANYWHERE in the first 1 KB. Every real PDF contains 'pe' (e.g. "/Type", "/Pages"), so every real PDF was refused
 * as "executable". Executable and script-interpreter markers are file-format signatures: they are now matched only where they
 * occur, at the very start of the file (MZ, \x7fELF, Mach-O magic, "#!"). PHP and JavaScript markers are still refused
 * anywhere in the first 1 KB. Uploads use Src\Foundation\Services\EnhancedMimeValidationService.
 *
 * The fixture tests/Fixtures/uploads/pilot-drawing-macos.pdf is a real PDF produced on macOS (cupsfilter) from a two-line
 * synthetic text; it contains no personal data.
 */
#[Group('uat-recovery-11')]
class UatRecovery11Upl1PdfUploadTest extends TestCase
{
    use RefreshDatabase;
    use RecoveryTenantFixtures;

    private const FIXTURE = 'tests/Fixtures/uploads/pilot-drawing-macos.pdf';

    /** @return array<string, array{class-string}> */
    public static function validators(): array
    {
        // Only the Src\Foundation copy is used by uploads (both FileStorageService classes construct it). The App\Services copy
        // is not referenced by application code and cannot run (it type-hints an unimported UploadedFile); it is left untouched.
        return [
            'Src\Foundation\Services' => [\Src\Foundation\Services\EnhancedMimeValidationService::class],
        ];
    }

    private function upload(string $name, string $content, string $mime = 'application/pdf'): UploadedFile
    {
        return UploadedFile::fake()->createWithContent($name, $content, $mime);
    }

    /** @param class-string $class */
    private function validate(string $class, UploadedFile $file): array
    {
        return (new $class())->validateFile($file);
    }

    #[DataProvider('validators')]
    public function test_a_real_pdf_drawing_is_accepted(string $class): void
    {
        $content = (string) file_get_contents(base_path(self::FIXTURE));
        $this->assertStringStartsWith('%PDF', $content);
        $this->assertNotFalse(stripos(substr($content, 0, 1024), 'pe'), 'the fixture is a real PDF that contains "pe" in its first 1 KB');

        $result = $this->validate($class, $this->upload('mat-bang-tang-1.pdf', $content));

        $this->assertTrue($result['is_valid'], json_encode($result['errors']));
    }

    #[DataProvider('validators')]
    public function test_pdfs_whose_text_contains_mz_pe_elf_or_bin_paths_are_accepted(string $class): void
    {
        $content = "%PDF-1.7\n1 0 obj << /Type /Catalog /Pages 2 0 R >> endobj\n% Elfin Bridge MZ-02 section, PE pipe, see #!/bin/ notes\ntrailer << >>\n%%EOF\n";

        $result = $this->validate($class, $this->upload('section.pdf', $content));

        $this->assertTrue($result['is_valid'], json_encode($result['errors']));
    }

    /** @return array<string, array{class-string, string, string}> */
    public static function threats(): array
    {
        $cases = [];
        foreach (self::validators() as $label => [$class]) {
            $cases["{$label}: Windows executable renamed .pdf"] = [$class, 'drawing.pdf', "MZ\x90\x00\x03\x00\x00\x00PE\x00\x00"];
            $cases["{$label}: ELF binary renamed .pdf"] = [$class, 'drawing.pdf', "\x7fELF\x02\x01\x01\x00"];
            $cases["{$label}: Mach-O binary renamed .pdf"] = [$class, 'drawing.pdf', "\xcf\xfa\xed\xfe\x07\x00\x00\x01"];
            $cases["{$label}: shell script renamed .pdf"] = [$class, 'drawing.pdf', "#!/bin/sh\nrm -rf /\n"];
            $cases["{$label}: PDF carrying a script tag"] = [$class, 'drawing.pdf', "%PDF-1.4\n<script>alert(1)</script>\n%%EOF\n"];
            $cases["{$label}: PDF carrying PHP"] = [$class, 'drawing.pdf', "%PDF-1.4\n<?php system(\$_GET['c']); ?>\n%%EOF\n"];
            $cases["{$label}: PDF carrying a javascript: URI"] = [$class, 'drawing.pdf', "%PDF-1.4\n/URI (javascript:alert(1))\n%%EOF\n"];
        }

        return $cases;
    }

    #[DataProvider('threats')]
    public function test_executables_scripts_and_embedded_code_are_still_refused(string $class, string $name, string $content): void
    {
        $result = $this->validate($class, $this->upload($name, $content));

        $this->assertFalse($result['is_valid'], 'refused');
    }

    #[DataProvider('validators')]
    public function test_an_executable_signature_is_refused_even_when_the_extension_has_no_format_signature_check(string $class): void
    {
        // The security check itself, not only the %PDF signature check, recognises an executable at the start of the file.
        $method = new \ReflectionMethod($class, 'validateSecurity');
        $method->setAccessible(true);
        foreach (["MZ\x90\x00", "\x7fELF\x02", "\xca\xfe\xba\xbe\x00", "#!/usr/bin/env python\n"] as $header) {
            $verdict = $method->invoke(new $class(), $this->upload('x.pdf', $header . str_repeat('A', 64)));
            $this->assertFalse($verdict['valid'], 'executable header ' . bin2hex(substr($header, 0, 4)));
        }
        $verdict = $method->invoke(new $class(), $this->upload('x.pdf', "%PDF-1.4\n/Type /Pages % MZ PE ELF\n"));
        $this->assertTrue($verdict['valid'], 'format markers in the middle of a PDF are not executables');
    }

    public function test_the_web_document_form_uploads_a_real_pdf_drawing_end_to_end(): void
    {
        Storage::fake('local');
        $this->withoutMiddleware(VerifyCsrfToken::class);
        Artisan::call('production:rbac');
        Cache::flush();
        $tenant = Tenant::factory()->create();
        /** @var User $pm */
        $pm = $this->persona($tenant, ['Project Manager']);
        $project = $this->makeProject($tenant, 'Pilot drawings', ['pm_id' => (string) $pm->id]);

        $file = new UploadedFile(base_path(self::FIXTURE), 'mat-bang-tang-1.pdf', 'application/pdf', null, true);
        $res = $this->actingAs($pm)->post('/app/documents', [
            'title' => 'Mặt bằng tầng 1', 'project_id' => (string) $project->id, 'document_type' => 'drawing', 'file' => $file,
        ]);

        $this->assertSame(302, $res->getStatusCode());
        $this->assertNull(session('errors'), 'no upload error: ' . json_encode(session('errors')?->getBag('default')->toArray()));
        $doc = DB::table('documents')->where('project_id', $project->id)->where('title', 'Mặt bằng tầng 1')->first();
        $this->assertNotNull($doc, 'the drawing is stored as a project document');
        $this->assertSame('application/pdf', (string) $doc->mime_type);
    }
}
