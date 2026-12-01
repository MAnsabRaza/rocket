<?php

namespace App\Console\Commands;

use App\Models\IsoOverlay;
use App\Models\IsoOverlayItem;
use App\Models\IsoOverlayVersion;
use App\Services\IsoOverlay\OverlayService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class BackfillLegacyIsoLibrarySnapshots extends Command
{
    protected $signature = 'iso:backfill-legacy-library-snapshots {--apply : Store snapshots only for authentic scheme-3 versions}';

    protected $description = 'Safely pin recoverable scheme-3 library history without changing historical hashes';

    public function handle(OverlayService $service): int
    {
        $apply = (bool)$this->option('apply');
        $totals = ['eligible' => 0, 'backfilled' => 0, 'already_pinned' => 0, 'unverifiable' => 0, 'failed' => 0];

        if (!$apply) {
            $this->info('Dry run: no database writes will be made. Use --apply only after reviewing this report.');
        }

        IsoOverlayVersion::query()
            ->whereIn('status', [IsoOverlayVersion::PUBLISHED, IsoOverlayVersion::ARCHIVED])
            ->whereNotNull('hash_scheme')
            ->orderBy('id')
            ->chunkById(100, function ($versions) use ($service, $apply, &$totals) {
                foreach ($versions as $version) {
                    $items = $version->items()->where('ref_source', 'library')->get();
                    if ($items->isEmpty()) continue;

                    if ($version->hashScheme() !== 3) {
                        // Schemes 1-2 do not authenticate library content. Never
                        // invent a snapshot or rewrite their stored hashes.
                        $totals['unverifiable'] += $items->count();
                        $this->warn("Version {$version->id} (scheme {$version->hashScheme()}): {$items->count()} library reference(s) have no authenticated legacy content hash; left unchanged.");
                        continue;
                    }

                    if (!$service->verifyIntegrity($version)) {
                        $totals['unverifiable'] += $items->count();
                        $this->error("Version {$version->id}: original scheme-3 integrity check failed; no snapshot was written.");
                        continue;
                    }

                    $alreadyPinned = $items->filter(fn (IsoOverlayItem $item) =>
                        is_array($item->library_snapshot)
                        && ($item->library_snapshot['format'] ?? null) === 'legacy-scheme-3-v1'
                    )->count();
                    $unknownPins = $items->filter(fn (IsoOverlayItem $item) =>
                        $item->library_snapshot !== null
                        && (!is_array($item->library_snapshot)
                            || ($item->library_snapshot['format'] ?? null) !== 'legacy-scheme-3-v1')
                    );
                    if ($unknownPins->isNotEmpty()) {
                        $totals['unverifiable'] += $unknownPins->count();
                        $this->warn("Version {$version->id}: {$unknownPins->count()} item(s) have an unrecognized existing snapshot; left untouched.");
                    }
                    $pending = $items->filter(fn (IsoOverlayItem $item) => $item->library_snapshot === null)->values();
                    $totals['already_pinned'] += $alreadyPinned;
                    if ($pending->isEmpty()) continue;

                    $totals['eligible'] += $pending->count();
                    if (!$apply) {
                        $this->line("Version {$version->id}: {$pending->count()} authenticated scheme-3 snapshot(s) can be pinned; original hash will remain unchanged.");
                        continue;
                    }

                    try {
                        $written = DB::transaction(function () use ($service, $version, $pending) {
                            $overlay = IsoOverlay::whereKey($version->overlay_id)->lockForUpdate()->firstOrFail();
                            $lockedVersion = IsoOverlayVersion::where('overlay_id', $overlay->id)
                                ->whereKey($version->id)->lockForUpdate()->firstOrFail();
                            $lockedItems = $lockedVersion->items()->lockForUpdate()->get()->keyBy('id');

                            if (!$service->verifyIntegrity($lockedVersion)) {
                                throw new RuntimeException('Scheme-3 integrity changed before backfill.');
                            }

                            $count = 0;
                            foreach ($pending as $candidate) {
                                $item = $lockedItems->get($candidate->id);
                                if (!$item || $item->ref_source !== 'library') {
                                    throw new RuntimeException("Library item {$candidate->id} changed before backfill.");
                                }
                                if (is_array($item->library_snapshot)
                                    && ($item->library_snapshot['format'] ?? null) === 'legacy-scheme-3-v1') {
                                    continue;
                                }
                                if ($item->library_snapshot !== null) {
                                    throw new RuntimeException("Item {$item->id} has an unrecognized existing snapshot; refusing to replace it.");
                                }
                                $pin = $service->authenticatedLegacySnapshotPin($item, $lockedVersion);
                                if ($pin === null) {
                                    throw new RuntimeException("No authenticated historical state is available for item {$item->id}.");
                                }
                                DB::table('iso_overlay_items')->where('id', $item->id)->update([
                                    'library_snapshot' => json_encode($pin, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                                ]);
                                $count++;
                            }

                            if (!$service->verifyIntegrity($lockedVersion->fresh())) {
                                throw new RuntimeException('Historical hash changed after snapshot backfill; transaction aborted.');
                            }
                            return $count;
                        });
                        $totals['backfilled'] += $written;
                        $this->info("Version {$version->id}: backfilled {$written} authenticated snapshot(s); stored hash unchanged.");
                    } catch (\Throwable $e) {
                        $totals['failed'] += $pending->count();
                        $this->error("Version {$version->id}: backfill failed and was rolled back ({$e->getMessage()}).");
                    }
                }
            });

        $this->newLine();
        $this->table(['Result', 'Count'], collect($totals)->map(fn ($count, $name) => [$name, $count])->values()->all());
        if ($totals['failed'] > 0) return self::FAILURE;
        return self::SUCCESS;
    }
}
