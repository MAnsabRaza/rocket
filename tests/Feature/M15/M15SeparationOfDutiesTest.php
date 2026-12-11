<?php

namespace Tests\Feature\M15;

use App\Models\FlinkISO\Record;
use App\Models\FlinkISO\RecordVersion;
use App\Models\IsoCatalogEdition;
use App\Models\IsoCatalogModule;
use App\Models\IsoCatalogStandard;
use App\Repositories\FlinkISO\RecordRepository;
use App\Services\IsoCatalog\CsvImportExportService;
use App\Services\IsoCatalog\WorkflowEngine;
use App\Services\IsoCatalog\WritePolicyEnforcer;
use App\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * M15.2 V1-V9 — VR-027 separation of duties and override rules (M11 v1.4.3 §9.5/§9.8).
 */
class M15SeparationOfDutiesTest extends TestCase
{
    use RefreshDatabase;
    use M15SecuritySupport;

    private User $admin;
    private User $manager;
    private User $manager2;
    private string $tmp;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedIsoAuthority();
        $this->admin = $this->makeUser(1, 'admin');
        $this->manager = $this->makeUser(2, 'quality_manager');
        $this->manager2 = $this->makeUser(12, 'quality_manager');
        $this->tmp = sys_get_temp_dir() . '/m15-2-v-' . uniqid();
        @mkdir($this->tmp, 0777, true);
        $this->ensureReferenceTables();
    }

    protected function tearDown(): void
    {
        foreach (glob($this->tmp . '/*') ?: [] as $file) {
            @unlink($file);
        }
        @rmdir($this->tmp);
        parent::tearDown();
    }

    private function workflow(): WorkflowEngine
    {
        return app(WorkflowEngine::class);
    }

    /** V1 — a creator may not approve their own record without the override. */
    public function testV1ApproverCannotBeCreator(): void
    {
        $record = $this->makeRecord('V1', 'planning', [], $this->manager);
        $record = $this->workflow()->transition($record, 'submitted', $this->manager);
        $record = $this->workflow()->transition($record, 'reviewed', $this->manager);

        try {
            $this->workflow()->transition($record, 'approved', $this->manager);
            $this->fail('Self-approval must be rejected with VR-027.');
        } catch (\DomainException $e) {
            $this->assertStringContainsString('VR-027', $e->getMessage());
            $this->assertStringContainsString('Approver must differ from creator', $e->getMessage());
        }

        $this->assertSame('reviewed', $record->refresh()->status);
    }

    /** V2 — a different approver succeeds and stamp-marks the record. */
    public function testV2DifferentApproverSuccess(): void
    {
        $record = $this->makeRecord('V2', 'planning', [], $this->manager);
        $record = $this->workflow()->transition($record, 'submitted', $this->manager);
        $record = $this->workflow()->transition($record, 'reviewed', $this->manager);
        $record = $this->workflow()->transition($record, 'approved', $this->manager2);

        $record->refresh();
        $this->assertSame('approved', $record->status);
        $this->assertSame((int) $this->manager2->getAuthIdentifier(), (int) $record->common_approved_by);
        $this->assertNotNull($record->common_approval_date);
    }

    /** V3 — Admin override with a >=10 char reason succeeds and is audited. */
    public function testV3AdminOverrideWithReason(): void
    {
        $reason = 'Emergency approval - board authorised';
        $record = $this->makeRecord('V3', 'planning', [], $this->admin);
        $record = $this->workflow()->transition($record, 'submitted', $this->admin);
        $record = $this->workflow()->transition($record, 'reviewed', $this->admin);
        $record = $this->workflow()->transition($record, 'approved', $this->admin, null, $reason);

        $this->assertSame('approved', $record->refresh()->status);
        $this->assertSame((int) $this->admin->getAuthIdentifier(), (int) $record->common_approved_by);

        $audit = DB::table('iso_audit_log')
            ->where('auditable_id', $record->id)
            ->where('event', 'record.transition.approved')
            ->orderByDesc('id')->first();

        $this->assertNotNull($audit, 'Override approval audit entry must exist.');
        $this->assertSame((int) $this->admin->getAuthIdentifier(), (int) $audit->actor_id);
        $this->assertSame((int) $record->id, (int) $audit->auditable_id);
        $this->assertSame($reason, $audit->reason);
        $this->assertNotNull($audit->created_at);
        // Creator / approver are resolvable on the record linked by the audit row.
        $this->assertSame((int) $this->admin->getAuthIdentifier(), (int) $record->common_created_by);
        $this->assertSame((int) $this->admin->getAuthIdentifier(), (int) $record->common_approved_by);

        $transition = DB::table('iso_record_transitions')
            ->where('record_id', $record->id)->where('to_state', 'approved')->first();
        $this->assertNotNull($transition);
        $this->assertTrue((bool) $transition->is_override);
        $this->assertSame($reason, $transition->override_reason);
        $this->assertSame((int) $this->admin->getAuthIdentifier(), (int) $transition->actor_id);
    }

    /** V4 — override without a reason is rejected. */
    public function testV4AdminOverrideRequiresReason(): void
    {
        $record = $this->reviewedAdminRecord('V4');

        try {
            $this->workflow()->transition($record, 'approved', $this->admin);
            $this->fail('Override without reason must be rejected.');
        } catch (\DomainException $e) {
            $this->assertStringContainsString('VR-027', $e->getMessage());
            $this->assertStringContainsString('reason', strtolower($e->getMessage()));
        }

        $this->assertSame('reviewed', $record->refresh()->status);
    }

    /** V5 — override reason shorter than 10 characters is rejected. */
    public function testV5AdminOverrideMinLength(): void
    {
        $record = $this->reviewedAdminRecord('V5');

        try {
            $this->workflow()->transition($record, 'approved', $this->admin, null, 'short');
            $this->fail('Short override reason must be rejected.');
        } catch (\DomainException $e) {
            $this->assertStringContainsString('VR-027', $e->getMessage());
            $this->assertStringContainsString('reason', strtolower($e->getMessage()));
        }

        $this->assertSame('reviewed', $record->refresh()->status);
    }

    /** V6 — override permission is Admin-only; Quality Manager self-approval stays blocked. */
    public function testV6AdminOverrideAdminOnly(): void
    {
        $this->assertFalse($this->manager->can('admin_iso_records_override'));

        $record = $this->makeRecord('V6', 'planning', [], $this->manager);
        $record = $this->workflow()->transition($record, 'submitted', $this->manager);
        $record = $this->workflow()->transition($record, 'reviewed', $this->manager);

        try {
            $this->workflow()->transition($record, 'approved', $this->manager, null, 'Emergency approval by QM');
            $this->fail('Quality Manager must not be able to use the Admin override.');
        } catch (\DomainException $e) {
            $this->assertStringContainsString('VR-027', $e->getMessage());
        }

        $this->assertSame('reviewed', $record->refresh()->status);
    }

    /** V7 — ordinary edit cannot set approval fields (workflow_only policy). */
    public function testV7OverrideCannotBeUsedInOrdinaryEdit(): void
    {
        $enforcer = app(WritePolicyEnforcer::class);

        foreach (['common_approved_by', 'common_approval_date'] as $field) {
            try {
                $enforcer->sanitize([$field => 1]);
                $this->fail("{$field} must be rejected by the workflow_only policy.");
            } catch (\DomainException $e) {
                $this->assertStringContainsString('workflow_only', $e->getMessage());
            }
        }

        // A normal edit payload still passes untouched.
        $clean = $enforcer->sanitize(['common_department' => 'dept_A']);
        $this->assertSame('dept_A', $clean['common_department']);
    }

    /** V8 — import cannot set approval fields (transition_only). */
    public function testV8OverrideCannotBeUsedInImport(): void
    {
        $path = $this->csv([$this->validRow('V8-BAD', ['common_approved_by' => '99999'])]);
        $result = app(CsvImportExportService::class)->import(
            $path, $this->isoModule('planning')->id, $this->edition()->id, $this->admin
        );

        $this->assertSame(0, $result->success_count);
        $this->assertSame(1, $result->fail_count);
        $this->assertNotNull($result->failure_report_path);
        $report = (string) file_get_contents($result->failure_report_path);
        $this->assertStringContainsString('workflow_only', $report);
        $this->assertSame(0, DB::table('iso_records')->where('technical_key', 'V8-BAD')->count());
    }

    /** V9 — API cannot set approval fields; the value is ignored by the allow-list. */
    public function testV9OverrideCannotBeUsedInApi(): void
    {
        Sanctum::actingAs($this->admin, ['iso:write']);

        $response = $this->postJson('/api/v1/records', array_merge($this->validApiPayload('V9'), [
            'common_approved_by' => 99999,
            'common_approval_date' => '1999-01-01',
        ]));

        $response->assertCreated();
        $record = Record::query()->where('technical_key', 'V9')->firstOrFail();
        $this->assertNull($record->common_approved_by);
        $this->assertNull($record->common_approval_date);
    }

    private function reviewedAdminRecord(string $key)
    {
        $record = $this->makeRecord($key, 'planning', [], $this->admin);
        $record = $this->workflow()->transition($record, 'submitted', $this->admin);

        return $this->workflow()->transition($record, 'reviewed', $this->admin);
    }

    private function edition(): IsoCatalogEdition
    {
        $standard = IsoCatalogStandard::query()->where('code', 'ISO9001')->firstOrFail();

        return IsoCatalogEdition::query()->where('standard_id', $standard->id)->where('version_year', 2026)->firstOrFail();
    }

    private function validRow(string $key, array $overrides = []): array
    {
        return array_merge([
            'technical_key' => $key,
            'plan_quality_objective' => 'Objective ' . $key,
            'plan_risk_register' => json_encode([[
                'risk_id' => 'R1', 'description' => 'Risk', 'likelihood' => 2, 'impact' => 2,
                'risk_score' => 4, 'risk_level' => 'low', 'owner' => 'QA', 'status' => 'open',
            ]]),
            'common_responsible_person' => 1,
            'common_department' => 1,
            'common_version' => '1',
        ], $overrides);
    }

    private function validApiPayload(string $key): array
    {
        $module = $this->isoModule('planning');

        return [
            'module_id' => $module->id,
            'standard_id' => $module->standard_id ?: IsoCatalogStandard::query()->where('code', 'ISO9001')->value('id'),
            'edition_id' => $this->edition()->id,
            'technical_key' => $key,
            'common_responsible_person' => 1,
            'common_department' => '1',
            'common_risk_level' => 'critical',
            'record_data' => [
                'plan_quality_objective' => 'Objective ' . $key,
                'common_risk_level' => 'critical',
                'plan_risk_register' => [[
                    'risk_id' => 'R1', 'description' => 'Risk', 'likelihood' => 2, 'impact' => 2,
                    'risk_score' => 4, 'risk_level' => 'low', 'owner' => 'QA', 'status' => 'open',
                ]],
            ],
        ];
    }

    private function csv(array $rows): string
    {
        $headers = ['technical_key'];
        foreach ($rows as $row) {
            foreach (array_keys($row) as $key) {
                if (!in_array($key, $headers, true)) {
                    $headers[] = $key;
                }
            }
        }
        $stream = fopen('php://temp', 'w+b');
        fwrite($stream, "\xEF\xBB\xBF");
        fputcsv($stream, $headers);
        foreach ($rows as $row) {
            $line = [];
            foreach ($headers as $header) {
                $line[] = $row[$header] ?? '';
            }
            fputcsv($stream, $line);
        }
        rewind($stream);
        $csv = stream_get_contents($stream);
        fclose($stream);
        $path = $this->tmp . '/import-' . uniqid() . '.csv';
        file_put_contents($path, $csv);

        return $path;
    }
}
