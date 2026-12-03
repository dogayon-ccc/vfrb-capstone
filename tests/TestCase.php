<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\DB;

abstract class TestCase extends BaseTestCase
{
    // CI uses a local PostgreSQL service (vfrb_demo) and developers use vfrb_test or the Laragon vfrb_demo.
    private const TEST_DATABASES = ['vfrb_test', 'vfrb_demo'];

    private const LOCAL_HOSTS = ['127.0.0.1', 'localhost', '::1'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertTestDatabase();
    }

    /** Why this connection must not run tests, or null when it is a local test database. Never includes credentials. */
    public static function databaseProblem(string $driver, ?string $database, array $hosts): ?string
    {
        if ($driver === 'sqlite') {
            return $database === ':memory:' ? null : 'SQLite tests must use :memory:.';
        }
        if (! in_array($database, self::TEST_DATABASES, true)) {
            return 'Tests run only against a database named '.implode(' or ', self::TEST_DATABASES).", not '{$database}'.";
        }
        foreach ($hosts as $host) {
            if (is_string($host) && $host !== '' && ! in_array(strtolower($host), self::LOCAL_HOSTS, true)) {
                return "Tests run only against a local database server (127.0.0.1 or localhost), not '{$host}'.";
            }
        }

        return null;
    }

    protected function assertTestDatabase(): void
    {
        $conn = DB::connection();
        $cfg = $conn->getConfig();
        $hosts = array_merge((array) ($cfg['host'] ?? []), (array) ($cfg['read']['host'] ?? []), (array) ($cfg['write']['host'] ?? []));
        $problem = self::databaseProblem((string) $conn->getDriverName(), $conn->getDatabaseName(), $hosts);

        $this->assertNull($problem, (string) $problem);
    }
}
