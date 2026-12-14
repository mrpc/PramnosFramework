<?php

declare(strict_types=1);

namespace Pramnos\Tests\Integration\Auth;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Pramnos\Auth\Licensing;
use Pramnos\Auth\PermissionResolver;
use Pramnos\Database\Database;
use Pramnos\Framework\Factory;
use Pramnos\Framework\Migrations\Auth\CreateUsersTable;
use Pramnos\Framework\Migrations\AuthServer;
use Pramnos\Framework\Migrations\Licensing\CreateLicensingTables;

/**
 * The licensing ceiling: effective = (RBAC ∩ ABAC) ∩ licence, for what an organisation's own
 * roles grant.
 *
 * Against a real MySQL and PostgreSQL database: the question is what real
 * `authserver.permissions` rows resolve to once the licence tables have their say.
 */
#[CoversClass(Licensing::class)]
#[CoversClass(PermissionResolver::class)]
class LicensingCeilingTest extends TestCase
{
    use \Pramnos\Tests\Support\ReusesProbeDatabase;

    private const PROBE = 'pramnos_licensing_probe';

    /** The application the licences cover, and one they do not. */
    private const APP = 10;

    private const OTHER_APP = 11;

    /** The licensee. */
    private const ORG = 5;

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
            CreateLicensingTables::class,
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

    // ── Seeding ──────────────────────────────────────────────────────────────

    private function insertId(string $table, array $row, string $key): int
    {
        $this->db->queryBuilder()->table($table)->insert($row);

        return (int) $this->db->queryBuilder()->table($table)->orderBy($key, 'desc')->first()->fields[$key];
    }

    /** A member of the licensee holding one role of its own and one system-wide. */
    private function member(): int
    {
        $userId = $this->insertId('users', ['username' => 'member', 'email' => 'member@example.com'], 'userid');
        $this->db->queryBuilder()->table('organizations')->insert(['organization_id' => self::ORG, 'name' => 'Licensee']);
        $this->db->queryBuilder()->table('authserver.user_organizations')
            ->insert(['userid' => $userId, 'organization_id' => self::ORG, 'is_active' => true]);

        return $userId;
    }

    /** A role, the organisation's or system-wide, held by the user, granting these pairs. */
    private function role(int $userId, ?int $organization, array $grants): void
    {
        $roleId = $this->insertId('authserver.roles', [
            'role_name' => 'Role ' . count($grants) . ($organization ?? 'sys') . random_int(1, 99999), 'is_active' => true, 'organization_id' => $organization,
        ], 'roleid');
        $this->db->queryBuilder()->table('authserver.user_roles')->insert(['userid' => $userId, 'roleid' => $roleId, 'is_active' => true]);
        foreach ($grants as [$type, $action, $grant]) {
            $this->db->queryBuilder()->table('authserver.permissions')->insert([
                'subject_type' => 'role', 'subject_id' => $roleId, 'object_type' => $type,
                'action' => $action, 'grant_type' => $grant ?? 'allow', 'is_active' => true,
            ]);
        }
    }

    /** A permission set of these pairs; a pair's third element marks it a read. */
    private function set(array $items): int
    {
        $setId = $this->insertId('authserver.permission_sets', ['name' => 'Set ' . random_int(1, 99999)], 'permission_set_id');
        foreach ($items as $item) {
            $this->db->queryBuilder()->table('authserver.permission_set_items')->insert([
                'permission_set_id' => $setId, 'object_type' => $item[0], 'action' => $item[1], 'is_read' => (bool) ($item[2] ?? false),
            ]);
        }

        return $setId;
    }

    /** A licence of the licensee covering APP with this set. */
    private function license(?int $setId, array $extra = [], ?int $maxUsers = null): int
    {
        $licenseId = $this->insertId('authserver.licenses', $extra + ['organization_id' => self::ORG, 'name' => 'Licence ' . random_int(1, 99999)], 'license_id');
        $this->db->queryBuilder()->table('authserver.license_applications')->insert([
            'license_id' => $licenseId, 'app_id' => self::APP, 'permission_set_id' => $setId, 'max_users' => $maxUsers,
        ]);

        return $licenseId;
    }

    /** @return list<string> "type:action" pairs allowed, sorted */
    private function allowed(array $resolution): array
    {
        $pairs = [];
        foreach ($resolution['permissions'] as $grant) {
            if (($grant['grant'] ?? '') === 'allow') {
                $pairs[] = $grant['object_type'] . ':' . $grant['action'];
            }
        }
        sort($pairs);

        return $pairs;
    }

    private function resolve(int $userId, ?int $appId = self::APP, ?int $now = null): array
    {
        return $this->allowed((new PermissionResolver($this->db))->resolve($userId, $appId));
    }

    // ── Tests ────────────────────────────────────────────────────────────────

    /**
     * An organisation role's wildcard grant is narrowed to the licence's set; a system-wide
     * role is not narrowed at all, so the operators are never caught by a customer's licence.
     * The same answer with and without the organisation in the request.
     */
    #[DataProvider('databases')]
    public function testAnOrganisationRoleIsNarrowedToItsLicence(string $type, string $host, int $port, string $user): void
    {
        // Arrange
        $this->boot($type, $host, $port, $user);
        $member = $this->member();
        $this->role($member, self::ORG, [['invoice', '*', null], ['report', 'edit', null]]);
        $this->role($member, null, [['settings', 'edit', null]]);
        $this->license($this->set([['invoice', 'view'], ['invoice', 'create']]));

        // Act
        $unscoped = $this->resolve($member);
        $scoped   = $this->allowed((new PermissionResolver($this->db))->resolveForOrganization($member, self::APP, self::ORG));

        // Assert
        $this->assertSame(['invoice:create', 'invoice:view', 'settings:edit'], $unscoped, 'report:edit is outside the licence');
        $this->assertSame($unscoped, $scoped, 'leaving the organisation out of the request escaped the licence');
    }

    /**
     * No licence for the application leaves the organisation's roles nothing there; a licence
     * with no set leaves them everything; a deny is never taken away.
     */
    #[DataProvider('databases')]
    public function testCoverageDecidesAndADenyIsKept(string $type, string $host, int $port, string $user): void
    {
        // Arrange
        $this->boot($type, $host, $port, $user);
        $member = $this->member();
        $this->role($member, self::ORG, [['invoice', 'view', null], ['invoice', 'delete', 'deny']]);
        $this->license(null);

        // Act
        $covered   = $this->resolve($member, self::APP);
        $uncovered = $this->resolve($member, self::OTHER_APP);
        $denies    = array_filter((new PermissionResolver($this->db))->resolve($member, self::OTHER_APP)['permissions'], static fn (array $g): bool => $g['grant'] === 'deny');

        // Assert
        $this->assertSame(['invoice:view'], $covered, 'a licence without a set is no ceiling');
        $this->assertSame([], $uncovered, 'an application the licence does not cover');
        $this->assertCount(1, $denies, 'the deny stays');
    }

    /**
     * With `max_users`, the licence counts only for a person holding a seat.
     */
    #[DataProvider('databases')]
    public function testASeatIsNeededWhereSeatsAreCounted(string $type, string $host, int $port, string $user): void
    {
        // Arrange
        $this->boot($type, $host, $port, $user);
        $member = $this->member();
        $this->role($member, self::ORG, [['invoice', 'view', null]]);
        $this->license(null, [], 2);

        // Act
        $without = $this->resolve($member);
        $this->db->queryBuilder()->table('authserver.license_seats')->insert(['organization_id' => self::ORG, 'app_id' => self::APP, 'userid' => $member]);
        $with = $this->resolve($member);

        // Assert
        $this->assertSame([], $without);
        $this->assertSame(['invoice:view'], $with);
    }

    /**
     * Expiry: still counting through the grace days, the smaller grace licence counting in
     * their place when there is one, the read pairs only after them in `read_only` mode, nothing
     * in `hard` mode, nothing before the start.
     */
    #[DataProvider('databases')]
    public function testExpiryGraceAndReadOnly(string $type, string $host, int $port, string $user): void
    {
        // Arrange
        $this->boot($type, $host, $port, $user);
        $member = $this->member();
        $this->role($member, self::ORG, [['invoice', '*', null]]);
        $full  = $this->set([['invoice', 'view', true], ['invoice', 'edit']]);
        $past  = gmdate('Y-m-d H:i:s', time() - 3 * 86400);
        $check = function (array $extra) use ($member, $full): array {
            $this->db->queryBuilder()->table('authserver.license_applications')->delete();
            $this->db->queryBuilder()->table('authserver.licenses')->delete();
            $this->license($full, $extra);

            return $this->resolve($member);
        };

        // Act
        $inGrace  = $check(['ends_at' => $past, 'grace_days' => 7]);
        $readOnly = $check(['ends_at' => $past, 'expiry_mode' => 'read_only']);
        $hard     = $check(['ends_at' => $past, 'expiry_mode' => 'hard']);
        $future   = $check(['starts_at' => gmdate('Y-m-d H:i:s', time() + 86400)]);

        $this->db->queryBuilder()->table('authserver.license_applications')->delete();
        $this->db->queryBuilder()->table('authserver.licenses')->delete();
        $grace = $this->license($this->set([['invoice', 'view']]));
        $this->license($full, ['ends_at' => $past, 'grace_days' => 7, 'grace_license_id' => $grace]);
        $viaGraceLicence = $this->resolve($member);

        // Assert
        $this->assertSame(['invoice:edit', 'invoice:view'], $inGrace);
        $this->assertSame(['invoice:view'], $readOnly, 'only the is_read pair');
        $this->assertSame([], $hard);
        $this->assertSame([], $future, 'not started');
        $this->assertSame(['invoice:view'], $viaGraceLicence, 'the grace licence counts, not the expired one');
    }

    /**
     * A row for no application, asked about no application, is narrowed by every application
     * the licence covers together.
     */
    #[DataProvider('databases')]
    public function testNoApplicationAskedUsesEveryCoveredApplication(string $type, string $host, int $port, string $user): void
    {
        // Arrange
        $this->boot($type, $host, $port, $user);
        $member  = $this->member();
        $this->role($member, self::ORG, [['invoice', '*', null], ['map', '*', null]]);
        $license = $this->license($this->set([['invoice', 'view']]));
        $this->db->queryBuilder()->table('authserver.license_applications')->insert([
            'license_id' => $license, 'app_id' => self::OTHER_APP, 'permission_set_id' => $this->set([['map', 'view']]),
        ]);

        // Act
        $any = $this->resolve($member, null);

        // Assert
        $this->assertSame(['invoice:view', 'map:view'], $any);
    }
}
