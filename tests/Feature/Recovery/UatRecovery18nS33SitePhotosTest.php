<?php

declare(strict_types=1);

namespace Tests\Feature\Recovery;

use App\Models\Ncr;
use App\Models\Project;
use App\Models\QcInspection;
use App\Models\QcPlan;
use App\Models\SiteDiary;
use App\Models\SitePhoto;
use App\Models\Tenant;
use App\Models\User;
use App\Services\SitePhotoService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;
use Tests\Traits\RecoveryTenantFixtures;

/**
 * OWN-2026-024 S0.33 (Owner, typed: "Làm phần ảnh"): photos of site diaries, inspections and defects. They follow the table
 * approved on 2026-12-19; everything runs on the canonical grants of production:rbac, with no test-owned role.
 */
#[Group('uat-recovery-18')]
class UatRecovery18nS33SitePhotosTest extends TestCase
{
    use RefreshDatabase;
    use RecoveryTenantFixtures;

    private Tenant $a;

    private User $owner;

    private User $pm;

    private User $engineer;

    private User $member;

    private User $outsider;

    private User $stranger;

    private Project $project;

    private int $day = 1;

    protected function setUp(): void
    {
        parent::setUp();
        Artisan::call('production:rbac');
        Cache::flush();
        Storage::fake((string) config('filesystems.default'));
        $this->a = Tenant::factory()->create();
        $this->owner = $this->persona($this->a, ['super_admin']);
        $this->pm = $this->persona($this->a, ['Project Manager']);
        $this->engineer = $this->persona($this->a, ['site_engineer'], null, ['name' => 'Kỹ sư Zp']);
        $this->member = $this->persona($this->a, ['Project Member']);
        $this->outsider = $this->persona($this->a, ['Project Manager']);
        $this->stranger = $this->persona(Tenant::factory()->create(), ['super_admin']);
        $this->project = $this->makeProject($this->a, 'Nhà phố Zp', ['pm_id' => (string) $this->pm->id, 'code' => 'ZP-1']);
        $this->addParticipant($this->project, $this->engineer);
        $this->addParticipant($this->project, $this->member);
    }

    private function diary(string $status = 'draft'): SiteDiary
    {
        return SiteDiary::query()->create([
            'tenant_id' => (string) $this->a->id, 'project_id' => (string) $this->project->id, 'diary_number' => 'ZP-' . uniqid('', true),
            'diary_date' => sprintf('2026-03-%02d', $this->day++), 'work_performed' => 'Zp đổ bê tông', 'status' => $status, 'created_by' => (string) $this->engineer->id,
        ]);
    }

    private function inspection(string $status = 'in_progress'): QcInspection
    {
        $plan = QcPlan::query()->create([
            'tenant_id' => (string) $this->a->id, 'project_id' => (string) $this->project->id, 'title' => 'Kế hoạch Zp', 'status' => 'active', 'created_by' => (string) $this->owner->id,
        ]);

        return QcInspection::query()->create([
            'tenant_id' => (string) $this->a->id, 'qc_plan_id' => (string) $plan->id, 'title' => 'Kiểm định Zp', 'inspection_date' => '2026-06-01',
            'inspector_id' => (string) $this->engineer->id, 'status' => $status,
        ]);
    }

    private function ncr(string $status = 'open'): Ncr
    {
        return Ncr::query()->create([
            'tenant_id' => (string) $this->a->id, 'project_id' => (string) $this->project->id, 'inspection_id' => (string) $this->inspection()->id,
            'ncr_number' => 'NCR-ZP-' . uniqid('', true), 'title' => 'Lỗi Zp', 'description' => 'Nứt tường Zp', 'status' => $status,
            'severity' => 'medium', 'created_by' => (string) $this->engineer->id, 'assigned_to' => (string) $this->member->id,
        ]);
    }

    private function web(User $user): self
    {
        $this->app['auth']->forgetGuards();

        // CSRF is enforced in tests too: without the token a refusal could be a 419 and prove nothing about the rule.
        return $this->actingAs($user)->withSession(['_token' => 'zp-token'])
            ->withHeaders(['X-Tenant-ID' => (string) $user->tenant_id, 'X-CSRF-TOKEN' => 'zp-token']);
    }

    private function page(SiteDiary|QcInspection|Ncr $record): string
    {
        return match (true) {
            $record instanceof SiteDiary => "/operator/site-diaries/{$record->id}",
            $record instanceof QcInspection => "/operator/inspections/{$record->id}",
            default => "/operator/inspections/{$record->inspection_id}/ncrs/{$record->id}",
        };
    }

    /** Each call gives a picture with other content. */
    private function picture(string $name = 'anh.jpg'): UploadedFile
    {
        static $width = 10;

        return UploadedFile::fake()->image($name, $width++, 10);
    }

    /** A real upload: its type is read from its content, where UploadedFile::fake() believes the name. */
    private function upload(string $name, string $bytes): UploadedFile
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'zp');
        file_put_contents($path, $bytes);

        return new UploadedFile($path, $name, 'image/jpeg', null, true);
    }

    private function add(User $user, SiteDiary|QcInspection|Ncr $record, ?UploadedFile $file = null, ?string $caption = null): TestResponse
    {
        return $this->web($user)->from($this->page($record))->post($this->page($record) . '/photos', ['photos' => [$file ?? $this->picture()], 'photo_caption' => $caption]);
    }

    private function photosOf(SiteDiary|QcInspection|Ncr $record): int
    {
        return DB::table('site_photos')->where('subject_id', $record->id)->count();
    }

    /** @return list<string> */
    private function files(): array
    {
        return Storage::disk((string) config('filesystems.default'))->allFiles('site-photos');
    }

    public function test_who_may_add_a_photo_and_until_when(): void
    {
        $everyone = ['owner' => $this->owner, 'pm' => $this->pm, 'engineer' => $this->engineer, 'member' => $this->member];
        // record, status => who may add
        $table = [
            ['diary', 'draft', ['owner', 'pm', 'engineer', 'member']],
            ['diary', 'submitted', []],
            ['diary', 'approved', []],
            ['inspection', 'scheduled', ['pm', 'engineer']],
            ['inspection', 'in_progress', ['pm', 'engineer']],
            ['inspection', 'completed', []],
            ['ncr', 'open', ['pm', 'engineer', 'member']],
            ['ncr', 'in_progress', ['member']],
            ['ncr', 'resolved', []],
            ['ncr', 'closed', []],
        ];
        foreach ($table as [$kind, $status, $allowed]) {
            /** @var SiteDiary|QcInspection|Ncr $record */
            $record = $this->{$kind}($status);
            foreach ($everyone as $who => $user) {
                $label = "{$who}, {$kind} {$status}";
                $before = $this->photosOf($record);
                $page = $this->web($user)->get($this->page($record))->assertOk();
                $res = $this->add($user, $record)->assertRedirect($this->page($record));
                if (in_array($who, $allowed, true)) {
                    $page->assertSee($this->page($record) . '/photos"', false);
                    $res->assertSessionHasNoErrors();
                    $this->assertSame($before + 1, $this->photosOf($record), $label);
                } else {
                    $page->assertDontSee($this->page($record) . '/photos"', false);
                    $res->assertSessionHasErrors('photos');
                    $this->assertSame($before, $this->photosOf($record), $label);
                }
            }
        }
        $this->assertCount(DB::table('site_photos')->count(), $this->files(), 'a refused photo leaves no file');
    }

    public function test_a_photo_is_seen_only_by_who_may_open_its_record(): void
    {
        foreach ([$this->diary(), $this->inspection(), $this->ncr()] as $record) {
            $file = $this->picture('Ảnh hiện trường.jpg');
            $bytes = (string) file_get_contents((string) $file->getRealPath());
            $this->add($this->engineer, $record, $file, 'Trước khi sửa Zp')->assertSessionHasNoErrors();
            $photo = SitePhoto::query()->where('subject_id', $record->id)->sole();
            $url = $this->page($record) . "/photos/{$photo->id}";
            foreach ([$this->owner, $this->pm, $this->engineer, $this->member] as $user) {
                $this->web($user)->get($this->page($record))->assertOk()->assertSee($url, false)->assertSee('Trước khi sửa Zp')->assertSee('Kỹ sư Zp');
                $res = $this->web($user)->get($url)->assertOk()->assertHeader('Content-Type', 'image/jpeg')->assertHeader('X-Content-Type-Options', 'nosniff');
                $this->assertSame($bytes, $res->streamedContent());
                $this->assertStringContainsString('private', (string) $res->headers->get('Cache-Control'));
            }
            // A person of another project, another company's Owner: as for a record that does not exist, and nothing changes.
            foreach ([$this->outsider, $this->stranger] as $user) {
                $this->web($user)->get($url)->assertNotFound();
                $this->add($user, $record)->assertNotFound();
                $this->web($user)->delete($url)->assertNotFound();
            }
            $this->assertSame(1, $this->photosOf($record));
            $this->web($this->engineer)->get($this->page($record) . '/photos/' . Str::ulid())->assertNotFound();
        }
    }

    public function test_a_photo_opens_only_through_its_own_record(): void
    {
        $records = [$this->diary(), $this->diary(), $this->inspection(), $this->ncr()];
        foreach ($records as $record) {
            $this->add($this->engineer, $record)->assertSessionHasNoErrors();
        }
        foreach ($records as $record) {
            foreach (SitePhoto::query()->get() as $photo) {
                $own = $photo->subject_id === (string) $record->id;
                $url = $this->page($record) . "/photos/{$photo->id}";
                $this->assertSame($own ? 200 : 404, $this->web($this->engineer)->get($url)->getStatusCode());
                if (!$own) {
                    $this->web($this->engineer)->delete($url)->assertNotFound();
                }
            }
        }
        $this->assertSame(4, SitePhoto::query()->count());
    }

    public function test_who_adds_or_removes_a_photo_of_a_diary_may_not_approve_it(): void
    {
        $added = $this->diary();
        $this->add($this->pm, $added)->assertSessionHasNoErrors();
        $this->assertSame([(string) $this->pm->id], $added->fresh()->edited_by);

        $removed = $this->diary();
        $this->add($this->engineer, $removed)->assertSessionHasNoErrors();
        $this->assertNull($removed->fresh()->edited_by, 'the author is a writer already');
        $photo = SitePhoto::query()->where('subject_id', $removed->id)->sole();
        $this->web($this->pm)->delete($this->page($removed) . "/photos/{$photo->id}")->assertSessionHasNoErrors();
        $this->assertSame([(string) $this->pm->id], $removed->fresh()->edited_by);

        foreach ([$added, $removed] as $diary) {
            $diary->fresh()->update(['status' => 'submitted']);
            $this->assertFalse($this->pm->can('approve', $diary->fresh()));
            $this->assertTrue($this->owner->can('approve', $diary->fresh()));
        }
        // Sending a photo the diary already has changes nothing, so it makes nobody a writer.
        $same = $this->diary();
        $file = $this->picture();
        $this->add($this->engineer, $same, $file)->assertSessionHasNoErrors();
        $this->add($this->owner, $same, $file)->assertSessionHasNoErrors()->assertSessionHas('success', 'Ảnh này đã có trong hồ sơ');
        $this->assertNull($same->fresh()->edited_by);
        $this->assertSame(1, $this->photosOf($same));
    }

    public function test_who_removes_a_photo(): void
    {
        $diary = $this->diary();
        $this->add($this->engineer, $diary);
        $photo = SitePhoto::query()->sole();
        $this->web($this->member)->delete($this->page($diary) . "/photos/{$photo->id}")->assertRedirect($this->page($diary))->assertSessionHasNoErrors();
        $this->assertSame([0, []], [$this->photosOf($diary), $this->files()], 'a draft is shared by its writers; the file goes with the row');

        foreach ([$this->inspection(), $this->ncr()] as $record) {
            $this->add($this->engineer, $record)->assertSessionHasNoErrors();
            $url = $this->page($record) . '/photos/' . SitePhoto::query()->where('subject_id', $record->id)->sole()->id;
            $this->web($this->pm)->get($this->page($record))->assertOk()->assertDontSee('aria-label="Xóa ảnh 1"', false);
            $this->web($this->pm)->from($this->page($record))->delete($url)->assertSessionHasErrors('photos');
            $this->assertSame(1, $this->photosOf($record), 'another person\'s photo');
            $this->web($this->engineer)->get($this->page($record))->assertSee('aria-label="Xóa ảnh 1"', false);
            $this->web($this->engineer)->delete($url)->assertSessionHasNoErrors();
            $this->assertSame(0, $this->photosOf($record));
        }

        // Locked with its record.
        foreach ([[$this->diary(), 'submitted'], [$this->inspection(), 'completed'], [$this->ncr(), 'resolved']] as [$record, $status]) {
            $this->add($this->engineer, $record)->assertSessionHasNoErrors();
            $record->update(['status' => $status]);
            $photo = SitePhoto::query()->where('subject_id', $record->id)->sole();
            $this->web($this->engineer)->from($this->page($record))->delete($this->page($record) . "/photos/{$photo->id}")->assertSessionHasErrors('photos');
            $this->assertSame(1, $this->photosOf($record), $status);
            $this->web($this->engineer)->get($this->page($record) . "/photos/{$photo->id}")->assertOk();
        }
        $actions = DB::table('audit_logs')->where('entity_type', 'site_photo')->pluck('action')->countBy()->all();
        $this->assertEquals(['site_photo.add' => 6, 'site_photo.remove' => 3], $actions);
    }

    public function test_the_status_is_read_again_when_the_photo_is_stored(): void
    {
        $service = app(SitePhotoService::class);
        $stale = $service->diary($this->engineer, (string) $this->diary()->id);
        $photo = $service->add($this->engineer, $stale, [$this->picture()], null)[0];
        DB::table('site_diaries')->where('id', $stale->id)->update(['status' => 'submitted']);
        foreach ([fn () => $service->add($this->engineer, $stale, [$this->picture()], null), fn () => $service->remove($this->engineer, $stale, $photo)] as $late) {
            try {
                $late();
                $this->fail('a photo was changed on a submitted diary');
            } catch (ValidationException) {
                $this->assertSame(1, $this->photosOf($stale));
            }
        }
        $this->assertCount(1, $this->files());
    }

    public function test_only_real_pictures_within_the_limits_are_stored(): void
    {
        $diary = $this->diary();
        $bad = [
            'text named .jpg' => [$this->upload('anh.jpg', '<script>alert(1)</script>'), 'Chỉ nhận ảnh JPG, PNG hoặc WEBP.'],
            'svg' => [$this->upload('anh.jpg', '<svg xmlns="http://www.w3.org/2000/svg"></svg>'), 'Chỉ nhận ảnh JPG, PNG hoặc WEBP.'],
            'gif' => [$this->upload('anh.jpg', (string) UploadedFile::fake()->image('anh.gif', 5, 5)->getContent()), 'Chỉ nhận ảnh JPG, PNG hoặc WEBP.'],
            'too heavy' => [UploadedFile::fake()->image('anh.jpg')->size(9217), 'Mỗi ảnh tối đa 9 MB.'],
            'broken' => [$this->upload('anh.png', "\x89PNG\r\n\x1a\n\0\0\0\rIHDR"), 'Ảnh bị hỏng hoặc không đọc được.'],
        ];
        foreach ($bad as $label => [$file, $message]) {
            $res = $this->add($this->engineer, $diary, $file)->assertSessionHasErrors('photos.0');
            $this->assertSame($message, session('errors')->first('photos.0'), $label);
            $res->assertRedirect($this->page($diary));
        }
        $this->web($this->engineer)->from($this->page($diary))->post($this->page($diary) . '/photos', [])->assertSessionHasErrors(['photos' => 'Hãy chọn ít nhất một ảnh.']);
        $eleven = array_map(fn (): UploadedFile => $this->picture(), range(1, 11));
        $this->web($this->engineer)->from($this->page($diary))->post($this->page($diary) . '/photos', ['photos' => $eleven])->assertSessionHasErrors(['photos' => 'Mỗi lần thêm tối đa 10 ảnh.']);
        $this->assertSame([0, []], [$this->photosOf($diary), $this->files()]);

        // The stored name and type come from the content; the name the user gave never reaches the disk.
        $png = (string) UploadedFile::fake()->image('goc.png', 8, 8)->getContent();
        $this->add($this->engineer, $diary, $this->upload('../../x.php', $png))->assertSessionHasErrors('photos.0');
        $this->add($this->engineer, $diary, $this->upload('../../x.html', $png))->assertSessionHasNoErrors();
        $photo = SitePhoto::query()->sole();
        $this->assertSame('image/png', $photo->mime_type);
        $this->assertMatchesRegularExpression('#^site-photos/' . $this->a->id . '/site_diary/' . $diary->id . '/[0-9a-zA-Z]{26}\.png$#', $photo->file_path);
        $this->assertSame([$photo->file_path], $this->files());

        // 30 in one record: a batch that does not fit is refused whole, with no file left behind.
        for ($i = 0; $i < 28; $i++) {
            DB::table('site_photos')->insert(['id' => (string) Str::ulid(), 'file_hash' => hash('sha256', (string) $i)] + (array) DB::table('site_photos')->where('id', $photo->id)->first());
        }
        $this->web($this->engineer)->from($this->page($diary))->post($this->page($diary) . '/photos', ['photos' => [$this->picture(), $this->picture()]])
            ->assertSessionHasErrors(['photos' => 'Mỗi hồ sơ có tối đa 30 ảnh.']);
        $this->assertSame([29, [$photo->file_path]], [$this->photosOf($diary), $this->files()]);
        $this->add($this->engineer, $diary)->assertSessionHasNoErrors();
        $this->assertSame(30, $this->photosOf($diary));
    }

    public function test_photos_are_added_while_writing_a_diary_or_recording_a_defect(): void
    {
        $this->web($this->engineer)->get('/operator/site-diaries/create')->assertOk()->assertSee('name="photos[]"', false)->assertSee('multipart/form-data', false);
        $form = ['project_id' => (string) $this->project->id, 'diary_date' => '2026-05-01', 'work_performed' => 'Zp xây tường'];
        // A bad file stops the form before anything is stored.
        $this->web($this->engineer)->from('/operator/site-diaries/create')
            ->post('/operator/site-diaries', $form + ['photos' => [$this->upload('a.jpg', 'x')]])
            ->assertRedirect('/operator/site-diaries/create')->assertSessionHasErrors('photos.0');
        $this->assertSame(0, SiteDiary::query()->count());

        $res = $this->web($this->engineer)->post('/operator/site-diaries', $form + ['photos' => [$this->picture(), $this->picture()], 'photo_caption' => 'Tường Zp']);
        $diary = SiteDiary::query()->sole();
        $res->assertSessionHasNoErrors()->assertRedirect(route('operator.site-diaries.show', $diary->id))->assertSessionHas('success', 'Đã lưu hồ sơ và ảnh');
        $this->assertSame(['Tường Zp', 'Tường Zp'], SitePhoto::query()->where('subject_id', $diary->id)->pluck('caption')->all());

        $inspection = $this->inspection();
        $res = $this->web($this->engineer)->post("/operator/inspections/{$inspection->id}/ncrs", ['title' => 'Lỗi mới Zp', 'description' => 'Nứt', 'photos' => [$this->picture()]]);
        $ncr = Ncr::query()->sole();
        $res->assertSessionHasNoErrors()->assertRedirect(route('operator.inspections.ncrs.show', ['inspection' => $inspection->id, 'ncr' => $ncr->id]));
        $this->assertSame(1, $this->photosOf($ncr));
        $this->assertSame(3, DB::table('audit_logs')->where('action', 'site_photo.add')->count());

        // The disk fails: the diary is kept and the page says that its photos are missing.
        Storage::shouldReceive('disk')->andReturn($disk = \Mockery::mock(\Illuminate\Contracts\Filesystem\Filesystem::class));
        $disk->shouldReceive('putFileAs')->andReturn(false);
        $disk->shouldReceive('delete')->andReturn(true);
        $res = $this->web($this->engineer)->post('/operator/site-diaries', ['diary_date' => '2026-05-02'] + $form + ['photos' => [$this->picture()]]);
        $diary = SiteDiary::query()->whereDate('diary_date', '2026-05-02')->sole();
        $res->assertRedirect(route('operator.site-diaries.show', $diary->id))->assertSessionHas('error');
        $this->assertSame(0, $this->photosOf($diary));
    }

    public function test_a_refusal_is_shown_once_on_the_page_of_every_record(): void
    {
        $refused = 'Không thêm hoặc xóa được ảnh';
        foreach ([$this->diary('submitted'), $this->inspection('completed'), $this->ncr('resolved')] as $record) {
            $page = (string) $this->web($this->member)->from($this->page($record))->followingRedirects()
                ->post($this->page($record) . '/photos', ['photos' => [$this->picture()]])->assertOk()->getContent();
            $this->assertSame(1, substr_count($page, $refused), $this->page($record));
            // A file that is no picture is stopped before the status is read: the page says so too.
            $page = (string) $this->web($this->member)->from($this->page($record))->followingRedirects()
                ->post($this->page($record) . '/photos', ['photos' => [$this->upload('a.jpg', 'x')]])->assertOk()->getContent();
            $this->assertSame(1, substr_count($page, 'Chỉ nhận ảnh JPG, PNG hoặc WEBP.'), $this->page($record));
        }
        // Adding is closed, the form for a new defect is not: its photo error is not repeated at the photos.
        $completed = $this->inspection('completed');
        $page = (string) $this->web($this->engineer)->from($this->page($completed))->followingRedirects()
            ->post($this->page($completed) . '/ncrs', ['photo_picker' => 'ncr_photos', 'title' => 'Zp', 'description' => 'Zp', 'photos' => array_map(fn (): UploadedFile => $this->picture(), range(1, 11))])->assertOk()->getContent();
        $this->assertSame([1, 0], [substr_count($page, 'Mỗi lần thêm tối đa 10 ảnh.'), substr_count($page, 'data-testid="site-photos"')]);
        $page = (string) $this->web($this->engineer)->from('/operator/site-diaries/create')->followingRedirects()
            ->post('/operator/site-diaries', ['project_id' => (string) $this->project->id, 'diary_date' => '2026-05-03', 'work_performed' => 'Zp', 'photos' => [$this->upload('a.jpg', 'x')]])->assertOk()->getContent();
        $this->assertSame(1, substr_count($page, 'Chỉ nhận ảnh JPG, PNG hoặc WEBP.'));
        // Two pickers on one page: the message and the caption stay with the one that was sent.
        $inspection = $this->inspection();
        foreach (['site_photos' => '/photos', 'ncr_photos' => '/ncrs'] as $picker => $to) {
            $other = $picker === 'site_photos' ? 'ncr_photos' : 'site_photos';
            $page = (string) $this->web($this->engineer)->from($this->page($inspection))->followingRedirects()
                ->post($this->page($inspection) . $to, ['photo_picker' => $picker, 'title' => 'Zp', 'description' => 'Zp', 'photo_caption' => 'Ghi chú Zp', 'photos' => [$this->upload('a.jpg', 'x')]])->assertOk()->getContent();
            $this->assertSame(1, substr_count($page, 'Chỉ nhận ảnh JPG, PNG hoặc WEBP.'), $picker);
            $this->assertMatchesRegularExpression('/id="' . $picker . '_caption"[^>]*value="Ghi chú Zp"/', $page);
            $this->assertMatchesRegularExpression('/id="' . $other . '_caption"[^>]*value=""/', $page);
        }
        $this->web($this->engineer)->from($this->page($inspection))->followingRedirects()
            ->post($this->page($inspection) . '/photos', ['photo_caption' => ['x'], 'photos' => [$this->picture()]])->assertOk()->assertSee('Ghi chú ảnh không hợp lệ.');
    }

    public function test_removing_a_photo_that_is_already_gone_changes_nothing(): void
    {
        $service = app(SitePhotoService::class);
        $diary = $service->diary($this->engineer, (string) $this->diary()->id);
        $photo = $service->add($this->engineer, $diary, [$this->picture()], null)[0];
        $again = clone $photo;
        $service->remove($this->engineer, $diary, $photo);

        try {
            $service->remove($this->pm, $diary, $again);
            $this->fail('a photo was removed twice');
        } catch (\Illuminate\Database\Eloquent\ModelNotFoundException) {
            $this->assertNull($diary->fresh()->edited_by);
        }
    }

    public function test_the_rule_is_read_again_and_a_deleted_record_closes_its_photos(): void
    {
        $service = app(SitePhotoService::class);
        $inspection = $service->inspection($this->engineer, (string) $this->inspection()->id);
        $photo = $service->add($this->engineer, $inspection, [$this->picture()], null)[0];
        DB::table('qc_inspections')->where('id', $inspection->id)->update(['inspector_id' => (string) $this->member->id]);

        try {
            $service->add($this->engineer, $inspection, [$this->picture()], null);
            $this->fail('the former inspector added a photo');
        } catch (ValidationException) {
            $this->assertSame(1, $this->photosOf($inspection));
        }
        $url = $this->page($inspection) . "/photos/{$photo->id}";
        $this->web($this->engineer)->get($url)->assertOk();
        $inspection->delete();
        $this->web($this->engineer)->get($url)->assertNotFound();
    }

    public function test_the_page_asks_the_rule_once_however_many_photos_there_are(): void
    {
        foreach ([$this->diary(), $this->inspection(), $this->ncr()] as $record) {
            $this->add($this->engineer, $record)->assertSessionHasNoErrors();
            $queries = [];
            foreach ([1, 20] as $photos) {
                $row = (array) DB::table('site_photos')->where('subject_id', $record->id)->first();
                for ($i = $this->photosOf($record); $i < $photos; $i++) {
                    DB::table('site_photos')->insert(['id' => (string) Str::ulid(), 'file_hash' => hash('sha256', (string) $i)] + $row);
                }
                $this->web($this->engineer)->get($this->page($record))->assertOk(); // warm caches
                DB::enableQueryLog();
                DB::flushQueryLog();
                $this->web($this->engineer)->get($this->page($record))->assertOk()->assertSee("Ảnh ({$photos})");
                $queries[] = count(DB::getQueryLog());
                DB::disableQueryLog();
            }
            $this->assertSame($queries[0], $queries[1], $record::class);
        }
    }

    public function test_a_form_heavier_than_the_server_takes_is_answered_in_vietnamese(): void
    {
        $limit = ini_parse_quantity((string) ini_get('post_max_size'));
        $this->web($this->engineer)->call('POST', $this->page($this->diary()) . '/photos', [], [], [], ['CONTENT_LENGTH' => $limit + 1])
            ->assertStatus(413)->assertSee('Tệp quá nặng');
    }

    public function test_a_page_without_photos_shows_no_empty_card_to_a_reader(): void
    {
        $this->web($this->pm)->get($this->page($this->diary('approved')))->assertOk()->assertDontSee('data-testid="site-photos"', false);
        $this->web($this->engineer)->get($this->page($this->diary()))->assertOk()->assertSee('data-testid="site-photos"', false);
    }
}
