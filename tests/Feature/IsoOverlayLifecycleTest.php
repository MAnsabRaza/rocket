<?php

namespace Tests\Feature;

use App\Models\IsoOverlay;
use App\Models\IsoOverlayVersion;
use App\Models\IsoContentWorkflow;
use App\Services\IsoOverlay\OverlayException;
use App\Services\IsoOverlay\OverlayService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

/**
 * M10: activation and rollback must refuse a published version whose stored
 * content no longer matches the content hash recorded at publication.
 */
class IsoOverlayLifecycleTest extends TestCase
{
    use DatabaseTransactions;

    private OverlayService $svc;

    protected function setUp(): void
    {
        parent::setUp();
        $this->svc = app(OverlayService::class);
    }

    /**
     * @return array{0: IsoOverlay, 1: IsoOverlayVersion}
     */
    private function publishedOverlay(string $code): array
    {
        $overlay = $this->svc->createOverlay([
            'code' => $code . '_' . Str::lower(Str::random(8)),
            'name' => ['en' => 'Lifecycle Test'],
            'framework_label' => 'ISO 9001',
        ]);

        $draft = $overlay->draftVersion();
        $this->svc->addItem($draft, [
            'type' => 'module',
            'key' => 'module_a',
            'label' => ['en' => 'Module A'],
        ]);
        $this->svc->publish($draft);

        return [$overlay->fresh(), $draft->fresh()];
    }

    private function tamper(IsoOverlayVersion $version): void
    {
        DB::table('iso_overlay_items')
            ->where('version_id', $version->id)
            ->update(['label' => json_encode(['en' => 'Tampered after publication'])]);
    }

    private function sortRecursively(array $value): array
    {
        if (!array_is_list($value)) ksort($value);
        foreach ($value as $key => $child) {
            if (is_array($child)) $value[$key] = $this->sortRecursively($child);
        }
        return $value;
    }

    public function test_legacy_hash_schemes_keep_their_original_snapshot_shape_and_reject_tampering(): void
    {
        foreach ([1, 2, 3] as $scheme) {
            $overlay = $this->svc->createOverlay([
                'code' => 'legacy_hash_' . $scheme . '_' . Str::lower(Str::random(7)),
                'name' => ['en' => 'Legacy Hash'],
                'framework_label' => 'ISO 9001',
            ]);
            $version = $overlay->draftVersion();
            $this->svc->addItem($version, [
                'type' => 'module',
                'key' => 'module_' . $scheme,
                'label' => ['en' => 'Module'],
            ]);
            $this->svc->publish($version);
            $version = $version->fresh();

            $item = [
                'type' => 'module',
                'key' => 'module_' . $scheme,
                'parent_key' => null,
                'ref_source' => null,
                'ref_table' => null,
                'ref_id' => null,
                'label' => ['en' => 'Module'],
                'sort_order' => 0,
                'data' => null,
            ];
            if ($scheme === 3) $item['ref_content_hash'] = null;
            $item = $this->sortRecursively($item);
            $expected = [
                'overlay_code' => $overlay->code,
                'version_no' => 1,
                'edition' => null,
                'items' => [$item],
            ];
            if ($scheme >= 2) $expected = ['details' => IsoOverlayVersion::canonicalMeta($version->meta)] + $expected;
            $legacyHash = hash('sha256', json_encode($expected, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

            DB::table('iso_overlay_versions')->where('id', $version->id)->update([
                'hash_scheme' => $scheme,
                'content_hash' => $legacyHash,
            ]);
            $version->refresh();
            $this->assertTrue($this->svc->verifyIntegrity($version), "Legacy hash scheme {$scheme} should verify with its original canonical form.");

            DB::table('iso_overlay_items')->where('version_id', $version->id)
                ->update(['label' => json_encode(['en' => 'Unauthorized change'])]);
            $this->assertFalse($this->svc->verifyIntegrity($version->fresh()), "Legacy hash scheme {$scheme} must reject tampered content.");
        }
    }

    public function test_scheme_three_uses_the_library_state_at_publication_after_a_later_library_update(): void
    {
        $library = IsoContentWorkflow::create([
            'technical_key' => 'legacy_workflow_' . Str::lower(Str::random(7)),
            'category' => 'test',
            'name' => ['en' => 'Published workflow'],
            'description' => null,
            'states' => ['draft', 'approved'],
            'transitions' => [],
            'roles' => null,
            'settings' => null,
            'version' => 1,
            'is_active' => true,
            'version_history' => null,
        ]);
        $overlay = $this->svc->createOverlay([
            'code' => 'scheme_three_library_' . Str::lower(Str::random(7)),
            'name' => ['en' => 'Scheme Three Library'],
            'framework_label' => 'ISO 9001',
        ]);
        $version = $overlay->draftVersion();
        $this->svc->addItem($version, [
            'type' => 'workflow',
            'key' => $library->technical_key,
            'ref_id' => (string)$library->id,
            'label' => ['en' => 'Published workflow'],
        ]);
        $version = $version->fresh();
        $publishedAt = now();
        $legacyHash = $this->svc->contentHash($version, 3);
        DB::table('iso_overlay_versions')->where('id', $version->id)->update([
            'status' => IsoOverlayVersion::PUBLISHED,
            'published_at' => $publishedAt,
            'hash_scheme' => 3,
            'content_hash' => $legacyHash,
        ]);
        $version->refresh();
        $this->assertTrue($this->svc->verifyIntegrity($version));

        $before = $library->toArray();
        unset($before['version_history'], $before['created_at'], $before['updated_at'], $before['deleted_at']);
        $history = [[
            'saved_at' => now()->addSecond()->toIso8601String(),
            'data' => $before,
        ]];
        DB::table($library->getTable())->where('id', $library->id)->update([
            'name' => json_encode(['en' => 'Updated workflow']),
            'version' => 2,
            'version_history' => json_encode($history),
        ]);

        $this->assertTrue($this->svc->verifyIntegrity($version->fresh()), 'A later legitimate library update must not invalidate scheme 3 history.');

        DB::table('iso_overlay_items')->where('version_id', $version->id)
            ->update(['label' => json_encode(['en' => 'Tampered published item'])]);
        $this->assertFalse($this->svc->verifyIntegrity($version->fresh()), 'A changed published item must still fail scheme 3 verification.');
    }

    public function test_scheme_four_snapshot_survives_library_edit_deactivation_and_soft_deletion(): void
    {
        $library = IsoContentWorkflow::create([
            'technical_key' => 'immutable_workflow_' . Str::lower(Str::random(7)),
            'category' => 'test',
            'name' => ['en' => 'Original publication content'],
            'description' => ['en' => 'Original description'],
            'states' => ['draft', 'approved'],
            'transitions' => [],
            'roles' => null,
            'settings' => null,
            'version' => 1,
            'is_active' => true,
            'version_history' => null,
        ]);
        $overlay = $this->svc->createOverlay([
            'code' => 'scheme_four_library_' . Str::lower(Str::random(7)),
            'name' => ['en' => 'Scheme Four Library'],
            'framework_label' => 'ISO 9001',
        ]);
        $draft = $overlay->draftVersion();
        $this->svc->addItem($draft, [
            'type' => 'workflow',
            'key' => $library->technical_key,
            'ref_id' => (string)$library->id,
            'label' => ['en' => 'Published workflow'],
        ]);

        $published = $this->svc->publish($draft)->fresh();
        $item = $published->items()->firstOrFail();
        $pinnedContent = $item->library_snapshot;
        $this->assertSame(IsoOverlayVersion::HASH_SCHEME, $published->hashScheme());
        $this->assertIsArray($pinnedContent);
        $this->assertSame(['en' => 'Original publication content'], $pinnedContent['name']);

        // Simulate later library maintenance, first changing content and then
        // making the current row unavailable to new publications.
        DB::table('iso_content_workflows')->where('id', $library->id)->update([
            'name' => json_encode(['en' => 'Changed after publication']),
            'description' => json_encode(['en' => 'Changed description']),
            'version' => 2,
            'is_active' => false,
        ]);
        DB::table('iso_content_workflows')->where('id', $library->id)->update(['deleted_at' => now()]);

        $item->refresh();
        $this->assertSame($pinnedContent, $item->library_snapshot);
        $historical = $this->svc->historicalLibrarySnapshots($published->fresh());
        $this->assertSame('publication_snapshot', $historical[0]['source']);
        $this->assertSame($pinnedContent, $historical[0]['content']);
        $this->assertTrue($this->svc->verifyIntegrity($published->fresh()), 'A live library edit, deactivation, or soft delete must not change the published snapshot or hash.');
    }

    public function test_activation_fails_if_integrity_check_fails(): void
    {
        [$overlay, $version] = $this->publishedOverlay('activation_integrity');

        $this->tamper($version);
        $version = $version->fresh();

        $this->assertFalse($this->svc->verifyIntegrity($version));

        try {
            $this->svc->activate($overlay, $version);
            $this->fail('Activation should have been refused for a version that fails its integrity check.');
        } catch (OverlayException $e) {
            $this->assertStringContainsString('Integrity check failed', $e->getMessage());
        }

        $this->assertNull($overlay->fresh()->current_version_id);
        $this->assertFalse($overlay->fresh()->is_active);
    }

    /**
     * Simulate requests that loaded a draft before another request published it.
     * Each write path must re-read status while holding the aggregate locks.
     */
    public function test_stale_draft_requests_cannot_mutate_after_publish(): void
    {
        $overlay = $this->svc->createOverlay([
            'code' => 'stale_draft_race_' . Str::lower(Str::random(8)),
            'name' => ['en' => 'Stale Draft Race'],
            'framework_label' => 'ISO 9001',
        ]);
        $staleOverlay = $overlay;
        $staleDraft = $overlay->draftVersion();
        $this->svc->addItem($staleDraft, [
            'type' => 'module',
            'key' => 'locked_module',
            'label' => ['en' => 'Locked Module'],
        ]);
        $staleItem = $staleDraft->items()->firstOrFail();

        $this->svc->publish($staleDraft);

        $writes = [
            fn () => $this->svc->updateDraft($staleDraft, ['change_note' => 'late edit']),
            fn () => $this->svc->updateOverlay($staleOverlay, ['name' => ['en' => 'Late edit']]),
            fn () => $this->svc->addItem($staleDraft, ['type' => 'module', 'key' => 'late_module', 'label' => ['en' => 'Late']]),
            fn () => $this->svc->updateItem($staleItem, ['label' => ['en' => 'Late edit']]),
            fn () => $this->svc->removeItem($staleItem),
            fn () => $this->svc->deleteDraft($staleDraft),
        ];

        foreach ($writes as $write) {
            try {
                $write();
                $this->fail('A stale draft request must not mutate a published version.');
            } catch (OverlayException $e) {
                $this->assertNotSame('', $e->getMessage());
            }
        }

        $published = $staleDraft->fresh();
        $this->assertSame(IsoOverlayVersion::PUBLISHED, $published->status);
        $this->assertSame(['locked_module'], $published->items()->pluck('key')->all());
        $this->assertTrue($this->svc->verifyIntegrity($published));
    }

    public function test_rollback_fails_if_integrity_check_fails(): void
    {
        [$overlay, $v1] = $this->publishedOverlay('rollback_integrity');
        $this->svc->activate($overlay, $v1);

        $v2 = $this->svc->newVersion($overlay->fresh(), $v1);
        $this->svc->publish($v2);
        $this->svc->activate($overlay->fresh(), $v2->fresh());

        $this->tamper($v1);
        $v1 = $v1->fresh();

        $this->assertFalse($this->svc->verifyIntegrity($v1));
        $this->assertSame($v2->id, $overlay->fresh()->current_version_id);

        try {
            $this->svc->rollback($overlay->fresh(), $v1);
            $this->fail('Rollback should have been refused for a version that fails its integrity check.');
        } catch (OverlayException $e) {
            $this->assertStringContainsString('Integrity check failed', $e->getMessage());
        }

        $this->assertSame($v2->id, $overlay->fresh()->current_version_id);
    }

    public function test_exceptional_m8_archive_preserves_unverifiable_versions_hashes_and_items(): void
    {
        $overlay = $this->svc->createOverlay([
            'code' => 'm8-staging-test',
            'name' => ['en' => 'M8 historical test overlay'],
            'framework_label' => 'ISO 9001',
        ]);
        $draft = $overlay->draftVersion();
        $this->svc->addItem($draft, ['type' => 'module', 'key' => 'historical_item', 'label' => ['en' => 'Original item']]);
        $v1 = $this->svc->publish($draft)->fresh();
        $this->svc->activate($overlay->fresh(), $v1);

        $draft2 = $this->svc->newVersion($overlay->fresh(), $v1);
        $v2 = $this->svc->publish($draft2)->fresh();
        $this->svc->activate($overlay->fresh(), $v2);

        // Simulate the known historical integrity failure without changing or
        // repairing its stored hashes.
        foreach ([$v1, $v2] as $version) {
            DB::table('iso_overlay_items')->where('version_id', $version->id)
                ->update(['label' => json_encode(['en' => 'Existing mismatched content'])]);
            $this->assertFalse($this->svc->verifyIntegrity($version->fresh()));
        }
        $hashes = DB::table('iso_overlay_versions')->whereIn('id', [$v1->id, $v2->id])->pluck('content_hash', 'id')->all();
        $schemes = DB::table('iso_overlay_versions')->whereIn('id', [$v1->id, $v2->id])->pluck('hash_scheme', 'id')->all();
        $items = DB::table('iso_overlay_items')->whereIn('version_id', [$v1->id, $v2->id])
            ->orderBy('id')->get(['id', 'version_id', 'type', 'key', 'label', 'data'])->toArray();

        $result = $this->svc->exceptionallyArchiveM8TestOverlay(
            'm8-staging-test', 'Client-authorized quarantine of unrecoverable test history', 'test-operator'
        );

        $this->assertFalse($overlay->fresh()->is_active);
        $this->assertSame($v2->id, $overlay->fresh()->current_version_id, 'Keep the historical current pointer as evidence.');
        $this->assertSame([IsoOverlayVersion::ARCHIVED, IsoOverlayVersion::ARCHIVED],
            IsoOverlayVersion::where('overlay_id', $overlay->id)->orderBy('version_no')->pluck('status')->all());
        $this->assertSame($hashes, DB::table('iso_overlay_versions')->whereIn('id', [$v1->id, $v2->id])->pluck('content_hash', 'id')->all());
        $this->assertSame($schemes, DB::table('iso_overlay_versions')->whereIn('id', [$v1->id, $v2->id])->pluck('hash_scheme', 'id')->all());
        $this->assertEquals($items, DB::table('iso_overlay_items')->whereIn('version_id', [$v1->id, $v2->id])
            ->orderBy('id')->get(['id', 'version_id', 'type', 'key', 'label', 'data'])->toArray());
        $this->assertSame([false, false], array_column($result['archived_versions'], 'integrity'));
        $this->assertSame(array_values($hashes), array_column($result['archived_versions'], 'content_hash'));
        $this->assertFalse($this->svc->verifyIntegrity($v1->fresh()), 'Archiving must not disguise or repair the failed integrity result.');

        $audit = DB::table('iso_overlay_audit_log')->where('overlay_id', $overlay->id)
            ->whereIn('action', ['exception_deactivated', 'exception_archived'])
            ->get();
        $this->assertSame(3, $audit->count());
        $archiveEvents = $audit->where('action', 'exception_archived');
        $this->assertSame(2, $archiveEvents->count());
        foreach ($archiveEvents as $event) {
            $this->assertSame($event->before_hash, $event->after_hash);
            $payload = json_decode($event->payload, true);
            $this->assertSame('test-operator', $payload['actor']);
            $this->assertSame('Client-authorized quarantine of unrecoverable test history', $payload['reason']);
            $this->assertFalse($payload['integrity_at_archive']);
            $this->assertTrue($payload['stored_hash_preserved']);
            $this->assertTrue($payload['items_preserved']);
        }
    }

    public function test_exceptional_m8_archive_refuses_any_assignment_dependency_without_changes(): void
    {
        $overlay = $this->svc->createOverlay([
            'code' => 'm8-staging-test',
            'name' => ['en' => 'M8 dependency test'],
            'framework_label' => 'ISO 9001',
        ]);
        $draft = $overlay->draftVersion();
        $this->svc->addItem($draft, ['type' => 'module', 'key' => 'dep_item', 'label' => ['en' => 'Item']]);
        $version = $this->svc->publish($draft)->fresh();
        $this->svc->activate($overlay->fresh(), $version);
        DB::table('iso_overlay_items')->where('version_id', $version->id)
            ->update(['label' => json_encode(['en' => 'Integrity mismatch'])]);
        DB::table('iso_overlay_assignments')->insert([
            'overlay_id' => $overlay->id,
            'target_type' => 'department',
            'target_ref' => 'test-department-reference',
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        try {
            $this->svc->exceptionallyArchiveM8TestOverlay('m8-staging-test', 'Test dependency guard', 'test-operator');
            $this->fail('Exceptional archive must be refused while any assignment exists.');
        } catch (OverlayException $e) {
            $this->assertStringContainsString('operational dependencies exist', $e->getMessage());
            $this->assertContains('department:test-department-reference (active)', $e->getErrors());
        }

        $this->assertTrue($overlay->fresh()->is_active);
        $this->assertSame(IsoOverlayVersion::PUBLISHED, $version->fresh()->status);
        $this->assertSame(0, DB::table('iso_overlay_audit_log')->where('overlay_id', $overlay->id)
            ->where('action', 'exception_archived')->count());
    }

    public function test_published_overlay_can_be_cloned(): void
    {
        [$overlay, $v1] = $this->publishedOverlay('clone_source');

        $cloneCode = 'clone_target_' . Str::lower(Str::random(8));
        $clone = $this->svc->cloneOverlay($v1, $cloneCode, ['en' => 'Clone Target']);

        $this->assertSame($cloneCode, $clone->code);
        $this->assertSame('Clone Target', $clone->name['en']);

        $draft = $clone->draftVersion();
        $this->assertNotNull($draft);
        $this->assertTrue($draft->isDraft());
        $this->assertSame($v1->items()->count(), $draft->items()->count());
        $this->assertSame($v1->items()->orderBy('id')->pluck('key')->all(), $draft->items()->orderBy('id')->pluck('key')->all());
    }

    public function test_arabic_rtl_content_is_preserved(): void
    {
        $overlay = $this->svc->createOverlay([
            'code' => 'rtl_overlay_' . Str::lower(Str::random(8)),
            'name' => ['en' => 'RTL Overlay', 'ar' => 'طبقة الاختبار'],
            'framework_label' => 'ISO 9001',
        ]);

        $draft = $overlay->draftVersion();
        $this->svc->addItem($draft, [
            'type' => 'module',
            'key' => 'module_ar',
            'label' => ['en' => 'Module', 'ar' => 'وحدة'],
        ]);
        $this->svc->publish($draft);
        $published = $draft->fresh();

        $this->assertSame('طبقة الاختبار', $published->localizedDetail('name', 'ar'));
        $this->assertSame('وحدة', $published->items()->first()->localizedLabel('ar'));
    }
}
