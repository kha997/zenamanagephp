<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\Permission;
use App\Models\Role;
use App\Models\Tenant;
use App\Support\Rbac\RbacSeedGrants;
use Database\Seeders\PayrollRolePermissionSeeder;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\TreasuryRolePermissionSeeder;
use Database\Seeders\V1PermissionGapSeeder;
use Database\Seeders\WorkTemplateBaselineSeeder;
use Database\Seeders\WorkTemplateVietnameseBaselineSeeder;
use Database\Seeders\ZenaAdminRolePermissionSeeder;
use Database\Seeders\ZenaPermissionsSeeder;
use Database\Seeders\ZenaProjectManagerRolePermissionSeeder;
use Illuminate\Console\Command;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * GAP-115 R-1 — loads roles and permissions on a real environment. Run it after deploy:migrate and before / after
 * production:bootstrap.
 *
 * - Creates the canonical roles if missing.
 * - Runs only the permission and role-grant seeders listed below.
 * - Once a company exists, adds the baseline work templates.
 * - Never creates companies, users or demo data. Idempotent; --dry-run writes nothing.
 */
class ProductionRbacCommand extends Command
{
    /** Canonical roles: name => description. Role grants match these names (TreasuryRolePermissionSeeder lists). */
    public const ROLES = [
        'super_admin' => 'Owner / quản trị — toàn quyền',
        'Finance' => 'Kế toán — lương, Ngân quỹ (không chốt)',
        'Project Manager' => 'Quản lý dự án',
        'site_engineer' => 'Kỹ sư công trường',
        'Project Member' => 'Thành viên dự án (xem)',
    ];

    /**
     * Permission catalogue and role grants only — no seeder here creates companies, users or demo data. Order matters:
     * the canonical catalogue first; ZenaPermissionsSeeder runs again after PermissionSeeder; the additive grant seeders
     * follow. O-18 (2026-11-24): PermissionSeeder grants Project Manager / Project Member additively (no longer sync()),
     * and Project Member no longer receives crm.view / contract.view / boq.view / vendor.view / event-record.view from
     * it. Re-running this command never revokes grants an environment already holds. OWN-2026-024 H2a: ZenaPermissionsSeeder also
     * creates the five platform.* codes (catalogue only; no seeder or baseline grant below ever hands them out).
     */
    private const SEEDERS = [
        ZenaPermissionsSeeder::class,
        PermissionSeeder::class,
        ZenaPermissionsSeeder::class,
        ZenaAdminRolePermissionSeeder::class,
        TreasuryRolePermissionSeeder::class,
        PayrollRolePermissionSeeder::class,
        ZenaProjectManagerRolePermissionSeeder::class,
        V1PermissionGapSeeder::class,
    ];

    /**
     * Baseline grants the go-live runbook relies on, added after the seeders (never removes anything): every staff role
     * logs time (task.view, GAP-112), project staff open project pages.
     */
    private const BASELINE_GRANTS = [
        // OWN-2026-024 H2a (Owner Gate 2, D3): the Owner manages its OWN notification settings explicitly. Deliberately NOT
        // granted (D3): task.assign, change_request.create, component.create, component.read, component.update.
        // OWN-2026-024 O-8 phase 1 (Owner decision 2026-12-10 "Chọn A", ILOG-Q1 = A): the Owner reads and approves work logs
        // (no interaction_log.create); site_engineer reads and writes its own work logs and reads its own notifications. These
        // replace the access both roles had by role NAME before the work-log and notification routes moved to permission codes.
        // Finance (Owner decision 2026-12-10 "Đồng ý A1"): only notification.read, so its own inbox keeps working; no
        // interaction_log code, so Finance loses the work logs it reached by role name on MySQL, on purpose.
        // Finance (Owner decision QĐ-O8-1c 2026-12-11 "Chọn B1"): project.view, so it keeps reading the project list and the
        // projects it belongs to once those routes need the code. No work.export: Finance loses bulk export, on purpose.
        // OWN-2026-024 S0.18 (Owner decision 2026-12-19, "Đồng ý bảng quyền trên"): site staff write and submit site diaries of
        // the projects they take part in; the Project Manager also approves or returns them (SiteDiaryPolicy: only as the PM of
        // that project, never a diary it wrote).
        // OWN-2026-024 S0.19 (same decision, table lines 3 to 6): the Project Manager plans, creates and carries out inspections
        // and closes defects; site staff carry out the inspections they are assigned and update the defects assigned to them
        // (InspectionAuthority: only inside a project the person takes part in). inspection.delete stays with super_admin.
        // OWN-2026-024 S0.42 (Owner decision 2026-12-27, "Cho quản lý dự án tạo" and "Cho xem và gửi"): the Project Manager reads
        // and creates RFIs and submittals of the projects it takes part in, and edits and sends the submittals it created
        // (VisibleRecordScope, SubmittalPolicy). Not granted: answering, closing, approving, rejecting, deleting, assigning.
        'super_admin' => ['notification.manage_rules', 'interaction_log.read', 'interaction_log.approve'],
        'Finance' => ['task.view', 'notification.read', 'project.view'],
        'Project Manager' => ['task.view', 'project.view', 'site_diary.create', 'site_diary.approve', 'inspection.view', 'inspection.create', 'inspection.edit', 'inspection.schedule', 'inspection.conduct', 'inspection.complete', 'rfi.view', 'rfi.create', 'submittal.view', 'submittal.create', 'submittal.edit', 'submittal.submit'],
        'site_engineer' => ['task.view', 'project.view', 'interaction_log.read', 'interaction_log.create', 'notification.read', 'site_diary.view', 'site_diary.create', 'inspection.view', 'inspection.conduct', 'inspection.complete'],
        'Project Member' => ['task.view', 'project.view', 'site_diary.create', 'inspection.view', 'inspection.conduct', 'inspection.complete'],
    ];

    protected $signature = 'production:rbac {--dry-run : Show what would be created and loaded, write nothing}';

    protected $description = 'Load canonical roles, permissions and role grants on a real environment (GAP-115) — never creates users or demo data';

    public function handle(): int
    {
        foreach (['roles', 'permissions', 'role_permissions'] as $table) {
            if (!Schema::hasTable($table)) {
                $this->error("Table {$table} is missing — run php artisan deploy:migrate first.");

                return 1;
            }
        }
        $withTemplates = Schema::hasTable('work_templates') && Tenant::query()->exists();

        if ($this->option('dry-run')) {
            $this->info('Dry run — nothing will be written.');
            $this->table(['Role', 'State'], array_map(
                static fn (string $name): array => [$name, Role::query()->where('name', $name)->exists() ? 'exists' : 'will be created'],
                array_keys(self::ROLES),
            ));
            $this->line('Seeders to run: ' . implode(', ', array_map(static fn (string $c): string => class_basename($c), self::SEEDERS)));
            $this->line('Baseline grants: ' . implode('; ', array_map(static fn (string $r, array $c): string => $r . ' ' . implode(', ', $c), array_keys(self::BASELINE_GRANTS), self::BASELINE_GRANTS)));
            $this->line('Baseline work templates: ' . ($withTemplates ? 'yes (company exists)' : 'no (no company yet)'));

            return 0;
        }

        DB::transaction(function () use ($withTemplates): void {
            foreach (self::ROLES as $name => $description) {
                Role::query()->firstOrCreate(['name' => $name], ['scope' => 'system', 'description' => $description, 'is_active' => true]);
            }
            foreach (self::SEEDERS as $class) {
                $this->runSeeder($class);
            }
            foreach (self::BASELINE_GRANTS as $roleName => $codes) {
                /** @var Role $role */
                $role = Role::query()->where('name', $roleName)->firstOrFail();
                // OWN-2026-024 H2b (D4): same filtered seed path (never restores a deliberate revocation, never platform.*).
                RbacSeedGrants::grantIds((string) $role->id, Permission::query()->whereIn('code', $codes)->pluck('id')->all());
            }
            if ($withTemplates) {
                $this->runSeeder(WorkTemplateBaselineSeeder::class);
                // GAP-123 S-1: the three Vietnamese work templates next to the English baselines.
                $this->runSeeder(WorkTemplateVietnameseBaselineSeeder::class);
            }
        });

        $this->info('Roles and permissions loaded.');
        $this->table(['Role', 'Permissions'], array_map(
            static fn (string $name): array => [$name, (string) (Role::query()->where('name', $name)->first()?->permissions()->count() ?? 0)],
            array_keys(self::ROLES),
        ));
        if (!$withTemplates) {
            $this->line('No company yet: run production:bootstrap, then run production:rbac again to add the baseline work templates.');
        }

        return 0;
    }

    /**
     * @param class-string<Seeder> $class
     */
    private function runSeeder(string $class): void
    {
        /** @var Seeder $seeder */
        $seeder = $this->laravel->make($class);
        $seeder->setContainer($this->laravel)->setCommand($this)->__invoke();
    }
}
