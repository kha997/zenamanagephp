<?php

declare(strict_types=1);

namespace App\Http\Controllers\Web\Admin;

use App\Http\Controllers\Controller;
use App\Models\Project;
use App\Models\User;
use App\Services\ImportExportService;
use App\Support\ImportFileRejected;
use App\Support\TaskCreationAuthority;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * OWN-2026-024 S0.46 — the page to import users, projects and tasks from a file. The same rights and the same service as
 * /api/auth/bulk/import/*: it opens nothing the address did not.
 */
final class ImportPageController extends Controller
{
    private const PERMISSION = 'auth.bulk.manage';

    private const TYPES = ['projects' => 'Dự án', 'tasks' => 'Công việc', 'users' => 'Người dùng'];

    /** Rows shown on the page; the rest is counted. */
    private const SHOWN_ERRORS = 50;

    public function __construct(private readonly ImportExportService $imports)
    {
    }

    public function index(Request $request): View
    {
        $actor = $this->actor($request);

        return view('app.admin.import', ['types' => $this->typesFor($actor), 'projects' => $this->projectsFor($actor)]);
    }

    public function store(Request $request): RedirectResponse
    {
        $actor = $this->actor($request);
        $data = $request->validate([
            'type' => ['required', 'string', Rule::in(array_keys($this->typesFor($actor)))],
            'project_id' => ['nullable', 'required_if:type,tasks', 'string', 'max:64'],
            'file' => ['required', 'file', 'max:9216', 'extensions:xlsx,csv'], // PHP takes 10 MB for the whole request
        ], [
            'type.*' => 'Chọn loại dữ liệu bạn được nhập.',
            'project_id.*' => 'Chọn dự án nhận công việc.',
            'file.required' => 'Chọn một tệp.',
            'file.extensions' => 'Tệp phải là .xlsx hoặc .csv.',
            'file.*' => 'Không nhận được tệp, hoặc tệp lớn hơn 9 MB.',
        ]);
        $type = (string) $data['type'];
        /** @var UploadedFile $file */
        $file = $request->file('file');
        $projectId = (string) ($data['project_id'] ?? '');

        // One answer for a project that is not there, another company's, or not this person's.
        if ($type === 'tasks' && !$this->projectsFor($actor)->contains('id', $projectId)) {
            TaskCreationAuthority::logDenial($actor, null, TaskCreationAuthority::DENY_RELATIONSHIP, 'web.app.admin.import');

            return $this->refused($request, 'Chọn một dự án mà bạn được tạo công việc.');
        }

        try {
            $result = match ($type) {
                'users' => $this->imports->importUsers($file),
                'projects' => $this->imports->importProjects($file),
                default => $this->imports->importTasks($file, $projectId),
            };
        } catch (ImportFileRejected $e) {
            return $this->refused($request, $e->getMessage(), $e->rowErrors);
        } catch (AuthorizationException) {
            return $this->refused($request, 'Bạn không có quyền nhập dữ liệu này.');
        } catch (\Throwable $e) {
            report($e);

            return $this->refused($request, 'Không nhập được tệp. Chưa có dòng nào được lưu.');
        }

        return redirect()->route('app.admin.import')->with('import_done', [
            'type' => $type,
            'label' => self::TYPES[$type],
            'count' => (int) $result['success'],
            'ignored' => array_map(static fn (string $title): string => Str::limit($title, 60), array_slice($result['ignored_columns'], 0, 20)),
        ]);
    }

    public function template(Request $request, string $type): BinaryFileResponse
    {
        abort_unless(isset($this->typesFor($this->actor($request))[$type]), 404);

        return response()->download(resource_path("import-templates/{$type}.xlsx"), ['projects' => 'mau-nhap-du-an', 'tasks' => 'mau-nhap-cong-viec', 'users' => 'mau-nhap-nguoi-dung'][$type] . '.xlsx');
    }

    /** Asked here too, so that the decision does not hang on the route's middleware alone. */
    private function actor(Request $request): User
    {
        $actor = $request->user();
        abort_unless($actor instanceof User && $actor->hasPermission(self::PERMISSION), 403);

        return $actor;
    }

    /** @return array<string, string> the kinds this person may import */
    private function typesFor(User $actor): array
    {
        return array_filter(self::TYPES, static fn (string $type): bool => match ($type) {
            'projects' => $actor->hasPermission('project.create'),
            'tasks' => $actor->hasPermission(TaskCreationAuthority::PERMISSION),
            default => true,
        }, ARRAY_FILTER_USE_KEY);
    }

    /** @return Collection<int, Project> the projects this person may create tasks in */
    private function projectsFor(User $actor): Collection
    {
        if (!$actor->hasPermission(TaskCreationAuthority::PERMISSION)) {
            return new Collection();
        }

        $joined = DB::table('project_user_roles')->where('user_id', (string) $actor->id)->whereNull('deleted_at')->select('project_id');

        return Project::query()
            ->where('tenant_id', (string) $actor->tenant_id)
            ->where(static function (Builder $query) use ($actor, $joined): void {
                $query->where('pm_id', (string) $actor->id)->orWhereIn('id', $joined);
            })
            ->get(['id', 'tenant_id', 'pm_id', 'name', 'code'])
            ->filter(static fn (Project $project): bool => TaskCreationAuthority::allows($actor, $project))
            ->sortBy('name')->values();
    }

    /** @param list<array{row: int, message: string}> $rows */
    private function refused(Request $request, string $message, array $rows = []): RedirectResponse
    {
        return redirect()->route('app.admin.import')->withInput($request->only(['type', 'project_id']))
            ->with('import_refused', ['message' => $message, 'rows' => array_slice($rows, 0, self::SHOWN_ERRORS), 'more' => max(0, count($rows) - self::SHOWN_ERRORS)]);
    }
}
