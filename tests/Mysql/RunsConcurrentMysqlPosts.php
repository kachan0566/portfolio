<?php

namespace Tests\Mysql;

use Illuminate\Support\Facades\DB;
use Symfony\Component\Process\Process;

/**
 * 検証用MySQLへ、別プロセスの POST を重ねる。先行の確定前に後続が待ったかを見る。
 */
trait RunsConcurrentMysqlPosts
{
    /**
     * 先行 POST を確定前で止め、後続を重ねて LOCK WAIT を確認する。
     *
     * 確認できなければその回は無効（saw_wait が false）。呼び出し側でやり直す。
     *
     * @param  array<string, mixed>  $firstPayload  url・body・hold_after
     * @param  array<string, mixed>  $secondPayload  url・body。hold は付けない
     * @return array{
     *     saw_wait: bool,
     *     first: array<string, mixed>,
     *     second: array<string, mixed>
     * }  両方の応答と、待機を見たかどうか
     */
    private function runOverlappingPosts(array $firstPayload, array $secondPayload): array
    {
        $dir = sys_get_temp_dir();
        $holdFile = $dir.'/nf-hold-'.bin2hex(random_bytes(8));
        $firstResult = $dir.'/nf-first-'.bin2hex(random_bytes(8)).'.json';
        $secondResult = $dir.'/nf-second-'.bin2hex(random_bytes(8)).'.json';
        $firstPayloadFile = $dir.'/nf-first-payload-'.bin2hex(random_bytes(8)).'.json';
        $secondPayloadFile = $dir.'/nf-second-payload-'.bin2hex(random_bytes(8)).'.json';

        $firstPayload['hold_file'] = $holdFile;
        $firstPayload['hold_ms'] = $firstPayload['hold_ms'] ?? 4000;
        $firstPayload['result_file'] = $firstResult;
        $secondPayload['result_file'] = $secondResult;
        unset($secondPayload['hold_after'], $secondPayload['hold_file']);

        file_put_contents($firstPayloadFile, json_encode($firstPayload));
        file_put_contents($secondPayloadFile, json_encode($secondPayload));

        $first = $this->startWorker($firstPayloadFile);
        $second = null;

        try {
            $this->waitUntilFileContains($holdFile, 'holding', 8.0, $first);

            $second = $this->startWorker($secondPayloadFile);
            $sawWait = $this->waitForLockWait(3.0);

            $first->wait();
            $second->wait();

            return [
                'saw_wait' => $sawWait,
                'first' => $this->readWorkerResult($firstResult, $first),
                'second' => $this->readWorkerResult($secondResult, $second),
            ];
        } finally {
            $first->stop(1);
            if ($second instanceof Process) {
                $second->stop(1);
            }
            foreach ([$holdFile, $firstResult, $secondResult, $firstPayloadFile, $secondPayloadFile] as $path) {
                if (is_file($path)) {
                    @unlink($path);
                }
            }
        }
    }

    /**
     * ワーカープロセスを1つ始める。接続先は検証用MySQLにする。
     *
     * @param  string  $payloadPath  JSON のパス
     * @return Process  開始済みのプロセス
     */
    private function startWorker(string $payloadPath): Process
    {
        $process = new Process(
            [PHP_BINARY, base_path('tests/Mysql/Support/concurrent_post_worker.php'), $payloadPath],
            base_path(),
            $this->workerEnv(),
        );
        $process->setTimeout(30);
        $process->start();

        return $process;
    }

    /**
     * 子プロセスが検証用MySQLを使うための環境変数を返す。
     *
     * PHPUnit の SQLite 設定は上書きする。開発用の portfolio は使わない。
     *
     * @return array<string, string>  子プロセスへ渡す環境
     */
    private function workerEnv(): array
    {
        $env = [];
        foreach (getenv() as $key => $value) {
            $env[(string) $key] = (string) $value;
        }
        foreach ($_ENV as $key => $value) {
            if (is_string($value)) {
                $env[(string) $key] = $value;
            }
        }
        $env['DB_CONNECTION'] = 'mysql';
        $env['DB_DATABASE'] = 'portfolio_verify';
        $env['APP_ENV'] = 'testing';
        $env['APP_KEY'] = (string) config('app.key');
        unset($env['DB_URL']);

        return $env;
    }

    /**
     * 合図ファイルに指定の文字列が入るまで待つ。
     *
     * @param  string  $path  合図ファイル
     * @param  string  $needle  入っていてほしい文字列
     * @param  float  $seconds  上限秒
     * @param  Process  $process  先行プロセス。先に落ちたら打ち切る
     * @return void  届かなければ例外
     */
    private function waitUntilFileContains(string $path, string $needle, float $seconds, Process $process): void
    {
        $deadline = microtime(true) + $seconds;
        while (microtime(true) < $deadline) {
            if (is_file($path) && str_contains((string) file_get_contents($path), $needle)) {
                return;
            }
            if (! $process->isRunning()) {
                $this->fail(
                    '先行プロセスが合図の前に終了した: '.$process->getErrorOutput().$process->getOutput()
                );
            }
            usleep(50000);
        }

        $this->fail('先行の保存確定前の合図に届かなかった');
    }

    /**
     * 後続がロック待ちになったかを、短い時間だけ見る。
     *
     * @param  float  $seconds  上限秒
     * @return bool  LOCK WAIT を見たら true。見なければその回は無効
     */
    private function waitForLockWait(float $seconds): bool
    {
        $deadline = microtime(true) + $seconds;
        while (microtime(true) < $deadline) {
            if ($this->lockWaitCount() > 0) {
                return true;
            }
            usleep(50000);
        }

        return false;
    }

    /**
     * いまロック待ちのトランザクション数を返す。
     *
     * @return int  LOCK WAIT の件数
     */
    private function lockWaitCount(): int
    {
        $trx = DB::selectOne(
            'SELECT COUNT(*) AS c FROM information_schema.innodb_trx WHERE trx_state = ?',
            ['LOCK WAIT'],
        );
        $fromTrx = (int) ($trx->c ?? 0);
        if ($fromTrx > 0) {
            return $fromTrx;
        }

        $locks = DB::selectOne('SELECT COUNT(*) AS c FROM performance_schema.data_lock_waits');

        return (int) ($locks->c ?? 0);
    }

    /**
     * ワーカーが書いた応答 JSON を読む。
     *
     * @param  string  $path  結果ファイル
     * @param  Process  $process  ワーカー
     * @return array<string, mixed>  status・location・content・success・error
     */
    private function readWorkerResult(string $path, Process $process): array
    {
        if ($process->getExitCode() !== 0) {
            $this->fail(
                'ワーカーが失敗した: '.$process->getErrorOutput().$process->getOutput()
            );
        }
        if (! is_file($path)) {
            $this->fail('ワーカーの結果ファイルが無い');
        }

        $decoded = json_decode((string) file_get_contents($path), true);
        $this->assertIsArray($decoded);

        return $decoded;
    }
}
