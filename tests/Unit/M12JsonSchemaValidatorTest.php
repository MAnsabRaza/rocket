<?php

namespace Tests\Unit;

use App\Services\IsoCatalog\JsonSchemaValidator;
use PHPUnit\Framework\TestCase;

class M12JsonSchemaValidatorTest extends TestCase
{
    public function testRiskRegisterSchemaRejectsMissingRequiredProperty(): void
    {
        $errors = $this->validate([['risk_id' => 'R1', 'description' => 'desc', 'likelihood' => 3, 'impact' => 2, 'risk_level' => 'medium', 'status' => 'open']], 'plan_risk_register');
        $this->assertStringContainsString('owner is required', implode('; ', $errors));
    }

    public function testRiskRegisterSchemaRejectsOutOfRangeAndWrongTypeValues(): void
    {
        $errors = $this->validate([['risk_id' => 'R1', 'description' => 'desc', 'likelihood' => 6, 'impact' => '2', 'risk_score' => 12, 'risk_level' => 'high', 'owner' => 'QA', 'status' => 'open']], 'plan_risk_register');
        $this->assertStringContainsString('likelihood is above the maximum 5', implode('; ', $errors));
        $this->assertStringContainsString('impact must be of type integer', implode('; ', $errors));
    }

    public function testRiskRegisterSchemaRejectsInvalidNestedItemsAndUnknownProperties(): void
    {
        $errors = $this->validate([
            ['risk_id' => 'R1', 'description' => 'desc', 'likelihood' => 3, 'impact' => 2, 'risk_score' => 6, 'risk_level' => 'medium', 'owner' => 'QA', 'status' => 'open', 'unlisted' => true],
            'not-an-object',
        ], 'plan_risk_register');
        $joined = implode('; ', $errors);
        $this->assertStringContainsString('unlisted is not permitted', $joined);
        $this->assertStringContainsString('$[1] must be of type object', $joined);
    }

    private function validate(array $value, string $schemaName): array
    {
        $path = dirname(__DIR__, 2) . '/docs/schemas/' . $schemaName . '.json';
        $schema = json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
        $decodedValue = json_decode(json_encode($value, JSON_THROW_ON_ERROR), false, 512, JSON_THROW_ON_ERROR);
        return (new JsonSchemaValidator())->errors($decodedValue, $schema);
    }
}
