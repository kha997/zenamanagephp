<?php

declare(strict_types=1);

namespace Tests\Feature\Recovery;

use App\Models\Project;
use App\Models\Tenant;
use App\Models\User;
use App\Support\ImportFileReader;
use App\Support\ImportFileRejected;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;
use Tests\Traits\RecoveryTenantFixtures;
use Tests\Traits\TenantUserFactoryTrait;
use ZipArchive;

/**
 * UAT RECOVERY 18y — OWN-2026-024 S0.45: users, projects and tasks are imported from an .xlsx or .csv file again.
 *
 * The three addresses used readers that do not exist, so every import failed. Contract: a file is stored whole or not at all,
 * the errors name the row in the file, nothing lands in another company, and the rights are those of the bulk creation.
 */
#[Group('uat-recovery-18')]
class UatRecovery18yS45FileImportTest extends TestCase
{
    use RefreshDatabase;
    use RecoveryTenantFixtures;
    use TenantUserFactoryTrait;

    private const MAIN = 'http://schemas.openxmlformats.org/spreadsheetml/2006/main';

    private Tenant $a;

    private Tenant $b;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        Artisan::call('production:rbac');
        $this->a = Tenant::factory()->create();
        $this->b = Tenant::factory()->create();
        $this->owner = $this->persona($this->a, ['super_admin']);
    }

    private function csv(string $content, string $name = 'rows.csv'): UploadedFile
    {
        return UploadedFile::fake()->createWithContent($name, $content);
    }

    /** @param array<string, string> $replace */
    private function xlsx(string $sheetData, string $sharedStrings = '', array $replace = []): UploadedFile
    {
        $path = (string) tempnam(sys_get_temp_dir(), 's45');
        $zip = new ZipArchive();
        $zip->open($path, ZipArchive::OVERWRITE);
        $parts = $replace + [
            'xl/workbook.xml' => '<workbook xmlns="' . self::MAIN . '" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><sheets><sheet name="A" sheetId="1" r:id="rId7"/><sheet name="B" sheetId="2" r:id="rId8"/></sheets></workbook>',
            'xl/_rels/workbook.xml.rels' => '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId8" Target="worksheets/other.xml"/><Relationship Id="rId7" Target="worksheets/sheet1.xml"/></Relationships>',
            'xl/styles.xml' => '<styleSheet xmlns="' . self::MAIN . '"><numFmts><numFmt numFmtId="164" formatCode="dd/mm/yyyy"/><numFmt numFmtId="165" formatCode="#,##0 &quot;dong&quot;"/></numFmts><cellStyleXfs><xf numFmtId="14"/></cellStyleXfs><cellXfs><xf numFmtId="0"/><xf numFmtId="14"/><xf numFmtId="164"/><xf numFmtId="165"/></cellXfs></styleSheet>',
            'xl/sharedStrings.xml' => '<sst xmlns="' . self::MAIN . '">' . $sharedStrings . '</sst>',
            'xl/worksheets/sheet1.xml' => '<worksheet xmlns="' . self::MAIN . '"><sheetData>' . $sheetData . '</sheetData></worksheet>',
        ];
        foreach ($parts as $name => $content) {
            $zip->addFromString($name, $content);
        }
        $zip->close();
        $content = (string) file_get_contents($path);
        unlink($path);

        return $this->csv($content, 'rows.xlsx');
    }

    /** @param array<string, mixed> $body */
    private function import(User $as, string $type, ?UploadedFile $file, array $body = []): TestResponse
    {
        $this->app['auth']->forgetGuards();
        Sanctum::actingAs($as);
        $uri = ['users' => '/api/auth/bulk/import/users', 'projects' => '/api/auth/bulk/import/projects', 'tasks' => '/api/auth/bulk/import/tasks'][$type];

        return $this->withHeaders(['X-Tenant-ID' => (string) $as->tenant_id, 'Accept' => 'application/json'])->post($uri, $body + array_filter(['file' => $file]));
    }

    /** @param list<array{0: int, 1: string}> $expected row number and a part of the message */
    private function assertRowErrors(TestResponse $response, array $expected): void
    {
        $this->assertSame(422, $response->getStatusCode(), (string) $response->getContent());
        $errors = $response->json('error.details.data.errors');
        $this->assertSame(array_column($expected, 0), array_column($errors, 'row'), (string) $response->getContent());
        foreach ($expected as $i => [, $part]) {
            $this->assertStringContainsString($part, $errors[$i]['message']);
        }
    }

    public function test_users_come_in_from_csv_in_the_own_company_without_a_role(): void
    {
        $files = glob(storage_path('app/imports/*')) ?: [];
        $res = $this->import($this->owner, 'users', $this->csv("\xEF\xBB\xBFName;Email;Phone;Password;Status\r\nNguyễn Văn An; an@example.test ;0901234567;;Active\r\n\r\n\"Trần; Bình\";binh@example.test;;Secret-123;\r\n"));

        $this->assertSame(200, $res->getStatusCode(), (string) $res->getContent());
        $this->assertSame([2, 2, ['Status']], [$res->json('data.total'), $res->json('data.success'), $res->json('data.ignored_columns')]);
        $an = User::query()->where('email', 'an@example.test')->firstOrFail();
        $this->assertSame([(string) $this->a->id, 'Nguyễn Văn An', '0901234567'], [(string) $an->tenant_id, $an->name, $an->phone]);
        $this->assertSame(0, DB::table('user_roles')->where('user_id', $an->id)->count());
        // No password in the file: an unknown one, never the old built-in default nor an empty one.
        foreach (['defaultpassword123', '', 'password'] as $guess) {
            $this->assertFalse(Hash::check($guess, (string) $an->password), $guess);
        }
        $binh = User::query()->where('email', 'binh@example.test')->firstOrFail();
        $this->assertSame('Trần; Bình', $binh->name);
        $this->assertTrue(Hash::check('Secret-123', (string) $binh->password));
        $audit = DB::table('audit_logs')->where('action', 'import_users')->get();
        $this->assertCount(1, $audit);
        $this->assertStringNotContainsString('Secret-123', (string) json_encode(DB::table('audit_logs')->get()));
        $this->assertStringNotContainsString('Secret-123', (string) $res->getContent());
        $this->assertSame($files, glob(storage_path('app/imports/*')) ?: [], 'no copy of the file stays behind');
    }

    public function test_one_wrong_row_stores_nothing_and_is_named_by_its_row_in_the_file(): void
    {
        User::factory()->create(['tenant_id' => $this->b->id, 'email' => 'Taken@example.test']);
        $before = User::query()->withoutGlobalScopes()->count();
        $res = $this->import($this->owner, 'users', $this->csv("name,email,password\nGood,good@example.test,\n\n,bad-address,\nTwice,GOOD@example.test,\nTaken,taken@example.test,\nShort,short@example.test,abc\n"));

        $this->assertRowErrors($res, [[4, 'Thiếu name'], [4, 'Email không hợp lệ'], [5, 'Email đã được dùng'], [6, 'Email đã được dùng'], [7, 'ít nhất 8']]);
        $this->assertSame($before, User::query()->withoutGlobalScopes()->count());
        $this->assertSame(0, DB::table('audit_logs')->where('action', 'import_users')->count());
    }

    public function test_projects_come_in_from_excel_with_dates_and_numbers(): void
    {
        $strings = '<si><t>Project Name</t></si><si><t>Description</t></si><si><r><t>Nhà </t></r><r><t xml:space="preserve">phố &amp; vườn</t></r><rPh sb="0" eb="1"><t>HINT</t></rPh></si>';
        $res = $this->import($this->owner, 'projects', $this->xlsx(
            '<row r="1"><c r="A1" t="s"><v>0</v></c><c r="B1" t="s"><v>1</v></c><c r="C1" t="inlineStr"><is><t>Start Date</t></is></c><c r="D1" t="inlineStr"><is><t>End Date</t></is></c><c r="E1" t="inlineStr"><is><t>budget</t></is></c><c r="F1" t="inlineStr"><is><t>Code</t></is></c></row>'
            . '<row r="2"><c r="A2" t="s"><v>2</v></c><c r="B2" t="str"><f>"a"&amp;"b"</f><v>ab</v></c><c r="C2" s="1"><v>46387</v></c><c r="D2" s="2"><v>46388.5</v></c><c r="E2" s="3"><v>1.5E9</v></c><c r="F2" s="0"/></row>'
            . '<row r="3" s="1"/><row r="5"><c r="A5" t="inlineStr"><is><t>Second</t></is></c><c r="B5" t="inlineStr"><is><t>x</t></is></c><c r="D5" t="inlineStr"><is><t>31/12/2027</t></is></c><c r="F5"><v>1024</v></c></row>',
            $strings
        ));

        $this->assertSame(200, $res->getStatusCode(), (string) $res->getContent());
        $first = Project::query()->withoutGlobalScopes()->where('name', 'Nhà phố & vườn')->firstOrFail();
        $this->assertSame(
            [(string) $this->a->id, (string) $this->owner->id, 'ab', '2026-12-31', '2027-01-01', 1500000000.0, 'planning'],
            [(string) $first->tenant_id, (string) $first->created_by, $first->description, $first->start_date?->format('Y-m-d'), $first->end_date?->format('Y-m-d'), $first->budget_total, $first->status]
        );
        $second = Project::query()->withoutGlobalScopes()->where('code', '1024')->firstOrFail();
        $this->assertSame(['Second', '2027-12-31', null], [$second->name, $second->end_date?->format('Y-m-d'), $second->start_date]);
    }

    public function test_wrong_project_rows_are_refused_together(): void
    {
        Project::factory()->create(['tenant_id' => $this->b->id, 'code' => 'P-1']);
        $before = DB::table('projects')->count();
        $res = $this->import($this->owner, 'projects', $this->csv("name,description,code,status,start_date,end_date,budget\nA,x,p-1,,,,\nB,x,,open,,,\nC,x,,,2026-12-31,30/12/2026,\nD,x,,,31/02/2026,,\nE,x,,,,,1.000.000\n#REF!,x,,,,,\n"));

        $this->assertRowErrors($res, [[2, 'Mã dự án đã được dùng'], [3, 'status không hợp lệ'], [4, 'Ngày kết thúc'], [5, 'phải là ngày'], [6, 'phải là số'], [7, 'công thức Excel bị lỗi']]);
        $this->assertSame($before, DB::table('projects')->count());
    }

    public function test_tasks_come_in_to_the_named_project_and_a_refused_assignee_stores_nothing(): void
    {
        $pm = $this->persona($this->a, ['super_admin', 'Project Manager']); // `task.assign` is not the Owner role's
        $project = Project::factory()->create(['tenant_id' => $this->a->id, 'pm_id' => $pm->id]);
        $stranger = $this->persona($this->a, ['Project Member']);

        $res = $this->import($pm, 'tasks', $this->csv("Task Title,Description,Priority,Due Date,Assignee ID,project_id\nDig,holes,high,2026-12-31,{$pm->id},other\nPour,concrete,,,,\n"), ['project_id' => $project->id]);
        $this->assertSame(200, $res->getStatusCode(), (string) $res->getContent());
        $this->assertSame(['project_id'], $res->json('data.ignored_columns'));
        $tasks = DB::table('tasks')->whereIn('name', ['Dig', 'Pour'])->orderBy('name')->get();
        $this->assertSame([(string) $project->id, (string) $project->id], $tasks->pluck('project_id')->all());
        $this->assertSame(['high', (string) $pm->id, '2026-12-31'], [$tasks[0]->priority, $tasks[0]->assigned_to, substr((string) $tasks[0]->end_date, 0, 10)]);

        $before = DB::table('tasks')->count();
        $this->addParticipant($project, $this->owner);
        $res = $this->import($this->owner, 'tasks', $this->csv("title,description,assignee_id\nGood,x,\nBad,x,{$pm->id}\n"), ['project_id' => $project->id]);
        $this->assertRowErrors($res, [[3, 'cần quyền giao việc']]);
        $res = $this->import($pm, 'tasks', $this->csv("title,description,assignee_id\nGood,x,\nBad,x,{$stranger->id}\n"), ['project_id' => $project->id]);
        $this->assertRowErrors($res, [[3, 'assignee_id']]);
        $this->assertSame($before, DB::table('tasks')->count());
        $this->assertSame(1, DB::table('audit_logs')->where('action', 'import_tasks')->count());
    }

    public function test_a_row_beyond_the_first_hundred_keeps_its_number(): void
    {
        $pm = $this->persona($this->a, ['super_admin', 'Project Manager']); // `task.assign` is not the Owner role's
        $project = Project::factory()->create(['tenant_id' => $this->a->id, 'pm_id' => $pm->id]);
        $lines = "title,description,assignee_id\n";
        for ($i = 2; $i <= 151; $i++) {
            $lines .= "T{$i},x," . ($i === 140 ? 'nobody' : '') . "\n";
        }
        $this->assertRowErrors($this->import($pm, 'tasks', $this->csv($lines), ['project_id' => $project->id]), [[140, 'assignee_id']]);
        $this->assertSame(0, DB::table('tasks')->where('project_id', $project->id)->count());
    }

    public function test_another_company_is_never_written_and_members_are_refused(): void
    {
        $before = [User::query()->withoutGlobalScopes()->count(), DB::table('projects')->count()];
        $csv = "name,email,description,tenant_id\nX,x@example.test,d,{$this->b->id}\n";
        foreach (['users', 'projects'] as $type) {
            $this->assertRowErrors($this->import($this->owner, $type, $this->csv($csv)), [[2, 'không khớp với công ty']]);
            $this->assertSame(422, $this->import($this->owner, $type, $this->csv("name,email,description\nX,x@example.test,d\n"), ['options' => ['tenant_id' => $this->b->id]])->getStatusCode());
            $this->assertSame(422, $this->import($this->owner, $type, $this->csv("name,email,description\nX,x@example.test,d\n"), ['options' => ['tenant_id' => ['x']]])->getStatusCode());
            foreach (['Project Member', 'Project Manager'] as $role) {
                $this->assertSame(403, $this->import($this->persona($this->a, [$role]), $type, $this->csv("name,email,description\nX,x{$role}@example.test,d\n"))->getStatusCode(), "{$role} {$type}");
            }
        }
        $this->assertSame(0, User::query()->withoutGlobalScopes()->where('email', 'x@example.test')->count());
        $this->assertSame($before[1], DB::table('projects')->count());
    }

    public function test_project_import_needs_the_right_to_create_projects(): void
    {
        $role = DB::table('roles')->where('name', 'super_admin')->value('id');
        $permission = DB::table('permissions')->where('code', 'project.create')->value('id');
        DB::table('role_permissions')->where('role_id', $role)->where('permission_id', $permission)->delete();
        $this->assertSame(403, $this->import($this->owner, 'projects', $this->csv("name,description\nX,d\n"))->getStatusCode());
        $this->assertSame(0, DB::table('projects')->where('name', 'X')->count());
    }

    /** @return array<string, array{0: string, 1: string, 2: string}> */
    public static function unusableFiles(): array
    {
        return [
            'old Excel' => ['rows.xls', "\xD0\xCF\x11\xE0", 'lưu lại thành .xlsx'],
            'other type' => ['rows.pdf', '%PDF', 'Chỉ nhận tệp'],
            'not a zip' => ['rows.xlsx', 'name,email', 'Không đọc được tệp Excel'],
            'header only' => ['rows.csv', "name,email\n", 'ít nhất một dòng dữ liệu'],
            'no email column' => ['rows.csv', "name,phone\nA,1\n", 'cột bắt buộc: email'],
            'same column twice' => ['rows.csv', "name,Name,email\nA,B,a@example.test\n", 'hai cột'],
            'not UTF-8' => ['rows.csv', "name,email\nNguy\xEAn,a@example.test\n", 'CSV UTF-8'],
            'too many rows' => ['rows.csv', "name,email\n" . str_repeat("A,a@example.test\n", 51), 'tối đa 50 dòng'],
            'open quote' => ['rows.csv', "name,email\n\"A,a@example.test\n", 'mở mà không đóng'],
            'one long cell' => ['rows.csv', "name,email\n" . str_repeat('A', 32768) . ",a@example.test\n", 'ô quá dài'],
            'only blank rows' => ['rows.csv', "name,email\n" . str_repeat("\n", 20001), 'quá nhiều dòng'],
            'a line of commas' => ['rows.csv', "name,email\n" . str_repeat(',', 3000000), 'quá nhiều cột'],
            'too many columns' => ['rows.csv', 'name,email' . str_repeat(',x', 60) . "\nA,a@example.test\n", 'quá nhiều cột'],
        ];
    }

    #[DataProvider('unusableFiles')]
    public function test_an_unusable_file_is_explained(string $name, string $content, string $message): void
    {
        $res = $this->import($this->owner, 'users', $this->csv($content, $name));
        $this->assertSame(422, $res->getStatusCode(), (string) $res->getContent());
        $this->assertStringContainsString($message, (string) $res->json('message'));
    }

    public function test_a_missing_file_is_a_validation_error(): void
    {
        $this->assertSame(422, $this->import($this->owner, 'users', null)->getStatusCode());
    }

    public function test_crafted_excel_files_are_refused_for_what_is_wrong_with_them(): void
    {
        $sheet = '<worksheet xmlns="' . self::MAIN . '"><sheetData>%s</sheetData></worksheet>';
        $cell = '<row r="1"><c r="A1" t="inlineStr"><is><t>%s</t></is></c></row>';
        $strings = static fn (string $text): string => '<sst xmlns="' . self::MAIN . '"><si><t>' . $text . '</t></si></sst>';
        $row = static fn (int $n, int $cells): string => "<row r=\"{$n}\">" . str_repeat('<c t="s"><v>0</v></c>', $cells) . '</row>';
        $unreadable = 'Không đọc được tệp Excel';
        $cases = [
            'external entity' => [['xl/worksheets/sheet1.xml' => '<!DOCTYPE w [<!ENTITY e SYSTEM "file:///etc/passwd">]>' . sprintf($sheet, sprintf($cell, '&e;'))], $unreadable],
            'internal entity' => [['xl/worksheets/sheet1.xml' => '<!DOCTYPE w [<!ENTITY e "text">]>' . sprintf($sheet, sprintf($cell, '&e;'))], $unreadable],
            'DOCTYPE alone' => [['xl/worksheets/sheet1.xml' => '<!DOCTYPE worksheet>' . sprintf($sheet, sprintf($cell, 'x'))], $unreadable],
            'broken XML' => [['xl/worksheets/sheet1.xml' => '<worksheet><sheetData>' . sprintf($cell, 'x')], $unreadable],
            'UTF-16' => [['xl/worksheets/sheet1.xml' => mb_convert_encoding("\u{FEFF}" . sprintf($sheet, sprintf($cell, 'x')), 'UTF-16LE', 'UTF-8')], $unreadable],
            'many attributes' => [['xl/worksheets/sheet1.xml' => sprintf($sheet, '<row r="1" ' . implode(' ', array_map(static fn (int $i): string => "a{$i}='1'", range(1, 300))) . '/>')], $unreadable],
            'many namespaces' => [['xl/workbook.xml' => '<workbook ' . implode(' ', array_map(static fn (int $i): string => "xmlns:a{$i}=\"u\"", range(1, 300))) . '/>'], $unreadable],
            'nested namespaces' => [['xl/worksheets/sheet1.xml' => implode('', array_map(static fn (int $n): string => '<a' . implode('', array_map(static fn (int $i): string => " xmlns:p{$n}_{$i}='u'", range(1, 60))) . '>', range(1, 4))) . str_repeat('</a>', 4)], $unreadable],
            'undeclared prefixes' => [['xl/worksheets/sheet1.xml' => sprintf($sheet, str_repeat('<a:b/>', 1700000))], $unreadable],
            'undeclared prefixes in one cell' => [['xl/worksheets/sheet1.xml' => sprintf($sheet, '<row r="1"><c r="A1">' . str_repeat('<a:b/>', 1700000) . '</c></row>')], $unreadable],
            'undeclared prefixes in one text' => [['xl/sharedStrings.xml' => $strings('</t>' . str_repeat('<a:b/>', 1000) . '<t>')], $unreadable],
            'comments' => [['xl/worksheets/sheet1.xml' => sprintf($sheet, str_repeat('<!---->', 101))], $unreadable],
            'processing instructions' => [['xl/worksheets/sheet1.xml' => sprintf($sheet, str_repeat('<?a?>', 101))], $unreadable],
            'missing string' => [['xl/worksheets/sheet1.xml' => sprintf($sheet, '<row r="1"><c r="A1" t="s"><v>9</v></c></row>')], $unreadable],
            'one row number twice' => [['xl/worksheets/sheet1.xml' => sprintf($sheet, sprintf($cell, 'x') . sprintf($cell, 'y'))], $unreadable],
            'too large when unpacked' => [['xl/sharedStrings.xml' => '<sst xmlns="' . self::MAIN . '">' . str_repeat('<si/>', 2200000) . '</sst>'], 'Tệp quá lớn'],
            'one long text' => [['xl/sharedStrings.xml' => $strings(str_repeat('a', 32768)), 'xl/worksheets/sheet1.xml' => sprintf($sheet, $row(1, 1))], 'ô quá dài'],
            'one text in very many cells' => [['xl/sharedStrings.xml' => $strings(str_repeat('a', 5000) . ' '), 'xl/worksheets/sheet1.xml' => sprintf($sheet, implode('', array_map(static fn (int $n): string => $row($n, 50), range(1, 60))))], 'Tệp quá lớn'],
            'only blank rows' => [['xl/worksheets/sheet1.xml' => sprintf($sheet, str_repeat('<row/>', 20001))], 'quá nhiều dòng'],
            'far column' => [['xl/worksheets/sheet1.xml' => sprintf($sheet, '<row r="1"><c r="XFD1"><v>9</v></c></row>')], 'quá nhiều cột'],
        ];
        foreach ($cases as $label => [$parts, $message]) {
            $file = $this->xlsx('', '', $parts);

            try {
                ImportFileReader::rows((string) $file->getRealPath(), 'xlsx', 1000);
                $this->fail($label);
            } catch (ImportFileRejected $e) {
                $this->assertStringContainsString($message, $e->getMessage(), $label);
            }
        }
    }

    public function test_a_doctype_is_refused_before_its_declarations_are_read(): void
    {
        $doctype = '<!DOCTYPE w [' . implode('', array_map(static fn (int $i): string => "<!ATTLIST w a{$i} CDATA ''>", range(1, 100000))) . ']><w/>';
        $file = $this->xlsx('', '', ['xl/workbook.xml' => $doctype]);
        $start = hrtime(true);

        try {
            ImportFileReader::rows((string) $file->getRealPath(), 'xlsx', 10);
            $this->fail('read');
        } catch (ImportFileRejected) {
            $this->assertLessThan(3.0, (hrtime(true) - $start) / 1e9, 'reading the declarations takes over ten seconds');
        }
    }

    public function test_reading_stops_when_the_time_is_up_wherever_it_is(): void
    {
        $many = static fn (string $before, string $after): string => $before . implode('', array_map(static fn (int $i): string => "<e{$i}/>", range(1, 200000))) . $after;
        $files = [
            'elements' => ['xl/worksheets/sheet1.xml' => $many('<worksheet>', '</worksheet>')],
            'one cell' => ['xl/worksheets/sheet1.xml' => $many('<worksheet><row><c>', '</c></row></worksheet>')],
            'one text' => ['xl/sharedStrings.xml' => $many('<sst><si>', '</si></sst>')],
        ];
        foreach ($files as $label => $parts) {
            $file = $this->xlsx('', '', $parts); // gone with the variable
            $path = (string) $file->getRealPath();
            $this->assertSame([], ImportFileReader::rows($path, 'xlsx', 10), $label);

            try {
                ImportFileReader::rows($path, 'xlsx', 10, 0.02);
                $this->fail($label);
            } catch (ImportFileRejected $e) {
                $this->assertStringContainsString('quá nhiều thời gian', $e->getMessage(), $label);
            }
        }
    }

    public function test_what_excel_writes_is_read_as_shown(): void
    {
        $book = '<workbook xmlns="' . self::MAIN . '" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><workbookPr date1904="1"/><sheets><sheet name="H" sheetId="1" state="hidden" r:id="rId8"/><sheet name="A" sheetId="2" r:id="rId7"/></sheets></workbook>';
        $styles = '<styleSheet xmlns="' . self::MAIN . '"><numFmts><numFmt numFmtId="170" formatCode="0000000000"/></numFmts><cellXfs><xf numFmtId="0"/><xf numFmtId="14"/><xf numFmtId="170"/></cellXfs></styleSheet>';
        $file = $this->xlsx("<row><c s=\"1\"><v>1</v></c><c s=\"2\"><v>901234567</v></c><c t=\"inlineStr\"><is><t>\u{00A0}\u{FEFF} a b \u{00A0}</t></is></c><c t=\"e\"><v>#SPILL!</v></c><c t=\"b\"><v>1</v></c><c><v>0.5</v></c></row>", '', ['xl/workbook.xml' => $book, 'xl/styles.xml' => $styles]);
        $this->assertSame([1 => ['1904-01-02', '0901234567', 'a b', ImportFileReader::FORMULA_ERROR, '1', '0.5']], ImportFileReader::rows((string) $file->getRealPath(), 'xlsx', 10));

        $csv = $this->csv("\"sep=;\"\r\n\"a \"\"b\"\"; c\" ;\t\"2\";\r\n\r\n \"two\r\nlines\";x,y");
        $this->assertSame([2 => ['a "b"; c', '2', ''], 4 => ["two\nlines", 'x,y']], ImportFileReader::rows((string) $csv->getRealPath(), 'csv', 10));
    }

    public function test_an_answer_can_always_be_sent_for_a_stored_file(): void
    {
        $cell = static fn (string $text): string => '<c t="inlineStr"><is><t>' . $text . '</t></is></c>';
        $quotes = str_repeat('5" x \'', 150);
        $res = $this->import($this->owner, 'projects', $this->xlsx('<row>' . $cell('name') . $cell('description') . '<c t="d"><v>aéééééé</v></c></row><row>' . $cell('#HOT!') . $cell($quotes) . '</row>'));
        $this->assertSame(200, $res->getStatusCode(), (string) $res->getContent());
        $this->assertSame(['aéééééé'], $res->json('data.ignored_columns'));
        $this->assertSame($quotes, Project::query()->withoutGlobalScopes()->where('name', '#HOT!')->sole()->description);
    }

    public function test_a_failed_formula_is_refused_in_every_column(): void
    {
        $this->assertRowErrors($this->import($this->owner, 'users', $this->csv("name,email,phone,job_title\nA,a@example.test,#N/A,\nB,b@example.test,,#SPILL!\n")), [[2, 'phone là một công thức'], [3, 'job_title là một công thức']]);
    }

    public function test_a_row_beyond_the_first_batch_keeps_its_number_for_projects_and_users(): void
    {
        config(['bulk.batch_size' => 2]);
        $lines = "name,email,description,tenant_id\n";
        for ($i = 2; $i <= 8; $i++) {
            $lines .= "N{$i},n{$i}@example.test,d," . ($i === 7 ? $this->b->id : '') . "\n";
        }
        foreach (['users', 'projects'] as $type) {
            $this->assertRowErrors($this->import($this->owner, $type, $this->csv($lines)), [[7, 'không khớp với công ty']]);
        }
        $this->assertSame(0, DB::table('projects')->where('name', 'N2')->count() + DB::table('users')->where('name', 'N2')->count());
    }

    /**
     * Each: what the model throws while the second row is saved, the status of the answer, and what the log says.
     *
     * @param list<string> $expectedLog
     */
    #[DataProvider('failures')]
    public function test_an_unexpected_failure_stores_nothing_and_shows_nothing(\Closure $failure, int $status, array $expectedLog = []): void
    {
        Project::creating(static function (Project $project) use ($failure): void {
            if ($project->name === 'Second') {
                throw $failure();
            }
        });
        $level = DB::transactionLevel();
        $logged = [];
        Log::listen(static function (MessageLogged $log) use (&$logged): void {
            if ($log->message === 'Import row not stored') {
                $logged[] = $log->context['error'];
            }
        });
        $res = $this->import($this->owner, 'projects', $this->csv("name,description\nFirst,d\nSecond,d\n"));

        $this->assertSame($status, $res->getStatusCode(), (string) $res->getContent());
        $this->assertStringNotContainsString('SECRET', (string) $res->getContent());
        $this->assertStringContainsString($status === 422 ? 'Không lưu được dòng này' : 'Chưa có dòng nào được lưu', (string) json_encode($res->json(), JSON_UNESCAPED_UNICODE));
        $this->assertSame($expectedLog, $logged);
        $this->assertSame($level, DB::transactionLevel());
        $this->assertSame(0, DB::table('projects')->whereIn('name', ['First', 'Second'])->count());
        $this->assertSame(0, DB::table('audit_logs')->whereIn('action', ['import_projects', 'bulk_project_create'])->count());
    }

    /** @return array<string, array{0: \Closure(): \Throwable, 1: int, 2?: list<string>}> */
    public static function failures(): array
    {
        return [
            'any exception' => [static fn (): \Throwable => new \RuntimeException('SECRET /var/www/path'), 422, ['SECRET /var/www/path']],
            'a database error' => [static fn (): \Throwable => new QueryException('mysql', 'insert SECRET', [], new \PDOException('SQLSTATE[23000]: SECRET')), 422, ['SQLSTATE[23000]']],
            'a deadlock' => [static fn (): \Throwable => new QueryException('mysql', 'insert SECRET', [], new \PDOException('Deadlock found when trying to get lock')), 500],
            'a PHP error' => [static fn (): \Throwable => new \TypeError('SECRET /var/www/path'), 500],
        ];
    }

    public function test_the_audit_names_the_company_and_a_strange_file_name_does_no_harm(): void
    {
        $this->assertSame(200, $this->import($this->owner, 'projects', $this->csv("name,description\nX,d\n", "d\xE1n.csv"))->getStatusCode());
        $audit = DB::table('audit_logs')->where('action', 'import_projects')->sole();
        $this->assertSame([(string) $this->a->id, (string) $this->owner->id], [(string) $audit->tenant_id, (string) $audit->user_id]);
        $this->assertEquals(['filename' => 'd?n.csv', 'total' => 1, 'success' => 1], json_decode((string) $audit->new_data, true));
    }
}
