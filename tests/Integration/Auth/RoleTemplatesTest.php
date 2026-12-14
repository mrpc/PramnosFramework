<?php

declare(strict_types=1);

namespace Pramnos\Tests\Integration\Auth;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Pramnos\Auth\RoleTemplates;
use Pramnos\Database\Database;
use Pramnos\Framework\Factory;
use Pramnos\Framework\Migrations\Auth\CreateUsersTable;
use Pramnos\Framework\Migrations\AuthServer;
use Pramnos\Framework\Migrations\AuthServer\CreateRoleTemplates;

/**
 * Role templates: a role made from one carries exactly its grants and follows it when it
 * changes; the old, never-read `role_templates` shape is replaced only when empty.
 *
 * Against a real MySQL and PostgreSQL database: the grants are `authserver.permissions` rows.
 */
#[CoversClass(RoleTemplates::class)]
#[CoversClass(CreateRoleTemplates::class)]
class RoleTemplatesTest extends TestCase
{
    use \Pramnos\Tests\Support\ReusesProbeDatabase;

    private const PROBE = 'pramnos_role_templates_probe';

    private ?Database $admin = null;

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

    private function boot(string $type, string $host, int $port, string $user): void
    {
        if (!defined('LOG_PATH')) {
            define('LOG_PATH', ROOT . \DS . 'var');
        }

        $make = static function (string $name) use ($type, $host, $port, $user): Database {
            $db           = new Database();
            $db->type     = $type;
            $db->server   = $host;
            $db->port     = $port;
            $db->user     = $user;
            $db->password = 'secret';
            $db->database = $name;

            return $db;
        };

        $this->admin = $make(TEST_DATABASE);
        try {
            if (!$this->admin->connect(false)) {
                $this->markTestSkipped($host . ' not reachable');
            }
        } catch (\Throwable $e) {
            $this->markTestSkipped($host . ' not reachable: ' . $e->getMessage());
        }
        $this->db = $this->openProbe($this->admin, self::PROBE, $make, [
            CreateUsersTable::class,
            AuthServer\CreateAuthserverRolesTable::class,
            AuthServer\CreateAuthserverPermissionsTable::class,
            AuthServer\AddAudienceAndConditionsToPermissions::class,
            AuthServer\CreateAuthserverUserRolesTable::class,
            AuthServer\CreateOrganizationsTable::class,
            AuthServer\CreateAuthserverUserOrganizationsTable::class,
            CreateRoleTemplates::class,
        ]);

        $this->previous = Factory::getDatabase();
        $singleton      = &Factory::getDatabase();
        $singleton      = $this->db;
    }

    protected function tearDown(): void
    {
        if ($this->previous !== null) {
            $singleton = &Factory::getDatabase();
            $singleton = $this->previous;
        }
        $this->db?->close();
        $this->admin?->close();
    }

    // ── Helpers ──────────────────────────────────────────────────────────────

    /** A template for application 10 with these (object_type, action) allows. */
    private function template(array $pairs): int
    {
        $this->db->queryBuilder()->table('authserver.role_templates')->insert(['name' => 'Clerk', 'description' => 'Files invoices', 'app_id' => 10]);
        $id = (int) $this->db->queryBuilder()->table('authserver.role_templates')->orderBy('role_template_id', 'desc')->first()->fields['role_template_id'];
        foreach ($pairs as [$type, $action]) {
            $this->db->queryBuilder()->table('authserver.role_template_items')->insert(['role_template_id' => $id, 'object_type' => $type, 'action' => $action]);
        }

        return $id;
    }

    /** @return list<string> "type:action@app" of a role's grants, sorted */
    private function grants(int $roleId): array
    {
        $out    = [];
        $result = $this->db->queryBuilder()->table('authserver.permissions')->where('subject_type', 'role')->where('subject_id', $roleId)->get();
        while ($result && $result->fetch()) {
            $out[] = $result->fields['object_type'] . ':' . $result->fields['action'] . '@' . ($result->fields['app_id'] ?? 'any');
        }
        sort($out);

        return $out;
    }

    // ── Tests ────────────────────────────────────────────────────────────────

    /**
     * A role made from a template carries its grants for the template's application, is linked
     * to it, and is rewritten when the template changes; an unlinked one keeps what it had.
     */
    #[DataProvider('databases')]
    public function testARoleFollowsItsTemplateUntilUnlinked(string $type, string $host, int $port, string $user): void
    {
        // Arrange
        $this->boot($type, $host, $port, $user);
        $templates = new RoleTemplates($this->db);
        $template  = $this->template([['invoice', 'view'], ['invoice', 'create']]);

        // Act
        $linked   = $templates->createRole($template, 'Clerk A', 5);
        $unlinked = $templates->createRole($template, 'Clerk B', 5);
        $templates->unlink($unlinked);
        $this->db->queryBuilder()->table('authserver.role_template_items')->where('action', 'create')->delete();
        $synced = $templates->sync($template);

        // Assert
        $role = $this->db->queryBuilder()->table('authserver.roles')->where('roleid', $linked)->first()->fields;
        $this->assertSame($template, (int) $role['template_id']);
        $this->assertSame(5, (int) $role['organization_id']);
        $this->assertSame(1, $synced, 'only the linked role follows');
        $this->assertSame(['invoice:view@10'], $this->grants($linked));
        $this->assertSame(['invoice:create@10', 'invoice:view@10'], $this->grants($unlinked), 'the unlinked role kept its grants');
    }

    /**
     * Asking for a template that does not exist is refused, not answered with an empty role.
     */
    #[DataProvider('databases')]
    public function testAMissingTemplateIsRefused(string $type, string $host, int $port, string $user): void
    {
        // Arrange
        $this->boot($type, $host, $port, $user);

        // Assert
        $this->expectException(\InvalidArgumentException::class);

        // Act
        (new RoleTemplates($this->db))->createRole(999, 'Nobody');
    }

    /**
     * The old shape of `role_templates`, which nothing ever read, is replaced when empty; with
     * rows the migration stops rather than drop them.
     */
    #[DataProvider('databases')]
    public function testTheOldShapeIsReplacedOnlyWhenEmpty(string $type, string $host, int $port, string $user): void
    {
        // Arrange — put the old table back in place of the new one
        $this->boot($type, $host, $port, $user);
        $this->probeChanged($type); // the next test rebuilds what this one changes
        $schema = $this->db->schema();
        $old    = function () use ($schema): void {
            $schema->dropTableIfExists('authserver.role_templates');
            $schema->createTable('authserver.role_templates', function ($table) {
                $table->increments('role_templateid');
                $table->string('template_name', 100);
                $table->text('permission_templateids')->nullable();
            });
        };
        $application = (new \ReflectionClass(\Pramnos\Application\Application::class))->newInstanceWithoutConstructor();
        $application->database = $this->db;
        $migration = new CreateRoleTemplates($application);

        // Act — empty: replaced
        $old();
        $migration->up();
        $replaced = $schema->hasColumn('authserver.role_templates', 'role_template_id');

        // Act — with a row: refused
        $old();
        $this->db->queryBuilder()->table('authserver.role_templates')->insert(['template_name' => 'kept']);
        $refused = null;
        try {
            $migration->up();
        } catch (\RuntimeException $e) {
            $refused = $e->getMessage();
        }

        // Assert
        $this->assertTrue($replaced, 'the empty old table was replaced');
        $this->assertNotNull($refused, 'a table with rows was dropped');
        $this->assertStringContainsString('1 row(s)', (string) $refused);
        $this->assertTrue($schema->hasColumn('authserver.role_templates', 'role_templateid'), 'the old rows are still there');
    }

    /**
     * The other old template tables go where empty and stay where not, without stopping the
     * migration; on PostgreSQL the functions that read them go once their table is gone.
     */
    #[DataProvider('databases')]
    public function testTheOtherOldTablesGoOnlyWhenEmpty(string $type, string $host, int $port, string $user): void
    {
        // Arrange — the two old tables, one empty and one with a row, and (PostgreSQL) a function
        $this->boot($type, $host, $port, $user);
        $this->probeChanged($type); // the next test rebuilds what this one changes
        $schema = $this->db->schema();
        foreach (['authserver.permission_templates', 'authserver.permission_inheritance'] as $table) {
            $schema->dropTableIfExists($table);
            $schema->createTable($table, function ($t) {
                $t->increments('id');
                $t->string('object_type', 50);
            });
        }
        $this->db->queryBuilder()->table('authserver.permission_inheritance')->insert(['object_type' => 'zone']);
        $postgres = $schema->getCapabilities()->isPostgreSQL();
        if ($postgres) {
            $this->db->query("CREATE OR REPLACE FUNCTION authserver.apply_role_template(INTEGER, VARCHAR, INTEGER, INTEGER) RETURNS INTEGER AS 'SELECT 1' LANGUAGE sql");
            $this->db->query("CREATE OR REPLACE FUNCTION authserver.check_permission_with_inheritance(VARCHAR, INTEGER, VARCHAR, VARCHAR, VARCHAR) RETURNS BOOLEAN AS 'SELECT true' LANGUAGE sql");
        }
        $application = (new \ReflectionClass(\Pramnos\Application\Application::class))->newInstanceWithoutConstructor();
        $application->database = $this->db;

        // Act
        (new CreateRoleTemplates($application))->up();

        // Assert
        $this->assertFalse($schema->hasTable('authserver.permission_templates'), 'the empty one was dropped');
        $this->assertTrue($schema->hasTable('authserver.permission_inheritance'), 'the one with a row was kept');
        if ($postgres) {
            $left = $this->db->query("SELECT proname FROM pg_proc p JOIN pg_namespace n ON n.oid = p.pronamespace WHERE n.nspname = 'authserver' AND proname IN ('apply_role_template', 'check_permission_with_inheritance')");
            $names = [];
            while ($left && $left->fetch()) {
                $names[] = $left->fields['proname'];
            }
            $this->assertSame(['check_permission_with_inheritance'], $names, 'only the function whose table stayed is left');
        }
        $schema->dropTableIfExists('authserver.permission_inheritance');
    }
}
