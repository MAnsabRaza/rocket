<?php

namespace Tests\Feature;

use App\Models\IsoOverlay;
use App\Models\IsoOverlayItem;
use App\Models\IsoOverlayVersion;
use App\Models\IsoContentWorkflow;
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
    public function test_publish_serializes_with_concurrent_library_edit_deactivation_and_soft_delete(): void
    {
        if (!function_exists('proc_open') || DB::connection()->getDriverName() !== 'mysql') {
            $this->markTestSkipped('This test requires process execution and MySQL row-level locking.');
        }

        $service = app(OverlayService::class);
        foreach (['edit', 'deactivate', 'soft-delete'] as $mode) {
            $library = IsoContentWorkflow::create([
                'technical_key' => 'publish_race_' . $mode . '_' . Str::lower(Str::random(7)),
                'category' => 'test',
                'name' => ['en' => 'Before concurrent mutation'],
                'description' => null,
                'states' => ['draft', 'approved'],
                'transitions' => [],
                'roles' => null,
                'settings' => null,
                'version' => 1,
                'is_active' => true,
                'version_history' => null,
            ]);
            $overlay = $service->createOverlay([
                'code' => 'library_publish_' . $mode . '_' . Str::lower(Str::random(8)),
                'name' => ['en' => 'Concurrent library publication'],
                'framework_label' => 'ISO 9001',
            ]);
            $draft = $overlay->draftVersion();
            $service->addItem($draft, [
                'type' => 'workflow',
                'key' => $library->technical_key,
                'ref_id' => (string)$library->id,
                'label' => ['en' => 'Workflow'],
            ]);

            $ready = tempnam(sys_get_temp_dir(), 'overlay-library-ready-');
            $result = tempnam(sys_get_temp_dir(), 'overlay-library-result-');
            $pipes = [];
            $worker = null;
            try {
                $worker = proc_open([
                    PHP_BINARY,
                    base_path('tests/Support/overlay_library_edit_worker.php'),
                    (string)$library->id,
                    $mode,
                    $ready,
                    $result,
                ], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, base_path(), ['APP_ENV' => 'testing']);
                $this->assertIsResource($worker, 'Could not start library mutation worker for ' . $mode . '.');
                fclose($pipes[0]);

                $deadline = microtime(true) + 5;
                while (!is_file($ready) && microtime(true) < $deadline) usleep(10000);
                $this->assertFileExists($ready, 'Worker did not lock the library row for ' . $mode . '.');

                $published = null;
                $publishError = null;
                try {
                    $published = $service->publish($draft->fresh());
                } catch (\Throwable $e) {
                    $publishError = $e;
                }

                $stdout = stream_get_contents($pipes[1]);
                $stderr = stream_get_contents($pipes[2]);
                fclose($pipes[1]);
                fclose($pipes[2]);
                $exit = proc_close($worker);
                $worker = null;
                $this->assertSame(0, $exit, trim($stdout . ' ' . $stderr . ' ' . (string)@file_get_contents($result)));

                $liveLibrary = DB::table('iso_content_workflows')->where('id', $library->id)->first();
                $item = $draft->items()->firstOrFail()->fresh();
                if ($mode === 'edit') {
                    $this->assertNull($publishError, 'Publish should wait for and accept the committed library edit.');
                    $this->assertSame('Edited while overlay publication waited', json_decode($liveLibrary->name, true)['en']);
                    $this->assertContains($item->library_snapshot['name']['en'], [
                        'Before concurrent mutation',
                        'Edited while overlay publication waited',
                    ], 'The pinned snapshot must be one complete committed library state, never a partial value.');
                    $this->assertSame(IsoOverlayVersion::PUBLISHED, $published->fresh()->status);
                    $this->assertTrue($service->verifyIntegrity($published->fresh()));
                } else {
                    if ($publishError === null) {
                        $this->assertSame(IsoOverlayVersion::PUBLISHED, $published->fresh()->status);
                        $this->assertSame('Before concurrent mutation', $item->library_snapshot['name']['en']);
                        $this->assertTrue($service->verifyIntegrity($published->fresh()));
                    } else {
                        $this->assertInstanceOf(\App\Services\IsoOverlay\OverlayException::class, $publishError);
                        $this->assertSame(IsoOverlayVersion::DRAFT, $draft->fresh()->status);
                        $this->assertNull($draft->fresh()->content_hash);
                        $this->assertNull($item->library_snapshot);
                    }
                    $this->assertSame($mode === 'deactivate' ? 0 : 1, (int)$liveLibrary->is_active);
                    $this->assertSame($mode === 'soft-delete', $liveLibrary->deleted_at !== null);
                }
            } finally {
                if (is_resource($worker)) {
                    proc_terminate($worker);
                    foreach ($pipes as $pipe) if (is_resource($pipe)) fclose($pipe);
                    proc_close($worker);
                }
                @unlink($ready);
                @unlink($result);
                DB::table('iso_overlay_audit_log')->where('overlay_id', $overlay->id)->delete();
                DB::table('iso_overlay_assignments')->where('overlay_id', $overlay->id)->delete();
                DB::table('iso_overlay_items')->whereIn('version_id', function ($query) use ($overlay) {
                    $query->select('id')->from('iso_overlay_versions')->where('overlay_id', $overlay->id);
                })->delete();
                DB::table('iso_overlay_versions')->where('overlay_id', $overlay->id)->delete();
                DB::table('iso_overlays')->where('id', $overlay->id)->delete();
                IsoContentWorkflow::withTrashed()->whereKey($library->id)->forceDelete();
            }
        }
    }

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
