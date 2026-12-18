<?php

namespace Tests\Feature\M4;

use App\Models\Role;
use App\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * Final authenticated functional verification of the five agreed M4 versioned
 * internal API endpoints. This is a verification harness only; it adds no
 * production code and changes no endpoint behaviour.
 *
 * A real Sanctum personal access token (not actingAs) is sent as a bearer
 * token so the full security chain runs: throttle, bearer authentication,
 * account-state gate and per-endpoint token ability.
 */
class M4AuthenticatedApiVerificationTest extends TestCase
{
    use RefreshDatabase;

    private string $token;

    /** @var array<int, array<string, mixed>> */
    private array $evidence = [];

    protected function setUp(): void
    {
        parent::setUp();

        $role = Role::firstOrCreate(['name' => 'admin'], ['caption' => 'Admin', 'created_at' => time()]);
        $user = User::forceCreate([
            'full_name' => 'M4 Functional Verification',
            'role_name' => 'admin',
            'role_id' => $role->id,
            'email' => 'm4-verification@example.test',
            'password' => bcrypt('verification-only'),
            'status' => 'active',
            'created_at' => time(),
        ]);

        $this->token = $user->createToken('m4-functional-verification', [
            'units:read', 'units:convert', 'preferences:read', 'preferences:write',
        ])->plainTextToken;
    }

    public function testAllFiveVersionedEndpointsWithAuthenticatedBearerToken(): void
    {
        $headers = [
            'Authorization' => 'Bearer ' . $this->token,
            'Accept' => 'application/json',
        ];

        // 1) GET /api/v1/units (ability: units:read)
        $units = $this->withHeaders($headers)->getJson('/api/v1/units');
        $units->assertOk()
            ->assertJsonPath('success', 1)
            ->assertJsonPath('status', 'retrieved')
            ->assertJsonStructure(['data' => ['categories', 'rounding_mode', 'max_batch_size']]);
        $this->record('GET', '/api/v1/units', $units);

        // 2) POST /api/v1/convert (ability: units:convert)
        $convert = $this->withHeaders($headers)->postJson('/api/v1/convert', [
            'value' => 10,
            'category' => 'length',
            'from' => 'cm',
            'to' => 'in',
        ]);
        $convert->assertOk()
            ->assertJsonPath('success', 1)
            ->assertJsonPath('status', 'converted')
            ->assertJsonPath('data.outcome', 'success')
            ->assertJsonPath('data.from_unit', 'cm')
            ->assertJsonPath('data.to_unit', 'in');
        $this->assertEqualsWithDelta(3.94, (float) $convert->json('data.value'), 0.001);
        $this->record('POST', '/api/v1/convert', $convert);

        // 3) POST /api/v1/convert/batch (ability: units:convert)
        $batch = $this->withHeaders($headers)->postJson('/api/v1/convert/batch', [
            'conversions' => [
                ['value' => 10, 'category' => 'mass', 'from' => 'kg', 'to' => 'lb'],
                ['value' => 100, 'category' => 'length', 'from' => 'cm', 'to' => 'in'],
            ],
        ]);
        $batch->assertOk()
            ->assertJsonPath('success', 1)
            ->assertJsonPath('status', 'converted')
            ->assertJsonPath('data.total', 2)
            ->assertJsonPath('data.succeeded', 2)
            ->assertJsonPath('data.failed', 0);
        $this->record('POST', '/api/v1/convert/batch', $batch);

        // 4) GET /api/v1/preferences (ability: preferences:read)
        $showPreferences = $this->withHeaders($headers)->getJson('/api/v1/preferences');
        $showPreferences->assertOk()
            ->assertJsonPath('success', 1)
            ->assertJsonPath('status', 'retrieved')
            ->assertJsonStructure(['data' => ['units', 'format', 'available_systems']]);
        $this->record('GET', '/api/v1/preferences', $showPreferences);

        // 5) PUT /api/v1/preferences (ability: preferences:write)
        $updatePreferences = $this->withHeaders($headers)->putJson('/api/v1/preferences', [
            'units' => ['length' => 'in'],
            'measurement_system' => 'imperial',
            'display_precision' => 2,
        ]);
        $updatePreferences->assertOk()
            ->assertJsonPath('success', 1)
            ->assertJsonPath('status', 'updated')
            ->assertJsonPath('data.units.length', 'in')
            ->assertJsonPath('data.format.measurement_system', 'imperial')
            ->assertJsonPath('data.format.display_precision', 2);
        $this->record('PUT', '/api/v1/preferences', $updatePreferences);

        $this->assertCount(5, $this->evidence);

        // Persist a machine-readable summary for the final verification report.
        $path = storage_path('app/m4-api-verification.json');
        if (! is_dir(dirname($path))) {
            mkdir(dirname($path), 0775, true);
        }
        file_put_contents($path, json_encode($this->evidence, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }

    private function record(string $method, string $uri, TestResponse $response): void
    {
        $json = $response->json();
        $text = json_encode($json, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $this->evidence[] = [
            'method' => $method,
            'endpoint' => $uri,
            'http_status' => $response->status(),
            'status' => $json['status'] ?? null,
            'success' => $json['success'] ?? null,
            'response_snippet' => strlen((string) $text) > 300 ? substr((string) $text, 0, 300) . '...' : $text,
        ];
    }
}
