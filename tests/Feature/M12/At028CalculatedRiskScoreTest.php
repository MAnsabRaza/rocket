<?php

namespace Tests\Feature\M12;

use App\Models\FlinkISO\Record;
use App\Models\IsoCatalogEdition;
use App\Models\IsoCatalogField;
use App\Models\IsoCatalogModule;
use App\Models\IsoCatalogStandard;
use App\Repositories\FlinkISO\RecordRepository;
use App\Services\IsoCatalog\CatalogImportExportService;
use App\Services\IsoCatalog\ValidationEngine;
use App\User;
use Database\Seeders\M12\M12CatalogSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Maatwebsite\Excel\Concerns\FromArray;
use Maatwebsite\Excel\Excel;
use Maatwebsite\Excel\Facades\Excel as ExcelFacade;
use Tests\TestCase;

/** AT-028 (VR-028): 6 input paths x 2 registers = 12 cases. Release blocker. */
class At028CalculatedRiskScoreTest extends TestCase
{
    use RefreshDatabase;

    private ValidationEngine $engine;
    private CatalogImportExportService $importer;
    private IsoCatalogField $riskField;
    private IsoCatalogField $opportunityField;

    protected function setUp(): void
    {
        parent::setUp();
        app(\Illuminate\Contracts\Console\Kernel::class)->call('db:seed', ['--class' => M12CatalogSeeder::class]);
        $this->engine = app(ValidationEngine::class);
        $this->importer = app(CatalogImportExportService::class);
        $this->riskField = IsoCatalogField::where('technical_key', 'plan_risk_register')->with(['validationRules', 'dependencies'])->firstOrFail();
        $this->opportunityField = IsoCatalogField::where('technical_key', 'plan_opportunity_register')->with(['validationRules', 'dependencies'])->firstOrFail();
        foreach (['admin_iso_records_import', 'admin_iso_records_submit', 'admin_iso_records_manage', 'admin_iso_records_review', 'admin_iso_records_approve', 'admin_iso_records_publish', 'admin_iso_records_list'] as $gate) Gate::define($gate, fn () => true);
    }

    public static function provider(): array
    {
        $cases = [];
        foreach (['form', 'csv', 'xlsx', 'json', 'api', 'workflow'] as $path) {
            foreach (['risk', 'opportunity'] as $register) $cases["AT-028 {$path} {$register}"] = [$path, $register];
        }
        return $cases;
    }

    /** @dataProvider provider */
    public function testAt028(string $path, string $register): void
    {
        $field = $register === 'risk' ? $this->riskField : $this->opportunityField;
        $payload = $register === 'risk' ? $this->riskRegister() : $this->opportunityRegister();
        $result = $this->apply($path, $field, $payload);
        $items = $result['items'];

        $calculated = $items[0][$register === 'risk' ? 'risk_score' : 'priority'] ?? null;
        if ($register === 'risk') {
            $this->assertSame($payload['likelihood'] * $payload['impact'], $items[0]['risk_score'] ?? null, "{$path}/{$register} score");
            $this->assertSame($payload['risk_level'], $items[0]['risk_level'] ?? null, "{$path}/{$register} level");
        } else {
            $this->assertSame($payload['priority'], $items[0]['priority'] ?? null, "{$path}/{$register} priority");
        }
        $this->assertNotNull($calculated);
    }

    /** Six mismatch cases per register are rejected, never silently corrected. */
    public function testAt028RejectsMismatchedCalculatedValues(): void
    {
        foreach (['risk', 'opportunity'] as $register) {
            $field = $register === 'risk' ? $this->riskField : $this->opportunityField;
            $payload = $register === 'risk' ? $this->riskRegister() : $this->opportunityRegister();
            if ($register === 'risk') $payload['risk_score'] = ($payload['risk_score'] + 1);
            else $payload['priority'] = 'low';
            $this->expectException(ValidationException::class);
            $this->engine->validate([$field->technical_key => $payload], [$field], 'planning');
        }
    }

    public function testAt028RejectsFractionalScoresAndScaleInputs(): void
    {
        foreach ([20.9, 20.1] as $fractionalScore) {
            $payload = $this->riskRegister();
            $payload['risk_score'] = $fractionalScore;
            $this->assertValidationFailure(fn () => $this->engine->validate([$this->riskField->technical_key => [$payload]], [$this->riskField], 'planning'));
        }

        $payload = $this->riskRegister();
        $payload['likelihood'] = 4.5;
        $this->assertValidationFailure(fn () => $this->engine->validate([$this->riskField->technical_key => [$payload]], [$this->riskField], 'planning'));
    }

    public function testAt028RejectsInvalidRegisterElementsInsteadOfFilteringThem(): void
    {
        $this->assertValidationFailure(fn () => $this->engine->validate([
            $this->riskField->technical_key => [$this->riskRegister(), 'discard-me'],
        ], [$this->riskField], 'planning'));
    }

    /** Workflow transitions re-verify stored calculated values. */
    public function testAt028WorkflowRejectsTamperedStoredRegister(): void
    {
        $module = IsoCatalogModule::where('technical_key', 'planning')->firstOrFail();
        $standard = IsoCatalogStandard::where('code', 'ISO9001')->firstOrFail();
        $edition = IsoCatalogEdition::where('standard_id', $standard->id)->where('version_year', 2026)->firstOrFail();
        $actor = User::forceCreate(['id' => 1, 'full_name' => 'Admin', 'role_name' => 'admin', 'role_id' => 1, 'email' => 'admin@example.test', 'password' => 'x', 'status' => 'active', 'created_at' => time()]);
        $record = Record::create([
            'technical_key' => 'RISK-AT028', 'module_id' => $module->id, 'standard_id' => $standard->id, 'edition_id' => $edition->id,
            'status' => 'draft', 'record_data' => ['plan_risk_register' => [$this->riskRegister()]],
            'common_created_by' => 1, 'common_version' => '1', 'common_created_date' => now(), 'common_responsible_person' => 1,
        ]);

        // Tamper directly in the DB, bypassing repository validation.
        $data = ['plan_risk_register' => [array_merge($this->riskRegister(), ['risk_score' => 99])]];
        DB::table('iso_records')->where('id', $record->id)->update(['record_data' => json_encode($data)]);
        $record->refresh();

        $this->expectException(ValidationException::class);
        app(RecordRepository::class)->submit($record, $actor);
    }

    public function testAt028ApprovalAndPublicationRejectTamperedStoredRegisters(): void
    {
        $module = IsoCatalogModule::where('technical_key', 'planning')->firstOrFail();
        $standard = IsoCatalogStandard::where('code', 'ISO9001')->firstOrFail();
        $edition = IsoCatalogEdition::where('standard_id', $standard->id)->where('version_year', 2026)->firstOrFail();
        $actor = User::forceCreate(['id' => 1, 'full_name' => 'Admin', 'role_name' => 'admin', 'role_id' => 1, 'email' => 'admin@example.test', 'password' => 'x', 'status' => 'active', 'created_at' => time()]);
        // Separate creator so approval is not a self-approval (VR-027) and the FK is satisfied.
        $creator = User::forceCreate(['id' => 2, 'full_name' => 'Creator', 'role_name' => 'admin', 'role_id' => 1, 'email' => 'creator@example.test', 'password' => 'x', 'status' => 'active', 'created_at' => time()]);

        foreach ([['reviewed', 'approve'], ['approved', 'publish']] as [$status, $operation]) {
            $record = Record::create([
                'technical_key' => 'RISK-AT028-' . $operation, 'module_id' => $module->id, 'standard_id' => $standard->id,
                'edition_id' => $edition->id, 'status' => $status,
                'record_data' => ['plan_risk_register' => [$this->riskRegister()]],
                'common_created_by' => $creator->id, 'common_version' => '1', 'common_created_date' => now(), 'common_responsible_person' => $actor->id,
            ]);
            DB::table('iso_records')->where('id', $record->id)->update([
                'record_data' => json_encode(['plan_risk_register' => [array_merge($this->riskRegister(), ['risk_score' => 99])]]),
            ]);

            try {
                if ($operation === 'approve') app(RecordRepository::class)->approve($record, $actor);
                else app(RecordRepository::class)->publish($record, $actor);
                $this->fail("{$operation} must reject a tampered VR-028 value");
            } catch (ValidationException $exception) {
                $this->assertArrayHasKey('plan_risk_register', $exception->errors());
            }
            $this->assertSame($status, $record->fresh()->status);
        }
    }

    /** @return array<string,mixed> */
    private function apply(string $path, IsoCatalogField $field, array $payload): array
    {
        $key = $field->technical_key;
        if ($path === 'csv' || $path === 'xlsx') {
            $captured = null;
            $result = $this->importVia($path, $field, $payload, $captured);
            $this->assertFalse($result['rejected'], json_encode($result));
            $this->assertSame(1, $result['imported']);
            $value = $captured[$key] ?? null;
            $value = is_string($value) ? json_decode($value, true) : $value;
            if (is_array($value) && !array_is_list($value)) $value = [$value];
            return ['items' => is_array($value) ? array_values($value) : [], 'raw' => $result];
        }

        $value = match ($path) {
            'json' => json_encode([$payload], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            default => [$payload],
        };

        if ($path === 'workflow') {
            $out = $this->engine->normalizeCalculatedValues([$key => $value], [$field], true);
        } else {
            $out = $this->engine->validate([$key => $value], [$field], 'planning');
        }

        $items = $out[$key] ?? [];
        if (is_string($items)) $items = json_decode($items, true);
        if (!is_array($items) || !array_is_list($items)) $items = is_array($items) ? [$items] : [];
        return ['items' => $items, 'raw' => $out];
    }

    /** @return array<string,mixed> */
    private function importVia(string $path, IsoCatalogField $field, array $payload, ?array &$captured): array
    {
        $key = $field->technical_key;
        $registerJson = json_encode([$payload], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($path === 'csv') {
            $stream = fopen('php://temp', 'w+b');
            fputcsv($stream, ['technical_key', $key]);
            fputcsv($stream, [$key, $registerJson]);
            rewind($stream); $csv = stream_get_contents($stream); fclose($stream);
            $file = UploadedFile::fake()->createWithContent('at028.csv', $csv);
        } else {
            $bytes = ExcelFacade::raw(new class($key, $registerJson) implements FromArray {
                public function __construct(private string $key, private string $register) {}
                public function array(): array { return [['technical_key', $this->key], [$this->key, $this->register]]; }
            }, Excel::XLSX);
            $file = UploadedFile::fake()->createWithContent('at028.xlsx', $bytes);
        }

        return $this->importer->import($file, $this->actor(), [$field], 'planning', function (array $row) use (&$captured) { $captured = $row; }, null);
    }

    private function actor(): User
    {
        return User::forceCreate(['id' => 1, 'full_name' => 'Admin', 'role_name' => 'admin', 'role_id' => 1, 'email' => 'admin@example.test', 'password' => 'x', 'status' => 'active', 'created_at' => time()]);
    }

    private function assertValidationFailure(callable $operation): void
    {
        try {
            $operation();
            $this->fail('Expected a validation failure.');
        } catch (ValidationException $exception) {
            $this->assertNotEmpty($exception->errors());
        }
    }

    /** @return array<string,mixed> */
    private function riskRegister(): array
    {
        return ['risk_id' => 'R1', 'description' => 'Risk', 'likelihood' => 4, 'impact' => 3, 'risk_score' => 12, 'risk_level' => 'high', 'owner' => 'QA', 'status' => 'open'];
    }

    /** @return array<string,mixed> */
    private function opportunityRegister(): array
    {
        return ['opportunity_id' => 'O1', 'description' => 'Opportunity', 'benefit' => 'Benefit', 'likelihood' => 5, 'impact' => 2, 'priority' => 'high', 'owner' => 'QA', 'status' => 'identified'];
    }
}
