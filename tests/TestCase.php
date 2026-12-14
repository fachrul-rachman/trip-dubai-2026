<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use RuntimeException;

abstract class TestCase extends BaseTestCase
{
    protected function useTripPostgres(): void
    {
        $port = getenv('TRIP_TEST_PGSQL_PORT');

        if ($port === false || $port === '') {
            $this->markTestSkipped('Set TRIP_TEST_PGSQL_PORT for a disposable loopback PostgreSQL instance.');
        }

        if (! ctype_digit($port) || (int) $port <= 1024 || (int) $port > 65535 || (int) $port === 5432) {
            throw new RuntimeException('Use a dedicated test port on loopback.');
        }

        $connection = [
            'driver' => 'pgsql',
            'host' => '127.0.0.1',
            'port' => (int) $port,
            'database' => 'trip_amg_test',
            'username' => 'trip_test',
            'password' => '',
            'charset' => 'utf8',
            'search_path' => 'public',
        ];

        config([
            'database.connections.trip_test' => $connection,
            'database.connections.trip_competitor' => $connection,
            'app.key' => 'base64:'.base64_encode(random_bytes(32)),
            'trip.identity_index_key' => base64_encode(random_bytes(32)),
        ]);
        app()->forgetInstance('encrypter');
        Crypt::clearResolvedInstance('encrypter');
        DB::setDefaultConnection('trip_test');

        $this->assertSame(0, Artisan::call('migrate', ['--database' => 'trip_test']));
        DB::beginTransaction();
        $this->beforeApplicationDestroyed(function (): void {
            DB::connection('trip_test')->rollBack();
            DB::disconnect('trip_competitor');
            DB::disconnect('trip_test');
        });
    }
}
