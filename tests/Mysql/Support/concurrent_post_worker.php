<?php

/**
 * 検証用MySQLへ、開始または入荷の POST を1回送る。親テストから別プロセスで呼ぶ。
 *
 * 引数1: JSON ファイルのパス。url・body・result_file は必須。hold_after と hold_file は任意。
 * hold_after が allocation なら引当保存のあと、receiving_line なら入荷明細作成のあと、確定前に合図して待つ。
 */

use App\Models\Receiving\ReceivingLine;
use App\Models\Yarn\YarnAllocation;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

$basePath = dirname(__DIR__, 3);
require $basePath.'/vendor/autoload.php';

$payloadPath = $argv[1] ?? '';
if ($payloadPath === '' || ! is_file($payloadPath)) {
    fwrite(STDERR, "payload file is required\n");
    exit(1);
}

$payload = json_decode((string) file_get_contents($payloadPath), true);
if (! is_array($payload)) {
    fwrite(STDERR, "payload is not JSON object\n");
    exit(1);
}

$app = require $basePath.'/bootstrap/app.php';
$console = $app->make(Illuminate\Contracts\Console\Kernel::class);
$console->bootstrap();

$app['config']->set('database.default', 'mysql');
$app['config']->set('database.connections.mysql.database', 'portfolio_verify');
$app['config']->set('database.connections.mysql.url', null);
DB::purge('mysql');
DB::reconnect('mysql');

$holdAfter = (string) ($payload['hold_after'] ?? '');
$holdFile = (string) ($payload['hold_file'] ?? '');
$holdMs = (int) ($payload['hold_ms'] ?? 4000);

if ($holdAfter === 'allocation') {
    YarnAllocation::saved(function () use ($holdFile, $holdMs): void {
        static $once = false;
        if ($once) {
            return;
        }
        $once = true;
        if ($holdFile !== '') {
            file_put_contents($holdFile, 'holding');
        }
        usleep($holdMs * 1000);
    });
}

if ($holdAfter === 'receiving_line') {
    ReceivingLine::created(function () use ($holdFile, $holdMs): void {
        static $once = false;
        if ($once) {
            return;
        }
        $once = true;
        if ($holdFile !== '') {
            file_put_contents($holdFile, 'holding');
        }
        usleep($holdMs * 1000);
    });
}

$request = Request::create(
    (string) $payload['url'],
    'POST',
    (array) ($payload['body'] ?? []),
);
$request->headers->set('Accept', 'text/html');

$http = $app->make(HttpKernel::class);
$response = $http->handle($request);

$session = $app['session']->driver();
file_put_contents((string) $payload['result_file'], json_encode([
    'status' => $response->getStatusCode(),
    'location' => $response->headers->get('Location'),
    'content' => $response->getContent(),
    'success' => $session->get('success'),
    'error' => $session->get('error'),
], JSON_UNESCAPED_UNICODE));

$http->terminate($request, $response);

exit(0);
