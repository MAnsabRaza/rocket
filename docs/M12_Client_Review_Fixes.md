# M12 client review fixes

## Scope and status

Implemented the M12 code changes corresponding to the 11 review findings. The M12/M13 acceptance suites could not reach application tests in this environment because PHPUnit's MySQL connection is blocked (`SQLSTATE[HY000] [2002] Operation not permitted`). Therefore this change set is **not signed off as fully accepted**. No production database was accessed.

## Findings and code changes

| # | Finding | Change |
|---|---|---|
| 1 | VR-015 organization timezone placeholder | `ValidationEngine` resolves both placeholder spellings through `getGeneralSettings('default_time_zone')`, with configured application timezone fallback. The import engine delegates to the same standard implementation. |
| 2 | Undefined VR-007/015/021 closure variables | VR-007 captures precision; VR-015 captures format; VR-021 defines and captures format. |
| 3 | Validation exception rendered as 500 | `Handler` returns a JSON 422 envelope for API/JSON validation exceptions before the legacy catch-all. |
| 4 | AT-028 test bypassed production path | Removed debug environment mutation, removed `ImportValidationEngine` replacement, stopped bypassing `SessionValidity`, and used persisted permissions plus a real login-history row. The uniqueness resolver is the application container binding. |
| 5 | VR-028 integer truncation | Numeric calculated values use exact float comparison; likelihood and impact reject fractional values and out-of-range values. |
| 6 | Invalid register rows silently filtered | Register parsing now rejects invalid JSON, non-array registers, and non-object list entries with validation errors. |
| 7 | VR-023 schema constraints incomplete | Added schema validation for the M11 schema keyword set used by catalog files, including required fields, types, ranges, nested items, formats, conditional/allOf constraints, and additional-property rejection. Active DB schema is preferred; declared file schema is fallback. Unknown schema keywords fail closed. |
| 8 | Raw fields merged back after validation | Repository rejects fields absent from the active catalog and persists only values present in validation output. |
| 9 | Workflow re-check absent at approve/publish | Both operations revalidate calculated register values while holding the record lock, before transition/version creation. |
| 10 | Rollback lacked scope query | Rollback fetches/locks the target through `scopedQuery` with rollback ability before checking version ownership. |
| 11 | REST API acceptance path missing | Added authenticated `POST /api/v1/records` and `PATCH /api/v1/records/{id}` routes, controller actions, and four acceptance cases covering valid and invalid VR-028 payloads. |

## Evidence available

- PHP syntax checks passed for `ValidationEngine.php`, `JsonSchemaValidator.php`, `IsoRecordController.php`, `api_v1_records.php`, `At028EndToEndTest.php`, and `M12ApiAcceptanceTest.php`.
- The isolated schema validator suite passed: `OK (3 tests, 5 assertions)`.
- API acceptance assertions explicitly set Laravel `app.debug=false` and exercise the standard container `ValidationEngine` through the real API routes and `RecordRepository`.
- Full suite run output and environment details are in [M12_Production_Configuration_Test.md](M12_Production_Configuration_Test.md).
- Endpoint matrix is in [M12_API_Acceptance_Coverage.md](M12_API_Acceptance_Coverage.md).

## Remaining acceptance work

Run M12 and M13 against a reachable isolated staging/test database. The current run failed before tests could exercise product behavior. Consequently no green regression result or 100% acceptance claim is made. See the test report for edge cases and exact commands.
