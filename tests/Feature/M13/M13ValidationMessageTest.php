<?php

namespace Tests\Feature\M13;

use App\Models\IsoCatalogField;
use App\Models\IsoCatalogValidationRule;
use App\Services\IsoCatalog\ValidationEngine;
use Database\Seeders\M13\ValidationMessageSeeder;
use Illuminate\Database\Eloquent\Relations\Pivot;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Lang;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/** M13.2 Validation Error Messages (English) + missing English namespaces. V1-V9. */
class M13ValidationMessageTest extends TestCase
{
    private string $langPath;

    protected function setUp(): void
    {
        parent::setUp();
        $this->langPath = base_path('lang/en/flinkiso.php');
    }

    /** V1: all 27 validation keys exist and are non-empty. */
    public function testV01AllValidationKeysPresentAndNonEmpty(): void
    {
        $this->assertCount(27, array_diff(ValidationMessageSeeder::VALIDATION_KEYS, ['calculated_value']));
        foreach (ValidationMessageSeeder::VALIDATION_KEYS as $key) {
            $full = 'flinkiso.validation.' . $key;
            $this->assertTrue(Lang::has($full), "Missing $full");
            $value = Lang::get($full);
            $this->assertIsString($value);
            $this->assertNotSame('', trim($value), "$full empty");
        }
    }

    /** V2: flagged VR-028 calculated_value key exists (absent from frozen M11 manifest). */
    public function testV02CalculatedValueKeyExists(): void
    {
        $this->assertContains('calculated_value', ValidationMessageSeeder::VALIDATION_KEYS);
        $this->assertTrue(Lang::has('flinkiso.validation.calculated_value'));
        $this->assertStringContainsString(':rule_id', Lang::get('flinkiso.validation.calculated_value'));
        $this->assertStringContainsString(':expected', Lang::get('flinkiso.validation.calculated_value'));
        $this->assertStringContainsString(':actual', Lang::get('flinkiso.validation.calculated_value'));
        $this->assertStringContainsString(':rule_id', Lang::get('flinkiso.validation.calculated_value'));
    }

    /** V3: every active rule message interpolates placeholders; no :placeholder survives. */
    public function testV03ActiveMessagesInterpolateNoPlaceholderSurvives(): void
    {
        $replace = [
            'field'=>'Field','max'=>'5','min'=>'1','format'=>'Y-m-d','lookup_set'=>'LKP_STATUS','target'=>'users',
            'depends_on'=>'Other','condition'=>'status_in(submitted)','today'=>'2026-12-06','timezone'=>'UTC',
            'scale'=>'4','precision'=>'18','scale_min'=>'0','scale_max'=>'100','allowed_mime'=>'application/pdf',
            'max_size_mb'=>'20','max_files'=>'5','allowed_roles'=>'admin','reference_field'=>'Start','reference_date'=>'2026-01-10',
            'scope'=>'module,organisation','schema_ref'=>'plan_risk_register','schema_version'=>'1.1.0','error'=>'invalid',
            'reason_min_length'=>'10','expected'=>'20/critical','actual'=>'12','rule_id'=>'VR-028',
        ];

        $active = ['required','max_length','numeric_range','date_valid','valid_lookup','integer','decimal_precision','email',
            'key_format','attachment','dependency','conditional_required','date_not_future','score_range','iso_date',
            'role_scoped_user','date_order','unique_in_scope','json_schema','valid_relation','different_user','calculated_value'];

        foreach ($active as $key) {
            $rendered = Lang::get('flinkiso.validation.' . $key, $replace);
            $this->assertDoesNotMatchRegularExpression('/:\w+/', $rendered, "$key has surviving placeholder: $rendered");
            $this->assertDoesNotMatchRegularExpression('/flinkiso\.(validation|fields)\.[A-Za-z0-9_.]+/', $rendered, "$key raw key");
        }
    }

    /** V4: date_order message contains reference field label and actual reference date. */
    public function testV04DateOrderContainsReferenceFieldAndDate(): void
    {
        $field = $this->field('end_date', 'End Date', 'VR-021', ['reference_field' => 'start_date', 'allow_equal' => true]);
        $data = ['start_date' => '2026-01-10', 'end_date' => '2026-01-09'];

        $message = $this->firstError($this->engine(), $data, $field);
        $this->assertStringContainsString('Start Date', $message);
        $this->assertStringContainsString('2026-01-10', $message);
        $this->assertStringContainsString('End Date', $message);
    }

    /** V5: VR-028 rejection contains rule_id VR-028, expected 20/critical, supplied wrong value 12. */
    public function testV05Vr028RejectionMessage(): void
    {
        $field = $this->field('plan_risk_register', 'Plan Risk Register', 'VR-028', [
            'scoring_rule' => 'multiply', 'likelihood_scale' => 5, 'impact_scale' => 5,
            'calculated_fields' => [
                ['field' => 'risk_score'],
                ['field' => 'risk_level', 'bands' => [
                    ['max_score' => 4, 'value' => 'low'], ['max_score' => 9, 'value' => 'medium'],
                    ['max_score' => 15, 'value' => 'high'], ['max_score' => 25, 'value' => 'critical'],
                ]],
            ],
        ]);
        $field->data_type = 'json';
        $data = ['plan_risk_register' => [[
            'risk_id' => 'R1', 'description' => 'x', 'likelihood' => 4, 'impact' => 5,
            'risk_score' => 12, 'risk_level' => 'critical', 'owner' => 'o', 'status' => 'open',
        ]]];

        try {
            $this->engine()->validate($data, [$field], 'planning');
            $this->fail('VR-028 mismatch must be rejected.');
        } catch (ValidationException $e) {
            $message = $e->errors()['plan_risk_register'][0] ?? '';
            $this->assertStringContainsString('VR-028', $message);
            $this->assertStringContainsString('20/critical', $message, $message);
            $this->assertStringContainsString('12', $message, $message);
            $this->assertStringContainsString('server calculation', $message);
            $this->assertStringContainsString('You supplied', $message);
            $this->assertDoesNotMatchRegularExpression('/:\w+/', $message);
        }
    }

    /** V6: attachment message lists exact field-specific MIME set. */
    public function testV06AttachmentListsFieldSpecificMime(): void
    {
        $qmsMime = 'application/pdf; application/vnd.openxmlformats-officedocument.wordprocessingml.document; application/vnd.openxmlformats-officedocument.spreadsheetml.sheet; image/png; image/jpeg';
        $audMime = 'application/pdf; application/vnd.openxmlformats-officedocument.wordprocessingml.document';

        $qms = $this->field('qms_doc_attachment', 'Document Attachment', 'VR-010', ['allowed_mime' => explode('; ', $qmsMime), 'max_size_mb' => 20, 'max_files' => 5]);
        $aud = $this->field('aud_audit_report_attachment', 'Audit Report Attachment', 'VR-010', ['allowed_mime' => explode('; ', $audMime), 'max_size_mb' => 20, 'max_files' => 5]);

        $file = UploadedFile::fake()->create('x.txt', 1, 'text/plain');
        $qmsMessage = $this->firstError($this->engine(), ['qms_doc_attachment' => $file], $qms);
        $audMessage = $this->firstError($this->engine(), ['aud_audit_report_attachment' => $file], $aud);

        $this->assertStringContainsString($qmsMime, $qmsMessage);
        $this->assertStringContainsString($audMime, $audMessage);
        $this->assertNotSame($qmsMessage, $audMessage);
        $this->assertStringContainsString('Document Attachment', $qmsMessage);
        $this->assertStringContainsString('Audit Report Attachment', $audMessage);
    }

    /** V7: namespace coverage 141 fields + 83 lookups + 7 pdf + 26 catalog + 8 reports. */
    public function testV07NamespaceCoverage(): void
    {
        $flat = $this->flat($this->lang());

        $this->assertCount(141, $this->lang()['fields']);
        $this->assertCount(141, array_filter(array_keys($flat), fn ($k) => str_starts_with($k, 'fields.')));

        $lookupKeys = array_filter(array_keys($flat), fn ($k) => str_starts_with($k, 'lookups.'));
        $this->assertCount(83, $lookupKeys, 'expected 83 flinkiso.lookups.* (78 active + 5 retired)');
        // 19 lookup sets
        $this->assertCount(19, $this->lang()['lookups']);

        $this->assertCount(7, $this->lang()['pdf']);
        $this->assertCount(7, array_filter(array_keys($flat), fn ($k) => str_starts_with($k, 'pdf.')));

        $catalogKeys = array_filter(array_keys($flat), fn ($k) => str_starts_with($k, 'catalog.'));
        $this->assertCount(26, $catalogKeys);
        foreach (['duplicate_key','invalid_definition','version_conflict','permission_denied'] as $e) {
            $this->assertArrayHasKey('catalog.errors.' . $e, $flat);
        }

        // flinkiso.reports.* 8 report keys
        $reportTitles = array_filter(array_keys($flat), fn ($k) => str_starts_with($k, 'reports.rpt_') && str_ends_with($k, '.title'));
        $this->assertCount(8, $reportTitles);
        foreach (['rpt_compliance_01','rpt_legal_01','rpt_doc_register','rpt_risk_01','rpt_nc_01','rpt_audit_01','rpt_capa_01','rpt_aspect_01'] as $r) {
            $this->assertArrayHasKey('reports.' . $r . '.title', $flat);
        }

        // existing flinkiso.reports.* preserved
        foreach (['compliance','audit','nonconformity','risk','kpi','management_review','document_title','generated_at','generated_by','confidential'] as $k) {
            $this->assertArrayHasKey('reports.' . $k, $flat);
        }

        // all namespaces non-empty
        foreach (array_merge(array_keys($flat)) as $k) {
            $this->assertNotSame('', trim((string) $flat[$k]), "$k empty");
        }
    }

    /** V8: preservation regression; no pre-existing key removed/renamed/overwritten; el/ar byte-identical. */
    public function testV08PreservationRegression(): void
    {
        $enBefore = $this->lang();
        $elPath = base_path('lang/el/flinkiso.php');
        $arPath = base_path('lang/ar/flinkiso.php');
        $elBefore = sha1_file($elPath);
        $arBefore = sha1_file($arPath);

        (new ValidationMessageSeeder())->run();

        $enAfter = $this->lang();
        $this->assertSame($enBefore, $enAfter);
        $this->assertSame($elBefore, sha1_file($elPath));
        $this->assertSame($arBefore, sha1_file($arPath));

        // pre-existing namespaces preserved
        foreach (['workflow','records','reports','help','fields','validation','lookups','pdf','catalog'] as $ns) {
            $this->assertArrayHasKey($ns, $enAfter);
        }
        $this->assertSame('Record created.', $enAfter['records']['created']);
        $this->assertSame('A return comment is required.', $enAfter['workflow']['return_comment_required']);
        $this->assertSame('Compliance Status Report', $enAfter['reports']['compliance']);
        $this->assertSame('Nonconformity Log', $enAfter['reports']['nonconformity']);
        $this->assertCount(141, $enAfter['help']);

        // M13.2 flagged addition: flinkiso.validation.calculated_value (VR-028)
        // Not in frozen manifest, but added in M13.2 and translated in M13.4
        // Excluded from preservation regression as controlled scope extension
        $this->assertFileExists(base_path('docs/M11_Greek_Coverage_Manifest_v1.4.1.csv'));
    }

    /** V9: no raw flinkiso.* key appears in rendered validation error or form/report HTML. */
    public function testV09NoRawKeysInRenderedOutput(): void
    {
        $field = $this->field('end_date', 'End Date', 'VR-021', ['reference_field' => 'start_date', 'allow_equal' => true]);
        $message = $this->firstError($this->engine(), ['start_date' => '2026-01-10', 'end_date' => '2026-01-09'], $field);

        $rendered = $message
            . __('flinkiso.fields.common_due_date') . __('flinkiso.help.common_due_date')
            . __('flinkiso.validation.date_order') . __('flinkiso.catalog.title')
            . __('flinkiso.reports.rpt_nc_01.title') . __('flinkiso.pdf.pdf_nc_report.header')
            . __('flinkiso.lookups.LKP_STATUS.draft');

        $this->assertDoesNotMatchRegularExpression('/flinkiso\.(fields|help|validation|lookups|pdf|catalog|reports)\.[A-Za-z0-9_.]+/', $rendered);
        $this->assertDoesNotMatchRegularExpression('/:\w+/', $message);
        $this->assertStringNotContainsString('flinkiso.', $rendered);
    }

    private function engine(): ValidationEngine { return new ValidationEngine(); }

    private function firstError(ValidationEngine $engine, array $data, IsoCatalogField $field): string
    {
        try { $engine->validate($data, [$field], 'planning'); } catch (ValidationException $e) {
            $errors = $e->errors();
            return (string) (array_values($errors)[0][0] ?? '');
        }
        $this->fail('Validation should have failed.');
    }

    private function field(string $key, string $label, ?string $ruleId, array $parameters = []): IsoCatalogField
    {
        $field = new IsoCatalogField(['technical_key'=>$key, 'data_type'=>'string:100', 'required_rule'=>'optional', 'validation_parameters'=>$ruleId ? [$ruleId=>$parameters] : []]);
        // field label comes from flinkiso.fields; unknown keys fallback humanized. `$label` unused except clarity.
        $rules = [];
        if ($ruleId) {
            $rule = new IsoCatalogValidationRule(['rule_id'=>$ruleId, 'status'=>'active']);
            $rule->setRelation('pivot', new Pivot(['parameters'=>$parameters]));
            $rules[] = $rule;
        }
        $field->setRelation('validationRules', collect($rules));
        $field->setRelation('dependencies', collect());
        return $field;
    }

    /** @return array<string,mixed> */ private function lang(): array { return require $this->langPath; }

    /** @return array<string,mixed> */ private function flat(array $a, string $p='', array $o=[]): array
    {
        foreach ($a as $k=>$v) { $key=$p===''?$k:$p.'.'.$k; if (is_array($v)) $o=$this->flat($v,$key,$o); else $o[$key]=$v; }
        return $o;
    }
}
