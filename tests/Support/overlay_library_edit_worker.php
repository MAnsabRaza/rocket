<?php

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;

$root = dirname(__DIR__, 2);
putenv('APP_ENV=testing');
$_ENV['APP_ENV'] = 'testing';
$_SERVER['APP_ENV'] = 'testing';
require $root . '/vendor/autoload.php';
$app = require $root . '/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

$id = (int)($argv[1] ?? 0);
$mode = (string)($argv[2] ?? 'edit');
$ready = (string)($argv[3] ?? '');
$result = (string)($argv[4] ?? '');

try {
    DB::beginTransaction();
    DB::table('iso_content_workflows')->where('id', $id)->lockForUpdate()->first();
    file_put_contents($ready, 'library row locked');
    usleep(350000);

    $changes = ['updated_at' => now()];
    if ($mode === 'edit') {
        $changes['name'] = json_encode(['en' => 'Edited while overlay publication waited']);
        $changes['version'] = DB::raw('version + 1');
    } elseif ($mode === 'deactivate') {
        $changes['is_active'] = false;
    } elseif ($mode === 'soft-delete') {
        $changes['deleted_at'] = now();
    } else {
        throw new InvalidArgumentException('Unknown library mutation mode.');
    }

    DB::table('iso_content_workflows')->where('id', $id)->update($changes);
    DB::commit();
    file_put_contents($result, 'ok');
    exit(0);
} catch (Throwable $e) {
    while (DB::transactionLevel() > 0) DB::rollBack();
    file_put_contents($result, $e::class . ': ' . $e->getMessage());
    fwrite(STDERR, $e::class . ': ' . $e->getMessage());
    exit(1);
}
