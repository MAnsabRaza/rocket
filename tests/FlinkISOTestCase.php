<?php
namespace Tests;

use Illuminate\Contracts\Console\Kernel;
use PDO;

/** Isolates all M12 tests from the application's configured MySQL database. */
abstract class FlinkISOTestCase extends TestCase
{
    public function createApplication()
    {
        $database=tempnam(sys_get_temp_dir(),'flinkiso-tests-');
        $pdo=new PDO('sqlite:'.$database);
        $pdo->exec('CREATE TABLE sections (id INTEGER PRIMARY KEY AUTOINCREMENT, name VARCHAR(191), caption VARCHAR(191), type VARCHAR(32), section_group_id INTEGER)');
        $pdo->exec('CREATE TABLE settings (id INTEGER PRIMARY KEY AUTOINCREMENT, page VARCHAR(191), name VARCHAR(191), value TEXT)');
        $pdo->exec('CREATE TABLE setting_translations (id INTEGER PRIMARY KEY AUTOINCREMENT, setting_id INTEGER, locale VARCHAR(12), value TEXT)');
        $pdo->exec('CREATE TABLE group_users (id INTEGER PRIMARY KEY AUTOINCREMENT, user_id INTEGER, group_id INTEGER, created_at INTEGER)');
        $pdo=null;
        putenv('DB_CONNECTION=sqlite'); putenv('DB_DATABASE='.$database);
        $_ENV['DB_CONNECTION']='sqlite'; $_ENV['DB_DATABASE']=$database;
        $_SERVER['DB_CONNECTION']='sqlite'; $_SERVER['DB_DATABASE']=$database;
        register_shutdown_function(static function() use($database){ @unlink($database); });
        $app=require __DIR__.'/../bootstrap/app.php';
        $app->make(Kernel::class)->bootstrap();
        return $app;
    }
}
