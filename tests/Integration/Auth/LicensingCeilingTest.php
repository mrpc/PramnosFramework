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
#[CoversClass(\Pramnos\Auth\OAuth2\ScopePolicy::class)]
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
            AuthServer\CreateApplicationsTable::class,
            AuthServer\CreateAuthserverAuditLogTable::class,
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

    /**
     * Signing in to a licensed application takes a free seat on the first sign-in, keeps it on
     * the next, and is refused once the seats are used up; a seat given back frees one. An
     * application no licence names admits everybody, and so does a system-wide role holder.
     */
    #[DataProvider('databases')]
    public function testSigningInTakesASeatUntilTheyAreUsedUp(string $type, string $host, int $port, string $user): void
    {
        // Arrange — one seat, two members, and an operator outside the organisation
        $this->boot($type, $host, $port, $user);
        $first  = $this->member();
        $second = $this->insertId('users', ['username' => 'second', 'email' => 'second@example.com'], 'userid');
        $this->db->queryBuilder()->table('authserver.user_organizations')->insert(['userid' => $second, 'organization_id' => self::ORG, 'is_active' => true]);
        $operator = $this->insertId('users', ['username' => 'operator', 'email' => 'operator@example.com'], 'userid');
        $this->role($operator, null, [['settings', 'edit', null]]);
        $this->license(null, [], 1);
        $licensing = new Licensing($this->db);

        // Act
        $firstIn     = $licensing->admit($first, self::APP);
        $firstAgain  = $licensing->admit($first, self::APP);
        $secondOut   = $licensing->admit($second, self::APP);
        $operatorIn  = $licensing->admit($operator, self::APP);
        $unlicensed  = $licensing->admit($second, self::OTHER_APP);
        $licensing->releaseSeat(self::ORG, self::APP, $first, $operator);
        $secondAfter = (new Licensing($this->db))->admit($second, self::APP);

        // Assert
        $this->assertNull($firstIn, 'the free seat was taken');
        $this->assertNull($firstAgain, 'the seat holder comes back in');
        $this->assertSame('seats_exhausted', $secondOut);
        $this->assertNull($operatorIn, 'a system-wide role is never kept out');
        $this->assertNull($unlicensed, 'an application no licence names is open');
        $this->assertNull($secondAfter, 'the seat given back went to the next person');
        $this->assertSame(1, $licensing->seatsTaken(self::ORG, self::APP));
    }

    /**
     * An administrator cannot give more seats than the licences hold, and somebody in no
     * licensed organisation is told there is no licence.
     */
    #[DataProvider('databases')]
    public function testAssigningIsBoundedBySeatsAndAStrangerHasNoLicence(string $type, string $host, int $port, string $user): void
    {
        // Arrange
        $this->boot($type, $host, $port, $user);
        $member   = $this->member();
        $stranger = $this->insertId('users', ['username' => 'stranger', 'email' => 'stranger@example.com'], 'userid');
        $this->license(null, [], 1);
        $licensing = new Licensing($this->db);

        // Act
        $given    = $licensing->assignSeat(self::ORG, self::APP, $member, 1);
        $again    = $licensing->assignSeat(self::ORG, self::APP, $member, 1);
        $tooMany  = $licensing->assignSeat(self::ORG, self::APP, $stranger, 1);
        $outside  = $licensing->admit($stranger, self::APP);

        // Assert
        $this->assertTrue($given);
        $this->assertTrue($again, 'giving a seat twice is not an error');
        $this->assertFalse($tooMany, 'more seats than the licence holds');
        $this->assertSame('not_licensed', $outside);
        $this->assertSame(1, $licensing->seatLimit(self::ORG, self::APP));
    }

    /**
     * The OAuth scope policy refuses every scope to somebody the licence keeps out, and says why
     * in the words the consent page shows; a seated person is not refused.
     */
    #[DataProvider('databases')]
    public function testTheScopePolicyRefusesEverythingWithoutASeat(string $type, string $host, int $port, string $user): void
    {
        // Arrange — the licensed application as an OAuth client, one seat, taken
        $this->boot($type, $host, $port, $user);
        $member = $this->member();
        $other  = $this->insertId('users', ['username' => 'other', 'email' => 'other@example.com'], 'userid');
        $this->db->queryBuilder()->table('authserver.user_organizations')->insert(['userid' => $other, 'organization_id' => self::ORG, 'is_active' => true]);
        $this->db->queryBuilder()->table('applications')->insert(['appid' => self::APP, 'name' => 'Licensed', 'apikey' => 'licensed-client']);
        $this->license(null, [], 1);
        $policy = new \Pramnos\Auth\OAuth2\ScopePolicy();

        // Act
        $seated  = $policy->refused($member, ['openid', 'profile'], 'licensed-client');
        $refused = $policy->refused($other, ['openid', 'profile'], 'licensed-client');
        $text    = $policy->refusalText($refused);

        // Assert
        $this->assertSame([], $seated);
        $this->assertSame(['openid', 'profile'], $refused, 'every scope, not only openid');
        $this->assertStringContainsString('used all of its seats', (string) $text);
    }

    /**
     * The scope policy's other answers: somebody in no licensed organisation is told there is no
     * licence; an unknown client and the anonymous account are not the licence's to judge; and a
     * licence table that cannot be read refuses rather than letting everybody in.
     */
    #[DataProvider('databases')]
    public function testTheScopePolicysOtherAnswers(string $type, string $host, int $port, string $user): void
    {
        // Arrange
        $this->boot($type, $host, $port, $user);
        $stranger = $this->insertId('users', ['username' => 'stranger', 'email' => 'stranger@example.com'], 'userid');
        $this->db->queryBuilder()->table('applications')->insert(['appid' => self::APP, 'name' => 'Licensed', 'apikey' => 'licensed-client']);
        $this->license(null);
        $policy = new \Pramnos\Auth\OAuth2\ScopePolicy();

        // Act
        $noLicence = $policy->refused($stranger, ['openid'], 'licensed-client');
        $text      = $policy->refusalText($noLicence);
        $unknown   = $policy->refused($stranger, ['openid'], 'no-such-client');
        $anonymous = $policy->refused(1, ['openid'], 'licensed-client');
        $this->probeChanged($type); // the next test rebuilds the table this one breaks
        $this->db->schema()->dropTableIfExists('authserver.license_applications');
        $broken = $policy->refused($stranger, ['openid'], 'licensed-client');

        // Assert
        $this->assertSame(['openid'], $noLicence);
        $this->assertStringContainsString('no licence', (string) $text);
        $this->assertSame([], $unknown, 'a client no application row names');
        $this->assertSame([], $anonymous);
        $this->assertSame(['openid'], $broken, 'an unreadable licence must not open the door');
    }
}
