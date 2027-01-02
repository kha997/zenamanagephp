<?php

declare(strict_types=1);

namespace Tests\Feature\Recovery;

use App\Models\Account;
use App\Models\DesignItem;
use App\Models\Document;
use App\Models\Opportunity;
use App\Models\Project;
use App\Models\Tenant;
use App\Models\User;
use App\Services\DesignItemStatusService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;

/**
 * OWN-2026-024 S0.40 (Owner decisions 2026-12-27, typed: "Chỉ mục đã gửi" and "Vẫn cho thấy") — in the client portal a client
 * sees a design item only once it was sent to them; one never sent answers like a missing one. An item sent back for changes
 * stays visible as being revised, but its documents added or changed since then are hidden until it is sent again.
 */
#[Group('uat-recovery-18')]
class UatRecovery18tS40ClientSeesSentDesignTest extends TestCase
{
    use RefreshDatabase;

    private const MISSING = '01JZZZZZZZZZZZZZZZZZZZZZZZ';

    private Tenant $tenant;

    private User $staff;

    private Account $client;

    private Project $project;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-11-02 03:00:00');
        $this->get('/login'); // starts the session, for its CSRF token
        $this->tenant = Tenant::factory()->create(['slug' => 'zt-khach']);
        $this->staff = User::factory()->create(['tenant_id' => (string) $this->tenant->id]);
        $this->client = Account::query()->create([
            'tenant_id' => (string) $this->tenant->id, 'account_type' => Account::TYPE_INDIVIDUAL, 'display_name' => 'Zt khách',
            'email' => 'zt-khach@example.com', 'status' => Account::STATUS_ACTIVE,
        ]);
        $this->project = Project::factory()->create(['tenant_id' => (string) $this->tenant->id, 'name' => 'Zt dự án', 'status' => 'active']);
        Opportunity::query()->create([
            'tenant_id' => (string) $this->tenant->id, 'account_id' => (string) $this->client->id, 'opportunity_name' => 'Zt', 'service_category' => 'architecture',
            'pipeline_stage' => Opportunity::STAGE_WON, 'converted_project_id' => (string) $this->project->id,
            'sales_owner_id' => (string) $this->staff->id, 'created_by' => (string) $this->staff->id,
        ]);
        $this->actingAs($this->client, 'client');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function item(string $name): DesignItem
    {
        $item = DesignItem::factory()->create([
            'tenant_id' => (string) $this->tenant->id, 'project_id' => (string) $this->project->id, 'name' => $name, 'review_status' => DesignItem::STATUS_DRAFT, 'revision_count' => 0,
            'due_to_client_at' => '2026-11-20', 'assigned_to' => null, 'created_by' => (string) $this->staff->id,
        ]);
        $this->document("$name tệp đầu", $item);

        return $item;
    }

    /** @param array<string, mixed> $attributes */
    private function document(string $title, ?DesignItem $item, array $attributes = []): Document
    {
        return Document::factory()->create($attributes + [
            'tenant_id' => (string) $this->tenant->id, 'project_id' => (string) $this->project->id, 'name' => $title, 'title' => $title, 'status' => 'approved',
            'uploaded_by' => (string) $this->staff->id, 'linked_entity_type' => $item === null ? null : Document::ENTITY_TYPE_DESIGN_ITEM,
            'linked_entity_id' => $item === null ? null : (string) $item->id, 'parent_document_id' => null,
        ]);
    }

    /** Moves the item through the real transitions, one minute apart. */
    private function move(DesignItem $item, string ...$steps): DesignItem
    {
        foreach ($steps as $to) {
            $this->travel(1)->minutes();
            $item = app(DesignItemStatusService::class)->transition($item, $to, ['client_feedback_notes' => 'Zt góp ý', 'approval_evidence' => 'phone']);
        }

        return $item;
    }

    private function dashboard(): string
    {
        return html_entity_decode((string) $this->get('/portal/zt-khach/dashboard')->assertOk()->getContent());
    }

    private function open(string $id): \Illuminate\Testing\TestResponse
    {
        return $this->get("/portal/zt-khach/design-items/$id");
    }

    private function assertHidden(DesignItem $item): void
    {
        $page = $this->dashboard();
        $this->assertStringNotContainsString((string) $item->name, $page);
        $this->assertStringNotContainsString((string) $item->id, $page);
        foreach (['', '/approve', '/request-revision'] as $action) {
            $answers = [];
            foreach ([(string) $item->id, self::MISSING] as $id) {
                $answer = $action === '' ? $this->open($id) : $this->post("/portal/zt-khach/design-items/$id$action", ['client_feedback_notes' => 'x']);
                $answers[] = $answer->getStatusCode() . str_replace($id, '', (string) $answer->getContent());
            }
            $this->assertStringStartsWith('404', $answers[0]);
            $this->assertSame($answers[1], $answers[0], "$action: an item never sent must answer like a missing one");
        }
    }

    public function test_an_item_never_sent_is_hidden_and_appears_once_sent(): void
    {
        $item = $this->item('Zt mặt tiền');
        $this->assertHidden($item);
        $this->assertStringContainsString('Chưa có hạng mục thiết kế.', $this->dashboard());
        $this->assertHidden($item = $this->move($item, 'internal_review'));
        $this->assertHidden($item = $this->move($item, 'draft'));

        $item = $this->move($item, 'internal_review', 'sent_to_client');
        $page = $this->dashboard();
        $this->assertStringContainsString('Zt mặt tiền', $page);
        $this->assertStringContainsString('Zt mặt tiền tệp đầu', $page);
        $this->assertStringContainsString('Chờ bạn phản hồi', $page);
        $this->open((string) $item->id)->assertOk()->assertSee('Duyệt phương án');

        foreach (['approved', 'final'] as $to) {
            $item = $this->move($item, $to);
            $this->assertStringContainsString('Zt mặt tiền tệp đầu', $this->dashboard());
            $this->open((string) $item->id)->assertOk();
        }
    }

    public function test_an_item_sent_back_stays_visible_without_the_work_done_since(): void
    {
        $item = $this->move($this->item('Zt mái'), 'internal_review', 'sent_to_client');
        $kept = $this->document('Zt mái xem trước', $item);
        $draftBefore = $this->document('Zt mái bản nháp cũ', $item, ['status' => 'draft']);
        $unlinkedBefore = $this->document('Zt mái chưa gắn', null, ['status' => 'draft']);
        $this->document('Zt hồ sơ chung', null);

        // The client asks for changes and lands on a page that still exists.
        $this->travel(1)->minutes();
        $url = '/portal/zt-khach/design-items/' . $item->id;
        $this->from($url)->post("$url/request-revision", ['client_feedback_notes' => 'Zt đổi màu'])->assertRedirect($url);
        $this->get($url)->assertOk()->assertSee('Đang chỉnh sửa')->assertSee('Zt đổi màu');

        $this->travel(1)->minutes();
        $this->document('Zt mái mới thêm', $item);
        $draftBefore->update(['status' => 'approved']);
        $unlinkedBefore->update(['status' => 'approved', 'linked_entity_type' => Document::ENTITY_TYPE_DESIGN_ITEM, 'linked_entity_id' => (string) $item->id]);
        $this->document('Zt mái phiên bản con', null, ['parent_document_id' => (string) $kept->id]);
        $new = ['Zt mái mới thêm', 'Zt mái bản nháp cũ', 'Zt mái chưa gắn', 'Zt mái phiên bản con'];

        foreach ([null, 'internal_review', 'draft', 'internal_review'] as $to) {
            $item = $to === null ? $item->fresh() : $this->move($item, $to);
            $page = $this->dashboard();
            foreach (['Zt mái tệp đầu', 'Zt mái xem trước', 'Zt hồ sơ chung', 'Đang chỉnh sửa'] as $seen) {
                $this->assertStringContainsString($seen, $page, (string) $to);
            }
            foreach ([...$new, 'internal_review', 'revision_requested', 'Nháp', 'thẩm định', 'Chờ bạn phản hồi'] as $unseen) {
                $this->assertStringNotContainsString($unseen, $page, (string) $to);
            }
            $this->open((string) $item->id)->assertOk()->assertSee('Đang chỉnh sửa')->assertDontSee('Nháp')->assertDontSee('thẩm định')->assertDontSee('Duyệt phương án')
                ->assertSee('Đang xử lý')->assertDontSee('Đã xử lý');
            $this->from($url)->post("$url/approve")->assertRedirect($url)->assertSessionHasErrors('action');
        }

        $item = $this->move($item, 'sent_to_client');
        $this->open((string) $item->id)->assertSee('Đã xử lý')->assertDontSee('Đang xử lý');
        $page = $this->dashboard();
        foreach ($new as $title) {
            $this->assertStringContainsString($title, $page);
        }

        // A second round starts from its own request: what was sent in between stays.
        $item = $this->move($item, 'revision_requested');
        $this->travel(1)->minutes();
        $this->document('Zt mái vòng hai', $item);
        $item = $this->move($item, 'internal_review');
        $page = $this->dashboard();
        $this->assertStringContainsString('Zt mái mới thêm', $page);
        $this->assertStringNotContainsString('Zt mái vòng hai', $page);
        $this->open((string) $item->id)->assertSee('Đã xử lý')->assertSee('Đang xử lý');
    }

    public function test_the_documents_of_an_item_never_sent_are_hidden(): void
    {
        $item = $this->item('Zt sân vườn');
        $first = Document::query()->where('linked_entity_id', (string) $item->id)->firstOrFail();
        $this->document('Zt phiên bản sau', null, ['parent_document_id' => (string) $first->id]);
        $this->document('Zt mồ côi', null, ['linked_entity_type' => Document::ENTITY_TYPE_DESIGN_ITEM, 'linked_entity_id' => self::MISSING]);
        $this->document('Zt hồ sơ chung', null);
        $this->document('Zt hồ sơ việc', null, ['linked_entity_type' => Document::ENTITY_TYPE_TASK, 'linked_entity_id' => self::MISSING]);

        $page = $this->dashboard();
        foreach (['Zt sân vườn', 'Zt phiên bản sau', 'Zt mồ côi'] as $hidden) {
            $this->assertStringNotContainsString($hidden, $page);
        }
        $this->assertStringContainsString('Zt hồ sơ chung', $page);
        $this->assertStringContainsString('Zt hồ sơ việc', $page);
    }
}
