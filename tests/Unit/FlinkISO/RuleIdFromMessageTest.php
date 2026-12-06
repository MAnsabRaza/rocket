<?php

namespace Tests\Unit\FlinkISO;

use App\Services\IsoCatalog\AbstractImportExportService;
use App\Services\IsoCatalog\FailureReportService;
use App\Services\IsoCatalog\RecordScopeService;
use App\Services\IsoCatalog\ValidationEngine;
use App\Services\IsoCatalog\WritePolicyEnforcer;
use Tests\TestCase;

/** ruleIdFromMessage(): rendered English + no-raw-key + backward-compatible raw keys. */
class RuleIdFromMessageTest extends TestCase
{
    private object $service;

    protected function setUp(): void
    {
        parent::setUp();
        $this->service = new class(
            app(ValidationEngine::class),
            app(WritePolicyEnforcer::class),
            app(FailureReportService::class),
            app(RecordScopeService::class)
        ) extends AbstractImportExportService {
            public function callRuleId(string $message): string { return $this->ruleIdFromMessage($message); }
        };
    }

    /** @dataProvider provider */
    public function testInfersRuleId(string $message, string $expected): void
    {
        $this->assertSame($expected, $this->service->callRuleId($message), $message);
    }

    public static function provider(): array
    {
        return [
            // rendered English M13.2
            'VR-028 rendered' => ['The Risk Register.risk_score value must equal the server calculation (20/critical). You supplied 12. Rule VR-028.', 'VR-028'],
            'VR-028 explicit' => ['Rule VR-028', 'VR-028'],
            'VR-021 rendered' => ['The Expiry Date date must be on or after Effective Date (2026-01-10).', 'VR-021'],
            'VR-004 rendered' => ['The Common Due Date field must be a valid date in Y-m-d format.', 'VR-004'],
            'VR-005 rendered' => ['The selected Status value is not an active option in LKP_STATUS.', 'VR-005'],
            'VR-023 rendered' => ['The Plan Risk Register JSON does not match schema plan_risk_register (version 1.1.0): invalid.', 'VR-023'],
            'VR-027 rendered' => ['The Approved By user must differ from common_created_by. Override requires admin_iso_records_override and a reason of at least 10 characters.', 'VR-027'],
            'VR-026 rendered' => ['The selected Owner users does not exist or is inactive.', 'VR-026'],
            'VR-001 rendered' => ['The Scope field is required.', 'VR-001'],
            'VR-002 rendered' => ['The Title field must not exceed 255 characters.', 'VR-002'],
            'VR-010 rendered' => ['The Document Attachment file type must be one of application/pdf; maximum 20 MB and 5 file(s).', 'VR-010'],
            'VR-003 rendered' => ['The Score value must be between 1 and 5.', 'VR-003'],
            'VR-006 rendered' => ['The Count field must be a whole number between 1 and 100.', 'VR-006'],
            'VR-007 rendered' => ['The Amount field must not exceed 4 decimal places (precision 18).', 'VR-007'],
            'VR-008 rendered' => ['The Email field must be a valid email address.', 'VR-008'],
            'VR-009 rendered' => ['The technical_key field may only contain letters, digits, dot, dash and underscore (max 100 characters).', 'VR-009'],
            'VR-012 rendered' => ['The Target field is controlled by Source and cannot be set to this value.', 'VR-012'],
            'VR-013 rendered' => ['The Approval Date field is required when status_in(approved,published) is met.', 'VR-013'],
            'VR-015 rendered' => ['The Created Date date must not be later than today (2026-12-06, UTC).', 'VR-015'],
            'VR-016 rendered' => ['The Significance Score score must be between 1 and 25.', 'VR-016'],
            'VR-017 rendered' => ['The Satisfaction value must be between 0 and 100.', 'VR-017'],
            'VR-018 rendered' => ['The Due Date date must be in YYYY-MM-DD format at the import/export boundary.', 'VR-018'],
            'VR-019 rendered' => ['The Amount field must be a valid monetary amount.', 'VR-019'],
            'VR-020 rendered' => ['The selected Approver user must hold one of these roles: admin, quality_manager.', 'VR-020'],
            'VR-022 rendered' => ['The Code value already exists within module,organisation and must be unique.', 'VR-022'],
            'VR-024 rendered' => ['The Phone field must be a valid phone number.', 'VR-024'],
            'VR-025 rendered' => ['The URL field must be a valid URL.', 'VR-025'],
            'VR-011 rendered' => ['The value must be within 1 and 10.', 'VR-011'],
            'VR-014 rendered' => ['Retired: use max_length with limit 255.', 'VR-002'], // documented backward key path; not active
            // backward raw keys
            'raw calculated_value' => ['flinkiso.validation.calculated_value', 'VR-028'],
            'raw date_order' => ['flinkiso.validation.date_order', 'VR-021'],
            'raw date_invalid' => ['flinkiso.validation.date_invalid', 'VR-004'],
            'raw lookup_invalid' => ['flinkiso.validation.lookup_invalid', 'VR-005'],
            'raw json_schema' => ['flinkiso.validation.json_schema', 'VR-023'],
            'raw json' => ['flinkiso.validation.json', 'VR-023'],
            'raw required' => ['flinkiso.validation.required', 'VR-001'],
            'raw max_length' => ['flinkiso.validation.max_length', 'VR-002'],
            'raw attachment' => ['flinkiso.validation.attachment', 'VR-010'],
            'raw numeric_range' => ['flinkiso.validation.numeric_range', 'VR-003'],
            'raw relation' => ['flinkiso.validation.relation', 'VR-026'],
            'raw relation_invalid' => ['relation_invalid', 'VR-026'],
            'raw unique' => ['flinkiso.validation.unique', 'VR-022'],
            'raw unique_in_scope' => ['flinkiso.validation.unique_in_scope', 'VR-022'],
            'raw valid_relation' => ['flinkiso.validation.valid_relation', 'VR-026'],
            'raw max_length_255' => ['flinkiso.validation.max_length_255', 'VR-014'],
            'unknown' => ['some other error', 'VR'],
        ];
    }
}
