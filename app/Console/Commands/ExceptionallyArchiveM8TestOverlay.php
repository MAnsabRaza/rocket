<?php

namespace App\Console\Commands;

use App\Models\IsoOverlay;
use App\Models\IsoOverlayAssignment;
use App\Models\IsoOverlayVersion;
use App\Services\IsoOverlay\OverlayService;
use Illuminate\Console\Command;

class ExceptionallyArchiveM8TestOverlay extends Command
{
    protected $signature = 'iso:exceptionally-archive-m8-test
        {--apply : Apply the guarded deactivation and exceptional archival}
        {--confirm-code= : Must exactly equal m8-staging-test when --apply is used}
        {--reason= : Required audit reason for the exceptional archival}
        {--actor= : Required operator identity for the audit trail}';

    protected $description = 'Inspect or exceptionally archive the unrecoverable m8-staging-test overlay without changing its hashes or content';

    public function handle(OverlayService $service): int
    {
        $overlay = IsoOverlay::where('code', 'm8-staging-test')->first();
        if (!$overlay) {
            $this->error('Overlay m8-staging-test was not found.');
            return self::FAILURE;
        }

        $assignments = IsoOverlayAssignment::where('overlay_id', $overlay->id)->orderBy('id')->get();
        $versions = IsoOverlayVersion::where('overlay_id', $overlay->id)->orderBy('version_no')->get();
        $this->info('Dependency preview (read-only; apply rechecks under row locks)');
        $this->line('Overlay ID: ' . $overlay->id);
        $this->line('Active: ' . ($overlay->is_active ? 'yes' : 'no'));
        $this->line('Current version ID: ' . ($overlay->current_version_id ?? 'none'));
        $this->line('Assignments: ' . $assignments->count());
        foreach ($assignments as $assignment) {
            $this->line('  - ' . $assignment->target_type . ':' . $assignment->target_ref . ($assignment->is_active ? ' [active]' : ' [inactive]'));
        }

        $rows = [];
        foreach ($versions as $version) {
            $rows[] = [
                $version->id,
                $version->version_no,
                $version->status,
                $version->hashScheme(),
                $version->content_hash ?: '(none)',
                $version->isDraft() ? 'draft' : ($service->verifyIntegrity($version) ? 'true' : 'false'),
            ];
        }
        $this->table(['ID', 'Version', 'Status', 'Scheme', 'Stored hash', 'Integrity'], $rows);

        if (!$this->option('apply')) {
            $this->warn('Dry run only: no database changes made. Review dependencies, then rerun with --apply and the required confirmation, reason, and actor.');
            return self::SUCCESS;
        }

        if ($this->option('confirm-code') !== 'm8-staging-test') {
            $this->error('Apply refused: pass --confirm-code=m8-staging-test exactly.');
            return self::FAILURE;
        }
        if (trim((string)$this->option('reason')) === '' || trim((string)$this->option('actor')) === '') {
            $this->error('Apply refused: --reason and --actor are required.');
            return self::FAILURE;
        }

        try {
            $result = $service->exceptionallyArchiveM8TestOverlay(
                'm8-staging-test',
                (string)$this->option('reason'),
                (string)$this->option('actor')
            );
        } catch (\Throwable $e) {
            $this->error('Exceptional archival refused; no changes committed: ' . $e->getMessage());
            return self::FAILURE;
        }

        $this->info('Exceptional deactivation and archival committed. Original hashes, version records, and items were preserved.');
        $this->table(['Version ID', 'Version', 'Scheme', 'Integrity at archive', 'Original hash preserved'],
            array_map(fn (array $version) => [
                $version['version_id'],
                $version['version_no'],
                $version['hash_scheme'],
                $version['integrity'] ? 'true' : 'false',
                $version['content_hash'],
            ], $result['archived_versions']));
        return self::SUCCESS;
    }
}
