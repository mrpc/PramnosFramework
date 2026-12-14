<?php

declare(strict_types=1);

namespace Pramnos\Tests\Unit\Auth;

use PHPUnit\Framework\TestCase;
use Pramnos\Application\Application;
use Pramnos\Application\ApiCrudController;
use Pramnos\Auth\Controllers\InternalPermissions;
use Pramnos\Auth\OrganizationAdmin;
use Pramnos\Auth\OrganizationPermissionResolverInterface;
use Pramnos\Auth\PermissionResolver;
use Pramnos\Auth\Permissions;
use Pramnos\Database\Database;

/**
 * A replacement resolver, as an application's `authserver.permission_resolver` returns: it
 * records what it was asked and answers one canned grant.
 */
class RecordingResolver implements OrganizationPermissionResolverInterface
{
    /** @var list<string> */
    public array $calls = [];

    /** The canned answer: `report` / `view`, unconditional. */
    private function grants(): array
    {
        return ['permissions' => [['object_type' => 'report', 'object_id' => null, 'action' => 'view', 'conditions' => null, 'grant_type' => 'allow']]];
    }

    public function resolve(int $userId, ?int $appId): array
    {
        $this->calls[] = 'resolve:' . $userId;

        return $this->grants();
    }

    public function resolveForOrganization(int $userId, ?int $appId, int $organizationId): array
    {
        $this->calls[] = 'organization:' . $userId . ':' . $organizationId;

        return $this->grants();
    }
}

/**
 * `PermissionResolver::make()` and the four places that read permissions through it.
 *
 * The point of the hook is that a narrowing — a licence's ceiling — applies everywhere: one
 * check that still built its own resolver would be a way around it. So each site is checked to
 * answer from the replacement, not only `make()` itself.
 */
class PermissionResolverMakeTest extends TestCase
{
    /** @var array<string, mixed>|null app.php's `authserver` before the test */
    private ?array $saved = null;

    private RecordingResolver $replacement;

    /** @var list<array{0: PermissionResolver, 1: Database}> What the hook was given */
    private array $given = [];

    protected function setUp(): void
    {
        parent::setUp();
        $app         = Application::getInstance();
        $this->saved = $app->applicationInfo['authserver'] ?? null;
        $this->replacement = new RecordingResolver();
        $app->applicationInfo['authserver'] = ['permission_resolver' => function (PermissionResolver $base, Database $db) {
            $this->given[] = [$base, $db];

            return $this->replacement;
        }];
    }

    protected function tearDown(): void
    {
        $app = Application::getInstance();
        if ($this->saved === null) {
            unset($app->applicationInfo['authserver']);
        } else {
            $app->applicationInfo['authserver'] = $this->saved;
        }
        \Pramnos\Auth\OrganizationScope::reset();
        parent::tearDown();
    }

    /**
     * Without the setting, `make()` is the framework's own resolver; with it, whatever the
     * callable returns — given the framework's resolver to decorate and the database.
     */
    public function testMakeReturnsTheConfiguredReplacement(): void
    {
        // Arrange
        $db = $this->createMock(Database::class);

        // Act
        $configured = PermissionResolver::make($db);
        unset(Application::getInstance()->applicationInfo['authserver']);
        $plain = PermissionResolver::make($db);

        // Assert
        $this->assertSame($this->replacement, $configured);
        $this->assertInstanceOf(PermissionResolver::class, $this->given[0][0], 'given the framework resolver to wrap');
        $this->assertSame($db, $this->given[0][1]);
        $this->assertInstanceOf(PermissionResolver::class, $plain, 'no setting: the framework resolver');
        $this->assertNotSame($this->replacement, $plain);
    }

    /**
     * The legacy `Permissions::isAllowed()` path answers from the replacement, in the request's
     * organisation when there is one.
     */
    public function testTheLegacyPermissionsCheckUsesTheReplacement(): void
    {
        // Arrange — a Permissions over a stub database, so nothing reaches a real one
        $db          = $this->createMock(Database::class);
        $permissions = new class ($db) extends Permissions {
            public function __construct(private Database $stub)
            {
            }

            protected function db()
            {
                return $this->stub;
            }

            /** The protected check, for the test to call. */
            public function check(int $subject, string $type = 'user'): ?bool
            {
                return $this->_isAllowedFromAuthserver($subject, 'report', 'view', '', $type);
            }
        };

        // Act
        $global = $permissions->check(7);
        \Pramnos\Auth\OrganizationScope::resolveWith(static fn (): int => 3);
        $scoped = $permissions->check(7);

        // Assert
        $this->assertTrue($global);
        $this->assertTrue($scoped);
        $this->assertSame(['resolve:7', 'organization:7:3'], $this->replacement->calls);
    }

    /**
     * A replacement that does not resolve groups leaves a group check to the framework's own
     * resolver rather than failing it: the replacement is not asked.
     */
    public function testAGroupCheckFallsBackWhenTheReplacementCannotResolveGroups(): void
    {
        // Arrange
        $db          = $this->createMock(Database::class);
        $permissions = new class ($db) extends Permissions {
            public function __construct(private Database $stub)
            {
            }

            protected function db()
            {
                return $this->stub;
            }

            /** The protected check, for the test to call. */
            public function check(int $subject, string $type = 'user'): ?bool
            {
                return $this->_isAllowedFromAuthserver($subject, 'report', 'view', '', $type);
            }
        };

        // Act — the framework resolver over a stub database finds nothing
        $permissions->check(5, 'group');

        // Assert
        $this->assertSame([], $this->replacement->calls, 'the replacement has no resolveForGroup()');
    }

    /**
     * The organisation admin, the API controllers and the permissions endpoint all read through
     * `make()`, so the replacement is what each of them gets.
     */
    public function testTheOtherCheckpointsUseTheReplacement(): void
    {
        // Arrange
        $grants   = new \ReflectionMethod(OrganizationAdmin::class, 'grants');
        $api      = new class extends ApiCrudController {
            public function __construct()
            {
            }

            public function exposed(): \Pramnos\Auth\PermissionResolverInterface
            {
                return $this->permissionResolver();
            }
        };
        $endpoint = new \ReflectionMethod(InternalPermissions::class, 'resolver');
        $controller = (new \ReflectionClass(InternalPermissions::class))->newInstanceWithoutConstructor();

        // Act
        $adminGrants = $grants->invoke(null, 9, 4);

        // Assert
        $this->assertSame('report', $adminGrants[0]['object_type'], 'the organisation admin reads the replacement');
        $this->assertSame(['organization:9:4'], $this->replacement->calls);
        $this->assertSame($this->replacement, $api->exposed(), 'the API controllers');
        $this->assertSame($this->replacement, $endpoint->invoke($controller), 'the permissions endpoint');
    }
}
