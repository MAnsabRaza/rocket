<?php

use App\Models\IsoOverlay;
use App\Models\IsoOverlayVersion;
use App\Services\IsoOverlay\OverlayService;
use Illuminate\Contracts\Console\Kernel;

$root = dirname(__DIR__, 2);
putenv('APP_ENV=testing');
$_ENV['APP_ENV'] = 'testing';
$_SERVER['APP_ENV'] = 'testing';

require $root . '/vendor/autoload.php';
$app = require $root . '/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

$overlayId = (int)($argv[1] ?? 0);
$targetId = (int)($argv[2] ?? 0);
$readyFile = $argv[3] ?? '';
$resultFile = $argv[4] ?? '';

try {
    file_put_contents($readyFile, 'attempting rollback');
    app(OverlayService::class)->rollback(
        IsoOverlay::findOrFail($overlayId),
        IsoOverlayVersion::findOrFail($targetId)
    );
    file_put_contents($resultFile, 'ok');
    exit(0);
} catch (Throwable $e) {
    file_put_contents($resultFile, $e::class . ': ' . $e->getMessage());
    fwrite(STDERR, $e::class . ': ' . $e->getMessage());
    exit(1);
}
