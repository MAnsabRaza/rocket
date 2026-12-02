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

    public function test_rollback_waits_for_a_concurrent_activation_and_uses_the_committed_current_version(): void
    {
        if (!function_exists('proc_open') || DB::connection()->getDriverName() !== 'mysql') {
            $this->markTestSkipped('This concurrency test requires process execution and MySQL row-level locking.');
        }

        $service = app(OverlayService::class);
        $overlay = $service->createOverlay([
            'code' => 'activation_rollback_' . Str::lower(Str::random(12)),
            'name' => ['en' => 'Activation rollback race'],
            'framework_label' => 'ISO 9001',
        ]);
        $v1Draft = $overlay->draftVersion();
        $service->addItem($v1Draft, [
            'type' => 'module', 'key' => 'race_module', 'label' => ['en' => 'Race module'],
        ]);
        $v1 = $service->publish($v1Draft)->fresh();
        $v2 = $service->newVersion($overlay->fresh(), $v1);
        $v2 = $service->publish($v2)->fresh();
        $v3 = $service->newVersion($overlay->fresh(), $v2);
        $v3 = $service->publish($v3)->fresh();
        $service->activate($overlay->fresh(), $v3);

        $readyFile = tempnam(sys_get_temp_dir(), 'iso-overlay-rollback-ready-');
        $resultFile = tempnam(sys_get_temp_dir(), 'iso-overlay-rollback-result-');
        $worker = null;
        $workerPipes = [];

        try {
            // Hold the aggregate root while the independent worker attempts a
            // rollback. Activation runs under the same root lock before commit.
            DB::beginTransaction();
            DB::table('iso_overlays')->where('id', $overlay->id)->lockForUpdate()->first();

            $worker = proc_open([
                PHP_BINARY,
                base_path('tests/Support/overlay_rollback_worker.php'),
                (string)$overlay->id,
                (string)$v2->id,
                $readyFile,
                $resultFile,
            ], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $workerPipes, base_path(), ['APP_ENV' => 'testing']);
            if (!is_resource($worker)) {
                $this->fail('Could not start the rollback worker process.');
            }
            fclose($workerPipes[0]);

            $deadline = microtime(true) + 5;
            while (!is_file($readyFile) && microtime(true) < $deadline) {
                usleep(10000);
            }
            $this->assertFileExists($readyFile, 'Rollback worker did not start.');
            usleep(150000);

            // This activation commits first. The waiting rollback must then
            // observe v3 as current and move the overlay back to v2 atomically.
            $service->activate($overlay->fresh(), $v3);
            DB::commit();

            $workerOut = stream_get_contents($workerPipes[1]);
            $workerErr = stream_get_contents($workerPipes[2]);
            fclose($workerPipes[1]);
            fclose($workerPipes[2]);
            $workerStatus = proc_close($worker);
            $worker = null;
            $this->assertSame(0, $workerStatus, trim($workerOut . ' ' . $workerErr . ' ' . (string)file_get_contents($resultFile)));
            $this->assertSame('ok', file_get_contents($resultFile));
            $this->assertSame($v2->id, $overlay->fresh()->current_version_id);
            $this->assertTrue($service->verifyIntegrity($v1->fresh()));
            $this->assertTrue($service->verifyIntegrity($v2->fresh()));
            $this->assertTrue($service->verifyIntegrity($v3->fresh()));
        } finally {
            while (DB::transactionLevel() > 0) {
                DB::rollBack();
            }
            if (is_resource($worker)) {
                proc_terminate($worker);
                foreach ($workerPipes as $pipe) {
                    if (is_resource($pipe)) fclose($pipe);
                }
                proc_close($worker);
            }
            @unlink($readyFile);
            @unlink($resultFile);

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
