# M12 REST API acceptance coverage

## Endpoint matrix

| Case | Request | Expected | Test |
|---|---|---|---|
| API1 | `POST /api/v1/records`, `risk_score=19` when expected is 20 | 422 validation response | `testPostRejectsCalculatedRiskScoreMismatchWith422` |
| API2 | `PATCH /api/v1/records/{id}`, `risk_score=19` when expected is 20 | 422 validation response | `testPatchRejectsCalculatedRiskScoreMismatchWith422` |
| API3 | `POST /api/v1/records`, valid likelihood 4 × impact 5 = score 20 | 201 created | `testPostPersistsValidRecordThroughStandardValidationEngine` |
| API4 | `PATCH /api/v1/records/{id}`, valid likelihood 3 × impact 4 = score 12 | 200 updated | `testPatchPersistsValidRecordThroughStandardValidationEngine` |

Tests use `tests/Feature/M12/M12ApiAcceptanceTest.php`, authenticate through Sanctum with `iso:write`, retain the API middleware stack, set `app.debug=false`, and send requests to the actual REST routes declared in `routes/api_v1_records.php`. The routes call the standard `RecordRepository` and application `ValidationEngine` binding.

## Current execution status

The file passes `php -l`. Runtime status is **blocked/unverified** because the full M12 run failed to connect to the isolated MySQL test service before app tests initialized (`SQLSTATE[HY000] [2002] Operation not permitted`). See [M12_Production_Configuration_Test.md](M12_Production_Configuration_Test.md). Run the M12 suite in the authorized isolated test/staging environment to obtain the HTTP assertions and response output.
