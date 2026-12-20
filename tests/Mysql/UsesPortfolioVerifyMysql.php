<?php

namespace Tests\Mysql;

use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

/**
 * 検証用MySQL（portfolio_verify）へ接続し、通常の php artisan test には混ぜない。
 *
 * 開発用の portfolio には接続しない。印 mysql を付けたテストから使う。
 */
trait UsesPortfolioVerifyMysql
{
    /** 検証用データベース名。この名前以外ではマイグレーションを実行しない */
    private const VERIFY_DATABASE = 'portfolio_verify';

    /**
     * 接続先を検証用MySQLにしてから、アプリケーションを用意する。
     *
     * phpunit.xml の SQLite 設定は、このクラスでは使わない。
     *
     * @return Application 検証用DBを向いたアプリケーション
     */
    public function createApplication(): Application
    {
        $app = parent::createApplication();
        $app['config']->set('database.default', 'mysql');
        $app['config']->set('database.connections.mysql.database', self::VERIFY_DATABASE);
        $app['config']->set('database.connections.mysql.url', null);

        return $app;
    }

    /**
     * 検証用DBだけを使い、表を空の開始状態から作り直す。
     *
     * 同時実行のテストは別プロセスから同じ行を見るため、テスト本体のトランザクションには包まない。
     *
     * @return void 準備だけで、値は返さない
     */
    protected function setUp(): void
    {
        parent::setUp();
        $this->refreshVerifySchema();
    }

    /**
     * 検証用DBの表を空にして、やり直すときに使う。
     *
     * @return void 表を作り直すだけで、値は返さない
     */
    private function refreshVerifySchema(): void
    {
        $this->assertUsingVerifyDatabase();
        Artisan::call('migrate:fresh', ['--force' => true]);
        $this->assertUsingVerifyDatabase();
        DB::purge('mysql');
        DB::reconnect('mysql');
        $this->assertUsingVerifyDatabase();
    }

    /**
     * いまの接続が検証用DBであることを確認する。開発用には進めない。
     *
     * @return void 合否は PHPUnit のアサーションで判定する
     */
    private function assertUsingVerifyDatabase(): void
    {
        $this->assertSame('mysql', (string) config('database.default'));
        $name = (string) DB::connection()->getDatabaseName();
        $this->assertSame(self::VERIFY_DATABASE, $name);
        $this->assertNotSame('portfolio', $name);
    }
}
