<?php

namespace Tests\Feature;

use App\Models\IsoOverlay;
use App\Models\IsoOverlayItem;
use App\Models\IsoOverlayVersion;
use App\Services\IsoOverlay\OverlayService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Uses two independent MySQL connections to exercise the publish/edit race.
 * SQLite does not implement the row locks this test is intended to verify.
 */
class IsoOverlayConcurrencyTest extends TestCase
{
    public function test_publish_waits_for_an_in_flight_draft_edit_and_hashes_the_committed_state(): void
    {
        if (!function_exists('pcntl_fork') || DB::connection()->getDriverName() !== 'mysql') {
            $this->markTestSkipped('This concurrency test requires pcntl and MySQL row-level locking.');
        }

        $service = app(OverlayService::class);
        $overlay = $service->createOverlay([
            'code' => 'concurrent_' . Str::lower(Str::random(12)),
            'name' => ['en' => 'Concurrent publish test'],
            'framework_label' => 'ISO 9001',
        ]);
        $draft = $overlay->draftVersion();
        $service->addItem($draft, [
            'type' => 'module',
            'key' => 'module_race',
            'label' => ['en' => 'Before concurrent edit'],
        ]);
        $item = $draft->items()->firstOrFail();

        $readyFile = tempnam(sys_get_temp_dir(), 'iso-overlay-ready-');
        $resultFile = tempnam(sys_get_temp_dir(), 'iso-overlay-result-');
        $childPid = null;

        try {
            $childPid = pcntl_fork();
            if ($childPid === -1) {
                $this->fail('Could not start the concurrent database worker.');
            }

            if ($childPid === 0) {
                try {
                    // A forked process must not reuse the parent's PDO socket.
                    DB::purge();
                    DB::reconnect();
                    DB::beginTransaction();

                    DB::table('iso_overlays')->where('id', $overlay->id)->lockForUpdate()->first();
                    DB::table('iso_overlay_versions')->where('id', $draft->id)->lockForUpdate()->first();
                    DB::table('iso_overlay_items')->where('version_id', $draft->id)->lockForUpdate()->get();
                    file_put_contents($readyFile, 'locked');

                    // Keep the aggregate locks while the parent begins publish.
                    usleep(400000);
                    app(OverlayService::class)->updateItem(
                        IsoOverlayItem::findOrFail($item->id),
                        ['label' => ['en' => 'Committed concurrent edit']]
                    );
                    DB::commit();
                    file_put_contents($resultFile, 'ok');
                    exit(0);
                } catch (\Throwable $e) {
                    while (DB::transactionLevel() > 0) {
                        DB::rollBack();
                    }
                    file_put_contents($resultFile, $e::class . ': ' . $e->getMessage());
                    exit(1);
                }
            }

            $deadline = microtime(true) + 5;
            while (!is_file($readyFile) && microtime(true) < $deadline) {
                usleep(10000);
            }
            $this->assertFileExists($readyFile, 'The worker did not acquire the aggregate locks.');

            // This call must wait for the editor transaction, then publish its
            // committed state. Without the shared locks it can race the update.
            $published = $service->publish($draft->fresh());

            pcntl_waitpid($childPid, $childStatus);
            $childPid = null;
            $this->assertSame(0, pcntl_wexitstatus($childStatus), file_get_contents($resultFile));

            $this->assertSame(IsoOverlayVersion::PUBLISHED, $published->fresh()->status);
            $this->assertSame('Committed concurrent edit', $item->fresh()->localizedLabel('en'));
            $verified = $service->verifyIntegrity($published->fresh());
            $this->assertTrue($verified, json_encode([
                'stored_hash' => $published->fresh()->content_hash,
                'computed_hash' => $service->contentHash($published->fresh()),
            ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        } finally {
            if ($childPid !== null) {
                pcntl_waitpid($childPid, $unusedStatus);
            }

            @unlink($readyFile);
            @unlink($resultFile);

            // These are isolated test rows; remove dependents first because the
            // production schema deliberately keeps its foreign keys enabled.
            DB::table('iso_overlay_audit_log')->where('overlay_id', $overlay->id)->delete();
            DB::table('iso_overlay_assignments')->where('overlay_id', $overlay->id)->delete();
            DB::table('iso_overlay_items')->whereIn('version_id', function ($query) use ($overlay) {
                $query->select('id')->from('iso_overlay_versions')->where('overlay_id', $overlay->id);
            })->delete();
            DB::table('iso_overlay_versions')->where('overlay_id', $overlay->id)->delete();
            DB::table('iso_overlays')->where('id', $overlay->id)->delete();
        }
    }
}
