<?php

declare(strict_types=1);

namespace Tests\Feature\Recovery;

use App\Http\Middleware\VerifyCsrfToken;
use App\Models\KnowledgeArticle;
use App\Models\Project;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Src\Notification\Requests\UpdateNotificationRuleRequest;
use Tests\TestCase;
use Tests\Traits\RecoveryTenantFixtures;

/**
 * UAT RECOVERY 18zg — OWN-2026-024 S0.54: a knowledge article and a notification rule take only a project of the user's company.
 *
 * Contract: the id of another company's project, and of a hidden (deleted) project, is refused exactly like one that does not exist.
 */
#[Group('uat-recovery-18')]
class UatRecovery18zgS54ProjectOfAnotherCompanyTest extends TestCase
{
    use RefreshDatabase;
    use RecoveryTenantFixtures;

    private Tenant $a;

    private Tenant $b;

    private User $owner;

    private User $ownerB;

    /** @var array<string, string> */
    private array $projects;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(VerifyCsrfToken::class);
        Artisan::call('production:rbac');
        $this->a = Tenant::factory()->create();
        $this->b = Tenant::factory()->create();
        $this->owner = $this->persona($this->a, ['super_admin']);
        $this->ownerB = $this->persona($this->b, ['super_admin']);
        $hidden = $this->makeProject($this->a, 'A-HIDDEN');
        $this->projects = [
            'own' => (string) $this->makeProject($this->a, 'A-OWN')->id,
            'foreign' => (string) $this->makeProject($this->b, 'B-SECRET')->id,
            'hidden' => (string) $hidden->id,
            'missing' => (string) Str::ulid(),
        ];
        $hidden->delete();
    }

    /** @return array<string, array{0: string}> */
    public static function refusedProjects(): array
    {
        return ['another company' => ['foreign'], 'hidden' => ['hidden'], 'missing' => ['missing']];
    }

    #[DataProvider('refusedProjects')]
    public function test_a_new_article_is_refused(string $which): void
    {
        $res = $this->callAs($this->owner, 'POST', route('operator.knowledge.store', [], false), $this->article($this->projects[$which]));

        $this->assertRefusedLikeMissing($res, 'POST', route('operator.knowledge.store', [], false), $this->article($this->projects['missing']));
        $this->assertSame(0, DB::table('knowledge_articles')->count());
    }

    #[DataProvider('refusedProjects')]
    public function test_an_article_is_not_moved(string $which): void
    {
        $article = $this->storedArticle($this->projects['own']);
        $address = route('operator.knowledge.update', $article->id, false);
        $before = $this->snapshotTables('knowledge_articles');

        $res = $this->callAs($this->owner, 'POST', $address, $this->article($this->projects[$which]));

        $this->assertRefusedLikeMissing($res, 'POST', $address, $this->article($this->projects['missing']));
        $this->assertSame($before, $this->snapshotTables('knowledge_articles'));
    }

    public function test_an_article_keeps_working_with_an_own_project_and_without_one(): void
    {
        $this->callAs($this->owner, 'POST', route('operator.knowledge.store', [], false), $this->article($this->projects['own']))->assertRedirect();
        $this->callAs($this->owner, 'POST', route('operator.knowledge.store', [], false), $this->article(null))->assertRedirect();
        $this->assertEqualsCanonicalizing([$this->projects['own'], null], DB::table('knowledge_articles')->pluck('project_id')->all());
    }

    public function test_an_article_of_a_project_hidden_later_can_still_be_edited(): void
    {
        $article = $this->storedArticle($this->projects['own']);
        Project::query()->findOrFail($this->projects['own'])->delete();

        $this->callAs($this->owner, 'POST', route('operator.knowledge.update', $article->id, false), ['title' => 'Sửa sau'] + $this->article($this->projects['own']))->assertRedirect();

        $this->assertSame(['Sửa sau', $this->projects['own']], [$article->refresh()->title, $article->project_id]);
    }

    /** What an article saved before this change can show: never the other company's project. */
    public function test_an_older_article_with_a_foreign_project_shows_nothing_of_it_and_does_not_keep_it(): void
    {
        $article = $this->storedArticle($this->projects['foreign']);

        $page = $this->callAs($this->owner, 'GET', route('operator.knowledge.show', $article->id, false))->assertOk();
        $this->assertStringNotContainsString('B-SECRET', (string) $page->getContent());
        $address = route('operator.knowledge.update', $article->id, false);
        $this->callAs($this->owner, 'POST', $address, $this->article($this->projects['foreign']))->assertStatus(422);
        $this->callAs($this->owner, 'POST', $address, $this->article(null))->assertRedirect();
        $this->assertNull($article->refresh()->project_id);
    }

    /** The form hides the project of an SOP; it must appear when it holds a value, or a refused project could not be cleared. */
    public function test_the_form_shows_a_project_that_has_to_be_cleared(): void
    {
        $article = $this->storedArticle($this->projects['foreign']);
        $article->update(['type' => KnowledgeArticle::TYPE_SOP]);

        $page = (string) $this->callAs($this->owner, 'GET', route('operator.knowledge.edit', $article->id, false))->assertOk()->getContent();

        $this->assertStringContainsString("(type === 'lesson_learned' || document.getElementById('project_id').value !== '') ? '' : 'none'", $page);
    }

    #[DataProvider('refusedProjects')]
    public function test_a_new_rule_is_refused(string $which): void
    {
        $address = route('notification-rules.store', [], false);

        $res = $this->callAs($this->owner, 'POST', $address, $this->rule($this->projects[$which]));

        $this->assertRefusedLikeMissing($res, 'POST', $address, $this->rule($this->projects['missing']));
        $this->assertSame(0, DB::table('notification_rules')->count());
    }

    public function test_a_rule_keeps_working_with_an_own_project_and_without_one(): void
    {
        $address = route('notification-rules.store', [], false);
        $this->callAs($this->owner, 'POST', $address, $this->rule($this->projects['own']))->assertSuccessful();
        $this->callAs($this->owner, 'POST', $address, $this->rule(null))->assertSuccessful();
        $this->assertEqualsCanonicalizing([$this->projects['own'], null], DB::table('notification_rules')->pluck('project_id')->all());
    }

    public function test_a_rule_does_not_tell_whether_a_person_of_another_company_exists(): void
    {
        $address = route('notification-rules.store', [], false);
        $foreign = $this->callAs($this->owner, 'POST', $address, ['user_id' => (string) $this->ownerB->id] + $this->rule(null));
        $missing = $this->callAs($this->owner, 'POST', $address, ['user_id' => (string) Str::ulid()] + $this->rule(null));

        $this->assertSame(422, $foreign->getStatusCode(), (string) $foreign->getContent());
        $this->assertSame($this->responseShape($missing), $this->responseShape($foreign));
        $this->assertSame(0, DB::table('notification_rules')->count());
    }

    /** The update address only matches digits, so no stored rule reaches it; its check is tried directly. */
    public function test_the_update_of_a_rule_applies_the_same_check(): void
    {
        $request = UpdateNotificationRuleRequest::create('/', 'PUT');
        $request->setUserResolver(fn () => $this->owner);
        $rules = ['project_id' => array_values(array_filter($request->rules()['project_id'], static fn (mixed $rule): bool => $rule !== 'integer'))];

        $passes = array_map(static fn (string $id): bool => Validator::make(['project_id' => $id], $rules)->passes(), $this->projects);

        $this->assertSame(['own' => true, 'foreign' => false, 'hidden' => false, 'missing' => false], $passes);
    }

    /** @param array<string, mixed> $missingBody */
    private function assertRefusedLikeMissing(TestResponse $res, string $method, string $uri, array $missingBody): void
    {
        $this->assertSame(422, $res->getStatusCode(), (string) $res->getContent());
        $this->assertStringContainsString('project_id', (string) $res->getContent());
        $this->assertStringNotContainsString('B-SECRET', (string) $res->getContent());
        $this->assertSame($this->responseShape($this->callAs($this->owner, $method, $uri, $missingBody)), $this->responseShape($res));
    }

    /** @return array<string, mixed> */
    private function article(?string $projectId): array
    {
        return ['type' => KnowledgeArticle::TYPE_LESSON_LEARNED, 'title' => 'Bài học', 'body' => 'Nội dung', 'project_id' => $projectId];
    }

    private function storedArticle(string $projectId): KnowledgeArticle
    {
        return KnowledgeArticle::query()->create($this->article($projectId) + [
            'tenant_id' => (string) $this->a->id, 'status' => KnowledgeArticle::STATUS_DRAFT, 'created_by' => (string) $this->owner->id, 'updated_by' => (string) $this->owner->id,
        ]);
    }

    /** @return array<string, mixed> */
    private function rule(?string $projectId): array
    {
        return ['project_id' => $projectId, 'event_key' => 'Project.Task.Completed', 'min_priority' => 'normal', 'channels' => ['inapp']];
    }
}
