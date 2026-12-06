<?php

namespace Database\Seeders\M12;

use App\Models\FlinkISO\CatalogJsonSchema;
use App\Models\IsoCatalogField;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/** Stores the seven M11 JSON Schema 2020-12 documents verbatim. */
class JsonSchemaSeeder extends M12Seeder
{
    public function run(): void
    {
        $this->enter();

        $path = base_path('docs/M11_JSON_Schemas_v1.1.0.json');
        if (!is_file($path)) throw new RuntimeException('The frozen M11 JSON schema bundle is missing.');
        $bundle = json_decode((string) file_get_contents($path), true);
        if (!is_array($bundle) || !isset($bundle['field_schemas']) || count($bundle['field_schemas']) !== 7) {
            throw new RuntimeException('Expected exactly 7 JSON schemas in the frozen bundle.');
        }

        DB::transaction(function () use ($bundle): void {
            $created = 0;
            $updated = 0;

            foreach ($bundle['field_schemas'] as $schemaKey => $schema) {
                if (!is_array($schema)) throw new RuntimeException("JSON schema {$schemaKey} is not a valid document.");
                $field = IsoCatalogField::where('technical_key', $schemaKey)->first();
                if (!$field) throw new RuntimeException("JSON field {$schemaKey} must be seeded before its schema.");

                $urn = (string) ($schema['$id'] ?? '');
                $version = '1.0.0';
                if (preg_match('/:([0-9]+\.[0-9]+\.[0-9]+)$/', $urn, $m)) $version = $m[1];

                $row = CatalogJsonSchema::updateOrCreate(
                    ['schema_key' => $schemaKey],
                    [
                        'field_id' => $field->id,
                        'version' => $version,
                        'urn' => $urn ?: null,
                        'schema' => $schema,
                        'status' => 'active',
                    ]
                );
                $row->wasRecentlyCreated ? $created++ : $updated++;
            }

            $this->expect('iso_catalog_json_schemas', 7);
            $this->report('json_schemas', $created, $updated);
        });
    }
}
