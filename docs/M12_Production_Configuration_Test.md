# M12 production-configuration test report

## Execution environment

- Project: Rocket LMS Laravel application
- PHP: 8.1.34
- PHPUnit: 9.6.22
- Configuration: `phpunit.xml` forces `APP_ENV=testing`, `DB_CONNECTION=mysql`, and `DB_DATABASE=rocket_test`.
- Invocation: `APP_DEBUG=false vendor/bin/phpunit tests/Feature/M12 --no-coverage`
- Safety boundary: only the configured test database was targeted. No production database was used.

## Result

The suite did **not** pass. The final run reported `Tests: 121, Assertions: 0, Errors: 121`. Every test failed during application boot while the permission provider queried `sections`; PDO reported:

```text
SQLSTATE[HY000] [2002] Operation not permitted
SQL: select * from `sections`
```

This is an environment/network-access failure to the local MySQL service, before M12 assertions ran. It does not establish whether the M12 suite passes or fails on application behavior.

The independent schema validator unit test does run without the database and passed: `OK (3 tests, 5 assertions)`.

M13 regression command:

```bash
APP_DEBUG=false vendor/bin/phpunit tests/Feature/M13 --no-coverage
```

Result: `Tests: 54, Assertions: 67, Errors: 46`; the errors have the same database-connect failure during application boot. The test run therefore does not establish a regression pass.

## Production configuration evidence

- `At028EndToEndTest` no longer writes `APP_DEBUG=true` into process environment and does not bind `ImportValidationEngine` or a permissive fake uniqueness callback.
- The test no longer disables `SessionValidity`; it seeds the login-history row expected by that middleware.
- `M12ApiAcceptanceTest` sets Laravel's `app.debug` to `false` and uses the application's standard `ValidationEngine` container binding.
- The standard ValidationEngine syntax check passed. The database-dependent runtime assertions remain unverified until the isolated test DB is reachable.

## Next command on an authorized isolated test/staging database

From `Project/rocket`:

```bash
APP_DEBUG=false vendor/bin/phpunit tests/Feature/M12 --no-coverage
APP_DEBUG=false vendor/bin/phpunit tests/Feature/M13 --no-coverage
```

Confirm the PHPUnit configuration points to an isolated test database before running. Do not point it at production.
