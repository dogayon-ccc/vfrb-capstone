<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;
use Tests\TestCase as AppTestCase;

// The guard that stops Laravel tests from running against hosted or unnamed databases.
class TestDatabaseGuardTest extends TestCase
{
    public function test_the_ci_and_laragon_setups_are_accepted(): void
    {
        $this->assertNull(AppTestCase::databaseProblem('pgsql', 'vfrb_demo', ['127.0.0.1']));
        $this->assertNull(AppTestCase::databaseProblem('mysql', 'vfrb_demo', ['localhost']));
        $this->assertNull(AppTestCase::databaseProblem('pgsql', 'vfrb_test', ['127.0.0.1']));
        $this->assertNull(AppTestCase::databaseProblem('mysql', 'vfrb_test', ['::1']));
        $this->assertNull(AppTestCase::databaseProblem('mysql', 'vfrb_demo', ['']), 'a socket connection has no host');
        $this->assertNull(AppTestCase::databaseProblem('sqlite', ':memory:', []));
    }

    public function test_a_hosted_server_is_refused_even_when_the_database_name_matches(): void
    {
        $this->assertStringContainsString('local database server', (string) AppTestCase::databaseProblem('pgsql', 'vfrb_demo', ['aws-0-ap-southeast-1.pooler.supabase.com']));
        $this->assertNotNull(AppTestCase::databaseProblem('pgsql', 'vfrb_demo', ['127.0.0.1', 'db.example.com']), 'every read/write host is checked');
    }

    public function test_any_other_database_name_is_refused(): void
    {
        $this->assertNotNull(AppTestCase::databaseProblem('pgsql', 'postgres', ['127.0.0.1']));
        $this->assertNotNull(AppTestCase::databaseProblem('mysql', 'vfrb_db', ['127.0.0.1']));
        $this->assertNotNull(AppTestCase::databaseProblem('mysql', null, ['127.0.0.1']));
        $this->assertNotNull(AppTestCase::databaseProblem('sqlite', '/var/data/vfrb.sqlite', []));
    }
}
