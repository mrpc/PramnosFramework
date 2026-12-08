<?php

declare(strict_types=1);

namespace Pramnos\Tests\Integration\Html;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Pramnos\Database\Database;
use Pramnos\Database\Grammar\Grammar;
use Pramnos\Database\Grammar\PostgreSQLGrammar;
use Pramnos\Database\QueryBuilder;
use Pramnos\Framework\Factory;
use Pramnos\Html\Datatable\Datasource;

/**
 * `$groupBy` on more than one column counts groups the same way on every database.
 *
 * `COUNT(DISTINCT a, b)` — comma-separated, no parentheses — is a MySQL extension: standard SQL
 * has no such form, so PostgreSQL reads it as a call to a `count(a_type, b_type)` function, which
 * does not exist, and the count query fails outright (not merely a wrong number — the whole
 * request). A single-column `$groupBy` never exercised this, because one column, comma or not,
 * parses the same everywhere.
 */
#[CoversClass(QueryBuilder::class)]
#[CoversClass(Grammar::class)]
#[CoversClass(PostgreSQLGrammar::class)]
#[CoversClass(Datasource::class)]
class DatasourceGroupByMultipleColumnsTest extends TestCase
{
    private ?Database $db = null;

    private ?Database $previous = null;

    /** @return array<string, array{string, string, int, string}> */
    public static function databases(): array
    {
        return [
            'mysql'      => ['mysql', 'db', 3306, 'root'],
            'postgresql' => ['postgresql', 'timescaledb', 5432, 'postgres'],
        ];
    }

    protected function tearDown(): void
    {
        $this->db?->query('DROP TABLE IF EXISTS dsgroup_events');
        if ($this->previous !== null) {
            $singleton = &Factory::getDatabase();
            $singleton = $this->previous;
        }
        $_POST = [];
        \Pramnos\Http\Request::resetInstance();
    }

    /**
     * Connect, make the connection the framework's, and seed rows across three (session, install)
     * pairs — two of them sharing a session, so a single-column group by session alone would
     * under-count and a plain row count would over-count.
     */
    private function connect(string $type, string $host, int $port, string $user): Database
    {
        $db           = new Database();
        $db->type     = $type;
        $db->server   = $host;
        $db->port     = $port;
        $db->user     = $user;
        $db->password = 'secret';
        $db->database = TEST_DATABASE;
        try {
            if (!$db->connect(false)) {
                $this->markTestSkipped($host . ' not reachable');
            }
        } catch (\Throwable $e) {
            $this->markTestSkipped($host . ' not reachable: ' . $e->getMessage());
        }
        $this->previous = Factory::getDatabase();
        $singleton      = &Factory::getDatabase();
        $singleton      = $db;
        $this->db       = $db;
        $db->query('DROP TABLE IF EXISTS dsgroup_events');
        $db->query(
            'CREATE TABLE dsgroup_events (id INT PRIMARY KEY, session_id VARCHAR(20), install_id VARCHAR(20))'
        );
        // Three rows, two (session, install) pairs sharing session 's1' across two installs,
        // and one pair repeated under a second row to prove duplicates are not double-counted.
        $db->queryBuilder()->table('dsgroup_events')->insert(['id' => 1, 'session_id' => 's1', 'install_id' => 'i1']);
        $db->queryBuilder()->table('dsgroup_events')->insert(['id' => 2, 'session_id' => 's1', 'install_id' => 'i2']);
        $db->queryBuilder()->table('dsgroup_events')->insert(['id' => 3, 'session_id' => 's1', 'install_id' => 'i1']);

        return $db;
    }

    /**
     * A render() grouped on two columns neither throws (PostgreSQL's prior failure mode) nor
     * miscounts (MySQL's comma form already worked) — three rows, two distinct pairs.
     */
    #[DataProvider('databases')]
    public function testGroupByOnTwoColumnsCountsDistinctPairs(string $type, string $host, int $port, string $user): void
    {
        // Arrange
        $this->connect($type, $host, $port, $user);
        $_POST = ['sEcho' => 1, 'iDisplayStart' => 0, 'iDisplayLength' => 10];
        \Pramnos\Http\Request::resetInstance();

        // Act
        $result = (new Datasource())->render(
            'dsgroup_events', ['session_id', 'install_id'], false, '', '', false, 5,
            'datatables', false, null, '', 'where', 'a.session_id, a.install_id'
        );

        // Assert — two distinct (session_id, install_id) pairs, not three rows and not one session
        $this->assertCount(2, $result['aaData'], 'one row per distinct pair');
        $this->assertSame(2, $result['iTotalRecords'], 'the count must match the distinct pairs, not the raw rows');
    }
}
