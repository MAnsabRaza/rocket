# M11 JSON field schemas — v1.0.0

These seven files define the expected structure of the JSON fields in
`docs/M11_Field_Dictionary_v1.4.csv`. They close Point 9 item 5.

| Schema | Field | ISO reference |
|---|---|---|
| `ctx_interest_party_register.json` | Interested party register | ISO 9001:2026 clause 4.2 |
| `lead_roles_responsibilities.json` | Leadership roles and responsibilities | ISO 9001:2026 clause 5.3 |
| `plan_risk_register.json` | Risk register | ISO 9001:2026 clause 6.1 |
| `plan_opportunity_register.json` | Opportunity register | ISO 9001:2026 clause 6.1 |
| `res_infrastructure_list.json` | Infrastructure list | ISO 9001:2026 clause 7.1.3 |
| `aud_audit_findings.json` | Audit findings | ISO 9001:2026 clause 9.2 |
| `mgmt_decisions.json` | Management review decisions | ISO 9001:2026 clause 9.3 |

## Contract

- Dialect: JSON Schema 2020-12 (`$schema: https://json-schema.org/draft/2020-12/schema`).
- Top level: an array of objects. An empty array is valid.
- Maximum: 1,000 rows (`maxItems: 1000`).
- Size limit: 1 MB (1,048,576 bytes), enforced by VR-023 before schema validation.
- Unknown properties are rejected (`additionalProperties: false`).
- Dates use `YYYY-MM-DD`; timestamps use `YYYY-MM-DD HH:MM:SS`.
- Enum values are the canonical English keys; the UI translates the labels.

## Versioning

Each schema is versioned independently. The field dictionary records the version
in `validation_parameters` as `VR-023.schema_version` (currently `1.0.0`) and the
path as `VR-023.schema_ref` (for example `schemas/plan_risk_register.json`).
A breaking change requires a new schema version and a new `$id`; additive
optional properties may keep the same version.

## Validation

```bash
# Structural check of every schema (requires jsonschema)
python3 - <<'PY'
import glob, json
from jsonschema import Draft202012Validator
for path in glob.glob('docs/schemas/*.json'):
    Draft202012Validator.check_schema(json.load(open(path)))
    print('OK', path)
PY
```

The end-to-end Point 9 check is `docs/tools/validate_m11_v14.py`.
