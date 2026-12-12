<?php

declare(strict_types=1);

namespace Tests\Feature\Recovery;

use Illuminate\Support\Facades\File;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\Process\Process;
use Symfony\Component\Yaml\Yaml;
use Tests\TestCase;

/**
 * UAT RECOVERY 07g — OWN-2026-024 RB-1 (Owner: RB1_APPROVED, explicit RBAC is roll-forward-only).
 *
 * The runtime guarantees (revoked grants stay revoked after production:rbac twice; an authorization-time check denies a
 * re-added pivot row; regrant needs an Owner approver, a reason and an audit row; the H2b migration down() refuses while
 * revocations/operators are active) are pinned in UatRecovery07cO17hH2bTest and UatRecovery07dO17hH3Test.
 *
 * This file closes the remaining path: the production workflow's AUTOMATIC code-only rollback. Rolling back to a release
 * that predates revocation-aware RBAC would restore the role-name super_admin bypass and an old production:rbac that re-adds
 * revoked grants. The recovery script must refuse that target (maintenance mode, Owner-only emergency gate) and still roll
 * back normally to any revocation-aware release. The script is executed for real (extracted from production.yml) against a
 * temporary release tree, with php / sudo stubbed.
 */
#[Group('uat-recovery-07g')]
class UatRecovery07gRb1RollbackSafetyTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        parent::setUp();
        $this->root = sys_get_temp_dir() . '/rb1-' . bin2hex(random_bytes(4));
        File::makeDirectory($this->root . '/bin', 0o755, true);
        foreach (['php', 'sudo'] as $stub) {
            file_put_contents($this->root . "/bin/{$stub}", "#!/bin/sh\necho \"{$stub} \$*\" >> \"{$this->root}/calls.log\"\n");
            chmod($this->root . "/bin/{$stub}", 0o755);
        }
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->root);
        parent::tearDown();
    }

    public function test_the_marker_the_guard_relies_on_exists_in_this_release(): void
    {
        // Without it, every FUTURE rollback to this release would also be refused (the guard would be vacuous or over-broad).
        $this->assertFileExists(base_path('app/Support/Rbac/PermissionRevocations.php'));
    }

    public function test_automatic_rollback_to_a_pre_rbac_release_is_refused_and_maintenance_is_kept(): void
    {
        $this->release('new-sha', revocationAware: true);
        $this->release('old-sha', revocationAware: false);
        file_put_contents($this->root . '/.previous-release', 'old-sha');

        $p = $this->runRecovery('new-sha');

        $this->assertSame(0, $p->getExitCode(), $p->getErrorOutput());
        $this->assertStringContainsString('RECOVERY_MODE=rbac_rollback_gate_required', $p->getOutput());
        $this->assertFileDoesNotExist($this->root . '/rolled-back', 'rollback.sh of the pre-RBAC release must never run');
        $this->assertStringContainsString('php artisan down', (string) file_get_contents($this->root . '/calls.log'));
    }

    public function test_automatic_rollback_to_a_revocation_aware_release_still_works(): void
    {
        $this->release('new-sha', revocationAware: true);
        $this->release('prev-sha', revocationAware: true);
        file_put_contents($this->root . '/.previous-release', 'prev-sha');
        symlink($this->root . '/releases/prev-sha', $this->root . '/current');

        $p = $this->runRecovery('new-sha');

        $this->assertSame(0, $p->getExitCode(), $p->getOutput() . $p->getErrorOutput());
        $this->assertStringContainsString('RECOVERY_MODE=rolled_back_to_prev-sha', $p->getOutput());
        $this->assertSame('prev-sha', trim((string) file_get_contents($this->root . '/rolled-back')));
    }

    private function release(string $sha, bool $revocationAware): void
    {
        $dir = "{$this->root}/releases/{$sha}";
        File::makeDirectory("{$dir}/scripts/deploy", 0o755, true);
        file_put_contents("{$dir}/scripts/deploy/rollback.sh", "#!/bin/sh\necho \"\$2\" > \"\$1/rolled-back\"\n");
        chmod("{$dir}/scripts/deploy/rollback.sh", 0o755);
        if ($revocationAware) {
            File::makeDirectory("{$dir}/app/Support/Rbac", 0o755, true);
            file_put_contents("{$dir}/app/Support/Rbac/PermissionRevocations.php", "<?php\n");
        }
    }

    private function runRecovery(string $sha): Process
    {
        $workflow = Yaml::parseFile(base_path('.github/workflows/production.yml'));
        $script = null;
        foreach ($workflow['jobs'] as $job) {
            foreach ($job['steps'] ?? [] as $step) {
                if (($step['id'] ?? null) === 'recovery') {
                    $script = (string) $step['with']['script'];
                }
            }
        }
        $this->assertNotNull($script, 'recovery step not found in production.yml');
        $script = str_replace(['${{ needs.verify-sha.outputs.verified_sha }}', 'ROOT="/var/www/zena"'], [$sha, 'ROOT="' . $this->root . '"'], $script);
        $this->assertStringNotContainsString('/var/www/zena', $script, 'the test must never touch a real release root');

        $p = new Process(['bash', '-c', $script], null, ['PATH' => $this->root . '/bin:/usr/bin:/bin', 'ALLOW_BREAKING_MIGRATIONS' => 'false']);
        $p->run();

        return $p;
    }
}
