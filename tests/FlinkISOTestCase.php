<?php
namespace Tests;

use Illuminate\Contracts\Console\Kernel;
use PDO;

/**
 * Isolates all M12 tests from the application's configured MySQL database.
 *
 * phpdotenv treats variables it loaded from .env.testing as "safe to
 * overwrite" on every later boot. DB_DATABASE is forced in phpunit.xml so
 * phpdotenv never claims it, and this test case restores the previous values
 * after each test to keep the MySQL-backed tests on rocket_test.
 */
abstract class FlinkISOTestCase extends TestCase
{
    private ?string $previousConnection = null;
    private ?string $previousDatabase = null;

    public function createApplication()
    {
        $this->previousConnection = $this->readEnv('DB_CONNECTION');
        $this->previousDatabase = $this->readEnv('DB_DATABASE');

        $database=tempnam(sys_get_temp_dir(),'flinkiso-tests-');
        $pdo=new PDO('sqlite:'.$database);
        $pdo->exec('CREATE TABLE sections (id INTEGER PRIMARY KEY AUTOINCREMENT, name VARCHAR(191), caption VARCHAR(191), type VARCHAR(32), section_group_id INTEGER)');
        $pdo->exec('CREATE TABLE settings (id INTEGER PRIMARY KEY AUTOINCREMENT, page VARCHAR(191), name VARCHAR(191), value TEXT)');
        $pdo->exec('CREATE TABLE setting_translations (id INTEGER PRIMARY KEY AUTOINCREMENT, setting_id INTEGER, locale VARCHAR(12), value TEXT)');
        $pdo->exec('CREATE TABLE group_users (id INTEGER PRIMARY KEY AUTOINCREMENT, user_id INTEGER, group_id INTEGER, created_at INTEGER)');
        $pdo=null;
        $this->writeEnv('DB_CONNECTION','sqlite');
        $this->writeEnv('DB_DATABASE',$database);
        register_shutdown_function(static function() use($database){ @unlink($database); });

        $app=require __DIR__.'/../bootstrap/app.php';
        $app->make(Kernel::class)->bootstrap();

        // Belt and braces: pin the resolved config even if an env file managed
        // to slip a different database name in during bootstrap.
        $app['config']->set('database.default', 'sqlite');
        $app['config']->set('database.connections.sqlite.database', $database);

        return $app;
    }

    protected function tearDown(): void
    {
        $this->restoreEnv('DB_CONNECTION', $this->previousConnection);
        $this->restoreEnv('DB_DATABASE', $this->previousDatabase);

        parent::tearDown();
    }

    private function readEnv(string $key): ?string
    {
        foreach ([$_SERVER[$key] ?? null, $_ENV[$key] ?? null, getenv($key)] as $value) {
            if ($value !== null && $value !== false) {
                return (string) $value;
            }
        }

        return null;
    }

    private function writeEnv(string $key, string $value): void
    {
        putenv($key.'='.$value);
        $_ENV[$key]=$value;
        $_SERVER[$key]=$value;
    }

    private function restoreEnv(string $key, ?string $value): void
    {
        if ($value === null) {
            putenv($key);
            unset($_ENV[$key], $_SERVER[$key]);

            return;
        }

        $this->writeEnv($key, $value);
    }
}
