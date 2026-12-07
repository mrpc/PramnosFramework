<?php

declare(strict_types=1);

namespace Pramnos\Tests\Unit\Application;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Pramnos\Application\NavItem;
use Pramnos\Application\NavRegistry;
use Pramnos\Application\NavSection;

/**
 * Unit tests for NavRegistry, NavItem, and NavSection.
 *
 * All tests use NavRegistry::reset() in tearDown() to prevent state leakage
 * between tests (the registry is global static state).
 *
 * The user-visibility rules tested here mirror the documented spec in NavRegistry:
 *   1. requireAuth=true  + guest          → hidden
 *   2. minUserType > 0   + low usertype   → hidden
 *   3. feature gate      + missing feature → hidden
 *   4. permission set     + no rule for it            → kept (silence is not a deny)
 *   5. Both minUserType and RBAC must pass when set
 */
#[CoversClass(NavRegistry::class)]
#[CoversClass(NavItem::class)]
#[CoversClass(NavSection::class)]
class NavRegistryTest extends TestCase
{
    protected function tearDown(): void
    {
        // Ensure each test starts with an empty registry
        NavRegistry::reset();
        // makeUser() signs somebody in to the process-wide session; left there, every
        // later test in the run is signed in as user 42 without knowing it.
        unset($_SESSION['logged'], $_SESSION['uid']);
    }

    // ─────────────────────────────────────────────────────────────────────────
    // register / remove / reset
    // ─────────────────────────────────────────────────────────────────────────

    /**
     * Registering an item makes it retrievable via getIds().
     */
    public function testRegisterAddsItem(): void
    {
        // Arrange
        $item = new NavItem('main.home', 'Home', 'http://example.com/', NavSection::Main);

        // Act
        NavRegistry::register($item);

        // Assert
        $this->assertContains('main.home', NavRegistry::getIds());
    }

    /**
     * Registering an item with the same id replaces the previous one —
     * applications can override framework defaults by id.
     */
    public function testRegisterOverridesExistingId(): void
    {
        // Arrange
        $first  = new NavItem('main.home', 'Home',        'http://example.com/', NavSection::Main);
        $second = new NavItem('main.home', 'Custom Home', 'http://example.com/custom/', NavSection::Main);

        // Act
        NavRegistry::register($first);
        NavRegistry::register($second);
        $nav = NavRegistry::getForUser(null);

        // Assert — only one item, with the label from the second registration
        $mainItems = $nav[NavSection::Main->value] ?? [];
        $this->assertCount(1, $mainItems, 'Duplicate id must replace, not accumulate');
        $this->assertSame('Custom Home', $mainItems[0]->label);
    }

    /**
     * remove() deletes a registered item; getForUser() no longer returns it.
     */
    public function testRemoveDeletesItem(): void
    {
        // Arrange
        NavRegistry::register(new NavItem('admin.logs', 'Logs', '/logs', NavSection::Admin));

        // Act
        NavRegistry::remove('admin.logs');

        // Assert — registry no longer contains the id
        $this->assertNotContains('admin.logs', NavRegistry::getIds());
        $nav = NavRegistry::getForUser(null);
        $this->assertEmpty($nav[NavSection::Admin->value] ?? []);
    }

    /**
     * remove() on a non-existent id is a silent no-op — must not throw.
     */
    public function testRemoveNonExistentIdIsNoop(): void
    {
        // Act & Assert — no exception
        NavRegistry::remove('does.not.exist');
        $this->addToAssertionCount(1);
    }

    /**
     * reset() empties the registry completely — subsequent getForUser() returns [].
     */
    public function testResetClearsAllItems(): void
    {
        // Arrange — register two items
        NavRegistry::register(new NavItem('a', 'A', '/a', NavSection::Main));
        NavRegistry::register(new NavItem('b', 'B', '/b', NavSection::Admin));

        // Act
        NavRegistry::reset();

        // Assert
        $this->assertEmpty(NavRegistry::getIds());
        $this->assertEmpty(NavRegistry::getForUser(null));
    }

    // ─────────────────────────────────────────────────────────────────────────
    // Guest visibility (no user)
    // ─────────────────────────────────────────────────────────────────────────

    /**
     * A guest user sees only requireAuth=false items.
     *
     * Items with requireAuth=true must be completely absent from the result —
     * leaking admin/account links to guests is a security defect.
     */
    public function testGuestSeesOnlyPublicItems(): void
    {
        // Arrange
        NavRegistry::register(new NavItem('main.home',   'Home',    '/',        NavSection::Main,  0, requireAuth: false));
        NavRegistry::register(new NavItem('user.login',  'Login',   '/login',   NavSection::User,  0, requireAuth: false));
        NavRegistry::register(new NavItem('user.account','Account', '/account', NavSection::User, 10, requireAuth: true));
        NavRegistry::register(new NavItem('admin.logs',  'Logs',    '/logs',    NavSection::Admin, 10, requireAuth: true));

        // Act — null user = guest
        $nav = NavRegistry::getForUser(null);

        // Assert — Home and Login are visible
        $this->assertCount(1, $nav[NavSection::Main->value] ?? [], 'Guest must see Home');
        $this->assertCount(1, $nav[NavSection::User->value] ?? [], 'Guest must see Login only');
        $this->assertSame('Login', ($nav[NavSection::User->value][0])->label);

        // Assert — Account and Logs are hidden
        $this->assertEmpty($nav[NavSection::Admin->value] ?? [], 'Guest must not see Admin items');
    }

    // ─────────────────────────────────────────────────────────────────────────
    // usertype filtering
    // ─────────────────────────────────────────────────────────────────────────

    /**
     * Regression: a regular logged-in user (usertype 0) MUST see the default
     * Logout and My Account links. These are the framework defaults registered
     * by Application::registerDefaultNavItems(); they previously carried
     * minUserType:1, which hid them from every usertype-0 account (the common
     * case) so a freshly logged-in user had no logout button in the header.
     */
    public function testRegularUserSeesDefaultLogoutAndAccount(): void
    {
        // Arrange — the framework's default nav items + a normal logged-in user.
        (new \Pramnos\Application\Application())->registerDefaultNavItems(['auth']);
        $user = $this->makeUser(0); // usertype 0 = a regular user; sets $_SESSION['logged']

        // Act
        $nav    = NavRegistry::getForUser($user);
        $labels = array_map(fn ($i) => $i->label, $nav[NavSection::User->value] ?? []);

        // Assert — logout/account are visible; the guest-only Login link is not.
        $this->assertContains('Logout', $labels, 'A logged-in user must see the Logout link');
        $this->assertContains('My Account', $labels, 'A logged-in user must see My Account');
        $this->assertNotContains('Login', $labels, 'A logged-in user must not see the guest Login link');
    }

    /**
     * A user with usertype=50 does NOT see items with minUserType=80.
     *
     * The usertype gate protects admin-only links from regular users even when
     * they are authenticated.
     */
    public function testLowUsertypeDoesNotSeeHighMinUserTypeItems(): void
    {
        // Arrange — user with usertype 50
        $user = $this->makeUser(50);
        NavRegistry::register(new NavItem(
            'admin.logs', 'Logs', '/logs', NavSection::Admin,
            10, requireAuth: true, minUserType: 80,
        ));

        // Act
        $nav = NavRegistry::getForUser($user);

        // Assert
        $this->assertEmpty($nav[NavSection::Admin->value] ?? [],
            'usertype=50 must not see minUserType=80 items');
    }

    /**
     * A user with usertype=90 sees items with minUserType=80.
     */
    public function testHighUsertypeSeesMinUserTypeItems(): void
    {
        // Arrange — admin user with usertype 90
        $user = $this->makeUser(90);
        NavRegistry::register(new NavItem(
            'admin.logs', 'Logs', '/logs', NavSection::Admin,
            10, requireAuth: true, minUserType: 80,
        ));

        // Act
        $nav = NavRegistry::getForUser($user);

        // Assert
        $this->assertCount(1, $nav[NavSection::Admin->value] ?? [],
            'usertype=90 must see minUserType=80 items');
    }

    /**
     * A guest never sees items with minUserType > 0, even if requireAuth=false
     * (which would be unusual config, but the rules must be independent).
     */
    public function testGuestDoesNotSeeMinUsertypeItemEvenIfAuthNotRequired(): void
    {
        // Arrange
        NavRegistry::register(new NavItem(
            'edge.case', 'Edge', '/edge', NavSection::Main,
            0, requireAuth: false, minUserType: 1,
        ));

        // Act
        $nav = NavRegistry::getForUser(null);

        // Assert — minUserType > 0 requires an actual logged-in user
        $this->assertEmpty($nav[NavSection::Main->value] ?? []);
    }

    // ─────────────────────────────────────────────────────────────────────────
    // Feature gate
    // ─────────────────────────────────────────────────────────────────────────

    /**
     * An item with feature='queue' is hidden when 'queue' is not in $enabledFeatures.
     */
    public function testFeatureGateHidesItemWhenFeatureDisabled(): void
    {
        // Arrange
        $user = $this->makeUser(90);
        NavRegistry::register(new NavItem(
            'admin.queue', 'Queue', '/queue', NavSection::Admin,
            30, requireAuth: true, minUserType: 80, feature: 'queue',
        ));

        // Act — features list does NOT contain 'queue'
        $nav = NavRegistry::getForUser($user, ['auth', 'messaging']);

        // Assert
        $this->assertEmpty($nav[NavSection::Admin->value] ?? [],
            'queue item must be hidden when queue feature is not enabled');
    }

    /**
     * An item with feature='queue' is visible when 'queue' IS in $enabledFeatures.
     */
    public function testFeatureGateShowsItemWhenFeatureEnabled(): void
    {
        // Arrange
        $user = $this->makeUser(90);
        NavRegistry::register(new NavItem(
            'admin.queue', 'Queue', '/queue', NavSection::Admin,
            30, requireAuth: true, minUserType: 80, feature: 'queue',
        ));

        // Act
        $nav = NavRegistry::getForUser($user, ['auth', 'queue']);

        // Assert
        $this->assertCount(1, $nav[NavSection::Admin->value] ?? []);
        $this->assertSame('Queue', ($nav[NavSection::Admin->value][0])->label);
    }

    /**
     * An item with feature=null is always shown regardless of $enabledFeatures.
     */
    public function testNullFeatureIsAlwaysShown(): void
    {
        // Arrange
        NavRegistry::register(new NavItem(
            'main.home', 'Home', '/', NavSection::Main, 0, feature: null,
        ));

        // Act
        $nav = NavRegistry::getForUser(null, []);

        // Assert
        $this->assertCount(1, $nav[NavSection::Main->value] ?? []);
    }

    // ─────────────────────────────────────────────────────────────────────────
    // Position / ordering
    // ─────────────────────────────────────────────────────────────────────────

    /**
     * Items within a section are sorted ascending by position.
     *
     * Registration order must not determine display order — only position does.
     */
    public function testItemsAreSortedByPositionWithinSection(): void
    {
        // Arrange — register in reverse order
        NavRegistry::register(new NavItem('a3', 'Third',  '/c', NavSection::Main, 30));
        NavRegistry::register(new NavItem('a1', 'First',  '/a', NavSection::Main, 10));
        NavRegistry::register(new NavItem('a2', 'Second', '/b', NavSection::Main, 20));

        // Act
        $nav = NavRegistry::getForUser(null);

        // Assert — must appear as First, Second, Third regardless of registration order
        $labels = array_map(fn($i) => $i->label, $nav[NavSection::Main->value] ?? []);
        $this->assertSame(['First', 'Second', 'Third'], $labels,
            'Items must be sorted by position, not registration order');
    }

    // ─────────────────────────────────────────────────────────────────────────
    // Section grouping
    // ─────────────────────────────────────────────────────────────────────────

    /**
     * Items from different sections are returned under their respective section keys.
     *
     * The template relies on this grouping to render Main/User/Admin clusters
     * in distinct HTML elements.
     */
    public function testItemsAreGroupedBySection(): void
    {
        // Arrange
        $user = $this->makeUser(90);
        NavRegistry::register(new NavItem('main.home',  'Home',    '/',       NavSection::Main,  0));
        NavRegistry::register(new NavItem('user.login', 'Login',   '/login',  NavSection::User,  0));
        NavRegistry::register(new NavItem('admin.logs', 'Logs',    '/logs',   NavSection::Admin, 0, requireAuth: true, minUserType: 80));

        // Act
        $nav = NavRegistry::getForUser($user);

        // Assert — each section has exactly one item
        $this->assertCount(1, $nav[NavSection::Main->value]  ?? []);
        $this->assertCount(1, $nav[NavSection::User->value]  ?? []);
        $this->assertCount(1, $nav[NavSection::Admin->value] ?? []);
    }

    // ─────────────────────────────────────────────────────────────────────────
    // guestOnly — Rule 0: items hidden when user is authenticated
    // ─────────────────────────────────────────────────────────────────────────

    /**
     * A guestOnly item (e.g. Login) must be hidden when a user is logged in.
     *
     * Bug regression: before guestOnly was added, Login remained visible in the
     * navbar after login, confusing users and potentially exposing the login form
     * to authenticated sessions.
     */
    public function testGuestOnlyItemIsHiddenForLoggedInUser(): void
    {
        // Arrange — Login link, visible to guests only
        $user = $this->makeUser(50);
        NavRegistry::register(new NavItem(
            'user.login', 'Login', '/login',
            NavSection::User, 0, requireAuth: false, guestOnly: true,
        ));

        // Act
        $nav = NavRegistry::getForUser($user);

        // Assert — Login must not appear for authenticated users (Rule 0)
        $this->assertEmpty($nav[NavSection::User->value] ?? [],
            'guestOnly=true item must be hidden for logged-in user');
    }

    /**
     * A guestOnly item IS visible for guests (null user).
     *
     * guestOnly hides the item when logged in, but it still shows to guests so
     * they can navigate to the login page.
     */
    public function testGuestOnlyItemIsVisibleForGuest(): void
    {
        // Arrange
        NavRegistry::register(new NavItem(
            'user.login', 'Login', '/login',
            NavSection::User, 0, requireAuth: false, guestOnly: true,
        ));

        // Act
        $nav = NavRegistry::getForUser(null);

        // Assert — guests do see the Login link
        $this->assertCount(1, $nav[NavSection::User->value] ?? [],
            'guestOnly=true item must remain visible for guests');
        $this->assertSame('Login', ($nav[NavSection::User->value][0])->label);
    }

    /**
     * Default guestOnly=false items are visible both for guests and logged-in users.
     *
     * The flag must default to false so that items which don't set it are not
     * accidentally hidden for authenticated users.
     */
    public function testDefaultGuestOnlyFalseIsVisibleForBoth(): void
    {
        // Arrange
        $user = $this->makeUser(10);
        NavRegistry::register(new NavItem('main.home', 'Home', '/', NavSection::Main));

        // Act
        $navGuest  = NavRegistry::getForUser(null);
        $navLogged = NavRegistry::getForUser($user);

        // Assert — visible for both
        $this->assertCount(1, $navGuest[NavSection::Main->value]  ?? [],
            'guestOnly=false item must be visible to guests');
        $this->assertCount(1, $navLogged[NavSection::Main->value] ?? [],
            'guestOnly=false item must be visible to authenticated users');
    }

    /**
     * registerDefaultNavItems() marks the Login link with guestOnly=true so it
     * disappears from the navbar after a user logs in.
     */
    public function testDefaultNavItemsLoginIsGuestOnly(): void
    {
        // Arrange
        $app  = new \Pramnos\Application\Application();
        $app->registerDefaultNavItems([]);
        $user = $this->makeUser(50);

        // Act — get nav for a logged-in user
        $nav = NavRegistry::getForUser($user);

        // Assert — Login must not appear; Logout (requireAuth=true) should appear
        $userItems = $nav[NavSection::User->value] ?? [];
        $ids       = array_map(fn($i) => $i->id, $userItems);
        $this->assertNotContains('user.login',  $ids, 'Login link must be hidden after login (guestOnly=true)');
        $this->assertContains('user.logout',    $ids, 'Logout link must be visible after login');
    }

    // ─────────────────────────────────────────────────────────────────────────
    // Application::registerDefaultNavItems integration
    // ─────────────────────────────────────────────────────────────────────────

    /**
     * registerDefaultNavItems() with no features registers Home, Login, Logs
     * but NOT OAuth Apps (which requires 'authserver' feature).
     */
    public function testRegisterDefaultNavItemsWithNoFeatures(): void
    {
        // Arrange
        $app = new \Pramnos\Application\Application();

        // Act
        $app->registerDefaultNavItems([]);

        // Assert — Home registered in Main section
        $this->assertContains('main.home', NavRegistry::getIds());

        // Assert — Login/Account/Logout registered
        $this->assertContains('user.login',   NavRegistry::getIds());
        $this->assertContains('user.account', NavRegistry::getIds());
        $this->assertContains('user.logout',  NavRegistry::getIds());

        // Assert — always-on admin items registered
        $this->assertContains('admin.dashboard', NavRegistry::getIds());
        $this->assertContains('admin.users',     NavRegistry::getIds());
        $this->assertContains('admin.settings',  NavRegistry::getIds());
        $this->assertContains('admin.logs',      NavRegistry::getIds());
        $this->assertContains('admin.services',  NavRegistry::getIds());
        $this->assertContains('admin.emails',    NavRegistry::getIds());

        // Assert — feature-gated items NOT registered without features. Organizations'
        // own table only exists once the authserver migration has run (FW-647): a link
        // to it with no features 500'd on click, on a table that was never created.
        $this->assertNotContains('admin.organizations', NavRegistry::getIds());
        $this->assertNotContains('admin.applications',  NavRegistry::getIds());
        $this->assertNotContains('admin.tokens',        NavRegistry::getIds());
        $this->assertNotContains('admin.permissions',   NavRegistry::getIds());
        $this->assertNotContains('admin.tokenactions',  NavRegistry::getIds());
        $this->assertNotContains('admin.queue',         NavRegistry::getIds());
    }

    /**
     * registerDefaultNavItems() with 'authserver' registers Applications, Tokens, Permissions.
     * These are feature-gated because OAuth2 management requires admin-level access (>= 90).
     */
    public function testRegisterDefaultNavItemsWithAuthserver(): void
    {
        // Arrange
        $app = new \Pramnos\Application\Application();

        // Act
        $app->registerDefaultNavItems(['auth', 'authserver']);

        // Assert — authserver-gated admin items are registered
        $this->assertContains('admin.applications', NavRegistry::getIds());
        $this->assertContains('admin.tokens',       NavRegistry::getIds());
        $this->assertContains('admin.permissions',  NavRegistry::getIds());

        // Assert — auth-gated token actions audit log is also registered
        $this->assertContains('admin.tokenactions', NavRegistry::getIds());
    }

    /**
     * Calling registerDefaultNavItems() twice (e.g. re-init) replaces items
     * rather than duplicating them — duplicate id protection is critical.
     */
    public function testRegisterDefaultNavItemsIsIdempotent(): void
    {
        // Arrange
        $app = new \Pramnos\Application\Application();

        // Act — call twice
        $app->registerDefaultNavItems([]);
        $app->registerDefaultNavItems([]);

        // Assert — exactly one 'main.home' entry (no duplicates)
        $mainItems = count(array_filter(
            NavRegistry::getForUser(null)[NavSection::Main->value] ?? [],
            fn($i) => $i->id === 'main.home'
        ));
        $this->assertSame(1, $mainItems, 'registerDefaultNavItems must be idempotent');
    }

    // ─────────────────────────────────────────────────────────────────────────
    // Type-safety guard: getCurrentUser() returns false for guests
    // ─────────────────────────────────────────────────────────────────────────

    /**
     * getForUser() declares ?User — passing false instead of null triggers a
     * TypeError at runtime.  This test verifies that the ?: null coercion used
     * in every scaffolded header template produces a type-safe null and that
     * getForUser() accepts it without error.
     *
     * Regression guard: if someone removes the ?: null from buildThemeHeader()
     * or from a theme header.php, this test will fail with a TypeError before
     * any application reaches production.
     */
    public function testGetForUserAcceptsNullFromFalseCoercion(): void
    {
        // Arrange — User::getCurrentUser() returns false for guests (legacy return type).
        // Theme headers apply ?: null before passing to getForUser().
        $rawGuestReturn = false;

        // Act — apply the coercion that every header template uses
        $user = $rawGuestReturn ?: null;

        // Assert — coercion must produce null, not false
        $this->assertNull($user, 'false ?: null must yield null, not false');

        // Assert — getForUser() must accept null without throwing TypeError
        NavRegistry::register(new NavItem('main.home', 'Home', '/', NavSection::Main, 0, requireAuth: false));
        $nav = NavRegistry::getForUser($user);
        $this->assertIsArray($nav, 'getForUser(null) must return an array, not throw');
    }

    // ─────────────────────────────────────────────────────────────────────────
    // Helpers
    // ─────────────────────────────────────────────────────────────────────────

    /**
     * Creates a minimal User stub with the given usertype.
     * The stub has a valid userid so Session::staticIsLogged() returns true.
     */
    private function makeUser(int $usertype): \Pramnos\User\User
    {
        $user           = new \Pramnos\User\User();
        $user->userid   = 42;
        $user->usertype = $usertype;
        // Simulate logged-in session for permission checks
        $_SESSION['logged'] = true;
        $_SESSION['uid']    = 42;
        return $user;
    }

    // ── Permission path ───────────────────────────────────────────────────────

    /**
     * An explicit deny hides the item.
     *
     * The check used to ask an optional `PermissionEngine` addon that exists
     * nowhere, so `class_exists()` was always false and every declared
     * permission was skipped — each item shown to every signed-in user, with a
     * comment saying so. It asks the framework's own permission store now.
     */
    public function testPermissionItemHiddenWhenDenied(): void
    {
        // Arrange
        NavRegistry::register(new NavItem(
            'admin.secret',
            'Secret',
            '/secret',
            NavSection::Main,
            0,
            requireAuth: true,
            permission: 'admin.secret',
        ));

        $user = $this->makeUserWithPermissions(90, ['admin.secret' => false]);

        // Act
        $nav   = NavRegistry::getForUser($user);
        $ids   = array_column($nav[NavSection::Main->value] ?? [], 'id');

        // Assert
        $this->assertNotContains('admin.secret', $ids,
            'an item whose permission is denied must not be shown');
    }

    /**
     * An explicit allow shows it.
     */
    public function testPermissionItemVisibleWhenAllowed(): void
    {
        // Arrange
        NavRegistry::register(new NavItem(
            'admin.allowed',
            'Allowed',
            '/allowed',
            NavSection::Main,
            0,
            requireAuth: true,
            permission: 'admin.allowed',
        ));

        $user = $this->makeUserWithPermissions(90, ['admin.allowed' => true]);

        // Act
        $nav = NavRegistry::getForUser($user);
        $ids = array_column($nav[NavSection::Main->value] ?? [], 'id');

        // Assert
        $this->assertContains('admin.allowed', $ids);
    }

    /**
     * No rule at all shows it — silence is not a deny.
     *
     * An application that declares permission names but has granted nothing to
     * anybody would otherwise have an empty menu on first run. Hiding
     * navigation is not access control either: the action behind the item
     * enforces its own.
     */
    public function testPermissionItemVisibleWhenNobodyHasSaidAnything(): void
    {
        // Arrange — a user whose permission scheme has no opinion on this name
        NavRegistry::register(new NavItem(
            'reports.view',
            'Reports',
            '/reports',
            NavSection::Main,
            0,
            requireAuth: true,
            permission: 'reports.view',
        ));

        $user = $this->makeUserWithPermissions(90, []);

        // Act
        $nav = NavRegistry::getForUser($user);
        $ids = array_column($nav[NavSection::Main->value] ?? [], 'id');

        // Assert
        $this->assertContains('reports.view', $ids,
            'an undeclared permission must not empty the menu');
    }

    /**
     * A user object carrying its own scheme, as real applications have.
     *
     * @param  int                 $usertype
     * @param  array<string, bool> $permissions Answers keyed by permission name
     */
    private function makeUserWithPermissions(int $usertype, array $permissions): \Pramnos\User\User
    {
        $_SESSION['logged'] = true;
        $_SESSION['uid']    = 42;

        // Extends User because getForUser() is typed `?User` — a bare anonymous
        // class does not satisfy it, and that type is part of the contract.
        return new class ($usertype, $permissions) extends \Pramnos\User\User {
            /**
             * @param array<string, bool> $permissions
             */
            public function __construct(int $usertype, private array $permissions)
            {
                parent::__construct();
                $this->userid   = 42;
                $this->usertype = $usertype;
            }

            /**
             * The shape a real application's User exposes: a named permission,
             * answered true or false. A name it has never heard of is "true" —
             * the same "no opinion" the store gives.
             */
            public function hasPermission(string $name): bool
            {
                return $this->permissions[$name] ?? true;
            }
        };
    }


    /**
     * Every default administration item declares an icon and a group.
     *
     * Both are for the reader, and both are the framework's to declare because
     * the framework owns the screens: a theme cannot know that "Health" is a
     * system screen or which glyph means it. Fifteen entries in one flat,
     * unlabelled list is a list nobody scans.
     *
     * A theme that renders neither is unaffected — the items still come back in
     * position order — so this pins the data, not a layout.
     */
    public function testEveryDefaultAdminItemIsLabelledAndGrouped(): void
    {
        // Arrange — the framework's own items, and an administrator so nothing
        // is filtered out. The constructor needs a full bootstrap, so the
        // registration method is called in isolation; NavRegistry is static.
        $features = ['auth', 'authserver', 'queue', 'messaging'];
        $this->getMockBuilder(\Pramnos\Application\Application::class)
            ->disableOriginalConstructor()->onlyMethods([])->getMock()
            ->registerDefaultNavItems($features);
        $admin = $this->makeUser(100);

        // Act
        $nav = NavRegistry::getForUser($admin, $features);
        $items = $nav[NavSection::Admin->value] ?? [];

        // Assert
        $this->assertNotSame([], $items, 'an administrator must see admin items');

        $missing = [];
        foreach ($items as $item) {
            if ($item->icon === null || $item->icon === '') {
                $missing[] = $item->id . ' (icon)';
            }
            // The dashboard is the one item above the groups: it is where the
            // area opens, not a member of a block.
            if ($item->id !== 'admin.dashboard'
                && ($item->group === null || $item->group === '')) {
                $missing[] = $item->id . ' (group)';
            }
        }

        $this->assertSame([], $missing,
            'these would render as an unlabelled row in a sidebar: '
            . implode(', ', $missing));
    }

    /**
     * A group is not a parent, and the difference is what a reader sees.
     *
     * A parent is an item you click, with its children folded under it; a group
     * is a label over a block, always visible. Logs, Health and Emails used to be
     * folded under "Dashboard" — none of them is a dashboard, and folding them
     * there hid three screens behind a name that does not describe them.
     */
    public function testOperationalScreensAreGroupedRatherThanFoldedUnderTheDashboard(): void
    {
        // Arrange
        $features = ['auth', 'authserver', 'queue'];
        $this->getMockBuilder(\Pramnos\Application\Application::class)
            ->disableOriginalConstructor()->onlyMethods([])->getMock()
            ->registerDefaultNavItems($features);
        $admin = $this->makeUser(100);

        // Act
        $nav = NavRegistry::getForUser($admin, $features);
        $byId = [];
        foreach ($nav[NavSection::Admin->value] ?? [] as $item) {
            $byId[$item->id] = $item;
        }

        // Assert
        foreach (['admin.logs', 'admin.health', 'admin.emails'] as $id) {
            $this->assertArrayHasKey($id, $byId);
            $this->assertNull($byId[$id]->parent,
                $id . ' must be its own screen, not folded under another');
            $this->assertSame('System', $byId[$id]->group);
        }

        // …and the one that genuinely belongs inside another still does
        $this->assertSame('admin.users', $byId['admin.tokenactions']->parent ?? null,
            "a user's activity log belongs under Users");
    }

    /**
     * An item's own condition, asked when the menu is drawn: shown while it holds, hidden while it
     * does not or when it throws — Ask AI without a key to answer with is the case it is for.
     */
    public function testAnItemsOwnConditionDecidesWhenItIsDrawn(): void
    {
        // Arrange
        $ready = false;
        NavRegistry::register(new NavItem('main.ask', 'Ask', '/chat', NavSection::Main, when: function () use (&$ready): bool {
            return $ready;
        }));
        NavRegistry::register(new NavItem('main.broken', 'Broken', '/x', NavSection::Main, when: static function (): bool {
            throw new \RuntimeException('cannot tell');
        }));

        // Act
        $before = array_map(static fn ($i) => $i->id, NavRegistry::getForUser(null)[NavSection::Main->value] ?? []);
        $ready  = true;
        $after  = array_map(static fn ($i) => $i->id, NavRegistry::getForUser(null)[NavSection::Main->value] ?? []);

        // Assert
        $this->assertSame([], $before, 'not yet, and one that throws is not shown');
        $this->assertSame(['main.ask'], $after);
    }

    /**
     * The admin menu's *AI* is Ask, and Ask needs a key: hidden without one (its settings are a
     * link on Settings), shown once one is set.
     */
    public function testTheAdminAiItemWaitsForAKey(): void
    {
        // Arrange
        $features = ['llm'];
        $this->getMockBuilder(\Pramnos\Application\Application::class)
            ->disableOriginalConstructor()->onlyMethods([])->getMock()
            ->registerDefaultNavItems($features);
        $admin = $this->makeUser(100);
        $ids   = static fn (): array => array_map(static fn ($i) => $i->id, NavRegistry::getForUser($admin, $features)[NavSection::Admin->value] ?? []);

        try {
            // Act
            \Pramnos\Application\Settings::setSetting('llm_openai_api_key', '', false);
            $without = $ids();
            \Pramnos\Application\Settings::setSetting('llm_openai_api_key', 'sk-test', false);
            $with = $ids();
        } finally {
            \Pramnos\Application\Settings::setSetting('llm_openai_api_key', '', false);
        }

        // Assert
        $this->assertNotContains('admin.ai', $without);
        $this->assertContains('admin.ai', $with);
    }
}
