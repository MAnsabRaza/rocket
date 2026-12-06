<?php

namespace Tests\Feature\M13;

use Database\Seeders\M13\HelpTextSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Lang;
use Tests\TestCase;

/** M13.1 Help Text Content Authoring (English): H1-H8. */
class M13HelpTextTest extends TestCase
{
    use RefreshDatabase;

    private string $langPath;

    protected function setUp(): void
    {
        parent::setUp();
        $this->langPath = base_path('lang/en/flinkiso.php');
    }

    /** H1: all 141 flinkiso.help.* keys exist in lang/en/flinkiso.php. */
    public function testAllHelpKeysPresent(): void
    {
        $lang = $this->lang();

        $this->assertCount(141, HelpTextSeeder::TECHNICAL_KEYS);
        $this->assertArrayHasKey('help', $lang);
        $this->assertCount(141, $lang['help']);

        foreach (HelpTextSeeder::TECHNICAL_KEYS as $key) {
            $this->assertTrue(Lang::has('flinkiso.help.' . $key), "Missing flinkiso.help.$key");
            $this->assertArrayHasKey($key, $lang['help'], "Missing help.$key");
        }
    }

    /** H2: all 141 help texts are non-empty strings. */
    public function testAllHelpKeysNonEmpty(): void
    {
        $lang = $this->lang();

        foreach (HelpTextSeeder::TECHNICAL_KEYS as $key) {
            $value = $lang['help'][$key] ?? null;
            $this->assertIsString($value, "flinkiso.help.$key is not a string");
            $this->assertNotSame('', trim($value), "flinkiso.help.$key is empty");
        }
    }

    /** H3: reasonable length, min 20 max 1000 chars. */
    public function testHelpTextLength(): void
    {
        $lang = $this->lang();

        foreach (HelpTextSeeder::TECHNICAL_KEYS as $key) {
            $len = mb_strlen($lang['help'][$key]);
            $this->assertGreaterThanOrEqual(20, $len, "flinkiso.help.$key too short");
            $this->assertLessThanOrEqual(1000, $len, "flinkiso.help.$key too long");
        }
    }

    /** H4: fields with validation rules reference VR-xxx. Spot check 10. */
    public function testHelpTextVRReference(): void
    {
        $lang = $this->lang();
        $checks = [
            'common_due_date' => ['VR-013', 'VR-004', 'VR-021'],
            'common_status' => ['VR-001', 'VR-005'],
            'common_approval_date' => ['VR-013', 'VR-004', 'VR-015', 'VR-021'],
            'common_approved_by' => ['VR-013', 'VR-026', 'VR-020', 'VR-027'],
            'mon_equipment_id' => ['VR-001', 'VR-002', 'VR-009', 'VR-022'],
            'plan_risk_register' => ['VR-001', 'VR-023', 'VR-028'],
            'plan_opportunity_register' => ['VR-023', 'VR-028'],
            'nc_detected_date' => ['VR-001', 'VR-004', 'VR-015'],
            'mgmt_actions_due_date' => ['VR-004', 'VR-021'],
            'compenv_next_review_date' => ['VR-004', 'VR-021'],
        ];

        foreach ($checks as $key => $rules) {
            $text = $lang['help'][$key];
            foreach ($rules as $rule) {
                $this->assertStringContainsString($rule, $text, "$key missing $rule");
            }
        }
    }

    /** H5: module-specific fields reference the correct ISO clause. Spot check 10. */
    public function testHelpTextISOClause(): void
    {
        $lang = $this->lang();
        $checks = [
            'ctx_org_name' => 'ISO 9001:2026 §4.1',
            'ctx_qms_scope' => 'ISO 9001:2026 §4.3',
            'lead_policy_statement' => 'ISO 9001:2026 §5.2.1',
            'lead_management_commitment' => 'ISO 9001:2026 §5.1.1',
            'lead_customer_focus' => 'ISO 9001:2026 §5.1.2',
            'plan_quality_objective' => 'ISO 9001:2026 §6.2',
            'res_resource_type' => 'ISO 9001:2026 §7.1',
            'mon_equipment_id' => 'ISO 9001:2026 §7.1.5',
            'qms_doc_title' => 'ISO 9001:2026 §7.5.2',
            'env_aspect_name' => 'ISO 14001:2026 §6.1.2',
            'compenv_requirement_source' => 'ISO 14001:2026 §9.1.2',
        ];

        foreach ($checks as $key => $needle) {
            $this->assertStringContainsString($needle, $lang['help'][$key], "$key missing $needle");
        }
    }

    /** H6: consistent ISO terminology. */
    public function testHelpTextConsistency(): void
    {
        $text = strtolower(json_encode($this->lang()['help']));

        $this->assertStringContainsString('nonconformity', $text);
        $this->assertStringContainsString('corrective action', $text);
        $this->assertStringNotContainsString('non-conformance', $text);
        $this->assertStringNotContainsString('non conformance', $text);
        $this->assertStringNotContainsString('corrective measure', $text);
        $this->assertStringNotContainsString('corrective measures', $text);
    }

    /** H7: HelpTextSeeder runs without error. */
    public function testHelpTextSeeder(): void
    {
        $this->seed(HelpTextSeeder::class);
        $this->assertTrue(true);

        // Idempotent + transactional: run again.
        $this->seed(HelpTextSeeder::class);
        $this->assertTrue(true);
    }

    /** H8: existing keys are preserved; nothing renamed or removed. */
    public function testExistingKeysPreserved(): void
    {
        $lang = $this->lang();

        // Existing English namespaces in lang/en/flinkiso.php remain.
        foreach (['workflow', 'records', 'reports', 'help'] as $ns) {
            $this->assertArrayHasKey($ns, $lang);
        }
        $this->assertSame('Record created.', $lang['records']['created']);
        $this->assertSame('A return comment is required.', $lang['workflow']['return_comment_required']);
        $this->assertSame('Compliance Status Report', $lang['reports']['compliance']);
        $this->assertSame('Nonconformity Log', $lang['reports']['nonconformity']);

        // flinkiso.reports.* keys are not removed or renamed.
        foreach (['compliance','audit','nonconformity','risk','kpi','management_review','document_title','generated_at','generated_by','confidential'] as $k) {
            $this->assertArrayHasKey($k, $lang['reports']);
        }

        // M12.1-12.8 namespaces are not created/removed in this file by M13.1; run seeder changes nothing outside `help`.
        $before = $this->lang();
        $this->seed(HelpTextSeeder::class);
        $after = $this->lang();
        $this->assertSame($before, $after, 'HelpTextSeeder must not modify lang/en/flinkiso.php');

        // Greek/Arabic files are untouched by M13.1.
        $this->assertFileExists(base_path('lang/el/flinkiso.php'));
        $this->assertFileExists(base_path('lang/ar/flinkiso.php'));
    }

    /** @return array<string,mixed> */
    private function lang(): array
    {
        return require $this->langPath;
    }
}
