<?php

namespace App\Services;

use App\Models\Project;
use App\Models\Task;
use App\Models\User;
use App\Support\BulkExportFiles;
use App\Support\ImportFileReader;
use App\Support\ImportFileRejected;
use Carbon\Carbon;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

/**
 * Import/Export Service.
 *
 * Handles data import/export operations for various entities
 */
class ImportExportService
{
    private SecureAuditService $auditService;

    private BulkOperationsService $bulkOperationsService;

    private int $maxImportRows;

    public function __construct(
        SecureAuditService $auditService,
        BulkOperationsService $bulkOperationsService
    ) {
        $this->auditService = $auditService;
        $this->bulkOperationsService = $bulkOperationsService;
        // S0.45: never more than one bulk operation takes.
        $this->maxImportRows = min((int) config('bulk.import.max_rows', 10000), (int) config('bulk.max_operations', 1000));
    }

    /*
    |--------------------------------------------------------------------------
    | Export Operations
    |--------------------------------------------------------------------------
    */

    /**
     * Export users to Excel.
     */
    public function exportUsers(array $filters = [], string $format = 'xlsx'): string
    {
        // OWN-2026-024 BLK-2: the caller's company only; a `tenant_id` filter is ignored.
        $tenantId = $this->exportTenantId();
        $query = User::query()->where('tenant_id', $tenantId);

        if (isset($filters['status'])) {
            $query->where('is_active', $filters['status'] === 'active');
        }

        if (isset($filters['date_from'])) {
            $query->where('created_at', '>=', $filters['date_from']);
        }

        if (isset($filters['date_to'])) {
            $query->where('created_at', '<=', $filters['date_to']);
        }

        $users = $query->get();

        $filename = $this->generateExportFilename('users', $format);
        $filepath = $this->exportToExcel($users, $filename, $this->getUserExportColumns());

        // Log export
        $this->auditService->logAction(
            userId: Auth::id() ?? 'system',
            action: 'export_users',
            entityType: 'User',
            newData: [
                'format' => $format,
                'count' => $users->count(),
                'filters' => $filters,
                'filename' => $filename,
            ]
        );

        return $filepath;
    }

    /**
     * Export projects to Excel.
     */
    public function exportProjects(array $filters = [], string $format = 'xlsx'): string
    {
        // OWN-2026-024 BLK-2: the caller's company only; a `tenant_id` filter is ignored.
        $tenantId = $this->exportTenantId();
        $query = Project::query()->where('tenant_id', $tenantId);

        if (isset($filters['status'])) {
            $query->where('status', $filters['status']);
        }

        $projects = $query->get();

        $filename = $this->generateExportFilename('projects', $format);
        $filepath = $this->exportToExcel($projects, $filename, $this->getProjectExportColumns());

        // Log export
        $this->auditService->logAction(
            userId: Auth::id() ?? 'system',
            action: 'export_projects',
            entityType: 'Project',
            newData: [
                'format' => $format,
                'count' => $projects->count(),
                'filters' => $filters,
                'filename' => $filename,
            ]
        );

        return $filepath;
    }

    /**
     * Export tasks to Excel.
     */
    public function exportTasks(array $filters = [], string $format = 'xlsx'): string
    {
        // OWN-2026-024 BLK-2: the caller's company only, and only tasks whose project is also the company's.
        $tenantId = $this->exportTenantId();
        $query = Task::query()
            ->where('tenant_id', $tenantId)
            ->whereIn('project_id', Project::query()->where('tenant_id', $tenantId)->select('id'));

        // Apply filters
        if (isset($filters['project_id'])) {
            $query->where('project_id', $filters['project_id']);
        }

        if (isset($filters['status'])) {
            $query->where('status', $filters['status']);
        }

        if (isset($filters['assignee_id'])) {
            $query->where('assignee_id', $filters['assignee_id']);
        }

        $tasks = $query->get();

        $filename = $this->generateExportFilename('tasks', $format);
        $filepath = $this->exportToExcel($tasks, $filename, $this->getTaskExportColumns());

        // Log export
        $this->auditService->logAction(
            userId: Auth::id() ?? 'system',
            action: 'export_tasks',
            entityType: 'Task',
            newData: [
                'format' => $format,
                'count' => $tasks->count(),
                'filters' => $filters,
                'filename' => $filename,
            ]
        );

        return $filepath;
    }

    /**
     * OWN-2026-024 BLK-2: the company of the authenticated caller; nothing is read without one, nor without the spreadsheet library
     * (absent today: export would otherwise read every row and then fail).
     */
    private function exportTenantId(): string
    {
        $actor = Auth::user();
        $tenantId = $actor instanceof User ? trim((string) $actor->tenant_id) : '';
        if ($tenantId === '') {
            throw new \RuntimeException('Export requires a signed-in user of a company.');
        }
        if (!$this->spreadsheetAvailable()) {
            throw new \RuntimeException('Spreadsheet export is not available on this installation.');
        }

        return $tenantId;
    }

    protected function spreadsheetAvailable(): bool
    {
        return class_exists(Spreadsheet::class);
    }

    /**
     * Export data to Excel file.
     *
     * @param \Illuminate\Support\Collection<array-key, mixed> $data rows read by getColumnValue() (models, or none for a template)
     */
    protected function exportToExcel(\Illuminate\Support\Collection $data, string $filename, array $columns): string
    {
        $spreadsheet = new Spreadsheet();
        $sheet = $spreadsheet->getActiveSheet();

        // Set headers
        $headerRow = 1;
        foreach ($columns as $index => $column) {
            $sheet->setCellValueByColumnAndRow($index + 1, $headerRow, $column['title']);
        }

        // Set data
        $row = 2;
        foreach ($data as $item) {
            foreach ($columns as $index => $column) {
                $value = $this->getColumnValue($item, $column);
                $sheet->setCellValueByColumnAndRow($index + 1, $row, $value);
            }
            $row++;
        }

        // Auto-size columns
        foreach ($columns as $index => $column) {
            $sheet->getColumnDimensionByColumn($index + 1)->setAutoSize(true);
        }

        // Save file
        $writer = new Xlsx($spreadsheet);
        // OWN-2026-024 BLK-2: the company's own folder, the only one the download route serves.
        $actor = Auth::user();
        $filepath = BulkExportFiles::directory($actor instanceof User ? (string) $actor->tenant_id : '') . '/' . $filename;

        // Ensure directory exists
        if (!file_exists(dirname($filepath))) {
            mkdir(dirname($filepath), 0o755, true);
        }

        $writer->save($filepath);

        return $filepath;
    }

    /*
    |--------------------------------------------------------------------------
    | Import Operations
    |--------------------------------------------------------------------------
    |
    | OWN-2026-024 S0.45: a file is stored whole or not at all, so it can be corrected and sent again without duplicates. The rows
    | go through the same bulk creation as before (company, permission and project rules, audit); an ImportFileRejected says what
    | is wrong, by the row number in the file.
    */

    /** Hashing a password takes about a quarter of a second and a request has 30, so a file of users is kept short. */
    private const MAX_USER_ROWS = 50;

    /** Column headings, besides the field names themselves; those of the export file are recognised. */
    private const IMPORT_COLUMNS = [
        'users' => ['name' => 'name', 'email' => 'email', 'password' => 'password', 'phone' => 'phone', 'first_name' => 'first_name', 'last_name' => 'last_name', 'department' => 'department', 'job_title' => 'job_title'],
        'projects' => ['name' => 'name', 'project name' => 'name', 'code' => 'code', 'description' => 'description', 'start_date' => 'start_date', 'start date' => 'start_date', 'end_date' => 'end_date', 'end date' => 'end_date', 'status' => 'status', 'priority' => 'priority', 'budget_total' => 'budget_total', 'budget' => 'budget_total'],
        'tasks' => ['title' => 'title', 'name' => 'title', 'task title' => 'title', 'description' => 'description', 'status' => 'status', 'priority' => 'priority', 'start_date' => 'start_date', 'start date' => 'start_date', 'end_date' => 'end_date', 'end date' => 'end_date', 'due_date' => 'end_date', 'due date' => 'end_date', 'estimated_hours' => 'estimated_hours', 'assignee_id' => 'assignee_id', 'assignee id' => 'assignee_id'],
    ];

    private const REQUIRED_COLUMNS = ['users' => ['name', 'email'], 'projects' => ['name', 'description'], 'tasks' => ['title', 'description']];

    /** What Excel writes for a formula that failed. */
    private const FORMULA_ERROR = '~^#(N/A|GETTING_DATA|NAME\?|(REF|VALUE|DIV/0|NUM|NULL|SPILL|CALC|FIELD|BLOCKED|CONNECT|UNKNOWN|BUSY|PYTHON|EXTERNAL)!)$~';

    private const IMPORT_MESSAGES = [
        'required' => 'Thiếu :attribute.',
        'email' => 'Email không hợp lệ.',
        'in' => 'Giá trị của :attribute không hợp lệ (nhận: :values).',
        'date_format' => ':attribute phải là ngày, dạng 2026-12-31 hoặc 31/12/2026.',
        'after_or_equal' => 'Ngày kết thúc phải từ ngày bắt đầu trở đi.',
        'numeric' => ':attribute phải là số, không có dấu ngăn cách.',
        'min' => ['numeric' => ':attribute không được âm.', 'string' => ':attribute cần ít nhất :min ký tự.'],
        'max' => ['numeric' => ':attribute quá lớn.', 'string' => ':attribute dài quá :max ký tự.'],
        'string' => ':attribute không hợp lệ.',
    ];

    /** The refusals of the bulk creation, in the words of the person who sent the file. */
    private const ROW_REFUSALS = [
        'tenant_id does not match the authenticated tenant.' => 'tenant_id không khớp với công ty của bạn.',
        'Not authorised to create tasks in this project.' => 'Bạn không có quyền tạo công việc này. Cột assignee_id cần quyền giao việc.',
        'assignee_id must be the project manager or an active participant of this project.' => 'assignee_id phải là quản lý dự án hoặc người đang tham gia dự án.',
    ];

    /**
     * Import users from Excel/CSV. A user without a password in the file gets a random one nobody knows and sets their own with
     * "forgotten password". No role is given.
     *
     * @param array<string, mixed> $options
     * @return array<string, mixed>
     */
    public function importUsers(UploadedFile $file, array $options = []): array
    {
        [$rows, $ignored] = $this->importRows($file, 'users', min(self::MAX_USER_ROWS, $this->maxImportRows));
        foreach ($rows as $number => $row) {
            $rows[$number]['password'] ??= Str::random(40);
        }

        return $this->storeImport('users', 'User', $file, $rows, $ignored, fn (array $data): array => $this->bulkOperationsService->bulkCreateUsers($data, $this->optionTenant($options)));
    }

    /**
     * Import projects from Excel/CSV.
     *
     * @param array<string, mixed> $options
     * @return array<string, mixed>
     */
    public function importProjects(UploadedFile $file, array $options = []): array
    {
        $actor = Auth::user();
        if (!$actor instanceof User || !$actor->hasPermission('project.create')) {
            throw new AuthorizationException('Bạn không có quyền tạo dự án.');
        }
        [$rows, $ignored] = $this->importRows($file, 'projects', $this->maxImportRows);

        return $this->storeImport('projects', 'Project', $file, $rows, $ignored, fn (array $data): array => $this->bulkOperationsService->bulkCreateProjects($data, $this->optionTenant($options)));
    }

    /**
     * Import tasks from Excel/CSV into one project.
     *
     * @param array<string, mixed> $options
     * @return array<string, mixed>
     */
    public function importTasks(UploadedFile $file, string $projectId, array $options = []): array
    {
        [$rows, $ignored] = $this->importRows($file, 'tasks', $this->maxImportRows);

        return $this->storeImport('tasks', 'Task', $file, $rows, $ignored, fn (array $data): array => $this->bulkOperationsService->bulkCreateTasks($data, $projectId, $this->optionTenant($options)), $projectId);
    }

    /** @param array<string, mixed> $options */
    private function optionTenant(array $options): ?string
    {
        $tenantId = $options['tenant_id'] ?? null;
        if ($tenantId !== null && !is_string($tenantId)) {
            throw new ImportFileRejected('Mã công ty không hợp lệ.');
        }

        return $tenantId;
    }

    /**
     * @param array<int, array<string, string>> $rows
     * @param list<string> $ignored
     * @param \Closure(list<array<string, string>>): array<string, mixed> $create
     * @return array<string, mixed>
     */
    private function storeImport(string $type, string $entity, UploadedFile $file, array $rows, array $ignored, \Closure $create, ?string $projectId = null): array
    {
        $numbers = array_keys($rows);
        $actor = Auth::user();
        $tenantId = $actor instanceof User ? (string) $actor->tenant_id : null;

        return DB::transaction(function () use ($type, $entity, $file, $rows, $ignored, $create, $projectId, $numbers, $tenantId): array {
            $level = DB::transactionLevel();

            try {
                $bulk = $create(array_values($rows));
            } catch (\InvalidArgumentException) { // options.tenant_id names another company
                throw new ImportFileRejected('Mã công ty không khớp với công ty của bạn.');
            } catch (\Error $e) { // the bulk creation only closes its own transaction for an exception
                while (DB::transactionLevel() > $level) {
                    DB::rollBack();
                }

                throw $e;
            }

            $errors = [];
            foreach ($bulk['errors'] as $error) {
                $message = (string) $error['error'];
                if (!isset(self::ROW_REFUSALS[$message])) { // it may carry a statement, its values or a path: for the log only
                    Log::warning('Import row not stored', ['type' => $type, 'row' => $numbers[$error['index']], 'error' => Str::match('/SQLSTATE\[\w+\]/', $message) ?: $message]); // a database message names values
                }
                $errors[] = ['row' => $numbers[$error['index']], 'message' => self::ROW_REFUSALS[$message] ?? 'Không lưu được dòng này (dữ liệu bị trùng hoặc không hợp lệ).'];
            }
            if ($errors !== [] || (int) $bulk['failed'] > 0) {
                throw new ImportFileRejected('Chưa nhập dòng nào: tệp có dòng không lưu được.', $errors);
            }

            $this->auditService->logAction(
                userId: Auth::id() ?? 'system',
                action: "import_{$type}",
                entityType: $entity,
                projectId: $projectId,
                tenantId: $tenantId,
                newData: ['filename' => mb_scrub($file->getClientOriginalName(), 'UTF-8'), 'total' => count($rows), 'success' => $bulk['success']]
            );

            return [
                'total' => count($rows),
                'success' => $bulk['success'],
                'failed' => 0,
                'errors' => [],
                "imported_{$type}" => $bulk["created_{$type}"],
                'ignored_columns' => $ignored,
            ];
        });
    }

    /**
     * Reads and checks the whole file before anything is written.
     *
     * @return array{0: array<int, array<string, string>>, 1: list<string>} the rows by their number in the file, and the columns not used
     */
    private function importRows(UploadedFile $file, string $type, int $maxRows): array
    {
        $sheet = ImportFileReader::rows((string) $file->getRealPath(), $file->getClientOriginalExtension(), $maxRows);
        if (count($sheet) < 2) {
            throw new ImportFileRejected('Tệp cần một dòng tiêu đề và ít nhất một dòng dữ liệu.');
        }
        $headerRow = (int) array_key_first($sheet);
        $fields = [];
        $ignored = [];
        foreach ($sheet[$headerRow] as $index => $title) {
            $key = mb_strtolower($title);
            $field = self::IMPORT_COLUMNS[$type][$key] ?? ($key === 'tenant_id' ? 'tenant_id' : null);
            if ($field === null) {
                if ($title !== '') {
                    $ignored[] = $title;
                }
                continue;
            }
            if (in_array($field, $fields, true)) {
                throw new ImportFileRejected("Tệp có hai cột cho cùng một thông tin ({$field}).");
            }
            $fields[$index] = $field;
        }
        unset($sheet[$headerRow]);
        foreach (self::REQUIRED_COLUMNS[$type] as $field) {
            if (!in_array($field, $fields, true)) {
                throw new ImportFileRejected("Tệp thiếu cột bắt buộc: {$field}.");
            }
        }

        $rows = [];
        $errors = [];
        foreach ($sheet as $number => $cells) {
            $row = [];
            foreach ($fields as $index => $field) {
                $value = $cells[$index] ?? '';
                if (preg_match(self::FORMULA_ERROR, $value) === 1) {
                    $errors[] = ['row' => $number, 'message' => "{$field} là một công thức Excel bị lỗi."];
                }
                if ($value !== '') { // an empty cell leaves the default
                    $row[$field] = in_array($field, ['start_date', 'end_date'], true) ? $this->importDate($value) : $value;
                }
            }
            $rows[$number] = $row;
            $validator = Validator::make($row, $this->importRules($type), self::IMPORT_MESSAGES);
            foreach ($validator->errors()->all() as $message) {
                $errors[] = ['row' => $number, 'message' => $message];
            }
        }
        $unique = ['users' => ['users', 'email'], 'projects' => ['projects', 'code']][$type] ?? null;
        if ($unique !== null) {
            $errors = array_merge($errors, $this->importDuplicates($rows, $unique[0], $unique[1]));
        }
        if ($errors !== []) {
            usort($errors, static fn (array $a, array $b): int => $a['row'] <=> $b['row']);

            throw new ImportFileRejected('Chưa nhập dòng nào: tệp có dòng cần sửa.', $errors);
        }

        return [$rows, $ignored];
    }

    /** `31/12/2026` as written here becomes `2026-12-31`; anything else is left for the date rule. */
    private function importDate(string $value): string
    {
        return preg_match('#^(\d{1,2})/(\d{1,2})/(\d{4})$#', $value, $m) === 1 ? sprintf('%04d-%02d-%02d', $m[3], $m[2], $m[1]) : $value;
    }

    /** @return array<string, list<mixed>> */
    private function importRules(string $type): array
    {
        $text = ['string', 'max:255'];

        $dates = ['start_date' => ['date_format:Y-m-d'], 'end_date' => ['date_format:Y-m-d', 'after_or_equal:start_date']];

        return match ($type) {
            'users' => ['name' => ['required', ...$text], 'email' => ['required', 'email', 'max:255'], 'password' => ['string', 'min:8', 'max:72'], 'phone' => ['string', 'max:20'],
                'first_name' => $text, 'last_name' => $text, 'department' => $text, 'job_title' => $text],
            'projects' => ['name' => ['required', ...$text], 'description' => ['required', 'string', 'max:1000'], 'code' => ['string', 'max:50'], 'status' => [Rule::in(Project::VALID_STATUSES)],
                'priority' => [Rule::in(Project::VALID_PRIORITIES)], 'budget_total' => ['numeric', 'min:0', 'max:9999999999999']] + $dates,
            default => ['title' => ['required', ...$text], 'description' => ['required', 'string', 'max:2000'], 'status' => [Rule::in(Task::VALID_STATUSES)], 'priority' => [Rule::in(Task::VALID_PRIORITIES)],
                'estimated_hours' => ['numeric', 'min:0', 'max:99999'], 'assignee_id' => ['string', 'max:64']] + $dates,
        };
    }

    /**
     * @param array<int, array<string, string>> $rows
     * @return list<array{row: int, message: string}> a value used twice in the file, or already taken
     */
    private function importDuplicates(array $rows, string $table, string $column): array
    {
        $values = array_map(static fn (array $row): string => mb_strtolower($row[$column] ?? ''), $rows);
        $taken = [];
        foreach (array_chunk(array_values(array_unique(array_filter($values, static fn (string $v): bool => $v !== ''))), 200) as $chunk) {
            $found = DB::table($table)->whereIn(DB::raw("LOWER({$column})"), $chunk)->pluck($column)->all();
            $taken += array_fill_keys(array_map(static fn ($v): string => mb_strtolower((string) $v), $found), true);
        }

        $errors = [];
        foreach ($values as $number => $value) {
            if ($value === '') {
                continue;
            }
            if (isset($taken[$value])) {
                $errors[] = ['row' => $number, 'message' => $column === 'email' ? 'Email đã được dùng, hoặc lặp lại trong tệp.' : 'Mã dự án đã được dùng, hoặc lặp lại trong tệp.'];
            }
            $taken[$value] = true;
        }

        return $errors;
    }

    /*
    |--------------------------------------------------------------------------
    | Helper Methods
    |--------------------------------------------------------------------------
    */

    /**
     * Generate export filename.
     */
    private function generateExportFilename(string $type, string $format): string
    {
        // OWN-2026-024 BLK-2: unguessable, and written to the company's own folder (see exportToExcel).
        return BulkExportFiles::newFilename($type, $format);
    }

    /**
     * Get column value for export.
     */
    private function getColumnValue($item, array $column): mixed
    {
        $value = data_get($item, $column['field']);

        if (isset($column['formatter']) && is_callable($column['formatter'])) {
            return $column['formatter']($value, $item);
        }

        return $value;
    }

    /**
     * Get user export columns.
     */
    private function getUserExportColumns(): array
    {
        return [
            ['field' => 'id', 'title' => 'ID'],
            ['field' => 'name', 'title' => 'Name'],
            ['field' => 'email', 'title' => 'Email'],
            ['field' => 'phone', 'title' => 'Phone'],
            ['field' => 'is_active', 'title' => 'Status', 'formatter' => fn ($value) => $value ? 'Active' : 'Inactive'],
            ['field' => 'created_at', 'title' => 'Created At', 'formatter' => fn ($value) => $value ? Carbon::parse($value)->format('Y-m-d H:i:s') : ''],
            ['field' => 'last_login_at', 'title' => 'Last Login', 'formatter' => fn ($value) => $value ? Carbon::parse($value)->format('Y-m-d H:i:s') : 'Never'],
        ];
    }

    /**
     * Get project export columns.
     */
    private function getProjectExportColumns(): array
    {
        return [
            ['field' => 'id', 'title' => 'ID'],
            ['field' => 'name', 'title' => 'Project Name'],
            ['field' => 'description', 'title' => 'Description'],
            ['field' => 'status', 'title' => 'Status'],
            ['field' => 'start_date', 'title' => 'Start Date'],
            ['field' => 'end_date', 'title' => 'End Date'],
            ['field' => 'created_at', 'title' => 'Created At', 'formatter' => fn ($value) => $value ? Carbon::parse($value)->format('Y-m-d H:i:s') : ''],
        ];
    }

    /**
     * Get task export columns.
     */
    private function getTaskExportColumns(): array
    {
        return [
            ['field' => 'id', 'title' => 'ID'],
            ['field' => 'title', 'title' => 'Task Title'],
            ['field' => 'description', 'title' => 'Description'],
            ['field' => 'status', 'title' => 'Status'],
            ['field' => 'priority', 'title' => 'Priority'],
            ['field' => 'due_date', 'title' => 'Due Date'],
            ['field' => 'assignee_id', 'title' => 'Assignee ID'],
            ['field' => 'created_at', 'title' => 'Created At', 'formatter' => fn ($value) => $value ? Carbon::parse($value)->format('Y-m-d H:i:s') : ''],
        ];
    }

    /**
     * Get import template.
     */
    public function getImportTemplate(string $type): string
    {
        $columns = match ($type) {
            'users' => $this->getUserExportColumns(),
            'projects' => $this->getProjectExportColumns(),
            'tasks' => $this->getTaskExportColumns(),
            default => throw new \Exception("Unknown template type: {$type}")
        };

        $this->exportTenantId(); // OWN-2026-024 BLK-2: a company folder and the library are required
        $filename = "{$type}_import_template.xlsx";
        $filepath = $this->exportToExcel(collect([]), $filename, $columns);

        return $filepath;
    }

    /**
     * Clean up old export files.
     */
    public function cleanupOldExports(int $daysOld = 7): int
    {
        $exportDir = storage_path('app/exports');
        $cutoffTime = Carbon::now()->subDays($daysOld);
        $deletedCount = 0;

        if (is_dir($exportDir)) {
            $files = glob($exportDir . '/*');

            foreach ($files as $file) {
                if (is_file($file) && filemtime($file) < $cutoffTime->timestamp) {
                    unlink($file);
                    $deletedCount++;
                }
            }
        }

        return $deletedCount;
    }
}
