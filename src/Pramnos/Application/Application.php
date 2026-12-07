<?php

namespace Pramnos\Application;
use Pramnos\Framework\Base;
/**
 * @copyright   (c) 2005 - 2026 Yannis - Pastis Glaros
 * @author      Yannis - Pastis Glaros <mrpc@pramnoshosting.gr>
 * @license    MIT
 */
class Application extends Base
{
    /**
     * Current Active Controller
     * @var mixed
     */
    public $activeController = null;

    public $currentUser = null;
    /**
     * Per-request CSP nonce. Generated once in exec() and used in render()
     * @var string
     */
    public $cspNonce = '';
    /**
     * Main Application Information
     * @var string
     */
    public $applicationInfo = array();

    /** @var bool Whether this process is the console rather than a request */
    private static $consoleContext = false;

    /** @var bool Whether an explicit caller has lifted the migrations.auto gate */
    private $autoMigrationsForced = false;

    /** Maintenance raised by a person, through `maintenance:on`. */
    public const MAINTENANCE_MANUAL = 'manual';

    /** Maintenance raised by the framework for the duration of some work. */
    public const MAINTENANCE_AUTOMATIC = 'automatic';

    /** A flag file written before the origin was recorded. */
    public const MAINTENANCE_UNKNOWN = 'unknown';

    /** How the origin is written into the flag file. */
    public const MAINTENANCE_ORIGIN_PREFIX = 'Origin: ';
    /**
     * Current Language name
     * @var string
     */
    public $language = '';
    /**
     * Session object
     * @var \Pramnos\Http\Session
     */
    public $session;
    /**
     * Application Name
     * @var string
     */
    public $appName = '';

    /**
     * The sub-application this request belongs to, or '' for the site itself.
     *
     * `'Admin'` inside the administration area, which makes the framework look for
     * `<Namespace>\Admin\Controllers\X` and `src/Admin/Views/x` before the site's
     * own — the same separation the JSON API has in `src/Api/`.
     *
     * The point is not tidiness. An administration screen that also answers on its
     * bare path is a second front door to the same code with the public theme, no
     * sidebar and none of the area's usertype floor. Once a project's admin
     * controllers live under `src/Admin/`, `/Users` finds nothing and `/admin/Users`
     * is the only way in.
     *
     * Empty for every project that has not moved anything, and the site's own paths
     * are still searched after the area's — so a shared view, a shared controller and
     * an application with no `src/Admin` at all keep working exactly as before.
     *
     * @var string
     */
    public string $area = '';
    /**
     * Settings Object
     * @var Settings
     */
    public $settings;
    /**
     * Database object
     * @var \Pramnos\Database\Database
     */
    public $database;
    /**
     * Default controller to run. Defaults to "home"
     * @var string
     */
    public $defaultController = 'home';
    /**
     * Current controller name
     * @var string
     */
    public $controller = '';
    /**
     * Current action to run
     * @var string
     */
    public $action;
    /**
     * What the URL said the route was, as {@see init()} read it.
     *
     * Kept so {@see exec()} can tell a route that nothing has touched since boot
     * from one an application deliberately assigned — `$app->controller = 'x'`
     * between `init()` and `exec()` must still win. Null until `init()` has run.
     *
     * @var array{0: string, 1: string}|null
     */
    private $routeAtInit = null;
    /**
     * Controller information
     * @var string
     */
    private $controllerInfo = array(
        "type" => '',
        "title" => '',
        "id" => null
    );
    private $_isStartPage = true;
    /**
     * Redirect address
     * @var string
     */
    private $_redirect = null;
    /**
     * Did the application already initialize?
     * @var bool
     */
    protected $initialized = false;

    /**
     * Guards against running the auto-migration check more than once per
     * Application instance (e.g. if exec() is called multiple times).
     * Protected so test subclasses can inspect or reset the flag.
     * @var bool
     */
    protected bool $autoMigrationsChecked = false;
    /**
     * Application instances
     * @var Application[]
     */
    protected static $appInstances = array();
    /**
     * Last used application name
     * @var string
     */
    protected static $lastUsedApplication = null;

    /** The name this instance is registered under in the application registry. */
    private string $instanceKey = 'default';

    /**
     * The registry name of an application built with no name: `default` for the site.
     * {@see Api} answers `api`, so building the API does not replace the site.
     */
    protected static function defaultInstanceName(): string
    {
        return 'default';
    }

    /**
     * The application registered under this name, or null — without building one.
     *
     * {@see getInstance()} builds an application when none is registered, which is a side
     * effect a caller that only wants to know may not want.
     */
    public static function instanceNamed(string $name): ?self
    {
        return self::$appInstances[$name] ?? null;
    }

    /**
     * Make this application the one {@see currentInstance()} and an argument-less
     * {@see getInstance()} answer with, and say which one was before.
     *
     * For code that drives more than one application in a process, as a test client does:
     * anything a request runs that asks for "the application" must get the one handling it.
     *
     * @return string|null The previous current application's name, for {@see restoreCurrentInstance()}
     */
    public function makeCurrentInstance(): ?string
    {
        $previous = self::$lastUsedApplication;
        // An instance the registry does not hold under its name — one built without the
        // constructor, or replaced since — gets a name of its own rather than taking a slot
        // that belongs to another application.
        if ((self::$appInstances[$this->instanceKey] ?? null) !== $this) {
            $this->instanceKey = isset(self::$appInstances[$this->instanceKey])
                ? $this->instanceKey . '#' . spl_object_id($this)
                : $this->instanceKey;
            self::$appInstances[$this->instanceKey] = $this;
        }
        self::$lastUsedApplication = $this->instanceKey;

        return $previous;
    }

    /**
     * Make the site the current application again, if one is registered.
     *
     * For the start of each test: the current application is process-wide, so one built by
     * the test before — the API, typically — would otherwise answer for the next test's
     * argument-less {@see getInstance()} and bare `TestClient`. `BaseTestCase` calls this in
     * `setUp()`.
     */
    public static function resetCurrentInstance(): void
    {
        self::$lastUsedApplication = isset(self::$appInstances['default']) ? 'default' : null;
    }

    /**
     * Put back the application {@see makeCurrentInstance()} replaced.
     */
    public static function restoreCurrentInstance(?string $name): void
    {
        self::$lastUsedApplication = $name;
    }

    /**
     * Service providers queued for bootstrap.
     *
     * Populated by addProvider() before init() and by bootServiceProviders()
     * from FeatureRegistry during init().
     *
     * @var ServiceProvider[]
     */
    protected array $serviceProviders = [];

    /**
     * Extra paths to look when getting models or views
     * @var array
     */
    protected $extraPaths = array();
    /**
     * Breadcrumbs
     * @var \Pramnos\Html\Breadcrumb
     */
    protected $breadcrumbs;

    /**
     * Application class constructor
     * @param string $appName Application Name used for namespaces
     */
    public function __construct($appName = '')
    {
        /*
         * The maintenance flag stops **traffic**, and the console is not traffic.
         *
         * Answering the HTML page here made every console command exit with a web
         * page the moment the flag went up — including `migrate`, which is the
         * work maintenance is usually raised *for*, and `maintenance:off`, which
         * is the way back. The only way out was deleting the file by hand, which
         * is the state this whole feature exists to replace.
         *
         * Keyed on a marker `Pramnos\Console\Application` sets before it builds
         * this, rather than on `PHP_SAPI`: a cron worker or a deploy script
         * booting an application under the CLI *should* still be held off a schema
         * in flux, and it does not set the marker.
         *
         * A resettable static and not a constant, which was the first attempt: a
         * constant cannot be undefined, so one test constructing a console
         * application disabled this guard for every test after it in the same
         * process, and the suite started depending on its own order.
         */
        if (!defined('PRAMNOS_DEFINES')) {
            $this->setDefines();
        }
        // A fatal error leaves only a file and line in PHP's log; this adds what was running.
        // Once per process, here because web requests and console commands both pass through.
        \Pramnos\Logs\FatalErrorReporter::register();
        $this->appName = $appName;
        if ($appName == '') {
            /*
             * Registered under the class's own default name, not always `default`.
             *
             * The API application is built with no name too, and used to take `default` —
             * the site's slot. In one process holding both (a test suite above all), building
             * the API replaced the site, and every later request meant for the site was
             * resolved by the API's controllers: a page that should be a 404 answered 200 with
             * an empty body, but only when an API test had run first. The configuration is
             * still `app.php`; only the registry key differs.
             */
            $this->instanceKey = static::defaultInstanceName();
            self::$appInstances[$this->instanceKey] = $this;
            self::$lastUsedApplication = $this->instanceKey;
            $this->applicationInfo = self::loadApplicationInfo(
                APP_PATH . DS . 'app.php'
            );
        } else {
            $this->instanceKey = $appName;
            self::$appInstances[$appName] = $this;
            self::$lastUsedApplication = $appName;
            $this->applicationInfo = self::loadApplicationInfo(
                APP_PATH . DS . $appName . '.php'
            );
        }

        /*
         * After `app.php`, because the breadcrumb reads it.
         *
         * `Breadcrumb::__construct()` seeds `listClass` from
         * `ComponentClasses::get('breadcrumb')`, which reads `component_classes` out of
         * `applicationInfo`. Built at the top of this constructor it ran twenty-eight
         * lines before that array existed, so `currentInstance()` answered null, the
         * `?->` swallowed it, and the framework's own `pf-breadcrumb` won whatever the
         * application had configured.
         *
         * The failure was silent in both directions: no warning that the key had been
         * ignored, and nothing to suggest that *timing* was the reason. An application
         * upgrading from the hardcoded Bootstrap class lost its breadcrumb styling, found
         * the documented setting, set it, and saw no change.
         *
         * Nothing between the old position and this one reads `$this->breadcrumbs`.
         */
        if ($this->breadcrumbs === null) {
            $this->breadcrumbs = new \Pramnos\Html\Breadcrumb();
        }
        /*
         * Moved to here, after `app.php` is read, so the exemption below can be
         * configured. What runs before it now is `setDefines()` and one file read —
         * both cheap, neither of them a request. The maintenance page's own path is a
         * literal `/`, so nothing here depends on a constant that is not set yet; that
         * dependency is what once made this a fatal, and moving later reduces the class
         * of it rather than adding to it.
         */
        if (!self::inConsoleContext()
            && file_exists($this->maintenanceFlagFile())
            && !$this->requestIsMaintenanceExempt()
        ) {
            $this->showError($this->maintenanceMessage());
        }

        // Before anything builds a Request, because that is when the path is
        // split into controller and action — and the prefix must be gone by then.
        $this->beginRequest();

        /**
         * Two bases, and each one names what it is:
         *
         *   - **`sURL`** — the site. `sURL . 'login'`, `sURL . 'assets/…'`.
         *   - **`URL`**  — the administration area. `URL . 'Users'`.
         *
         * `URL` used to be a second name for the site URL, from before the
         * framework had an administration area at all: `sURL` was defined *from*
         * it and nothing else read it. Now it is the area's base — what a template
         * inside `/admin` concatenates onto — so the two constants answer the two
         * questions a link has.
         *
         * With no area configured `URL` is exactly `sURL`, so a template carrying
         * it works in an application that mounted one and an application that did
         * not. `adminUrl('Users')` is the same answer for code that runs with no
         * constants defined — a controller under test, a CLI render.
         *
         * Both end in a slash, because a base is something a caller concatenates
         * onto; the day `URL` did not, every breadcrumb in the area pointed at
         * `/adminusers`.
         *
         * Defined after `beginRequest()`: that is what reads the `admin` config and
         * hands `AdminArea` its prefix.
         */
        if (!defined('sURL')) {
            // @codeCoverageIgnoreStart
            // sURL is defined by the first Application() construction; subsequent
            // constructions (in the same process) skip this entire block.
            $siteUrl = getUrl();
            define('sURL', $appName == '' ? $siteUrl : basename($siteUrl));
            // @codeCoverageIgnoreEnd
        }
        if (!defined('URL')) {
            define('URL', \Pramnos\Http\AdminArea::url());
        }

        parent::__construct();
    }

    /**
     * Read an application configuration file (app/app.php or app/<name>.php).
     *
     * The file is optional: a project that has not been scaffolded yet (the
     * `pramnos init` bootstrap case — the framework is installed via Composer
     * but app/app.php does not exist) must still be able to construct an
     * Application, otherwise the console front-controller fatals before `init`
     * ever gets the chance to create that file. A missing or malformed config
     * therefore yields an empty info array; every consumer already treats the
     * individual keys as optional.
     *
     * An existing file is returned exactly as before — including a config that
     * returns an object — so nothing changes for a scaffolded project. Only a
     * scalar/null return (a half-written file, or one missing its `return`)
     * degrades to [], instead of assigning a scalar that would break every
     * later `$app->applicationInfo['…']` read.
     *
     * @param  string $file Absolute path of the configuration file
     * @return array|object Application information, or [] when unavailable
     */
    /**
     * The application's config file, read without constructing anything.
     *
     * A `require` of an array literal — no defines, no database, no session, no
     * language, no theme. That distinction is the whole reason this exists: the
     * thing {@see \Pramnos\Cache\Page\PageCache::serveEarly()} avoids is
     * `init()`, and reading a config file is three orders of magnitude away from it.
     *
     * ## Why the early serve needs it
     *
     * `serveEarly()` used to take its configuration as an argument, so the
     * `pagecache` block had to be **copied by hand into `www/index.php`** beside the
     * one in `app.php`. That is the same failure as reading the config from the
     * wrong place, arriving by a different route: change `bypassCookies` in
     * `app.php`, forget the copy, and the early path keeps serving a signed-in page
     * to everybody from rules that no longer exist anywhere else. Reading the file
     * makes one declaration the only declaration — and hands `serveEarly()` the
     * `csp` block in the same breath, which is what lets a hit carry a policy.
     *
     * ## The paths, and why `null` matters
     *
     * `APP_PATH` when the application has already booted, `ROOT . /app` when it has
     * not — `setDefines()` derives the first from the second, and every front
     * controller defines `ROOT` before the autoloader. When neither is defined, or
     * the file is not there, the answer is **`null` rather than `[]`**: "there is no
     * configuration to read" and "the configuration says nothing" are different
     * answers, and a caller about to send a security header on the strength of it
     * must be able to tell them apart.
     *
     * @param  string $app Application name; `'default'` reads `app.php`
     * @return array<string,mixed>|null Null when there is no file to read
     */
    public static function readApplicationConfig(string $app = 'default'): ?array
    {
        if (defined('APP_PATH')) {
            $dir = APP_PATH;
        } elseif (defined('ROOT')) {
            $dir = ROOT . DIRECTORY_SEPARATOR . 'app';
        } else {
            return null;
        }

        $file = $dir . DIRECTORY_SEPARATOR
            . ($app === '' || $app === 'default' ? 'app.php' : $app . '.php');

        if (!file_exists($file)) {
            return null;
        }

        return (array) self::loadApplicationInfo($file);
    }

    protected static function loadApplicationInfo($file)
    {
        if (!file_exists($file)) {
            return array();
        }
        $info = require $file;
        return (is_array($info) || is_object($info)) ? $info : array();
    }

    /**
     * Setup initial defines for the application
     */
    protected function setDefines()
    {
        // @codeCoverageIgnoreStart
        // Every define() body below is guarded by !defined(...).  By the time any
        // test constructs an Application these constants are already set (by the
        // test bootstrap or by an earlier Application() call in the same process),
        // so none of the define() bodies are ever entered during testing.
        if (!defined('DS')) {
            define('DS', DIRECTORY_SEPARATOR);
        }
        if (!defined('APP_PATH')) {
            define('APP_PATH', ROOT . DS . 'app');
        }
        if (!defined('INCLUDES')) {
            define('INCLUDES', 'src');
        }
        if (!defined('CONFIG')) {
            define('CONFIG', basename(APP_PATH) . DS . 'config');
        }
        if (!defined('VAR_PATH')) {
            define('VAR_PATH', ROOT . DS . 'var');
        }
        if (!defined('CACHE_PATH')) {
            define('CACHE_PATH', VAR_PATH . DS . 'cache');
        }
        if (!defined('VAR_PATH')) {
            define('VAR_PATH', ROOT . DS . 'var');
        }
        if (!defined('ADDONS_PATH')) {
            define('ADDONS_PATH', APP_PATH . DS . 'addons');
        }
        if (!defined('LOG_PATH')) {
            define('LOG_PATH', VAR_PATH);
        }
        if (!defined('DB_USERSTABLE')) {
            define('DB_USERSTABLE', "#PREFIX#users");
        }
        if (!defined('DB_USERGROUPSTABLE')) {
            define('DB_USERGROUPSTABLE', "#PREFIX#usergroups");
        }
        if (!defined('DB_USERGROUPSUBSCRIPTIONS')) {
            define('DB_USERGROUPSUBSCRIPTIONS', "#PREFIX#userstogroups");
        }
        if (!defined('DB_USERDETAILSTABLE')) {
            define('DB_USERDETAILSTABLE', "#PREFIX#userdetails");
        }
        if (!defined('DB_PERMISSIONSTABLE')) {
            define('DB_PERMISSIONSTABLE', "#PREFIX#permissions");
        }
        // @codeCoverageIgnoreEnd
        ini_set('error_log', LOG_PATH . DS . 'logs' . DS . 'php_error.log');
        ini_set('log_errors', '1');
        define('PRAMNOS_DEFINES', true);
    }

    /**
     * Queues a service provider for bootstrapping.
     *
     * Must be called before init(). The provider will be registered and booted
     * alongside feature-registry providers during init().
     *
     * @param ServiceProvider $provider
     */
    public function addProvider(ServiceProvider $provider): void
    {
        $this->serviceProviders[] = $provider;
    }

    /**
     * The application's service container, created on first use.
     *
     * Service providers bind into `$app->container` and commands read from it,
     * but nothing ever created it: `container` is a magic property, so it read
     * back as `null` and every one of those call sites died with "Call to a
     * member function on null" — `mcp:serve` on launch, and `init()` itself for
     * any application that enabled the `mcp` or `webhook` feature.
     *
     * Created lazily rather than in `init()` because the console reaches the
     * application without initialising it, which is exactly the path that
     * crashed. The instance is stored back on `$this->container`, so the
     * existing `$app->container->…` call sites keep working unchanged.
     */
    public function getContainer(): Container
    {
        $existing = $this->container;
        if ($existing instanceof Container) {
            return $existing;
        }

        $container = new Container();
        $this->container = $container;

        return $container;
    }

    /**
     * Register and boot the providers this application's features declare.
     *
     * Public, and the reason is a reported dead end: this is called from
     * {@see init()}, so an application that deliberately does not run the MVC boot —
     * a console-safe bootstrap, an attribute-routed HTTP kernel of its own — got **no
     * providers at all**, while looking fully configured. Listing `debug` in
     * `app.php`'s features array was necessary and not sufficient, and nothing said
     * so: the symptom is that everything looks right and no response ever carries a
     * debug payload. Such an application can now opt in with one call.
     *
     * Safe to call once. Calling it twice would register every provider twice, so a
     * bootstrap that also calls `init()` should not call this as well.
     *
     * @return void
     */
    public function bootFeatureProviders(): void
    {
        $this->bootServiceProviders();
    }

    /**
     * Instantiates providers from enabled FeatureRegistry features, merges
     * them with any manually-added providers, then runs register() on all
     * followed by boot() on all.
     */
    protected function bootServiceProviders(): void
    {
        foreach (FeatureRegistry::getEnabled() as $feature) {
            $class = FeatureRegistry::getProvider($feature);
            if ($class !== null && class_exists($class)) {
                $this->serviceProviders[] = new $class($this);
            }
        }

        // Auto-activate the DebugBar in development/debug mode even when the
        // app has not listed 'debug' in its features array.  Mirrors the
        // Laravel Debugbar experience: set APP_DEBUG (or the DEVELOPMENT constant)
        // and the toolbar appears on every HTML page.
        //
        // A valid debug token counts too, and that is the only way the toolbar
        // ever loads on a live server. It is checked here rather than inside
        // isDebugMode(), because that method also decides whether errors are
        // shown to the browser — a debug token must open the toolbar for one
        // person, not turn a production server into a development one.
        //
        // Asked through the toolbar's own gate rather than through `isDebugMode()`. That
        // method also decides whether errors are shown, and it still reads the `debug` and
        // `development` **settings** for that purpose — but a settings row must not open the
        // toolbar: it is editable from `/admin/Settings`, it applies to every visitor, and
        // what the toolbar carries is every query with its bindings, the session's keys and
        // the request's authentication state. Two expressions of one question also meant an
        // installation could satisfy one gate and not the other, leaving a provider
        // registered and inert.
        if (!FeatureRegistry::isEnabled('debug')
            && \Pramnos\Debug\DebugBarServiceProvider::toolbarAllowed()) {
            $class = FeatureRegistry::getProvider('debug');
            if ($class !== null && class_exists($class)) {
                $this->serviceProviders[] = new $class($this);
            }
        }

        foreach ($this->serviceProviders as $provider) {
            $provider->register();
        }
        foreach ($this->serviceProviders as $provider) {
            $provider->boot();
        }
    }

    /**
     * Load the theme named in the application configuration, if there is one.
     *
     * @param  object|null $document
     * @return void
     */
    public function loadConfiguredTheme($document): void
    {
        if (!isset($this->applicationInfo['theme'])
            || $this->applicationInfo['theme'] == ''
            || $this->applicationInfo['theme'] == null
            || !is_object($document)
            || !method_exists($document, 'loadtheme')) {
            return;
        }

        $document->loadtheme($this->applicationInfo['theme'], '', $this);
    }

    /**
     * Load the theme after the controller has run, when that was deferred.
     *
     * By this point the response type is known — a controller answering with
     * JSON has asked for that document — so a theme is built only when
     * something is going to render one. On a page that keeps talking to the
     * server after it loads, that is the difference between building a theme
     * once and building it on every datatable page, every autocomplete, every
     * save.
     *
     * Does nothing unless the application opted in.
     *
     * @param  object|null $document
     * @return void
     */
    protected function loadThemeIfDeferred($document): void
    {
        if (!$this->lazyThemeEnabled() || !$this->documentCanRenderATheme($document)) {
            return;
        }

        $this->loadConfiguredTheme($document);
    }

    /**
     * Has the application asked for the theme to be built only when needed?
     *
     * Off by default. A controller may read `$document->themeObject` while it
     * runs, and deferring the load would hand it a null it never used to get —
     * so an application says when that is safe for its own controllers.
     *
     * ```php
     * // app/app.php
     * return ['theme' => 'default', 'lazytheme' => true, ...];
     * ```
     *
     * @return bool
     */
    protected function lazyThemeEnabled(): bool
    {
        if (!empty($this->applicationInfo['lazytheme'])) {
            return true;
        }

        $setting = Settings::getSetting('lazytheme');

        return $setting === true || $setting === '1'
            || $setting === 'true' || $setting === 'yes';
    }

    /**
     * Should the session wait until something actually uses it?
     *
     * ```php
     * // app/app.php
     * return ['session' => 'lazy', ...];
     * ```
     *
     * Off by default, and deliberately not the other way round. Two hundred-odd places in
     * this framework read `$_SESSION` directly, and an application may well have as many
     * of its own; changing what they find on an upgrade is not something a minor release
     * gets to do.
     *
     * ## What "lazy" means, and what it does not
     *
     * It means *do not create a session for a visitor who has none*. A request arriving
     * with a session cookie still starts one at exactly the point it always did, so
     * everything reading `$_SESSION` — `Session::staticIsLogged()` first among them —
     * behaves as before for anybody who has ever had a session.
     *
     * The naive reading, "never start one", would have `staticIsLogged()` report every
     * signed-in visitor as anonymous until something happened to call a token helper.
     * That is a mode nobody could turn on.
     *
     * ## Why it exists
     *
     * `init()` started a session unconditionally, so every response carried
     * `Set-Cookie: PHPSESSID` — including a page render for an anonymous visitor who
     * never reads or writes a thing. {@see \Pramnos\Cache\Page\PageCache} refuses to
     * store a response that sets a cookie, correctly, because such a response is
     * per-visitor in its body too. So the page cache and the session were mutually
     * exclusive as shipped, and an application turning the cache on found it stored
     * nothing for a reason in two lines it did not write.
     *
     * Reported from a consuming application that had removed every other cookie it set:
     * one `Set-Cookie` left on an anonymous page, and it was this one.
     *
     * ## What an application has to do
     *
     * Anything of its own writing `$_SESSION` on a request that may not have a session
     * must call `$app->session->ensureStarted()` first. The framework's own write paths
     * already do. A write without it goes into a plain array and is gone at the end of
     * the request — silently, which is the whole reason this is opt-in.
     *
     * @return bool
     */
    protected function lazySessionEnabled(): bool
    {
        $configured = $this->applicationInfo['session'] ?? null;
        if (is_string($configured)) {
            return strtolower($configured) === 'lazy';
        }

        $setting = Settings::getSetting('session');

        return is_string($setting) && strtolower($setting) === 'lazy';
    }

    /**
     * Can this document put a theme to use?
     *
     * `html`, `amp` and `print` render a page, and therefore a theme — a
     * printable invoice may well want the site's styling. Everything else —
     * `json`, `raw`, `rss`, `png` — has nowhere to put one.
     *
     * An unknown or missing type is treated as themeable, so a custom document
     * type an application registered keeps working as it did.
     *
     * Protected rather than private so an application with an unusual document
     * type can widen it.
     *
     * @param  object|null $document The document this request will render
     * @return bool
     */
    protected function documentCanRenderATheme($document): bool
    {
        if (!is_object($document)) {
            return true;
        }

        // The document the controller actually chose. `Factory::getDocument()`
        // sets the static default type, so a controller that switched to JSON
        // has changed this even though $document is still the instance the
        // request started with.
        $type = \Pramnos\Document\Document::$type ?? ($document->type ?? 'html');

        return !in_array($type, ['json', 'raw', 'rss', 'png'], true);
    }

    /**
     * Is this application running in debug / development mode?
     *
     * Checked in order: the `APP_DEBUG` environment variable, the `DEVELOPMENT`
     * constant, the `debug` setting, the `development` setting.
     *
     * Public because an application has the same question and had no way to ask it:
     * re-implementing this four-way check is precisely how two definitions of
     * "development" drift apart, and one of them then decides something the other
     * one would not have.
     *
     * Note what it deliberately does **not** include: a debug-access token. A token
     * opens the toolbar for one browser on a live server, and must not turn that
     * server into a development one — this method also governs whether errors are
     * shown. See {@see \Pramnos\Debug\DebugAccess::isGranted()} for that question.
     *
     * @return bool
     */
    public function isDebugMode(): bool
    {
        // NOTE: this one still reads the `debug` and `development` settings, and it is the
        // *widest* of the three questions. For "is a developer looking at this request",
        // which is what decides whether internals are written into a page, ask
        // {@see isDeveloperEnvironment()} — a settings row must not change what a visitor's
        // page source contains.

        $env = getenv('APP_DEBUG');
        if ($env !== false && $env !== '' && $env !== '0' && $env !== 'false') {
            return true;
        }
        if (defined('DEVELOPMENT') && DEVELOPMENT === true) {
            return true;
        }
        $debug = Settings::getSetting('debug');
        if ($debug === true || $debug === '1' || $debug === 'true' || $debug === 'yes') {
            return true;
        }
        $dev = Settings::getSetting('development');
        return $dev === true || $dev === '1' || $dev === 'true' || $dev === 'yes';
    }

    /**
     * Whether this deployment is a development one.
     *
     * The environment or the constant, and nothing else. Two things are deliberately not
     * here:
     *
     *  - **the `debug` and `development` settings.** They are rows in the settings table,
     *    editable from `/admin/Settings`, and they apply to every visitor of the site. A row
     *    like that must not decide whether internals are written into a page: the view-path
     *    comment this gates was in the source of every rendered page, indexed along with it,
     *    telling anybody who looked where the application's files live.
     *  - **a debug token.** A token opens the *toolbar* for one browser on a live server, on
     *    purpose. It should not also start rewriting the HTML that everybody else's cache and
     *    crawler will see.
     *
     * `isDebugMode()` remains the wider question — it still reads the settings, and it is
     * what an application should ask about its own error display.
     */
    public static function isDeveloperEnvironment(): bool
    {
        $env = function_exists('envvar') ? envvar('APP_DEBUG', null) : (getenv('APP_DEBUG') ?: null);

        if (is_string($env)) {
            $env = strtolower(trim($env));
        }

        if ($env !== null && $env !== '' && $env !== '0' && $env !== 'false'
            && $env !== false && $env !== 0
        ) {
            return true;
        }

        return defined('DEVELOPMENT') && DEVELOPMENT === true;
    }

    /**
     * Load the database, session and settings classes
     */
    public function init($settingsFile = '')
    {
        // @codeCoverageIgnoreStart
        // init() connects to the database, starts the session, and boots all
        // service providers.  Unit tests use stub Application instances with
        // initialized=true and never call init() directly; full coverage is
        // provided by the integration test suite which runs against real DB containers.
        if ($this->initialized === true) {
            return;
        }
        if (PHP_VERSION_ID < 80100) {
            $this->showError("Pramnos Framework requires PHP 8.1.0 or greater. You are running PHP " . PHP_VERSION . ".");
        }
        // Bootstrap is the classic invisible cost — connecting to the database,
        // booting service providers and starting the session all happen before
        // a single line of application code runs, and none of it was on the
        // timeline. It cannot be timed the usual way either: the collector that
        // would record it is registered *by* one of these phases. So each phase
        // is measured here and handed over at the end, with absolute times, once
        // there is something to hand them to.
        $bootstrapStart = microtime(true);

        $this->settings = Settings::getInstance($settingsFile);
        $this->database = \Pramnos\Database\Database::getInstance(
            $this->settings
        );

        $databaseStart = microtime(true);
        try {
            $this->database->connect();
        } catch (\Exception $ex) {
            $this->showError($ex->getMessage());
        }
        $databaseEnd = microtime(true);

        \Pramnos\Application\Settings::setDatabase($this->database);
        $this->initialized = true;
        FeatureRegistry::loadFromConfig($this->applicationInfo['features'] ?? []);
        \Pramnos\Database\HypertableRegistry::loadOverridesFromConfig(
            $this->applicationInfo['hypertables'] ?? []
        );
        \Pramnos\Security\PersonalDataRegistry::loadFromConfig(
            $this->applicationInfo['personal_data'] ?? []
        );
        // Which class owns this installation's scope catalogue. Without it a `Scopes`
        // subclass answers only the calls that name it, and the framework's own ten —
        // `scopes_supported`, the consent screen, the OAuth2 ScopeRepository — go on
        // publishing the framework's list.
        \Pramnos\Auth\Scopes::loadFromConfig($this->applicationInfo['scopes'] ?? []);
        /*
         * The one tool the framework offers on the *public* MCP endpoint, and the
         * exception to `PublicRegistry`'s own rule that a tool is there «only
         * because an application put it here».
         *
         * The rule is about disclosure and this discloses nothing: it answers with
         * the id and scopes of the token the caller already holds. What it buys is
         * that the endpoint is testable at all — a client that connects,
         * authenticates and receives an empty tool list cannot tell working wiring
         * from a wrong token from scopes nobody granted.
         *
         * Here rather than in `McpServiceProvider`, because that provider builds
         * the *internal* stdio server and never runs in a web request — which is
         * the only place the public endpoint is answered from. It is before
         * bootServiceProviders() so an application that wants even this gone can
         * call `PublicRegistry::remove('whoami')` in its own provider.
         *
         * Behind the `authserver` gate because that is what scaffolds `POST /mcp`:
         * with no endpoint there is nothing to smoke-test, and registering it anyway
         * would put `mcp` into the `scopes_supported` that
         * `/.well-known/oauth-authorization-server` serves to anybody — announcing an
         * MCP endpoint on installations that do not have one.
         */
        if (FeatureRegistry::isEnabled('authserver')) {
            \Pramnos\Mcp\PublicRegistry::add(new \Pramnos\Mcp\Tools\WhoAmITool());
        }

        $providersStart = microtime(true);
        $this->bootServiceProviders();
        $providersEnd = microtime(true);

        $this->registerBuiltInHealthChecks();
        /**
         * Start Session
         */
        $sessionStart = microtime(true);
        $this->session = \Pramnos\Http\Session::getInstance();
        if ($this->lazySessionEnabled()) {
            $this->session->startIfPresent();
        } else {
            $this->session->start();
        }
        $sessionEnd = microtime(true);

        // From here the collectors exist, so the phases can be reported. Each
        // keeps the times it actually ran at rather than being stacked at this
        // instant.
        \Pramnos\Debug\DebugBar::recordSegment('db-connect', $databaseStart, $databaseEnd);
        \Pramnos\Debug\DebugBar::recordSegment('providers', $providersStart, $providersEnd);
        \Pramnos\Debug\DebugBar::recordSegment('session', $sessionStart, $sessionEnd);


        $request = new \Pramnos\Http\Request();
        if ($request->getController() !== '') {
            $this->controller = $request->getController();
        }
        $this->action = $request->getAction();

        // The route as the URL gave it. {@see adoptLateRouteChanges()}
        $this->routeAtInit = [(string) $this->controller, (string) $this->action];

        //End of set session defaults
        $this->language = $this->resolveLanguage();

        if (
            isset($this->applicationInfo['addons'])
            && is_array($this->applicationInfo['addons'])
        ) {
            foreach ($this->applicationInfo['addons'] as $addon) {
                if (!\Pramnos\Addon\Addon::load(
                    $addon['addon'], $addon['type']
                )) {
                    $this->showError('Cannot load addon: ' . $addon['addon']);
                }
            }
        }

        $lang = \Pramnos\Translator\Language::getInstance($this->language);
        $lang->load($this->language);
        \Pramnos\Addon\Addon::triger('AppInit', 'system');

        // The whole of init(), so the timeline shows what starting up cost
        // beside what the request itself cost.
        \Pramnos\Debug\DebugBar::recordSegment('bootstrap', $bootstrapStart, microtime(true));
        $this->bootSessionTracking();
        $this->database->setTrackingInfo();
        $this->registerDefaultNavItems($this->applicationInfo['features'] ?? []);
        // @codeCoverageIgnoreEnd
    }

    /**
     * Which language this request is served in.
     *
     * Every candidate in the chain existed before this method did; nothing read them.
     * `?lang=` was written into the session and the session was never consulted again,
     * so the choice held for exactly one page. Login writes a `language` cookie and a
     * `default_language` setting has been in `Settings` all along — neither reached the
     * translator either. So `Language` used its own hardcoded `'english'` on every
     * request, and an application whose catalogue was named anything else rendered its
     * keys: the symptom is a page in English with no way to influence it, which reads
     * as "translations do not work" rather than as "no language was selected".
     *
     * The order is most specific first:
     *
     *   1. `?lang=` — an explicit choice, and remembered in the session
     *   2. the administration area's own `language`, when the request is inside it —
     *      the site an operator administers is often not in the operator's language,
     *      and without this the panel picks up whatever the front decided
     *   3. the session — the last explicit choice
     *   4. the `language` cookie — the choice from a previous session, which is also
     *      where a login puts the account's own `users.language`
     *   5. the `language` setting, then `default_language` — the installation's default.
     *      Two names because both are already in use: `language` is in the settings file
     *      of every project scaffolded here, and `default_language` is what the login
     *      addon has always written its cookie from
     *   6. the first installed language, then `english`
     *
     * Every candidate is checked against the languages actually installed, which is
     * also a fix worth having on its own: `Language::load()` interpolates the name into
     * an `include` path, and `?lang=` reached it unfiltered.
     */
    protected function resolveLanguage(): string
    {
        $installed = $this->installedLanguages();

        $explicit = isset($_GET['lang']) ? (string) $_GET['lang'] : '';
        if ($explicit !== '' && ($installed === [] || in_array($explicit, $installed, true))) {
            // Remembering the choice is the point, so this is a write and needs somewhere
            // to write to. Under lazy mode a first-time visitor has no session yet, and
            // without this `?lang=` would appear to work for one page and then forget —
            // the kind of half-broken that gets the whole mode switched back off.
            $this->session?->ensureStarted();
            $_SESSION['language'] = $explicit;

            return $explicit;
        }

        $candidates = [
            \Pramnos\Http\AdminArea::isActive()
                ? (string) ($this->applicationInfo['admin']['language'] ?? '')
                : '',
            $_SESSION['language'] ?? '',
            $_COOKIE['language'] ?? '',
            \Pramnos\Application\Settings::getSetting('language'),
            \Pramnos\Application\Settings::getSetting('default_language'),
        ];

        foreach ($candidates as $candidate) {
            if (!is_string($candidate) || $candidate === '') {
                continue;
            }
            if ($installed === [] || in_array($candidate, $installed, true)) {
                return $candidate;
            }
        }

        // `english` is the framework's default and is not necessarily a file that
        // exists: a project whose catalogues are `en.php` and `el.php` has no
        // `english.php`, so asking for it loads *nothing* — `load()` tries the name,
        // then tries `english`, and returns false. Every key then renders as itself,
        // which is a page in English that no setting can change and no error reports.
        if ($installed !== [] && !in_array('english', $installed, true)) {
            return $installed[0];
        }

        return 'english';
    }

    /**
     * The languages this installation ships, or `[]` when the question cannot be answered.
     *
     * An empty list means *unknown*, not *none*: `getLanguages()` throws when there is no
     * language directory at all, which is the normal state of a console application. The
     * caller treats unknown as "accept the candidate", so a project without the directory
     * behaves as it did before any of this existed.
     *
     * @return list<string>
     */
    protected function installedLanguages(): array
    {
        try {
            return \Pramnos\Translator\Language::getLanguages();
        } catch (\Throwable $exception) {
            return [];
        }
    }

    /**
     * Serve the rest of this request — and this visitor's next ones — in another language.
     *
     * For the screen where a language is chosen, and for a login that knows the account's
     * own `users.language`. Refuses a language that is not installed rather than loading
     * nothing, because `load()` falling through to English looks identical to success.
     */
    public function setLanguage(string $language): bool
    {
        $installed = $this->installedLanguages();
        if ($language === '' || ($installed !== [] && !in_array($language, $installed, true))) {
            return false;
        }

        $this->language = $language;
        if ($this->session !== null) {
            $this->session->ensureStarted();
            $_SESSION['language'] = $language;
        }

        $lang = \Pramnos\Translator\Language::getInstance();

        return $lang->load($language);
    }

    /**
     * Built-in DB session tracking for apps on the new path.
     *
     * Runs {@see \Pramnos\Http\Middleware\SessionTrackingMiddleware::track()}
     * automatically so a scaffolded app populates the `sessions` table (active
     * devices, force-logout) with zero wiring. It is deliberately skipped when
     * the app already handles session tracking another way, so nothing is
     * tracked twice:
     *
     *   - a `middleware` config listing SessionTrackingMiddleware — the app runs
     *     it explicitly through its own pipeline (the scaffold's default);
     *   - a registered `Addon\System\Session` (the deprecated addon still used
     *     by legacy apps such as the reference application), which does the same on AppInit.
     *
     * The middleware itself is also idempotent per request (run-once guard), so
     * this is belt-and-suspenders.
     *
     * @return void
     */
    /**
     * The HTTP middleware stack declared in app.php ('middleware' => [...]).
     *
     * Returned as-is (FQCN strings or instances) for a front controller to feed
     * into a {@see \Pramnos\Http\MiddlewarePipeline} around the dispatch. Empty
     * when the app declares none.
     *
     * @return array<int, \Pramnos\Http\MiddlewareInterface|class-string>
     */
    public function getMiddleware(): array
    {
        $middleware = $this->applicationInfo['middleware'] ?? [];
        return is_array($middleware) ? $middleware : [];
    }

    /**
     * Does this application want visitors tracked in the `sessions` table?
     *
     * The single reader of `session_tracking`, because there are two places that
     * must agree about it: {@see bootSessionTracking()}, which registers the
     * tracker when nothing else does, and
     * {@see \Pramnos\Http\Middleware\SessionTrackingMiddleware::handle()}, which is
     * how an application that lists the middleware in `middleware` runs it.
     *
     * Only the first used to read the key. So the documented pair —
     *
     * ```php
     * 'session'          => 'lazy',   // no session for a visitor who has none
     * 'session_tracking' => false,    // no tracking cookies either
     * ```
     *
     * — worked for an application that had not named the middleware and did nothing
     * at all for one that had. The second is the shape the Page Cache Guide
     * recommends while a page refuses to cache, and the symptom of the half that
     * failed is identical to the symptom before: `Set-Cookie` on every response,
     * nothing stored, and no error to read.
     *
     * **Absent means enabled.** `getSetting()`'s own default is `false`, so reading
     * it without an explicit `null` would turn "this application never mentioned the
     * key" into "this application declined" — switching tracking off for every
     * installation on upgrade.
     *
     * @return bool
     */
    public function sessionTrackingEnabled(): bool
    {
        $configured = $this->applicationInfo['session_tracking']
            ?? Settings::getSetting('session_tracking', null);

        return $configured === null
            || in_array($configured, [true, 1, '1', 'true', 'yes', 'on'], true);
    }

    private function bootSessionTracking(): void
    {
        // The key that means what it says.
        //
        // Until it existed, the only way to decline session tracking was to *name* the
        // middleware in `middleware` — so switching a feature off meant declaring it, and
        // then arranging not to run it. A consuming application did exactly that across
        // two files, each with a comment explaining the other, because either half alone
        // reads as a mistake.
        //
        // It also cost them the thing that shape is supposed to prevent: their app.php
        // carried the comment "NO SessionTrackingMiddleware … deliberately NOT wired" and
        // it had been running the whole time — two cookies and an upsert into `sessions`
        // on every request, crawlers included — because omission is not refusal. They had
        // a passing test guarding the claim while the behaviour was the opposite.
        //
        // Checked first, before the two inference rules below, so an explicit answer is
        // never overruled by a guess about one.
        if (!$this->sessionTrackingEnabled()) {
            return;
        }

        $mwClass = \Pramnos\Http\Middleware\SessionTrackingMiddleware::class;

        // Skip when an explicit middleware pipeline will run it.
        $middleware = $this->applicationInfo['middleware'] ?? [];
        if (is_array($middleware)) {
            foreach ($middleware as $mw) {
                if (is_string($mw) && ltrim($mw, '\\') === $mwClass) {
                    return;
                }
            }
        }

        // Skip when the deprecated Session addon is registered (it tracks on AppInit).
        foreach ($this->applicationInfo['addons'] ?? [] as $addon) {
            $class = is_array($addon) ? ($addon['addon'] ?? '') : (string) $addon;
            if (ltrim((string) $class, '\\') === \Pramnos\Addon\System\Session::class) {
                return;
            }
        }

        try {
            (new $mwClass())->track(\Pramnos\Http\Request::getInstance());
        } catch (\Throwable $ex) {
            \Pramnos\Logs\Logger::log('Session tracking failed: ' . $ex->getMessage());
        }
    }

    /**
     * What the constructor found before any request-scoped override.
     *
     * @var array{theme: ?string, defaultController: string}|null
     */
    protected ?array $requestDefaults = null;

    /**
     * Re-derive the state that belongs to one request.
     *
     * A web request constructs an `Application` and ends, so whatever the
     * constructor decided is per-request by accident rather than by design.
     * Anything handling a second request in the same process — a `TestClient`, a
     * worker that renders, a long-running server — inherited the first request's
     * decisions for all of them.
     *
     * Not hypothetical: the administration area is recognised from `$_GET['r']`,
     * so a second request to `/admin/users` was never seen as being inside the
     * area, and a first one to `/admin` left the admin theme selected for every
     * public page after it.
     *
     * Called by the constructor, so a single-request process behaves exactly as
     * before. Call it again per request if you handle more than one.
     */
    public function beginRequest(): void
    {
        // The theme and the default controller are what the area overrides, so
        // they are what has to be put back before deciding again. Captured on the
        // first call, while nothing has overridden them yet.
        if ($this->requestDefaults === null) {
            $this->requestDefaults = [
                'theme' => $this->applicationInfo['theme'] ?? null,
                'defaultController' => $this->defaultController,
            ];
        } elseif ($this->requestDefaults['theme'] === null) {
            unset($this->applicationInfo['theme']);
            $this->defaultController = $this->requestDefaults['defaultController'];
        } else {
            $this->applicationInfo['theme'] = $this->requestDefaults['theme'];
            $this->defaultController = $this->requestDefaults['defaultController'];
        }

        // Per-request like the theme, and for the same reason: a first request to
        // `/admin` must not leave the area's controllers in scope for the public
        // page after it.
        $this->area = '';

        // The request's own state only: what the application declared — an area it serves, its
        // sign-in page — holds for every request this process handles.
        \Pramnos\Http\AdminArea::resetRequest();
        // The page the side panel is about is this request's first controller, not the last
        // request's: one process can serve many (TestClient, a long-running runtime).
        \Pramnos\Assist\Page::reset();
        $this->enterAdminAreaIfRequested();
        // The language too, once init() has chosen one: the admin area's own `language` depends on
        // whether this request is inside it, which init() decided for the first request only.
        if ($this->initialized) {
            $this->language = $this->resolveLanguage();
            \Pramnos\Translator\Language::getInstance($this->language)->load($this->language);
        }
    }

    /**
     * Mount the administration area, if this request is inside it.
     *
     * Reads `admin` from `app/app.php`; with no such key, or an empty prefix,
     * nothing happens and the application behaves exactly as it did before.
     *
     * Inside the area two things change: the prefix is stripped from the route so
     * the ordinary controllers serve it, and the configured theme replaces the
     * site theme. The usertype floor is enforced later, in `exec()`, because a
     * refusal has to redirect and that needs a session.
     *
     * @see \Pramnos\Http\AdminArea
     */
    protected function enterAdminAreaIfRequested(): void
    {
        $config = $this->applicationInfo['admin'] ?? null;
        $config = is_array($config) ? $config : [];

        // An application that is the area — its own front controller — says so here, and serves
        // it from the first request on: before init(), so the navigation and the area's language
        // are built inside it.
        if (!empty($config['serve'])) {
            \Pramnos\Http\AdminArea::serve(
                (string) ($config['prefix'] ?? 'admin'),
                (int) ($config['min_usertype'] ?? 0)
            );
        }

        $active = \Pramnos\Http\AdminArea::served()
            || ($config !== [] && \Pramnos\Http\AdminArea::detect(
                (string) ($config['prefix'] ?? ''),
                (int) ($config['min_usertype'] ?? 0)
            ));

        if (!$active) {
            return;
        }

        /**
         * Everything under `src/Admin/` is now in scope, and only now.
         *
         * Configurable, because a project may name the directory after the area it
         * mounted — but `Admin` is what `pramnos init` writes and what the guides
         * describe.
         */
        $this->area = trim((string) ($config['area'] ?? 'Admin'));

        $theme = trim((string) ($config['theme'] ?? ''));
        if ($theme !== '') {
            $this->applicationInfo['theme'] = $theme;
        }

        /**
         * The area's front door.
         *
         * Without this, the bare prefix falls through to the site's default
         * controller — the public home page, which for a signed-in visitor
         * usually redirects to their account. An administrator clicking the
         * area's own logo ends up outside it.
         */
        $default = trim((string) ($config['default_controller'] ?? ''));
        if ($default !== '') {
            $this->defaultController = $default;
        }
    }

    /**
     * Refuse a request into the administration area from somebody below its floor.
     *
     * A guest is sent to sign in and brought back afterwards. A signed-in user
     * who is simply not an administrator is sent to the site root — bouncing them
     * to a login form they are already past would read as a broken session, and
     * they would try their password again.
     *
     * The floor is not a substitute for the checks each controller makes: those
     * still run, and several are stricter. This is what stops the *area* being
     * browsable, so a screen that forgot its own check is not the only thing
     * standing between an ordinary account and the admin dashboard.
     *
     * @return bool Whether the request may proceed
     */
    public function allowAdminAreaRequest(): bool
    {
        if (!\Pramnos\Http\AdminArea::isActive()) {
            return true;
        }

        $minimum = \Pramnos\Http\AdminArea::minUserType();
        if ($minimum <= 0) {
            return true;
        }

        $user = $this->adminAreaUser();

        if (!$this->adminAreaUserIsSignedIn()) {
            $this->setRedirect(
                \Pramnos\Http\AdminArea::loginRedirect((string) ($_SERVER['REQUEST_URI'] ?? '/'))
            );
            return false;
        }

        if ((int) ($user->usertype ?? 0) < $minimum && !$this->adminAreaGrantsAScreen($user)) {
            $this->setRedirect(sURL);
            return false;
        }

        return true;
    }

    /**
     * Whether grants open at least one screen to somebody below the area's floor.
     *
     * Under `admin_access = mixed` or `permissions` a role is how an account below the floor is
     * given a screen, and the area's floor would otherwise refuse them before the screen's own
     * check could say yes. Under `usertype` grants decide nothing, and neither does this.
     */
    protected function adminAreaGrantsAScreen(mixed $user): bool
    {
        if (!is_object($user) || !\Pramnos\Auth\AdminAccess::usesPermissions()) {
            return false;
        }

        return \Pramnos\Auth\AdminAccess::landingFor($user, (array) ($this->applicationInfo['features'] ?? [])) !== null;
    }

    /**
     * The user the administration guard should judge.
     *
     * A seam, so the guard can be exercised without a session: it is otherwise
     * the only thing in that method that needs one, and a test for "is an
     * ordinary account refused" should not have to sign anybody in.
     */
    protected function adminAreaUser(): mixed
    {
        return \Pramnos\User\User::getCurrentUser();
    }

    /**
     * Is there a real, signed-in account behind this request?
     *
     * `userid` 0 and 1 are the framework's guest and system rows, so neither
     * counts — a request carrying one of them must be judged as a guest and sent
     * to sign in, not measured against a usertype it does not have.
     */
    protected function adminAreaUserIsSignedIn(): bool
    {
        $user = $this->adminAreaUser();

        return $user !== null
            && $user !== false
            && (int) ($user->userid ?? 0) > 1
            && \Pramnos\Http\Session::staticIsLogged();
    }

    /**
     * Registers the framework's built-in navigation items into NavRegistry.
     *
     * Called automatically at the end of init().  Applications may call
     * NavRegistry::remove() after init() to suppress unwanted items, or
     * NavRegistry::register() to add their own.
     *
     * @param string[] $features Enabled feature keys from applicationInfo['features'].
     */
    public function registerDefaultNavItems(array $features): void
    {
        $base = defined('sURL') ? \sURL : '/';

        /**
         * Admin links go through the administration area when one is mounted.
         *
         * Not only when the current request is already inside it: the site header
         * shows this same section, and its links have to lead into the area from
         * outside. With no area configured this is `$base . $path`, exactly as
         * before.
         */
        $admin = static fn (string $path): string => \Pramnos\Http\AdminArea::url($path);

        // Home — always visible
        NavRegistry::register(new NavItem(
            'main.home', 'Home', $base,
            NavSection::Main, 0,
        ));

        // User section — auth-aware links
        NavRegistry::register(new NavItem(
            'user.login', 'Login', $base . 'login',
            NavSection::User, 0, requireAuth: false, guestOnly: true,
        ));
        NavRegistry::register(new NavItem(
            'user.account', 'My Account', $base . 'account',
            NavSection::User, 10, requireAuth: true,
        ));
        /*
         * The inbox, when this application has the messaging feature.
         *
         * Registered here rather than left to each application because the table it reads has
         * been written to since that feature shipped — a mass message sent as an internal
         * message writes one row per recipient — and nothing displayed any of it. The
         * administration side reported every recipient delivered, and "delivered" meant
         * "written to a table nobody looks at".
         */
        NavRegistry::register(new NavItem(
            'user.messages', 'Messages', $base . 'messages',
            NavSection::User, 5, requireAuth: true, feature: 'messaging',
            icon: 'mail',
            /*
             * The unread count, beside the label.
             *
             * `unreadCount()` had existed since the inbox screen shipped and had exactly one
             * caller — the inbox itself, which is the one screen where the number is redundant.
             * Somebody with an unread message had no way of knowing unless they went looking,
             * which for a message somebody sent them is the whole problem.
             *
             * A closure, so it is resolved when a page is rendered rather than when the
             * navigation is registered: a count read at boot is the count as it was when the
             * process started, which for this is always wrong.
             */
            badge: static fn (int $userId): int
                => \Pramnos\Messaging\Controllers\MessagesController::unreadCount($userId),
        ));

        // Conversations with a model — llm feature.
        NavRegistry::register(new NavItem(
            'user.chat', 'Ask AI', $base . 'chat',
            NavSection::User, 6, requireAuth: true, feature: 'llm', icon: 'sparkles',
            // Not offered until there is a key for it to answer with.
            when: static fn (): bool => \Pramnos\Llm\Chat\Chat::available(),
        ));

        NavRegistry::register(new NavItem(
            'user.logout', 'Logout', $base . 'login/logout',
            NavSection::User, 99, requireAuth: true,
        ));

        /**
         * Admin section — always registered; visibility is filtered by
         * minUserType at runtime.
         *
         * Each item carries an `icon` name and a `group`. Both are for the
         * reader: fifteen screens in one flat, unlabelled list is a list nobody
         * scans, and a name alone does not say what kind of screen it is. The
         * icon is a **name**, not markup, so a theme maps it to whatever its
         * icon set is — an SVG sprite, a font class, an emoji — and a theme that
         * ignores both still renders every item in position order.
         *
         * `parent` is used only where a screen genuinely belongs *inside*
         * another: Token Actions is a view of a user's activity. Logs, Health and
         * Emails used to be folded under Dashboard, which is not what any of them
         * is — they are their own screens under a `System` heading.
         */
        // One floor for every framework screen, the one its controller applies too — see
        // AdminAccess::defaultUsertype(). Below it, a role opens a screen.
        $floor = \Pramnos\Auth\AdminAccess::defaultUsertype();
        NavRegistry::register(new NavItem(
            'admin.dashboard', 'Dashboard', $admin('Dashboard'),
            NavSection::Admin, 1, requireAuth: true, minUserType: $floor,
            icon: 'gauge',
        ));
        // The dashboards a person made, or was shared, under Dashboard — asked when the menu is
        // drawn, since they are this person's.
        NavRegistry::provide(static function (?\Pramnos\User\User $user) use ($admin, $floor): array {
            if ($user === null || (int) ($user->userid ?? 0) < 2) {
                return [];
            }
            $items = [];
            foreach ((new \Pramnos\Dashboard\UserBoards())->visibleTo($user) as $position => $board) {
                $items[] = new NavItem(
                    'admin.dashboard.' . $board['board'], (string) $board['name'], $admin('Dashboard?board=' . $board['board']),
                    NavSection::Admin, 1 + $position, requireAuth: true, minUserType: $floor, icon: 'gauge',
                    parent: 'admin.dashboard', ability: 'admin.dashboard',
                );
            }

            return $items;
        });

        // Reports built from the application's metrics, where it declares any.
        NavRegistry::register(new NavItem(
            'admin.reports', 'Reports', $admin('MetricReports'),
            NavSection::Admin, 2, requireAuth: true, minUserType: $floor,
            icon: 'chart',
            when: static fn (): bool => \Pramnos\Metrics\Metrics::all() !== [],
        ));
        // A metric defined on the screen (phase 7i), where the application allowed any table at all.
        NavRegistry::register(new NavItem(
            'admin.reports.nocode', 'Metrics defined on the screen', $admin('MetricDefinitions'),
            NavSection::Admin, 1, requireAuth: true, minUserType: $floor,
            icon: 'chart', parent: 'admin.reports', ability: 'admin.reports',
            when: static fn (): bool => \Pramnos\Metrics\NoCodeMetrics::allowedTables() !== [],
        ));
        // The to-do list, where it is installed, for whoever may read it (`todos.can`); an
        // organisation's member below the floor reaches it from the application's own menu.
        NavRegistry::register(new NavItem(
            'admin.todos', 'To-dos', $admin('Todo'),
            NavSection::Admin, 4, requireAuth: true, minUserType: $floor,
            icon: 'check',
            when: static fn (): bool => \Pramnos\Todos\Todos::offers('menu') && \Pramnos\Todos\Todos::can(\Pramnos\User\User::current(), 'read'),
        ));
        NavRegistry::register(new NavItem(
            'admin.goals', 'Goals', $admin('Goals'),
            NavSection::Admin, 3, requireAuth: true, minUserType: $floor,
            icon: 'chart', parent: 'admin.reports',
            when: static fn (): bool => \Pramnos\Metrics\Metrics::all() !== [],
        ));

        // The help pages, with the `help` feature and where the project has the screen —
        // `src/Admin/Controllers/Help.php`.
        if (\Pramnos\Assist\Help::enabled() && \Pramnos\Assist\Help::screen() !== '') {
            NavRegistry::register(new NavItem(
                'admin.help', 'Help', $admin('Help'),
                NavSection::Admin, 99, requireAuth: true,
                // The area's floor as the area knows it: from app.php's `admin` block, or from
                // AdminArea::serve() in an application that is the area.
                minUserType: \Pramnos\Http\AdminArea::minUserType() ?: (int) ($this->applicationInfo['admin']['min_usertype'] ?? 0),
                icon: 'question', group: 'System',
            ));
        }

        // ── People ───────────────────────────────────────────────────────────
        NavRegistry::register(new NavItem(
            'admin.users', 'Users', $admin('users'),
            NavSection::Admin, 5, requireAuth: true, minUserType: $floor,
            icon: 'users', group: 'People',
        ));

        // ── System ───────────────────────────────────────────────────────────
        NavRegistry::register(new NavItem(
            'admin.settings', 'Settings', $admin('settings'),
            NavSection::Admin, 8, requireAuth: true, minUserType: $floor,
            icon: 'settings', group: 'System',
        ));
        NavRegistry::register(new NavItem(
            'admin.logs', 'Logs', $admin('logs'),
            NavSection::Admin, 10, requireAuth: true, minUserType: $floor,
            icon: 'document', group: 'System',
        ));
        NavRegistry::register(new NavItem(
            'admin.health', 'Health', $admin('health'),
            NavSection::Admin, 11, requireAuth: true, minUserType: $floor,
            icon: 'heartbeat', group: 'System',
        ));
        NavRegistry::register(new NavItem(
            'admin.services', 'Services', $admin('Services'),
            NavSection::Admin, 12, requireAuth: true, minUserType: $floor,
            icon: 'server', group: 'System',
        ));
        // What the schedule runs and when, how each task's last run went, and what is late.
        NavRegistry::register(new NavItem(
            'admin.scheduler', 'Scheduler', $admin('Scheduler'),
            NavSection::Admin, 13, requireAuth: true, minUserType: $floor,
            icon: 'clock', group: 'System',
        ));
        NavRegistry::register(new NavItem(
            'admin.emails', 'Emails', $admin('Emails'),
            NavSection::Admin, 16, requireAuth: true, minUserType: $floor,
            icon: 'mail', group: 'System',
        ));
        // Who is on each opt-in list — the people the history beside it was sent to.
        NavRegistry::register(new NavItem(
            'admin.mailinglists', 'Mailing lists', $admin('MailingLists'),
            NavSection::Admin, 18, requireAuth: true, minUserType: $floor,
            icon: 'users', group: 'System',
        ));
        /*
         * Beside the email history, because it answers the same question about the other
         * channel — and because a screen nothing links to is a screen nobody finds. The email
         * history had this and push had nothing, so «τα push που στάλθηκαν πού τα βλέπω;» had
         * no answer at all.
         */
        NavRegistry::register(new NavItem(
            'admin.pushlog', 'Push', $admin('PushLog'),
            NavSection::Admin, 17, requireAuth: true, minUserType: $floor,
            icon: 'bell', group: 'System',
        ));

        // ── Access — authserver feature ───────────────────────────────────────
        if (in_array('authserver', $features, true)) {
            // Its table only exists when this feature's migration has run — grouped
            // under People, beside Users, because that is what it manages.
            NavRegistry::register(new NavItem(
                'admin.organizations', 'Organizations', $admin('Organizations'),
                NavSection::Admin, 14, requireAuth: true, minUserType: $floor,
                feature: 'authserver', icon: 'building', group: 'People',
            ));
            NavRegistry::register(new NavItem(
                'admin.applications', 'Applications', $admin('Applications'),
                NavSection::Admin, 20, requireAuth: true, minUserType: $floor,
                feature: 'authserver', icon: 'apps', group: 'Access',
            ));
            NavRegistry::register(new NavItem(
                'admin.tokens', 'Tokens', $admin('Tokens'),
                NavSection::Admin, 22, requireAuth: true, minUserType: $floor,
                feature: 'authserver', icon: 'key', group: 'Access',
            ));
            NavRegistry::register(new NavItem(
                'admin.permissions', 'Permissions', $admin('Permissions'),
                NavSection::Admin, 24, requireAuth: true, minUserType: $floor,
                feature: 'authserver', icon: 'shield', group: 'Access',
            ));
            // Roles sit next to permissions because that is the order the work is
            // done in: define the role, then grant it something. Until this screen
            // existed the first half had no home at all — the tables shipped and
            // nothing could write to them.
            NavRegistry::register(new NavItem(
                'admin.roles', 'Roles', $admin('Roles'),
                NavSection::Admin, 23, requireAuth: true, minUserType: $floor,
                feature: 'authserver', icon: 'users', group: 'Access',
            ));
        }

        // Token Actions audit log — auth feature, nested under Users because
        // that is what it is: a view of one account's activity.
        if (in_array('auth', $features, true)) {
            // Invitations: inviting ends in an account, which is a superuser's call unless
            // `admin.invitations` has been granted.
            NavRegistry::register(new NavItem(
                'admin.invitations', 'Invitations', $admin('Invitations'),
                NavSection::Admin, 6, requireAuth: true, minUserType: $floor,
                feature: 'auth', icon: 'mail', group: 'People',
            ));
            NavRegistry::register(new NavItem(
                'admin.tokenactions', 'Token Actions', $admin('TokenActions'),
                NavSection::Admin, 26, requireAuth: true, minUserType: $floor,
                feature: 'auth', icon: 'history',
                parent: 'admin.users', group: 'People',
            ));
        }

        // Message templates — messaging feature. The tables and the model shipped with
        // it from the start; the screen did not, so the wording of an application's own
        // notifications was editable only in a database client. Grouped under System
        // rather than People: a template is a thing the system says, not a person.
        if (in_array('messaging', $features, true)) {
            NavRegistry::register(new NavItem(
                'admin.mailtemplates', 'Message templates', $admin('MailTemplates'),
                NavSection::Admin, 28, requireAuth: true, minUserType: $floor,
                feature: 'messaging', icon: 'mail', group: 'System',
            ));
        }

        // Mass messages — messaging feature. Same story as the templates one step above,
        // one step further along: `massmessages` and `massmessagerecipients` shipped with
        // models and nothing that composed, sent or displayed one, so telling an
        // application's users something meant writing a loop inside a request.
        //
        if (in_array('messaging', $features, true)) {
            NavRegistry::register(new NavItem(
                'admin.massmessages', 'Mass messages', $admin('MassMessages'),
                NavSection::Admin, 29, requireAuth: true, minUserType: $floor,
                feature: 'messaging', icon: 'mail', group: 'System',
            ));
        }

        // Language models — llm feature. Providers, keys, prices and the call log, and the
        // application's own sections of the same screen.
        if (in_array('llm', $features, true)) {
            NavRegistry::register(new NavItem(
                'admin.ai', 'AI', $admin('Ai'),
                NavSection::Admin, 31, requireAuth: true, minUserType: $floor,
                feature: 'llm', icon: 'sparkles', group: 'System',
                // Ask, once there is a key; until then its settings are a link on Settings.
                when: static fn (): bool => \Pramnos\Llm\Analyst\Analyst::available(),
            ));
        }

        // Conversations — the team's channels and direct messages. Their own ability and floor
        // (`'conversations' => ['usertype' => …]`), not the administration's: a team talks with
        // people who administer nothing, and a floor of 99 keeps them to root while being tried.
        if (in_array('conversations', $features, true)) {
            NavRegistry::register(new NavItem(
                \Pramnos\Conversations\Access::ABILITY, 'Conversations', $admin('Conversations'),
                NavSection::Admin, 5, requireAuth: true, minUserType: \Pramnos\Conversations\Access::floor(),
                feature: 'conversations', icon: 'chat', group: 'People',
            ));
        }

        // User groups — usergroups feature
        if (in_array('usergroups', $features, true)) {
            NavRegistry::register(new NavItem(
                'admin.groups', 'Groups', $admin('Groups'),
                NavSection::Admin, 15, requireAuth: true, minUserType: $floor,
                feature: 'usergroups', icon: 'users', group: 'People',
            ));
        }

        // Audiences: segments and the consent lists every send and rule asks — no feature of
        // their own, since the tables are the core's and an empty library says how to start.
        NavRegistry::register(new NavItem(
            'admin.segments', 'Groups & segments', $admin('Segments'),
            NavSection::Admin, 16, requireAuth: true, minUserType: $floor,
            icon: 'filter', group: 'People',
            // Not before the migrations have made the tables: an application can hold them back.
            when: static fn (): bool => \Pramnos\Audience\Installed::segments(),
        ));
        // Rules send to people on their own: an ability of their own, given per administrator.
        NavRegistry::register(new NavItem(
            'admin.rules', 'Rules', $admin('Rules'),
            NavSection::Admin, 18, requireAuth: true, minUserType: $floor,
            icon: 'sparkles', group: 'People',
            when: static fn (): bool => \Pramnos\Audience\Installed::has('rules'),
        ));
        // A/B tests change what people see on the site: an ability of their own too.
        NavRegistry::register(new NavItem(
            'admin.experiments', 'A/B tests', $admin('Experiments'),
            NavSection::Admin, 19, requireAuth: true, minUserType: $floor,
            icon: 'gauge', group: 'People',
            when: static fn (): bool => \Pramnos\Audience\Installed::has('experiments'),
        ));
        NavRegistry::register(new NavItem(
            'admin.consent', 'Consent lists', $admin('ConsentLists'),
            NavSection::Admin, 17, requireAuth: true, minUserType: $floor,
            icon: 'check', group: 'People',
            when: static fn (): bool => \Pramnos\Audience\Installed::consentLists(),
        ));

        // Queue — queue feature
        if (in_array('queue', $features, true)) {
            NavRegistry::register(new NavItem(
                'admin.queue', 'Queue', $admin('Queue'),
                NavSection::Admin, 30, requireAuth: true, minUserType: $floor,
                feature: 'queue', icon: 'queue', group: 'System',
            ));
        }
    }

    /**
     * Set a redirect location
     * @param string $url
     */
    public function setRedirect($url = '')
    {
        $this->_redirect = $url;
    }


    /**
     * Add a breadcrumb to navigation
     * @param string $text
     * @param string $link
     * @param string $title Title property
     * @return $this
     */
    public function addbreadcrumb($text, $link = '#', $title = '')
    {
        $this->breadcrumbs->addItem($text, $link, $title);
        return $this;
    }

    /**
     * Render the breadcrumbs
     * @return string
     */
    public function renderBreadcrumbs()
    {
        return $this->breadcrumbs->render();
    }


    /**
     * Display an error
     * @param string $msg Message to add
     */
    /**
     * Paths that still answer while the site is stopped.
     *
     * Maintenance exists to keep traffic off a schema in flux — and the person who
     * raised it is usually the one who needs to *look* at that schema. Adminer behind
     * the same page as everybody else meant the tool for inspecting a half-finished
     * migration was unreachable for exactly the duration of one.
     *
     * ```php
     * 'maintenance' => ['exempt' => ['adminer', 'devpanel']],
     * ```
     *
     * ### What this grants, and what it does not
     *
     * Only that the application **boots** for that path. Every route's own
     * authorisation still runs, and for `adminer` that is
     * {@see \Pramnos\Application\Controllers\Adminer::mayOpen()}: signed in, and
     * either `usertype >= 99` or a development environment plus the DevPanel's floor.
     * Anybody else gets the 404 that route gives everybody else, and it is logged.
     *
     * So the loose matching below is not a hole. The worst a stray URL can do is boot
     * an application that then refuses it — which is what an ordinary request does.
     *
     * Auto-migrations are already held off by the flag ({@see runAutoMigrations()}
     * returns early while it is up), so booting here cannot start the thing the flag
     * was raised to prevent.
     *
     * @var array<int, string>
     */
    public const MAINTENANCE_EXEMPT_DEFAULT = array('adminer');

    /**
     * Does this request name an exempt path?
     *
     * Segment-wise on the raw `REQUEST_URI`, because the base path is not known yet:
     * `beginRequest()` has not run and there is no Request to ask. A subdirectory
     * install therefore matches on any segment rather than only the first, which is the
     * looseness the constant's docblock accounts for.
     */
    protected function requestIsMaintenanceExempt(): bool
    {
        $exempt = $this->applicationInfo['maintenance']['exempt']
            ?? self::MAINTENANCE_EXEMPT_DEFAULT;

        if (!is_array($exempt) || $exempt === array()) {
            return false;
        }

        $path = (string) (parse_url((string) ($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_PATH) ?? '');

        if ($path === '') {
            return false;
        }

        $segments = array_filter(explode('/', strtolower($path)));

        foreach ($exempt as $name) {
            if (is_string($name) && in_array(strtolower(trim($name)), $segments, true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether the client asked for JSON rather than a page.
     *
     * Browsers send `text/html,application/xhtml+xml,…` and never name
     * `application/json`, so testing for that one token is enough to tell an API
     * consumer from a person — without a list of paths to keep in sync.
     *
     * Public because it is not only `showError()` that needs the answer: any code
     * deciding whether to render a page or hand back data has the same question, and
     * a second implementation of it would drift from this one.
     *
     * @return bool
     */
    public function clientWantsJson(): bool
    {
        if (isset($_SERVER['HTTP_X_REQUESTED_WITH'])
            && strtolower((string) $_SERVER['HTTP_X_REQUESTED_WITH']) === 'xmlhttprequest') {
            return true;
        }

        $accept = isset($_SERVER['HTTP_ACCEPT'])
            ? strtolower((string) $_SERVER['HTTP_ACCEPT'])
            : '';

        return $accept !== '' && strpos($accept, 'application/json') !== false;
    }

    /**
     * Whether the site is flagged as being down on purpose.
     *
     * @return bool
     */
    protected function isInMaintenance(): bool
    {
        return file_exists($this->maintenanceFlagFile());
    }

    /**
     * Where the maintenance flag lives.
     *
     * Built with a literal `/` and **not** with `DS`, because the earliest
     * caller is the constructor's first act and `DS` is defined by
     * `setDefines()`, further down the same constructor. Anything on this path
     * that reaches for `DS` is an uncaught `Error` on any entry point that has
     * not defined it — which is what the framework's own older scaffolding
     * produces:
     *
     *     define('ROOT', dirname(__DIR__));
     *     require ROOT . '/vendor/autoload.php';
     *     $app = new \MyApp\Application();
     *
     * and nothing there should have to define it: a filesystem check cannot
     * depend on constants its own caller has not set yet. PHP's filesystem
     * functions accept `/` on every platform, including Windows, so there is
     * nothing `DS` was buying here.
     *
     * One method rather than the string repeated at each site, so the next
     * caller cannot reintroduce the dependency.
     *
     * @return string
     */
    /**
     * Say that this process is the console, not a request.
     *
     * `Pramnos\Console\Application` calls this before it builds an application.
     * The maintenance flag stops traffic, and a command is not traffic — without
     * this, raising maintenance made every console command answer an HTML page
     * and exit, `maintenance:off` included.
     *
     * @param  bool $inConsole
     * @return void
     */
    public static function markConsoleContext(bool $inConsole = true): void
    {
        self::$consoleContext = $inConsole;
    }

    /**
     * Is this the console?
     *
     * @return bool
     */
    public static function inConsoleContext(): bool
    {
        return self::$consoleContext;
    }

    protected function maintenanceFlagFile(): string
    {
        return ROOT . '/var/MAINTENANCE';
    }

    /**
     * Who raised the maintenance flag, or '' when it is not raised.
     *
     * The distinction exists so that taking it down can be refused. A flag a
     * migration raised means a schema is in flux; a flag a person raised means a
     * person decided. Clearing the first because you meant to clear the second is
     * the mistake worth making impossible.
     *
     * A flag with no origin line predates this and reads
     * {@see MAINTENANCE_UNKNOWN} — deliberately not «manual», so it is not
     * cleared by a command that only clears its own.
     *
     * @return string One of the MAINTENANCE_* constants, or '' when not in maintenance.
     */
    public function maintenanceOrigin(): string
    {
        $file = $this->maintenanceFlagFile();

        if (!file_exists($file)) {
            return '';
        }

        $contents = is_readable($file) ? (string) @file_get_contents($file) : '';

        foreach (preg_split('/\r?\n/', $contents) ?: [] as $line) {
            if (str_starts_with($line, self::MAINTENANCE_ORIGIN_PREFIX)) {
                return trim(substr($line, strlen(self::MAINTENANCE_ORIGIN_PREFIX)));
            }
        }

        return self::MAINTENANCE_UNKNOWN;
    }

    /**
     * What the maintenance page should say, read from the flag itself.
     *
     * `startMaintenance()` has always accepted a reason and written it into the
     * file, and nothing ever read it back — so the page rendered whatever
     * `showError()` could find on its own, which under DEVELOPMENT is a var-dump
     * of the last database error and is usually this:
     *
     *     Maintenance Mode
     *     Array ( [message] => '' [code] => 0 )
     *
     * An operator reading that has nothing to act on and no way to know the file
     * exists at all.
     *
     * The reason is shown wherever there is one: it is operator-authored text
     * ("Database migrations in progress"), which is the appropriate thing to tell
     * whoever is looking at a 503. **Where the flag lives is only named under
     * DEVELOPMENT** — a public visitor has no use for a path, and the operator
     * who needs it is the one running with DEVELOPMENT on or reading the log.
     *
     * @return string HTML-escaped, because showError() interpolates it into a page.
     */
    protected function maintenanceMessage(): string
    {
        $file   = $this->maintenanceFlagFile();
        $reason = is_readable($file) ? trim((string) @file_get_contents($file)) : '';

        // The origin line is bookkeeping for whoever may clear the flag, not
        // something a visitor on a 503 has any use for.
        $reason = trim(implode("\n", array_filter(
            preg_split('/\r?\n/', $reason) ?: [],
            static fn(string $line): bool
                => !str_starts_with($line, self::MAINTENANCE_ORIGIN_PREFIX)
        )));

        $parts = [];
        if ($reason !== '') {
            $parts[] = htmlspecialchars($reason, ENT_QUOTES, 'UTF-8');
        }
        if ($this->inDevelopmentMode()) {
            $parts[] = 'Remove <code>var/MAINTENANCE</code> to clear this.';
        }

        return implode('<br />', $parts);
    }

    /**
     * Whether this installation is running with DEVELOPMENT on.
     *
     * A method rather than the bare constant so both answers are reachable from
     * a test: the constant is defined once per process, and a suite that does not
     * define it can otherwise never exercise the branch that depends on it — the
     * branch here decides whether a production page names a filesystem path.
     *
     * @return bool
     */
    protected function inDevelopmentMode(): bool
    {
        return defined('DEVELOPMENT') && DEVELOPMENT == true;
    }

    /**
     * Send the status line and content type for a terminal error.
     *
     * Split out from {@see showError()} so the decisions above it — which status,
     * which content type, whether to advertise a retry — are reachable from a test.
     * Under PHPUnit `headers_sent()` is already true by the time any test runs (the
     * progress dots are output), so a guard inside this method is unreachable there;
     * putting the decisions in the caller is what keeps them covered.
     *
     * @param  int  $status        503 while stopped on purpose, 500 for a fault
     * @param  bool $json          Client asked for JSON
     * @param  bool $advertiseRetry Send `Retry-After`
     * @return void
     * @codeCoverageIgnore
     */
    protected function sendErrorHeaders(int $status, bool $json, bool $advertiseRetry): void
    {
        if (headers_sent()) {
            return;
        }

        http_response_code($status);
        if ($advertiseRetry) {
            header('Retry-After: ' . $this->maintenanceRetryAfter());
        }
        header(
            'Content-Type: '
            . ($json ? 'application/json; charset=UTF-8' : 'text/html; charset=UTF-8')
        );
    }

    /**
     * How long a client should wait before retrying, in seconds.
     *
     * Read from a constant rather than the settings table on purpose: this runs while
     * the site is down, and in the case that matters most — the database being the
     * reason — asking the database how long to wait cannot work.
     *
     * @return int
     */
    protected function maintenanceRetryAfter(): int
    {
        if (defined('PRAMNOS_MAINTENANCE_RETRY_AFTER')) {
            $seconds = (int) constant('PRAMNOS_MAINTENANCE_RETRY_AFTER');
            if ($seconds > 0) {
                return $seconds;
            }
        }

        return 300;
    }

    /**
     * Stop the request and tell the client why.
     *
     * This is the framework's terminal error path: maintenance mode (the constructor
     * calls it when `var/MAINTENANCE` exists), an unsupported PHP version, an addon
     * that would not load, a database that would not answer.
     *
     * It used to emit an HTML page and nothing else — **no status code and no
     * content type** — which produced two failures that look unrelated and are the
     * same bug:
     *
     *   - a JSON API answered `200 OK` with a page of HTML, so the client failed with
     *     a parse error instead of a recognisable "the site is down". Applications
     *     that route with `Router::dispatch()` still construct an `Application`, so
     *     they inherit this path whether or not they use the rest of the MVC stack;
     *   - a crawler was served the maintenance page as a **`200`**, which makes it
     *     eligible to be indexed in place of the real page. For a site whose reason
     *     for rendering on the server is search engines, that is the worst possible
     *     outcome of an hour's downtime.
     *
     * So the status is now `503` while `var/MAINTENANCE` exists — with `Retry-After`,
     * which is what tells a crawler to come back rather than to re-index — and `500`
     * otherwise, because the other callers are genuine faults rather than a planned
     * stop. The signature is unchanged, and so is the HTML for anyone asking for HTML.
     *
     * @param  string $msg   Message to show
     * @param  string $title Title of the page
     * @return void
     */
    public function showError($msg='', $title='Maintenance Mode')
    {
        $inMaintenance = $this->isInMaintenance();
        $wantsJson     = $this->clientWantsJson();

        $this->sendErrorHeaders(
            $inMaintenance ? 503 : 500,
            $wantsJson,
            $inMaintenance
        );

        if (defined('DEVELOPMENT') && DEVELOPMENT == true) {
            $database = \Pramnos\Framework\Factory::getDatabase();
            $error = \Pramnos\General\Helpers::varDumpToString($database->getError());
        } else {
            $error = '';
        }
        if ($msg != '') {
            $error .= "<br />" . $msg;
        }

        if ($wantsJson) {
            $payload = array(
                'error' => $inMaintenance ? 'maintenance' : 'unavailable',
            );
            // The default title is 'Maintenance Mode', which is right for the branch
            // it was named after and misleading everywhere else: a database fault
            // reported to an API client as "Maintenance Mode" sends whoever reads it
            // to check the deploy. Carried only when it says something — a caller
            // that passed one, or an actual maintenance stop.
            if ($inMaintenance || $title !== 'Maintenance Mode') {
                $payload['title'] = $title;
            }
            if ($inMaintenance) {
                $payload['retry_after'] = $this->maintenanceRetryAfter();
            }
            // The same information the HTML branch shows, in the same conditions —
            // $msg always, the database dump only under DEVELOPMENT (that gate is
            // applied above, where $error is built). Carrying less here would mean
            // the format a client can actually parse is the one told least.
            if ($error !== '') {
                $payload['message'] = trim(strip_tags(str_replace('<br />', ' ', $error)));
            }
            $this->closeWithStatus((string) json_encode($payload), $inMaintenance ? 503 : 500);
            return;
        }

        $this->closeWithStatus(
            '<html><head><title>'
            . $title
            . '</title>'
            . '<style>body {background-color: #cccccc;font-family: '
            . 'verdana;color: midnightblue;}div {margin: 100px auto 0 auto;'
            . 'width:500px;background-color: #ffffff;height: 400px;'
            . 'text-align: center;padding: 20px;}.powered {font-size: 10px;}'
            . '</style></head><body><div><h1>'
            . $title
            . '</h1>'
            . '<p>'
            . $error
            . '</p><br /><br /><br /><br /><br /><br /><br />'
            . '</div></body></html>',
            $inMaintenance ? 503 : 500
        );
    }

    /**
     * Emit an SEO-friendly HTTP 404 "Not Found" response and terminate.
     *
     * Used when a request resolves to a controller that does not exist. A real
     * 404 status — rather than a 200 "There is no controller to run..." string
     * or a blanket 301 redirect to the home page — is the correct signal for
     * search engines: redirecting every unknown URL to "/" is treated as a
     * soft-404 and hurts indexing, whereas a genuine 404 tells crawlers the URL
     * has no content. The page carries a `noindex` robots directive and a link
     * back to the home page.
     *
     * @param string $message Optional human-readable message shown on the page.
     */
    public function notFound($message = '')
    {
        if (function_exists('http_response_code') && PHP_SAPI !== 'cli' && !headers_sent()) {
            http_response_code(404);
        }
        if (defined('DEVELOPMENT') && DEVELOPMENT == true) {
            \Pramnos\Logs\Logger::log(
                'Controller not found: ' . $this->controller
                . ' (URL: ' . ($_SERVER['REQUEST_URI'] ?? '') . ')',
                'notFound'
            );
        }
        $home = defined('sURL') && sURL !== '' ? sURL : '/';
        if ($message === '') {
            $message = 'The page you are looking for could not be found.';
        }
        $safeMessage = htmlspecialchars($message, ENT_QUOTES, 'UTF-8');
        $safeHome    = htmlspecialchars($home, ENT_QUOTES, 'UTF-8');
        $this->closeWithStatus(
            '<!DOCTYPE html><html lang="en"><head><meta charset="utf-8">'
            . '<meta name="viewport" content="width=device-width, initial-scale=1">'
            . '<meta name="robots" content="noindex, follow">'
            . '<title>404 - Page Not Found</title>'
            . '<style>body{background:#f4f5f7;font-family:-apple-system,"Segoe UI",'
            . 'Roboto,Helvetica,Arial,sans-serif;color:#2d3748;margin:0}'
            . '.wrap{max-width:520px;margin:12vh auto;padding:40px 24px;text-align:center}'
            . 'h1{font-size:72px;margin:0;color:#4a5568}'
            . 'h2{font-size:22px;margin:8px 0 16px;font-weight:600}'
            . 'p{color:#718096;line-height:1.6}'
            . 'a{display:inline-block;margin-top:24px;padding:10px 22px;background:#4CAF50;'
            . 'color:#fff;text-decoration:none;border-radius:6px}</style></head>'
            . '<body><div class="wrap"><h1>404</h1><h2>Page Not Found</h2>'
            . '<p>' . $safeMessage . '</p>'
            . '<a href="' . $safeHome . '">Go to homepage</a>'
            . '</div></body></html>',
            404
        );
    }

    /**
     * Force redirect of the page to another url
     * @param string  $url  Url to redirect to
     * @param boolean $quit If you want to quit after redirecting.
     * @param string  $code Forces HTTP response code to the specified value.
     */
    public function redirect($url = null, $quit = true, $code='302')
    {
        //@codeCoverageIgnoreStart
        if (defined('DEVELOPMENT') && DEVELOPMENT && $url != '') {
            $backtrace = debug_backtrace();
            $back = '';
            $comma = " - ";
            foreach ($backtrace as $backTraceObject) {
                if (isset($backTraceObject['file'])
                    && isset($backTraceObject['line'])) {
                    $back .= $comma
                        . $backTraceObject['file']
                        . " :: "
                        . $backTraceObject['line'];
                    $comma = "\n - ";
                }
            }

            $request = new \Pramnos\Http\Request();
            \Pramnos\Logs\Logger::log(
                "\n"
                . 'Redirect from: '
                . $request->getURL(false)
                . ' to '
                .
                $url .
                "\nBacktrace:\n"
                . $back,
                'redirects'
            );
        }
        //@codeCoverageIgnoreEnd
        if ($url !== null) {
            // Recorded before it is acted on, so anything that has to work out
            // afterwards where the request went can read it — `getRedirect()`.
            // Previously only `setRedirect()` left a trace, so a redirect given
            // its destination inline left none at all.
            $this->_redirect = $url;
            if (!headers_sent()) {
                header("Location: " . $url, true, $code);
            }
            echo $this->redirectFallback($url);
            if ($quit == true) {
                $this->closeWithStatus('', (int) $code);
            }
            return true;
        }
        if ($this->_redirect !== null) {
            if (!headers_sent()) {
                header("Location: " . $this->_redirect, true, $code);
            }
            echo $this->redirectFallback($this->_redirect);
            if ($quit == true) {
                $this->closeWithStatus('', (int) $code);
            }
            return true;
        }
        return false;
    }

    /**
     * The body of a redirect: the script and the link a visitor falls back to.
     *
     * Only reached when the `Location` header could not be sent, which is the case this exists
     * for — output had already started, so the header is gone and the page has to move the
     * browser itself.
     *
     * **The script carries the request's CSP nonce.** It did not, and the policy this framework
     * sends is nonce-based, so every such redirect was refused by the browser with
     * «Executing inline script violates the following Content Security Policy directive» in
     * the console and nothing at all on the page — the visitor sat on a page that had already
     * decided to send them somewhere else. The nonce injector could not save it either: that
     * runs inside the HTML document's own render, and this is echoed straight to the output
     * stream, outside it.
     *
     * The URL is escaped twice over, for the two contexts it lands in. It was interpolated raw
     * into a JavaScript string literal *and* an HTML attribute: a destination carrying a quote
     * — a return URL, a filter, anything built from a request — closed the string and the rest
     * was code.
     *
     * @param  string $url Where the visitor is being sent
     * @return string HTML
     */
    protected function redirectFallback(string $url): string
    {
        $nonce = (string) ($this->cspNonce ?? '');
        $attribute = $nonce === ''
            ? ''
            : ' nonce="' . htmlspecialchars($nonce, ENT_QUOTES) . '"';

        return '<script' . $attribute . '>window.location='
            // `JSON_UNESCAPED_SLASHES` so the URL stays readable in a view-source; the HEX
            // flags are what make it safe to sit inside a `<script>` element at all.
            . json_encode(
                $url,
                JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_SLASHES
            )
            . ';</script>Redirecting. If your browser doesn\'t redirect, please click '
            . '<a href="' . htmlspecialchars($url, ENT_QUOTES) . '">here</a>.';
    }

    public function setControllerInfo($controllerInfo = array())
    {
        $this->controllerInfo = $controllerInfo;
    }

    public function isStartPage()
    {
        return $this->_isStartPage;
    }

    public function setStartPage($bool)
    {
        $this->_isStartPage = $bool;
    }

    public function getControllerInfo()
    {
        return $this->controllerInfo;
    }

    /**
     * Get a controller
     * @param string $controller
     * @param array|string $userPermissions
     * @return \Pramnos\Application\Controller
     */
    public function getController($controller, $userPermissions = [])
    {
        $className = ucfirst($controller);
        $namespace = 'Pramnos';
        if (isset($this->applicationInfo['namespace'])) {
            $namespace = $this->applicationInfo['namespace'];
        }
        /**
         * The area's own controllers first — `<Ns>\Admin\Controllers\Users`.
         *
         * Tried before the site's, and falling through to them, so an area can hold
         * only the screens that belong to it: an application whose `Home` is shared
         * still reaches `<Ns>\Controllers\Home` from inside `/admin`.
         */
        /*
         * Exact names everywhere first, as they always were; only when the area, the site and
         * the framework all have nothing by that name is any case tried ({@see controllerClass()}).
         * The other order would scan the autoloader on every request for a site controller
         * reached from inside an area, which is most of an administration's requests.
         */
        foreach ([false, true] as $anyCase) {
            if ($this->area !== '') {
                $areaClass = $this->controllerClass('\\' . $namespace . '\\' . $this->area . '\\Controllers\\' . $className, $anyCase);
                if ($areaClass !== null) {
                    return new $areaClass($this, $userPermissions);
                }
            }

            $nameSpacedClass = $this->controllerClass('\\' . $namespace . '\\Controllers\\' . $className, $anyCase);
            if ($nameSpacedClass !== null) {
                return new $nameSpacedClass($this, $userPermissions);
            }
            if (!$anyCase) {
                $controllerObject = $this->getFrameworkController($controller, $userPermissions);
            } else {
                $frameworkClass   = $this->controllerClass('\\Pramnos\\Application\\Controllers\\' . $className, true);
                $controllerObject = $frameworkClass !== null ? new $frameworkClass($this, $userPermissions) : false;
            }
            if ($controllerObject) {
                return $controllerObject;
            }
        }


        /*
         * The request URI and the signed-in username go to the **log**, not into the
         * message.
         *
         * They were appended to it, to help whoever read the log, and they did. But where
         * an exception message goes next is the caller's choice, and every unhandled path
         * puts it somewhere it should not be: an application that lets it escape renders a
         * PHP error page carrying the username of whoever was logged in, a debug toolbar or
         * an exception reporter forwards it by design, `display_errors` on a staging host
         * turns it into a page.
         *
         * That is how it was found — a mistyped API version (`/api/1.09/…` for `1.0`)
         * answered 500 with a trace, and the trace named the signed-in user. A mistyped
         * path is also the shape of a path being probed, so the audience for that message
         * is not always a colleague.
         *
         * Nothing is lost: the log has it, and the exception carries it in
         * {@see ControllerNotFoundException::getContext()} for a handler with somewhere
         * safe to put it.
         */
        $context = array();
        if (isset($_SERVER['REQUEST_URI'])) {
            $context['url'] = (string) $_SERVER['REQUEST_URI'];
        }
        if (isset($_SESSION['user']) && is_object($_SESSION['user'])) {
            $context['user'] = (string) ($_SESSION['user']->username ?? '');
        }

        \Pramnos\Logs\Logger::log(
            'Cannot find controller: ' . $controller
            . (isset($context['url']) ? ' | url: ' . $context['url'] : '')
            . (isset($context['user']) ? ' | user: ' . $context['user'] : ''),
            'controllernotfound'
        );

        throw new ControllerNotFoundException($controller, $context);
    }



    /**
     * Executes a controller
     * @param string $coontrollerName
     */
    /**
     * This site's base URL — `sURL`, through a method.
     *
     * A method rather than the constant read inline, because a constant defined once per process is
     * not something a test can vary: the suite's bootstrap defines `sURL` as an `https` address, so
     * the `forcessl` branch below it — a redirect whose entire purpose is to happen on every insecure
     * request — could not be reached from a test at all. It had never executed once.
     *
     * @return string
     */
    protected function siteUrl(): string
    {
        return defined('sURL') ? (string) sURL : '';
    }

    /**
     * Take a route the request has been given since {@see init()} read it.
     *
     * ## The problem this solves
     *
     * `init()` copies the controller and action off the URL, and the middleware
     * pipeline runs **after** it — the scaffolded entry point is `init()`, then
     * `new MiddlewarePipeline()`, then `$pipeline->run($request, fn() => $app->exec())`.
     * So a middleware calling `$request->setController('bio')->setAction('geekdom')`
     * was writing to an object nothing read again, and `exec()` dispatched whatever
     * the path had said.
     *
     * Deciding what a request *is* from something other than the path — a `Host`
     * header, a locale prefix, a maintenance switch, an A/B split — is close to the
     * whole reason to have a pipeline. It wrapped the dispatch, as documented, but
     * only the *execution* of a decision already taken.
     *
     * ## Why it was invisible
     *
     * `Request::$_controller` is static, so the setter succeeded and
     * `getController()` returned the new value straight back. A test asserting the
     * middleware's decision passed. The first thing that ever disagreed was a
     * production URL serving the wrong page.
     *
     * ## Why this cannot change an application that does not use it
     *
     * The request is only consulted when the route **still is** what `init()` read.
     * An application that assigns `$app->controller` itself between the two calls
     * has said something the URL did not, and keeps it. An explicit
     * `exec('somecontroller')` argument is likewise untouched — it is the most
     * explicit statement of all.
     *
     * And on a request no middleware touched, the value read here is the one
     * `init()` already read, so the assignment is its own no-op.
     *
     * `getInstance()` rather than `new Request()`: constructing one re-runs
     * `calcParams()`, which recomputes the controller from the URI — it would
     * erase the very decision this is here to collect.
     *
     * @param  string $explicit The controller name passed to {@see exec()}, if any
     * @return void
     */
    private function adoptLateRouteChanges(string $explicit): void
    {
        if ($explicit !== '' || $this->routeAtInit === null) {
            return;
        }

        if ([(string) $this->controller, (string) $this->action] !== $this->routeAtInit) {
            // Somebody assigned the route by hand. That outranks the URL.
            return;
        }

        $request    = \Pramnos\Http\Request::getInstance();
        $controller = (string) $request->getController();

        if ($controller === '') {
            return;
        }

        $this->controller = $controller;
        $this->action     = $request->getAction();
    }

    public function exec($coontrollerName = '')
    {
        $this->cspNonce = base64_encode(random_bytes(16));
        /*
         * Run any needed updates (legacy app migration system).
         *
         * Gated here rather than inside upgrade(), because upgrade() is also the
         * explicit path — an application, a deploy script or
         * runPendingMigrations() calls it on purpose, and a gate inside it would
         * turn "do not run by yourself" into "do not run at all". That mistake
         * has a measured cost: an installation that gated the method rather than
         * this call site took 738 test errors from a bootstrap that was relying
         * on the explicit call.
         */
        if ($this->autoMigrationsEnabled() && $this->checkversion() !== true) {
            $this->upgrade();
        }

        /*
         * Run pending framework-level migrations (new MigrationRunner system).
         * Only autoExecute=true migrations run here; autoExecute=false require
         * an explicit `pramnos migrate` or DevPanel trigger.
         */
        $this->runAutoMigrations();

        // A middleware may have decided what this request is. It runs after
        // init(), so its answer has to be collected here or not at all.
        $this->adoptLateRouteChanges((string) $coontrollerName);

        /*
         * Find the right controller to load
         */
        $controller = strtolower($coontrollerName);
        if ($controller === '' && $this->controller === '') {
            if ($this->defaultController !== "") {
                $this->controller = $this->defaultController;
            } else {
                $this->notFound();
            }
        } elseif ($controller != '') {
            $this->controller = $controller;
        }
        /*
         * If there is a setting for ssl, enforce it
         */
        if (\Pramnos\Application\Settings::getSetting('forcessl') == '1') {
            $base = $this->siteUrl();
            if (strpos($base, 'https') !== 0) {
                $this->redirect(
                    str_replace('http://', 'https://', $base), true, 301
                );
            }
        }
        /*
         * Get a document to fill with content
         */
        $doc = \Pramnos\Framework\Factory::getDocument();

        if (isset($this->applicationInfo['scripts'])) {
            foreach ($this->applicationInfo['scripts'] as $script) {
                $doc->registerScript(
                    $script['script'],
                    sURL . $script['src'],
                    $script['deps'],
                    $script['version'],
                    $script['footer']
                );
            }
        }

        if (isset($this->applicationInfo['css'])) {
            foreach ($this->applicationInfo['css'] as $css) {
                $doc->registerStyle(
                    $css['name'],
                    sURL . $css['src'],
                    $css['deps'],
                    $css['version'],
                    $css['media']
                );
            }
        }
        $lang = \Pramnos\Framework\Factory::getLanguage();

        if ($doc->getType() == 'html') {
            $this->addbreadcrumb($lang->_('Home'), sURL);
        }

        // Before the controller is resolved, so a screen inside the area is never
        // constructed for somebody who may not be there.
        if (!$this->allowAdminAreaRequest()) {
            return '';
        }

        /*
         * Try to load the controller
         */
        \Pramnos\Debug\DebugBar::startTimer('routing');
        try {
            $controllerObject = $this->getController($this->controller);
        } catch (\Exception $Exception) {
            \Pramnos\Debug\DebugBar::stopTimer('routing');
            try {
                $ec = \Pramnos\Debug\DebugBar::getInstance()->getCollector('exceptions');
                if ($ec instanceof \Pramnos\Debug\Collectors\ExceptionsCollector) {
                    $ec->record($Exception);
                }
            } catch (\Throwable) {
            // Instrumentation and shutdown housekeeping: neither is allowed to be
            // the reason a request fails.
        }
            //\Pramnos\Logs\Logger::log($Exception->getMessage());
            $this->notFound();
        }
        \Pramnos\Debug\DebugBar::stopTimer('routing');
        $this->activeController = $controllerObject;

        // Feed resolved route into DebugBar RouteCollector when debug toolbar is active.
        try {
            $routeCollector = \Pramnos\Debug\DebugBar::getInstance()->getCollector('route');
            if ($routeCollector instanceof \Pramnos\Debug\Collectors\RouteCollector) {
                $routeCollector->setRoute([
                    'uri'        => $_SERVER['REQUEST_URI'] ?? '/',
                    'method'     => $_SERVER['REQUEST_METHOD'] ?? 'GET',
                    'controller' => $this->controller,
                    'action'     => $this->action ?: 'display',
                    'class'      => get_class($controllerObject),
                ]);
            }
        } catch (\Throwable) {
            // Instrumentation and shutdown housekeeping: neither is allowed to be
            // the reason a request fails.
        }

        /*
         * Check for theme in the application configuration. If set, load it.
         *
         * This runs before the controller, which is why it cannot know what the
         * response will be: a controller that answers with JSON says so inside
         * its own action (`getDocument('json')`), which has not happened yet. So
         * a datatable endpoint, an XHR handler, anything that replies with JSON
         * builds a theme that nothing will ever render.
         *
         * Deferring it is opt-in (`'lazytheme' => true` in app.php) because a
         * controller is entitled to read `$document->themeObject` while it runs,
         * and moving the load after the controller would hand such a controller
         * a null it never used to get. See loadThemeIfDeferred().
         */
        if (!$this->lazyThemeEnabled()) {
            $this->loadConfiguredTheme($doc);
        }

        // Track the web request in tokenactions when a web-session token is present.
        // This mirrors Api::_executeCore() so that both web and API paths appear
        // in the same audit log — and both ask the same setting whether the
        // application wants that log at all. See VisitLogPolicy.
        if (isset($_SESSION['usertoken']) && is_object($_SESSION['usertoken'])
            && $_SESSION['usertoken']->tokentype === \Pramnos\User\Token::TYPE_WEB_SESSION
            && VisitLogPolicy::shouldLog(VisitLogPolicy::CONTEXT_WEB)) {
            try {
                $_SESSION['usertoken']->addAction();
            } catch (\Exception $ex) {
                unset($_SESSION['usertoken']);
                \Pramnos\Logs\Logger::log($ex->getMessage());
            }
        }

        /*
         * Execute the controller and add content to the document
         */
        \Pramnos\Debug\DebugBar::startTimer('controller');
        try {
            $controllerResult = $controllerObject->exec($this->action);
            if ($controllerResult instanceof \Pramnos\Http\Response) {
                $doc = \Pramnos\Framework\Factory::getDocument('raw');
                http_response_code($controllerResult->getStatusCode());
                if (!headers_sent()) {
                    foreach ($controllerResult->getHeaders() as $headerName => $headerValue) {
                        header($headerName . ': ' . $headerValue);
                    }
                }
                $doc->setContent($controllerResult->getBody());
            } else {
                $doc->addContent($controllerResult);
            }
            \Pramnos\Debug\DebugBar::stopTimer('controller');
            $this->loadThemeIfDeferred($doc);
        } catch (\Pramnos\Http\RedirectException $exception) {
            \Pramnos\Debug\DebugBar::stopTimer('controller');
            $this->redirect($exception->getUrl(), true, $exception->getStatusCode());
        } catch (\Pramnos\Validation\ValidationException $exception) {
            \Pramnos\Debug\DebugBar::stopTimer('controller');
            try {
                $ec = \Pramnos\Debug\DebugBar::getInstance()->getCollector('exceptions');
                if ($ec instanceof \Pramnos\Debug\Collectors\ExceptionsCollector) {
                    $ec->record($exception);
                }
            } catch (\Throwable) {
            // Instrumentation and shutdown housekeeping: neither is allowed to be
            // the reason a request fails.
        }
            $request = new \Pramnos\Http\Request();
            $_SESSION['_validation_errors'] = $exception->errors();
            $_SESSION['_old_input'] = $request->allCurrent();

            /*
             * **`HTTP_REFERER` is chosen by whoever made the request.**
             *
             * On a `POST` that fails validation, that means the sender picks where the
             * framework sends the user — and nothing opts in to this: every controller that
             * throws `ValidationException` reaches these lines, so an application that has
             * never written a redirect of its own still had this one.
             *
             * Worse than an ordinary open redirect because of the two lines above it. They
             * write `_validation_errors` and `_old_input` — `allCurrent()`, the whole
             * submitted request — so the user arrives at the sender's chosen destination
             * having just posted a form, with their session holding a copy of what they
             * typed. On a login or a payment form that is the interesting part. The
             * destination cannot read the session across origins, but it now controls the
             * page the user believes they were returned to, having proved the framework will
             * send them there.
             *
             * A local path only. `sURL` is the fallback, which is already the behaviour when
             * there is no referer at all, so the failure mode is one the framework accepts.
             * {@see \Pramnos\Http\Request::isLocalPath()} for the five shapes that look
             * like a path and are not — including a newline, which in a `Location` header is
             * response splitting rather than navigation.
             */
            $referer    = (string) ($_SERVER['HTTP_REFERER'] ?? '');
            $redirectTo = \Pramnos\Http\Request::isLocalPath($referer)
                ? $referer
                : $this->localPathOf($referer);

            $this->redirect($redirectTo);
        } catch (\Exception $exception) {
            \Pramnos\Debug\DebugBar::stopTimer('controller');
            try {
                $ec = \Pramnos\Debug\DebugBar::getInstance()->getCollector('exceptions');
                if ($ec instanceof \Pramnos\Debug\Collectors\ExceptionsCollector) {
                    $ec->record($exception);
                }
            } catch (\Throwable) {
            // Instrumentation and shutdown housekeeping: neither is allowed to be
            // the reason a request fails.
        }
            $format = isset($doc) && $doc->getType() === 'json' ? 'json' : 'html';
            $debug  = defined('DEVELOPMENT') && DEVELOPMENT === true;
            \Pramnos\Http\ExceptionHandler::log($exception);
            \Pramnos\Http\ExceptionHandler::render($exception, $format, $debug)->send();
            $this->close();
        }
    }

    /**
     * The path of a referer that is on this site, or the site root.
     *
     * A browser sends an **absolute** `Referer`, so refusing everything that is not already a
     * path would send every validation failure to the front page and lose the form the user
     * was on. So a referer whose origin is this site is reduced to its path — which is then
     * local by construction — and anything else falls back to `sURL`.
     *
     * Compared by origin rather than by string prefix: `sURL` and the referer can disagree
     * about the scheme behind a proxy, about `www`, or about an explicit `:443`, and a prefix
     * comparison refuses all three. That exact mistake sent the debug-bar switch to the front
     * page on an installation behind a proxy.
     */
    protected function localPathOf(string $referer): string
    {
        $siteRoot = defined('sURL') ? (string) sURL : '/';

        if ($referer === '') {
            return $siteRoot;
        }

        $refererParts = parse_url($referer);
        $siteParts    = parse_url($siteRoot);

        if (!is_array($refererParts) || !is_array($siteParts)) {
            return $siteRoot;
        }

        $refHost  = strtolower((string) ($refererParts['host'] ?? ''));
        $siteHost = strtolower((string) ($siteParts['host'] ?? ''));

        // `www.` either way is the same site for this purpose; the scheme and the port are
        // not compared at all, because a proxy routinely changes both.
        $normalise = static fn(string $host): string => preg_replace('/^www\./', '', $host);

        if ($refHost === '' || $siteHost === ''
            || $normalise($refHost) !== $normalise($siteHost)
        ) {
            return $siteRoot;
        }

        $path = (string) ($refererParts['path'] ?? '/');
        $path = $path === '' ? '/' : $path;

        if (isset($refererParts['query']) && $refererParts['query'] !== '') {
            $path .= '?' . $refererParts['query'];
        }

        return \Pramnos\Http\Request::isLocalPath($path) ? $path : $siteRoot;
    }

    /**
     * Resolve the kernel class for an application from its config.
     *
     * Uses `<namespace>\Application` when the app ships such a subclass, and
     * otherwise falls back to this base kernel — so an app that needs no custom
     * kernel behaviour does not have to provide an empty subclass just to be
     * instantiable, and an app that declares no namespace still resolves.
     *
     * @param array<string,mixed> $config The app config (app.php contents)
     * @return class-string<self>
     */
    public static function resolveApplicationClass(array $config): string
    {
        if (isset($config['namespace']) && $config['namespace'] !== '') {
            $candidate = '\\' . $config['namespace'] . '\\Application';
            if (class_exists($candidate)) {
                return $candidate;
            }
        }

        return self::class;
    }

    /**
     * The current application if one exists, without creating one.
     *
     * {@see getInstance()} is a factory: given no existing instance it reads
     * `app.php`, defines constants and runs the whole constructor — which sets
     * up the database, the language and the session. That is correct for a
     * caller that wants an application, and wrong for one that only wants to
     * read a setting.
     *
     * Low-level code must use this instead. A CSRF fingerprint check that boots
     * an application is not a configuration lookup, it is a side effect in the
     * middle of a security decision — and it broke exactly that way once:
     * `Session::getFingerprint()` began asking for the trusted-proxy list, and
     * a reference application's login tests started failing on invalid tokens
     * because a second application instance was being constructed underneath
     * them.
     *
     * @return static|null
     */
    public static function currentInstance(): ?self
    {
        $app = self::$lastUsedApplication ?? 'default';

        return self::$appInstances[$app] ?? null;
    }

    /**
     * Factory method
     * @param string $app
     * @return \Pramnos\Application\Application
     * @throws Exception
     */
    public static function &getInstance($app = '')
    {
        if ($app == '' && self::$lastUsedApplication !== null) {
            $app = self::$lastUsedApplication;
        }
        if ($app == '') {
            $app = 'default';

        }
        if (!isset(self::$appInstances[$app])) {
            if (!defined('DS')) {
                define('DS', DIRECTORY_SEPARATOR);
            }
            if (!defined('APP_PATH')) {
                define('APP_PATH', ROOT . DS . 'app');
            }
            try {
                if ($app == 'default') {
                    $configFile = APP_PATH . DS . 'app.php';
                    $tmpConfig = file_exists($configFile) ? require $configFile : ['namespace' => 'Pramnos'];
                } else {
                    $configFile = APP_PATH . DS . $app . '.php';
                    $tmpConfig = file_exists($configFile) ? require $configFile : ['namespace' => 'Pramnos'];
                }

                $class = self::resolveApplicationClass($tmpConfig);
                if (class_exists($class)) {
                    if ($app == 'default') {
                        self::$appInstances['default'] = new $class();
                    } else {
                        self::$appInstances[$app] = new $class($app);
                    }
                }

            } catch (\Exception $Exception) {
                \Pramnos\Logs\Logger::log(
                    'Cannot start ' . $app . ' application: '
                    . $Exception->getMessage()
                );

                /*
                 * Rethrown, matching this method's own `@throws` — it had never actually
                 * thrown. `self::$appInstances[$app]` stays unset either way, so a caller that
                 * swallowed the silent null got the same broken application either way, just
                 * three layers later and as an unrelated symptom: a maintenance-mode failure
                 * (the one case most likely to land here) surfaced as "Database is not
                 * connected", since nothing after this point had run.
                 *
                 * Does not reach a real request in production: `close()` — which
                 * maintenance mode and every other terminal path in the constructor route
                 * through — calls `exit()` there, ending the script before an exception could
                 * ever get here. It only throws (`ApplicationClosedException`) under
                 * `PRAMNOS_TESTING`, so that a test can assert on it without ending the PHPUnit
                 * process — and that throw is exactly what this catch used to swallow.
                 */
                throw $Exception;
            }
        }
        return self::$appInstances[$app];
    }

    /**
     * Make sure this response has a CSP nonce before anything needs one.
     *
     * `exec()` generates it, and that was the only place — so any render that did not
     * go through `exec()` produced a page whose inline scripts carried no nonce, under
     * a policy that then refused to run them.
     *
     * **An application overriding `exec()` is the ordinary way to end up there**, and
     * it happened: a consuming application replaced `exec()` without calling the
     * parent, `$cspNonce` stayed `''` for the life of every request, and every inline
     * script on every server-rendered page was blocked. The report was *"the night-mode
     * button does not work"*, twice — because a blocked inline script is **present and
     * correct** in the response, on the right storage key, and the browser simply
     * declines to run it. Nothing in a test suite can see that.
     *
     * Here rather than in `exec()` because this is the last point before the two things
     * that consume the nonce, and they have to agree: {@see sendCspHeader()} puts it in
     * the policy, and `Document\DocumentTypes\Html::render()` stamps it into every
     * inline `<script>` afterwards. Generating it any later would send a policy naming a
     * nonce the body does not have; any earlier is what `exec()` already tries to do.
     *
     * Deliberately **not** called on the page-cache hit path. There is no document to
     * stamp there, {@see \Pramnos\Cache\Page\PageCache::store()} refuses to store a
     * body containing a nonce, and {@see buildCspPolicy()} omits the nonce source when
     * there is none — so a hit gets a policy with nothing to match and nothing to miss.
     *
     * @return void
     */
    protected function ensureCspNonce(): void
    {
        if ($this->cspNonce === '') {
            $this->cspNonce = base64_encode(random_bytes(16));
        }
    }

    /**
     * Build and send the Content-Security-Policy header.
     * 
     * This method constructs a CSP header string based on the application's
     * configuration and the per-request nonce. It includes directives for
     * script-src, style-src, img-src, etc., allowing for both secure
     * defaults and application-specific overrides.
     * 
     * @return void
     */
    protected function sendCspHeader()
    {
        if (headers_sent()) {
            return;
        }

        header("Content-Security-Policy: " . $this->cspPolicy());
    }

    /**
     * The Content-Security-Policy this request should carry, as a header value.
     *
     * Split out of {@see sendCspHeader()} because `header()` is not the only way a
     * policy leaves the framework any more. A page-cache hit returns a
     * {@see \Pramnos\Http\Response} from the middleware without ever reaching
     * `render()`, so the only send site was skipped and the page went out with no
     * policy at all — see
     * {@see \Pramnos\Http\Middleware\PageCacheMiddleware::handle()}, which now
     * attaches this to the stored response.
     *
     * @return string
     */
    public function cspPolicy(): string
    {
        return self::buildCspPolicy(
            (array) ($this->applicationInfo['csp'] ?? []),
            $this->cspNonce
        );
    }

    /**
     * The directives {@see buildCspPolicy()} extends from the application's `csp` block.
     *
     * Written down because four times now a directive in that list has been hard-coded,
     * has forbidden something a real deployment needed, and the application's attempt to
     * permit it from `app.php` was read, discarded and never mentioned — which is the
     * worst shape a configuration option can have, because it looks applied. In order:
     * `media-src` blocked third-party audio, `worker-src 'none'` refused the service
     * worker the scaffolder itself writes, then the Blob worker `pf-humancheck.js`
     * builds, then `form-action 'self'` cancelled every SSO login that went through the
     * login form.
     *
     * A key outside this list is reported once per process by
     * {@see reportUnusedCspKeys()}, so the fifth one is a log line rather than a day
     * spent in a browser console.
     *
     * The ones deliberately absent are absent on one test — whether a legitimate
     * deployment can need another origin there. `default-src 'none'` is the floor every
     * other directive is measured against; `object-src 'none'` and `base-uri 'self'` are
     * worth keeping absolute; `style-src-attr` and `upgrade-insecure-requests` take no
     * sources at all; and a web manifest a browser will fetch is same-origin in
     * practice.
     *
     * @var list<string>
     */
    public const CSP_CONFIGURABLE = [
        'script-src',
        'style-src',
        'img-src',
        'font-src',
        'connect-src',
        'media-src',
        'worker-src',
        'frame-src',
        'frame-ancestors',
        'form-action',
    ];

    /**
     * The same policy, from a `csp` block and a nonce, with no application.
     *
     * Static because the two callers that need it most have no instance to ask.
     * {@see \Pramnos\Cache\Page\PageCache::serveEarly()} runs after the
     * autoloader and before anything is constructed — that is the whole point of it
     * — and it still has to send a policy, because a cached page that goes out
     * without one is a page whose scripts run for want of anything to stop them.
     *
     * **An empty `$nonce` omits the nonce source rather than emitting `'nonce-'`.**
     * The two go together: `Document\DocumentTypes\Html` and `Raw` stamp a nonce
     * into inline `<script>` only when there is one, so a response with no nonce has
     * no nonced element for the source to match, and `'nonce-'` would be a source
     * expression nobody wrote. This is the ordinary case on a cache hit — the nonce
     * is generated in `exec()`, which a hit never reaches, and
     * {@see \Pramnos\Cache\Page\PageCache::store()} refuses to store a body
     * carrying one, so a stored page provably has no inline script to cover.
     *
     * @param  array<string,mixed> $csp   The application's `csp` block
     * @param  string              $nonce This response's nonce, or '' for none
     * @return string
     */
    public static function buildCspPolicy(array $csp, string $nonce = ''): string
    {
        self::reportUnusedCspKeys($csp);

        $scriptDomains = self::cspDomains($csp, 'script-src');
        $styleDomains = self::cspDomains($csp, 'style-src');

        $nonceSource = $nonce === '' ? '' : " 'nonce-{$nonce}'";

        // The hash of the `no-js` flip, so that script needs no nonce.
        //
        // Computed from the constant it is emitted from, never written down: a hash and
        // the bytes it covers have to agree exactly, and a hardcoded one would go stale
        // the first time somebody edited the script — as a blocked script, which is the
        // failure that leaves a page permanently in its no-JavaScript styling.
        //
        // Its purpose is cacheability. `PageCache::store()` refuses a body carrying the
        // request's nonce, and this is often the only inline script on a page, so a nonce
        // here made an otherwise static page uncacheable. A hash allows the same script
        // without putting a per-visitor value in the body.
        $flipHash = " 'sha256-" . base64_encode(
            hash('sha256', \Pramnos\Document\DocumentTypes\Html::NO_JS_FLIP, true)
        ) . "'";
        // The configured speculation rules, the same on every page: hashed for the same reason.
        $speculation = \Pramnos\Document\Document::speculationJson();
        if ($speculation !== '') {
            $flipHash .= " 'sha256-" . base64_encode(hash('sha256', $speculation, true)) . "'";
        }

        // `unsafe-inline` is ignored by a browser as soon as a nonce or hash is present,
        // so an application that asked for it gets neither — otherwise the framework
        // would be quietly cancelling the thing it was told to allow.
        $scriptAllowsInline = strpos($scriptDomains, "'unsafe-inline'") !== false;
        $scriptNonce = $scriptAllowsInline ? "" : $nonceSource . $flipHash;
        $styleNonce = strpos($styleDomains, "'unsafe-inline'") === false ? $nonceSource : "";

        $policy = [
            "default-src 'none'",
            "manifest-src 'self'",
            "script-src 'self'{$scriptNonce}" . $scriptDomains,
            "style-src 'self'{$styleNonce}" . $styleDomains,
            "style-src-attr 'unsafe-inline'",
            // blob: for a picture the page itself made — pf-image.js shows the chosen file through
            // URL.createObjectURL(). Only script of this page can make one, and here it can only
            // be an image.
            "img-src 'self' data: blob:" . self::cspDomains($csp, 'img-src'),
            "font-src 'self' data:" . self::cspDomains($csp, 'font-src'),
            "connect-src 'self'" . self::cspDomains($csp, 'connect-src'),
            // **`media-src` was absent, so `default-src 'none'` decided it.**
            //
            // An <audio> or <video> element whose source is not same-origin was
            // blocked outright, with a console message naming a directive the
            // policy never contained — which reads as a misconfiguration rather
            // than a gap. Any application that plays third-party media hits this
            // and cannot fix it from configuration, because this list did not
            // consult `csp` for it.
            //
            // `'self'` keeps the same default posture as the directives around
            // it; a site that streams from elsewhere adds its hosts under
            // `csp: media-src` in app.php, exactly like `img-src`.
            "media-src 'self'" . self::cspDomains($csp, 'media-src'),
            "frame-src 'self'" . self::cspDomains($csp, 'frame-src'),
            // **`frame-ancestors` decides who may embed *this* application**, and it
            // was the only directive in this list an application could not answer for
            // itself. It has no fallback to `default-src`, so `'self'` is absolute:
            // a deployment embedded in a partner's page — a dashboard inside a
            // customer portal, a widget inside a CMS — is refused with nothing to set.
            "frame-ancestors 'self'" . self::cspDomains($csp, 'frame-ancestors'),
            "object-src 'none'",
            // **`worker-src` was `'none'`, which forbade a feature this framework
            // scaffolds.** `init --service-worker=y` writes `sw.js` and the lines that
            // register it, and the policy then refused the registration outright:
            // `worker-src` governs `Worker`, `SharedWorker` *and* the service-worker
            // script, so `'none'` means the `register()` promise rejects and nothing
            // installs. Reported from a freshly scaffolded project as "I don't see it
            // registering the worker", which is exactly what it looked like.
            //
            // `'self'` rather than a wider default because it is the tightest value that
            // works: a browser will not accept a cross-origin service-worker script in
            // the first place. And it gives up very little over `'none'` — the only
            // extra thing it permits is a same-origin `new Worker(...)`, which needs a
            // script on this origin to reach, at which point `script-src 'self'` has
            // already been defeated.
            //
            // Consulted from `csp` like the directives around it, which `'none'` was not:
            // this is the second time a hard-coded value in this list has forbidden
            // something an application could not then permit from configuration — see
            // `media-src` above, and the audio element it silently blocked.
            // `blob:` for the same reason, one step further along: `pf-humancheck.js`
            // builds its solver worker from a Blob rather than a published file, so that
            // adopting the check is one script tag and not two, and `'self'` alone refuses
            // it — a `blob:` URL is not this origin. Third time this list has forbidden
            // something the framework itself ships.
            //
            // It gives up nothing that matters here: creating a Blob URL requires running
            // script on the page, which `script-src 'self'` plus the nonce already
            // governs. An attacker who can do that does not need a worker.
            "worker-src 'self' blob:" . self::cspDomains($csp, 'worker-src'),
            "base-uri 'self'",
            // **`form-action 'self'` forbids an OAuth2 authorization server its whole
            // purpose.** Such a server exists to send a user, after a form POST, to a
            // registered third-party callback — and Chrome applies `form-action` to
            // *every redirect in the chain*, not only the form's `action` attribute.
            // So `POST /Home/login` → 302 `/oauth/authorize` → 302 `https://client/…`
            // is cancelled at the last hop, and the violation is reported against the
            // *initial*, same-origin URL, which reads as a paradox in the console.
            //
            // Nothing on the server knows: the authorization code is generated, stored
            // and named in a `Location` header, and the browser then declines to
            // navigate. The reporting user saw no `Location` and no error, and the
            // database said five of six codes had been redeemed — a login the server
            // believes it completed.
            //
            // Intermittent, too, and that is the same cause: only the attempt that
            // goes *through the login form* is a form submission. A user who still
            // holds a session takes `GET /oauth/authorize` → 302 → client, which no
            // form governs and which works. So the same client succeeds or fails on
            // whether the session had expired.
            //
            // `'self'` stays the default and is the right one — it is the mitigation
            // for a form injected by an XSS that would otherwise post credentials
            // off-site, and most applications never need more. The defect was that an
            // application which demonstrably needs more had no way to say so.
            "form-action 'self'" . self::cspDomains($csp, 'form-action'),
            "upgrade-insecure-requests"
        ];

        return implode('; ', $policy);
    }

    /**
     * Helper to get domains from config for a specific CSP directive.
     * 
     * Extracts an array of domains from the 'csp' configuration array
     * and joins them into a space-separated string.
     * 
     * @param array  $csp       The CSP configuration array.
     * @param string $directive The directive name (e.g., 'script-src').
     * @return string A space-prefixed string of domains, or empty string if none.
     */
    protected function getCspDomains(array $csp, string $directive): string
    {
        return self::cspDomains($csp, $directive);
    }

    /**
     * The static half of {@see getCspDomains()}, for {@see buildCspPolicy()}.
     *
     * The instance method is kept and delegates to this one: it is `protected`, so
     * an application may have overridden it, and removing it would break that
     * application for nothing. An override no longer reaches the policy builder,
     * which is the honest trade — a static policy cannot consult an instance that
     * does not exist.
     *
     * @param array<string,mixed> $csp
     */
    /**
     * Say so, once, when the `csp` block names a directive the policy never consults.
     *
     * Not a refusal at boot, which is what the report that prompted it asked for: this
     * runs on a page-cache hit too, from {@see \Pramnos\Cache\Page\PageCache::serveEarly()},
     * before there is an application to refuse on behalf of — and a policy that stops
     * serving because of a stale key in `app.php` is a worse failure than the one it
     * would be warning about. A log line is the strongest thing available in both
     * places.
     *
     * Once per process per directive, because {@see buildCspPolicy()} can run more than
     * once in a request and a warning repeated is a warning skipped.
     *
     * @param array<array-key,mixed> $csp
     */
    private static function reportUnusedCspKeys(array $csp): void
    {
        /** @var array<string,true> $reported */
        static $reported = [];

        foreach (array_keys($csp) as $key) {
            $directive = (string) $key;
            if (in_array($directive, self::CSP_CONFIGURABLE, true)
                || isset($reported[$directive])
            ) {
                continue;
            }
            $reported[$directive] = true;

            // Bare, like every other Logger call in this class: `Logger::logDirectory()`
            // falls back to the system temp directory when `LOG_PATH` is undefined, which
            // is the only reason this could fail from `serveEarly()`, and the write itself
            // warns rather than throws. A try/catch here would be a branch no test can
            // reach.
            \Pramnos\Logs\Logger::log(
                "CSP: the application's `csp` block sets `" . $directive
                . '`, which the policy does not consult — those sources are ignored. '
                . 'Configurable directives: '
                . implode(', ', self::CSP_CONFIGURABLE) . '.'
            );
        }
    }

    private static function cspDomains(array $csp, string $directive): string
    {
        if (isset($csp[$directive]) && is_array($csp[$directive]) && !empty($csp[$directive])) {
            return ' ' . implode(' ', $csp[$directive]);
        }
        return '';
    }

    /**
     * This should be called for default framework controllers when no
     * controller is found
     * @param string $controller
     * @param array|string $userPermissions
     * @return \pramnos_application_controller
     */
    protected function getFrameworkController($controller, $userPermissions = [])
    {
        $className = ucfirst($controller);
        $nameSpacedClass = '\\Pramnos\\Application\\Controllers\\' . $className;
        if (class_exists($nameSpacedClass)) {
            return $controller = new $nameSpacedClass($this, $userPermissions);
        }

        return false;
    }

    /**
     * The controller class a URL segment names, whatever its case, or null.
     *
     * A URL is lower case more often than not, and a class is found by `ucfirst()` of it:
     * `/twofactorauth` asks for `Twofactorauth`. PHP's class names ignore case, so that worked —
     * but only once `TwoFactorAuth` had been loaded by something else. Before that the autoloader
     * looked for `Twofactorauth.php`, which a case-sensitive filesystem does not have, and the
     * same address answered 404 or the page depending on what the request happened to load first.
     *
     * So the exact name; then, with `$anyCase`, the autoloader's class map and PSR-4
     * directories for a class of that name in any case. The name a URL gives is compared with
     * names that exist, never used to build a path.
     *
     * @param string $class   Fully qualified, leading backslash optional
     * @param bool   $anyCase Search the autoloader when the exact name is not a class
     */
    protected function controllerClass(string $class, bool $anyCase = false): ?string
    {
        if (class_exists($class)) {
            return $class;
        }
        if (!$anyCase) {
            return null;
        }
        $class = ltrim($class, '\\');
        // Always qualified: every caller builds the name under a namespace.
        $split = (int) strrpos($class, '\\');
        $namespace = substr($class, 0, $split + 1);
        $short     = substr($class, $split + 1);
        foreach (\Composer\Autoload\ClassLoader::getRegisteredLoaders() as $loader) {
            foreach (array_keys($loader->getClassMap()) as $mapped) {
                if (strcasecmp($mapped, $class) === 0 && class_exists($mapped)) {
                    return '\\' . $mapped;
                }
            }
            foreach ($loader->getPrefixesPsr4() as $prefix => $directories) {
                if (!str_starts_with($namespace, $prefix)) {
                    continue;
                }
                $subdirectory = str_replace('\\', DIRECTORY_SEPARATOR, substr($namespace, strlen($prefix)));
                foreach ($directories as $directory) {
                    foreach (glob(rtrim($directory, '/\\') . DIRECTORY_SEPARATOR . $subdirectory . '*.php') ?: [] as $file) {
                        $name = basename($file, '.php');
                        if (strcasecmp($name, $short) === 0 && class_exists($namespace . $name)) {
                            return '\\' . $namespace . $name;
                        }
                    }
                }
            }
        }

        return null;
    }

    /**
     * Render the application and return the content
     * @return string
     */
    public function render()
    {
        $this->redirect(); //Redirect if it's needed
        $this->ensureCspNonce();
        $this->sendCspHeader();
        $doc = \Pramnos\Framework\Factory::getDocument();
        // A named page a signed-in person opened is something they did: PersonEvents::page().
        \Pramnos\Audience\PersonEvents::visitedNow();

        // The debug toolbar goes in here, on the response the framework itself
        // built, rather than through a process-wide output buffer. That buffer was
        // removed because booting the toolbar added an output-buffer level, and code
        // that cleared "its" buffer cleared ours with the page inside it — an empty
        // 200 with every header saying the request had succeeded. Injecting into the
        // response is what Laravel's debugbar and Symfony's profiler do.
        //
        // This is also why an application needs no pipeline to get a toolbar: every
        // MVC application ends its request with `echo $app->render()`. A no-op
        // outside development, and idempotent, so a pipeline that also runs
        // DebugBarMiddleware cannot produce two.
        return \Pramnos\Debug\DebugBar::getInstance()->injectInto(
            (string) $doc->render(),
            $this->cspNonce ?? ''
        );
    }

    /**
     * Dynamically allow unsafe-inline for a specific CSP directive.
     * 
     * @param string $directive The CSP directive (e.g., 'script-src' or 'style-src')
     * @return void
     */
    public function allowUnsafeInline(string $directive)
    {
        $this->allowCspSource($directive, "'unsafe-inline'");
    }

    /**
     * Add one source to a CSP directive for this request only.
     *
     * The generalisation of {@see allowUnsafeInline()}, which now calls it. What needed it
     * was a request that only discovers its own policy while running: the authorization
     * endpoint knows the registered callback a form submission will end at, and no
     * `app.php` can — a `form-action` list naming every client of an authorization server
     * would be the union of everything anyone might be authorising, on every page.
     *
     * Safe to call from a controller because {@see render()} sends the header after the
     * controller has run. It does not reach a response that has already left, which is the
     * one case worth knowing about: a page served from
     * {@see \Pramnos\Cache\Page\PageCache::serveEarly()} never runs a controller, and a
     * page whose policy varies per request is not a page to cache.
     *
     * Only directives in {@see CSP_CONFIGURABLE} reach the header; anything else is
     * reported by {@see reportUnusedCspKeys()} rather than silently dropped.
     *
     * @param  string $directive A CSP directive, e.g. `form-action`
     * @param  string $source    One source expression, e.g. `https://client.example`
     * @return void
     */
    public function allowCspSource(string $directive, string $source): void
    {
        if ($source === '') {
            return;
        }
        if (!isset($this->applicationInfo['csp'])) {
            $this->applicationInfo['csp'] = [];
        }
        if (!isset($this->applicationInfo['csp'][$directive])) {
            $this->applicationInfo['csp'][$directive] = [];
        }
        if (!in_array($source, $this->applicationInfo['csp'][$directive], true)) {
            $this->applicationInfo['csp'][$directive][] = $source;
        }
    }

    /**
     * The CSP source expression that covers a URL — its origin, and nothing more.
     *
     * A policy names origins, not URLs. Handing `form-action` a full callback with its
     * path and query would be both wider than it looks in one direction (a browser matches
     * the path as a prefix) and narrower in another (a client that appends its own
     * parameters no longer matches), so the origin is the honest unit.
     *
     * **A non-`http(s)` scheme contributes `scheme:` alone.** `parse_url('hwmapp://oauth')`
     * reports `oauth` as the host, which is true of the string and useless as a policy —
     * a custom scheme registered by a mobile application has no authority worth matching,
     * and `hwmapp://oauth` and `hwmapp://callback` are the same app. This is the shape a
     * native OAuth client actually needs.
     *
     * The default port is left off: a browser treats `https://host` and `https://host:443`
     * as the same origin, and writing the port only when it is explicit keeps the source
     * identical to what the client registered.
     *
     * @param  string $uri A URL, typically a registered OAuth2 callback
     * @return string A source expression, or '' when there is nothing usable to name
     */
    public static function cspSourceForUri(string $uri): string
    {
        $uri = trim($uri);
        if ($uri === '') {
            return '';
        }

        $scheme = parse_url($uri, PHP_URL_SCHEME);
        if (!is_string($scheme) || $scheme === '') {
            return '';
        }
        $scheme = strtolower($scheme);

        if ($scheme !== 'http' && $scheme !== 'https') {
            return $scheme . ':';
        }

        $host = parse_url($uri, PHP_URL_HOST);
        if (!is_string($host) || $host === '') {
            return '';
        }

        $port = parse_url($uri, PHP_URL_PORT);

        return $scheme . '://' . strtolower($host)
            . ($port === null ? '' : ':' . $port);
    }

    /**
     * Exit the application
     * @param string $msg Message to show before quiting
     */
    /**
     * End the request with a body and the status that goes with it.
     *
     * `close()` cannot take the status: applications subclass `Application` and
     * override `close($msg = '')`, so adding a parameter to it is a signature
     * break in every one of them — this framework's own test suite has such a
     * subclass, which is how that was established rather than assumed.
     *
     * The status matters only under test, where `close()` throws instead of
     * exiting. Without it a 404, a maintenance 503 and a genuine fault all
     * arrived at the caller as the same exception, so a `TestClient` could only
     * render them as 500s and no test could assert that a URL is not found.
     *
     * @param string $body   What close() would have sent
     * @param int    $status The status the application decided on
     */
    protected function closeWithStatus(string $body, int $status): void
    {
        if (defined('PRAMNOS_TESTING')) {
            throw new ApplicationClosedException(
                "Application::close() called with msg: " . $body,
                $status,
                $body
            );
        }

        $this->close($body);
    }

    /**
     * Where the application has decided to send the visitor, if anywhere.
     *
     * `setRedirect()` records the destination and `render()` performs it, so
     * between those two points the decision exists and nothing could read it.
     * Anything that does not call `render()` — a `TestClient`, a worker — saw a
     * refusal that named no destination and had to guess what had happened.
     *
     * A reader, not a behaviour change: `redirect()` still does exactly what it
     * did, including the `<script>` fallback for a response whose headers have
     * already gone out.
     */
    public function getRedirect(): ?string
    {
        return $this->_redirect;
    }

    public function close($msg = "")
    {
        if (defined('DEVELOPMENT') && DEVELOPMENT == true) {
            \Pramnos\Logs\Logger::log(
                \Pramnos\General\Helpers::varDumpToString(debug_backtrace()),
                'exitAppLog'
            );
        }
        if (defined('PRAMNOS_TESTING')) {
            // Typed, and carrying the status: everything that ends a request used
            // to arrive at the caller as the same bare exception, so a 404, a
            // maintenance 503 and a genuine fault were indistinguishable and a
            // TestClient could only render all three as a 500. The message shape
            // is unchanged, and the class extends \Exception, so existing
            // handlers and assertions are unaffected.
            throw new ApplicationClosedException(
                "Application::close() called with msg: " . $msg,
                200,
                $msg
            );
        }
        session_write_close();
        exit($msg);
    }


    /**
     * Should be called if there is a new version update
     * Return true if upgrade is done
     */
    public function upgrade()
    {
        $migrations = $this->legacyMigrationMap();

        $unrecorded = array();
        foreach ($migrations as $version => $class) {
            if (!$this->checkversion($version)) {
                $unrecorded[$version] = $class;
            }
        }

        /*
         * The same refusal the runner makes, at the other entry point — and the reason it
         * has to be at both is that this one is where the second replay happened.
         *
         * Two days after 91 migrations were replayed through `migrate`, a single web request
         * on the same installation reached `exec()` → `checkversion()` → `upgrade()`, found
         * no `0.137` … `0.147` rows and replayed eleven more. One of them decompresses a
         * 70-chunk hypertable, and it did — in a client request, behind the maintenance
         * mode `runMigration()` correctly raises, at a measured cost of roughly thirty to
         * sixty meter readings that were never recorded.
         *
         * `migrate:status` reported "0 pending" throughout, because it reads slugs and this
         * ledger is keyed by version. So the two halves of the migration system disagreed
         * at *both* entry points, and this one has no status command to warn anybody first.
         *
         * It also defeated a deliberate guard, which is the part worth keeping in view: the
         * application had set `autoExecute = false` on its own copy of that decompression,
         * precisely to keep it out of a client request. The work happened in a client
         * request anyway, through a different migration, on the path that does not consult
         * the new runner at all.
         */
        if (count($unrecorded) >= \Pramnos\Database\MigrationRunner::WHOLE_HISTORY) {
            \Pramnos\Logs\Logger::log(
                'Refusing to auto-run ' . count($unrecorded) . ' unrecorded legacy '
                . 'migrations: that is a history, not an upgrade, and this path runs inside '
                . 'a web request. Run `migrate:adopt-legacy --dry-run` to see whether this '
                . 'ledger already knows them under another key, or `migrate '
                . '--adopt-baseline` deliberately from a shell.',
                'migrations'
            );

            return;
        }

        foreach ($unrecorded as $class) {
            $this->runMigration($class);
        }
    }

    /**
     * The legacy `version => class` map, from `app/migrations.php`.
     *
     * Its own method so {@see upgrade()}'s refusal can be tested without a file on disk at
     * `APP_PATH`, which is a constant and therefore the same for every test in a process.
     * A `require` is a collaborator like any other; the only reason it did not look like
     * one is that it is spelled as a keyword.
     *
     * @return array<string,string> version => migration class name
     */
    protected function legacyMigrationMap(): array
    {
        $migrationsFile = APP_PATH . DS . 'migrations.php';
        if (!file_exists($migrationsFile)) {
            return array();
        }

        return (array) require($migrationsFile);
    }

    /**
     * Run a migration
     * @param string $class Class name to run
     */
    public function runMigration($class)
    {
        $path = APP_PATH . DS . 'Migrations' . DS;
        $namespace = 'Pramnos';
        if (isset($this->applicationInfo['namespace'])) {
            $namespace = $this->applicationInfo['namespace'];
        }
        if ($this->appName != '') {
            $namespace .= '\\' . $this->appName;
            $path .= $this->appName . DS;
        }
        if (file_exists($path . $class . '.php')) {
            require_once $path . $class . '.php';

            $nameSpacedClass = '\\' . $namespace . '\\Migrations\\' . $class;
            if (!class_exists($nameSpacedClass)) {
                throw new \Exception('Cannot find ' . $class . ' migration');
            }
            $object = new $nameSpacedClass($this);
            if ($object->autoExecute == true) {
                // Two things this used to get wrong, both of which cost an
                // afternoon somewhere.
                //
                // The flag went up and came down with no `finally`, so a
                // migration that threw left `var/MAINTENANCE` on disk — and the
                // constructor of this very class refuses to build an application
                // while that file exists. Every request after it, the API front
                // controllers and the test bootstrap included, answered
                // Maintenance Mode until somebody guessed which file to delete.
                //
                // And it went up with no reason, though startMaintenance() takes
                // one and writes it into the file, so not even the file named the
                // migration that stopped the site.
                $weStartedMaintenance = !$this->isInMaintenance();
                $this->startMaintenance(
                    'Running migration ' . $class
                    . ($object->version != '' ? ' (version ' . $object->version . ')' : '')
                );

                try {
                    $object->up();

                    /*
                     * `addQuery()` queues; this is what empties the queue.
                     *
                     * `MigrationRunner` learned to do this and **this path did not** — the
                     * legacy loader, which `upgrade()` uses and which `exec()` reaches on
                     * its own when the version check fails. So a legacy migration that
                     * queued its statements and returned was recorded in `schemaversion`
                     * and changed nothing, exactly as the other path did before it was
                     * fixed. Two callers, one fix, and only one of them had it.
                     *
                     * Guarded on the base class because this loader requires only that the
                     * class exists: a legacy migration extending nothing is a shape it has
                     * always accepted.
                     */
                    if ($object instanceof \Pramnos\Database\Migration) {
                        $object->runQueuedQueries();
                    }

                    $sql = $this->database->prepareQuery(
                        "insert into `#PREFIX#schemaversion` (`key`) values (%s);",
                        $object->version
                    );
                    $this->database->query($sql);
                    \Pramnos\Logs\Logger::log("\n" . $sql . "\n\n", 'upgrades');

                    // Recorded either way — a statement that merely repeats work
                    // must not make a migration run for ever — but not silently.
                    // This ledger has one column and cannot hold the detail, so
                    // the detail goes somewhere an operator will actually meet it.
                    //
                    // Guarded on the base class rather than assumed: this loader
                    // requires only that the class exists, so a legacy migration
                    // that extends nothing is a shape it has always accepted.
                    if ($object instanceof \Pramnos\Database\Migration
                        && $object->hasFailedStatements()
                    ) {
                        \Pramnos\Logs\Logger::logError(
                            'Migration ' . $class . ' completed but the database '
                            . 'rejected statements: ' . $object->failedStatementSummary(),
                            null,
                            'upgradeerrors'
                        );
                    }
                } finally {
                    /*
                     * The cached column lists, whatever happened above.
                     *
                     * `getColumns()` caches a table's schema for an hour, so a migration
                     * that added a column left every reader answering without it until the
                     * hour was up — and a payload indexing a row by name emits an
                     * undefined-key warning ahead of the body, which makes the JSON
                     * unparseable. The screen says it could not load anything and nothing
                     * reports a failure.
                     *
                     * In the `finally` rather than after the insert, because a migration
                     * that threw **half way** is the case that matters most: some of its
                     * DDL ran, the ledger has no row, and the cache is now wrong about a
                     * table nobody knows changed.
                     *
                     * `SchemaBuilder` already flushes the tables its own methods touch, so
                     * this is for the raw SQL that DDL is explicitly allowed to be.
                     */
                    $this->database?->forgetAllColumns();

                    // Only ours to clear. startMaintenance() returns early when the
                    // file is already there, so a flag an operator put up by hand
                    // must survive a migration run rather than be lifted by it.
                    if ($weStartedMaintenance) {
                        $this->stopMaintenance();
                    }
                }
            }
        }
    }

    /**
     * Returns the name of the migrations history table.
     *
     * Defaults to 'schemaversion' (same as the old legacy migration system).
     * Override in a test subclass to use an isolated table and avoid
     * contaminating the real history.
     *
     * @return string
     */
    protected function getMigrationHistoryTable(): string
    {
        return 'schemaversion';
    }

    /**
     * Returns the framework-level migration directories to scan for auto-run.
     *
     * Includes one sub-directory per registered feature under
     * database/migrations/framework/, filtered by feature activation
     * (see filterMigrationDirsByEnabledFeatures()).  Override in a subclass to
     * add application-specific framework migration directories.
     *
     * @return string[] Absolute directory paths.
     */
    protected function getFrameworkMigrationDirs(): array
    {
        $base = \Pramnos\Database\MigrationLoader::resolveFrameworkMigrationsBase();
        if ($base === null || !is_dir($base)) {
            return [];
        }
        $dirs = glob($base . '/*', GLOB_ONLYDIR) ?: [];

        return $this->filterMigrationDirsByEnabledFeatures($dirs);
    }

    /**
     * Filters framework migration directories by feature activation.
     *
     * Each framework migration sub-directory is named after a feature key
     * (e.g. `framework/authserver/` → feature `authserver`).  A directory is
     * kept only when its feature is active for this application; otherwise its
     * migrations are skipped by auto-run.
     *
     * Gating rule (BC-safe, fail-open):
     *   - A directory whose name is NOT a KNOWN framework feature always runs
     *     (fail-open — covers test fixtures and any ad-hoc directory).
     *   - A directory whose name IS a known feature runs only when that feature
     *     is enabled (FeatureRegistry::isEnabled()).  `core` is always enabled.
     *
     * This means new authserver/auth/queue migrations auto-run only on
     * installations that declare the feature in their `app.php` `features`
     * array — without breaking any directory that is not a registered feature.
     *
     * @param string[] $dirs Absolute directory paths, one per feature sub-dir.
     * @return string[] The subset whose feature is active.
     */
    protected function filterMigrationDirsByEnabledFeatures(array $dirs): array
    {
        $known = \Pramnos\Application\FeatureRegistry::getKnown();

        return array_values(array_filter($dirs, static function (string $dir) use ($known): bool {
            $feature = basename($dir);

            // Unknown directory name → not a gated feature → always run.
            if (!in_array($feature, $known, true)) {
                return true;
            }

            // Known feature → run only when enabled ('core' is always enabled).
            return \Pramnos\Application\FeatureRegistry::isEnabled($feature);
        }));
    }

    /**
     * Which migrations apply to this installation, and which do not.
     *
     * There were two answers to that question in this codebase and they
     * disagreed. Auto-run filtered the framework directories through the
     * `features` gate and the migrations through `app.php`'s `migration_cutoff`;
     * `MigrationLoader::resolveDefaultDirectories()` — what the CLI read —
     * globbed every feature directory and knew nothing about a cutoff. On an
     * installation whose schema predates the migration system that is the
     * difference between "nothing to migrate" and 44 pending migrations, 42 of
     * them the baseline epoch the cutoff exists to skip. `migrate` would have
     * run them.
     *
     * So the filters live here, once, and everything that needs the answer reads
     * it: auto-run, `migrate` and `migrate:status`.
     *
     * **Why this returns the skipped set and not just a directory list.** A
     * report that quietly omitted the out-of-scope rows would mislead as badly
     * as the one that counted them as pending — it is the only place an operator
     * can find out *why* something is not going to run. `migrate` takes `dirs`;
     * `migrate:status` reads both and labels the difference.
     *
     * Nothing here touches the database, so the console can ask before it has a
     * connection.
     *
     * @param  bool $includeConventionalAppDir Also scan `app/Migrations` when the
     *         application declares no `migrations.paths`. False for auto-run,
     *         whose directories are exactly what `app.php` declares; true for the
     *         CLI, which has always scanned the conventional directory and must
     *         not start hiding what it finds there.
     * @return array{dirs: string[], skipped: array<string, string>, cutoff: string, exclude: string[]}
     *         dirs — eligible directories; skipped — directory path => reason;
     *         cutoff — `YYYY_MM_DD_HHmmss`, or `''` when the app sets none.
     */
    public function migrationScope(bool $includeConventionalAppDir = false): array
    {
        $skipped = [];

        $base = \Pramnos\Database\MigrationLoader::resolveFrameworkMigrationsBase();
        $frameworkDirs = ($base !== null && is_dir($base))
            ? (glob($base . '/*', GLOB_ONLYDIR) ?: [])
            : [];

        if ($this->autoMigrationsIncludeFramework()) {
            // Through getFrameworkMigrationDirs() rather than the feature filter
            // directly, because that method is the documented override point for
            // what auto-run scans and a subclass that narrows it must still
            // narrow this. `skipped` is then whatever is on disk but not in the
            // answer, whoever decided it.
            $dirs = $this->getFrameworkMigrationDirs();
            foreach (array_diff($frameworkDirs, $dirs) as $dir) {
                $skipped[$dir] = 'feature: ' . basename($dir);
            }
        } else {
            // `migrations.framework => false`: the app manages a schema that
            // collides with a framework table and runs only its own directories.
            $dirs = [];
            foreach ($frameworkDirs as $dir) {
                $skipped[$dir] = 'framework migrations disabled';
            }
        }

        $appDirs = $this->getApplicationMigrationDirs();
        if (empty($appDirs) && $includeConventionalAppDir) {
            $conventional = (defined('ROOT') ? ROOT : getcwd()) . '/app/Migrations';
            if (is_dir($conventional)) {
                $appDirs[] = realpath($conventional) ?: $conventional;
            }
        }

        return [
            'dirs'    => array_values(array_merge($dirs, $appDirs)),
            'skipped' => $skipped,
            'cutoff'  => $this->normalizeMigrationCutoff(
                $this->applicationInfo['migration_cutoff'] ?? ''
            ),
            'exclude' => $this->excludedMigrations(),
        ];
    }

    /**
     * Migrations this installation never runs, by slug.
     *
     * `app.php`'s `'migrations' => ['exclude' => ['create_mailtemplates_table']]`: a framework
     * migration whose table the application manages itself. Unlike `migration_cutoff`, which
     * skips an epoch, and `'framework' => false`, which skips every framework migration, this
     * names the ones to leave alone. Read by every path that runs or counts migrations,
     * through {@see migrationScope()}.
     *
     * @return string[]
     */
    protected function excludedMigrations(): array
    {
        $config = $this->applicationInfo['migrations'] ?? null;
        if (!is_array($config) || !is_array($config['exclude'] ?? null)) {
            return [];
        }

        return array_values(array_unique(array_filter(
            array_map(static fn ($slug): string => strtolower(trim((string) $slug)), $config['exclude']),
            static fn (string $slug): bool => $slug !== ''
        )));
    }

    /**
     * Whether auto-run should include the framework feature migration dirs.
     *
     * Reads app.php `'migrations' => ['framework' => bool]`; defaults to true so
     * existing applications keep running the framework migrations exactly as
     * before. An application whose own schema collides with a framework table
     * (for instance a bespoke `sessions` layout) sets it to false and declares
     * only its own directories via {@see getApplicationMigrationDirs()}.
     */
    /**
     * May the framework apply migrations **on its own**?
     *
     * `app.php`'s `'migrations' => ['auto' => false]`. It gates the entry points
     * nobody asked for by name — `exec()`'s `checkversion()`/`upgrade()` pair, and
     * {@see runAutoMigrations()}, which {@see migrate()} exists to reach — and
     * nothing else.
     *
     * **«Do not run by yourself» is not «do not run at all».** An installation
     * that applies migrations during a watched deploy window still wants
     * `pramnos migrate` and {@see runPendingMigrations()} to do the whole job;
     * what it does not want is the first visitor after a deploy discovering that
     * a `CREATE INDEX` locks every chunk of a compressed hypertable while it
     * builds.
     *
     * **`migrations.framework` is not this switch**, though it is the one that
     * looks like it. That key answers «which directories are in scope», and
     * {@see migrationScope()} is read by the CLI as well as by auto-run — so
     * turning it off to stop the automatic run also empties the `pramnos migrate`
     * it was turned off in order to perform. The two questions had one answer
     * until this key existed.
     *
     * @return bool
     */
    protected function autoMigrationsEnabled(): bool
    {
        $config = $this->applicationInfo['migrations'] ?? null;

        if (is_array($config) && array_key_exists('auto', $config)) {
            return (bool) $config['auto'];
        }

        return true;
    }

    protected function autoMigrationsIncludeFramework(): bool
    {
        $config = $this->applicationInfo['migrations'] ?? null;
        if (is_array($config) && array_key_exists('framework', $config)) {
            return (bool) $config['framework'];
        }

        return true;
    }

    /**
     * Application-declared migration directories for auto-run.
     *
     * Read from app.php `'migrations' => ['paths' => [...]]` — absolute paths to
     * the application's own migration directories (e.g. APP_PATH/Migrations).
     * These are scanned in addition to (or, with 'framework' => false, instead
     * of) the framework feature directories, so an app baseline auto-runs on the
     * same fingerprint fast-path as framework migrations. Non-existent paths are
     * skipped. Empty when the app declares none (unchanged behaviour).
     *
     * @return string[] Absolute directory paths.
     */
    protected function getApplicationMigrationDirs(): array
    {
        $config = $this->applicationInfo['migrations'] ?? null;
        if (!is_array($config) || !isset($config['paths']) || !is_array($config['paths'])) {
            return [];
        }

        $dirs = [];
        foreach ($config['paths'] as $path) {
            $path = (string) $path;
            if ($path !== '' && is_dir($path)) {
                $dirs[] = realpath($path) ?: $path;
            }
        }

        return $dirs;
    }

    /**
     * On-demand pool of ALL framework migrations, keyed by slug.
     *
     * Unlike {@see getFrameworkMigrationDirs()} this is NOT feature-gated and is
     * NOT affected by `migrations.framework` — it is the resolution pool a
     * MigrationRunner draws from when an application migration declares a
     * dependency on a framework migration it does not otherwise run. Declaring
     * the dependency is the explicit opt-in, so any framework slug (including one
     * belonging to a disabled feature) can be pulled in on demand — and only the
     * ones actually depended upon, transitively, are ever executed.
     *
     * Loaded lazily by the runner (only when a missing dependency is hit), so it
     * costs nothing on the common no-cross-dependency path.
     *
     * @return array<string,Migration> slug => Migration
     */
    public function frameworkMigrationPool(): array
    {
        $base = \Pramnos\Database\MigrationLoader::resolveFrameworkMigrationsBase();
        if ($base === null || !is_dir($base)) {
            return [];
        }
        $dirs = glob($base . '/*', GLOB_ONLYDIR) ?: [];

        $pool = [];
        foreach (\Pramnos\Database\MigrationLoader::loadFromDirectories($dirs, $this) as $migration) {
            $pool[$migration->getSlug()] = $migration;
        }

        return $pool;
    }

    /**
     * Run pending auto-migrations as standalone infrastructure.
     *
     * This is the entry point for applications that do NOT go through the full
     * {@see init()}/{@see exec()} request lifecycle — e.g. a front controller
     * using attribute routing, or a console bootstrap — but still want the
     * fingerprint-fast-path auto-migration on every execution. It connects the
     * database if needed (without starting a session, booting addons, or running
     * session tracking) and then runs {@see runAutoMigrations()}.
     *
     * It never throws: auto-migration is best-effort infrastructure and must not
     * take down a request or a command. Failures are logged on the framework
     * logger instead.
     */
    public function migrate(): void
    {
        try {
            if ($this->database === null) {
                if ($this->settings === null) {
                    $this->settings = Settings::getInstance();
                }
                $this->database = \Pramnos\Database\Database::getInstance($this->settings);
                if (!$this->database->connected) {
                    $this->database->connect();
                }
                Settings::setDatabase($this->database);
            }

            // Feature activation gates which framework dirs run; honour app.php
            // without the rest of the init() lifecycle.
            FeatureRegistry::loadFromConfig($this->applicationInfo['features'] ?? []);

            $this->runAutoMigrations();
        } catch (\Throwable $e) {
            if (class_exists(\Pramnos\Logs\Logger::class)) {
                \Pramnos\Logs\Logger::logError('Auto-migration skipped: ' . $e->getMessage(), $e);
            }
        }
    }

    /**
     * Apply every pending migration now, whatever `migrations.auto` says.
     *
     * The counterpart to {@see migrate()}. That one is the automatic path — it is
     * what a front controller calls on every execution, and it stands down when
     * an installation has said not to run by itself. This one is somebody asking,
     * so it ignores that key and runs **both** systems: the legacy
     * `migrations.php` ledger through {@see upgrade()}, and the framework's own
     * through {@see runAutoMigrations()}.
     *
     * Both, because an installation that turned the automatic run off has two
     * halves to catch up and no reason to remember that they are two. A deploy
     * script calls this; `pramnos migrate` covers the framework half from the
     * command line.
     *
     * Unlike `migrate()` it **does** let a failure out. A migration failing
     * during a watched deploy window is the thing the operator is standing there
     * to see, and swallowing it would be the opposite of why the automatic run
     * was switched off.
     *
     * @return void
     */
    public function runPendingMigrations(): void
    {
        if ($this->database === null) {
            if ($this->settings === null) {
                $this->settings = Settings::getInstance();
            }
            $this->database = \Pramnos\Database\Database::getInstance($this->settings);
            if (!$this->database->connected) {
                $this->database->connect();
            }
            Settings::setDatabase($this->database);
        }

        FeatureRegistry::loadFromConfig($this->applicationInfo['features'] ?? []);

        if ($this->checkversion() !== true) {
            $this->upgrade();
        }

        // The per-instance guard is what stops one request migrating twice; an
        // explicit call is a second request's worth of intent.
        $this->autoMigrationsChecked = false;
        $this->runAutoMigrationsExplicitly();
    }

    /**
     * {@see runAutoMigrations()} with the `migrations.auto` gate lifted.
     *
     * The gate lives in `runAutoMigrations()` so that every automatic caller
     * inherits it without having to remember; this is the one caller that is not
     * automatic.
     *
     * @return void
     */
    private function runAutoMigrationsExplicitly(): void
    {
        $wasEnabled = $this->autoMigrationsForced;
        $this->autoMigrationsForced = true;

        try {
            $this->runAutoMigrations();
        } finally {
            $this->autoMigrationsForced = $wasEnabled;
        }
    }

    /**
     * Forget which migration fingerprints have been verified.
     *
     * The cache is keyed on the migration files themselves, so it invalidates
     * itself when they change — but a test that rewrites those files within one
     * process, and a deploy that swaps the directory under a long-running
     * worker, both want it gone now rather than at the next key change.
     *
     * @return void
     */
    public static function forgetVerifiedMigrations(): void
    {
        if (function_exists('apcu_enabled') && apcu_enabled() && function_exists('apcu_delete')) {
            // Only this application's entries: several may share a pool.
            $prefix = 'pramnos:migrations:' . md5(defined('ROOT') ? ROOT : '');

            if (class_exists('\APCUIterator')) {
                apcu_delete(new \APCUIterator('/^' . preg_quote($prefix, '/') . '/'));
            } else {
                // no iterator available
                apcu_clear_cache(); // @codeCoverageIgnore
            }
        }

        $base = defined('VAR_PATH')
            ? VAR_PATH
            : (defined('ROOT') ? ROOT . DIRECTORY_SEPARATOR . 'var' : null);

        if ($base === null) {
            return;
        }

        foreach (glob($base . DIRECTORY_SEPARATOR . 'migrations' . DIRECTORY_SEPARATOR . '*.verified') ?: [] as $file) {
            @unlink($file);
        }
    }

    /**
     * Has this exact set of migration files already been checked?
     *
     * Keyed on the fingerprint, which is derived from the files themselves —
     * their count, the latest timestamp, and the cutoff. That is what makes a
     * cache safe here where a time-based one would not be: adding a migration
     * changes the key, so the answer cannot outlive the thing it describes.
     *
     * APCu when it is available, because this is asked once per request and a
     * shared-memory read costs nothing. A file otherwise, which is still far
     * cheaper than the round trip it replaces. Neither is required: with no
     * cache at all this returns false and the check runs as it always did.
     *
     * @param  string $fingerprint
     * @return bool
     */
    protected function fingerprintAlreadyVerified(string $fingerprint): bool
    {
        if (function_exists('apcu_fetch') && function_exists('apcu_enabled') && apcu_enabled()) {
            return apcu_fetch($this->fingerprintCacheKey($fingerprint)) === true;
        }

        $file = $this->fingerprintCacheFile($fingerprint);

        return $file !== null && is_file($file);
    }

    /**
     * Remember that this set of migration files is up to date.
     *
     * A lifetime is still applied to the APCu entry as a backstop — not because
     * the key can go stale, but so that a long-lived process on a machine whose
     * files changed underneath it (a deploy that swaps the directory rather than
     * restarting) rechecks eventually.
     *
     * @param  string $fingerprint
     * @return void
     */
    protected function rememberVerifiedFingerprint(string $fingerprint): void
    {
        if (function_exists('apcu_store') && function_exists('apcu_enabled') && apcu_enabled()) {
            apcu_store($this->fingerprintCacheKey($fingerprint), true, 3600);

            return;
        }

        $file = $this->fingerprintCacheFile($fingerprint);

        if ($file === null) {
            return;
        }

        $directory = dirname($file);

        if (!is_dir($directory) && !@mkdir($directory, 0775, true) && !is_dir($directory)) {
            return;
        }

        // The name carries the fingerprint, so the content is irrelevant and the
        // file is a marker. Written to a temporary name and moved into place, so
        // a concurrent reader never sees a half-written one.
        $temporary = $file . '.' . getmypid();

        if (@file_put_contents($temporary, (string) time()) !== false) {
            @rename($temporary, $file);
        }
    }

    /**
     * The APCu key for a fingerprint.
     *
     * Namespaced by the application root, so several applications sharing one
     * PHP-FPM pool do not answer each other's question.
     *
     * @param  string $fingerprint
     * @return string
     */
    protected function fingerprintCacheKey(string $fingerprint): string
    {
        $root = defined('ROOT') ? ROOT : '';

        /*
         * The connection goes **after** the root, not into it.
         *
         * `forgetVerifiedMigrations()` deletes by the prefix
         * `pramnos:migrations:<md5(ROOT)>`, so folding the connection into that hash makes
         * forgetting silently stop working — which is what the first attempt at this did,
         * and what `AutoMigrationFingerprintTest` caught. Keeping the prefix intact also
         * gives forgetting the right scope: "this checkout", every database of it.
         */
        return 'pramnos:migrations:' . md5($root)
            . ':' . md5($this->connectionIdentity())
            . ':' . $fingerprint;
    }

    /**
     * Which database a verification was performed against.
     *
     * **The fingerprint says these migration files have been verified; it does not say
     * against what.** One checkout used to mean one database in practice, so the omission
     * cost nothing. It now routinely means two — the application's and the suite's — and a
     * fingerprint verified against the first was suppressing the check for the second:
     * the test database stayed empty, every test that needed a table failed with "the
     * table does not exist", and nothing anywhere mentioned migrations. The diagnosis was
     * deleting `var/migrations/*.verified` by hand, which is not one anybody reaches by
     * reading the failure.
     *
     * Read from the settings rather than from the connection, because this is asked before
     * anything has necessarily connected. The host is in it as well as the name: two
     * servers hosting a database of the same name is the ordinary shape of a staging box.
     *
     * The fingerprint itself is deliberately left alone. The copy stored **inside** the
     * database is already per-database by construction — it lives in the one it describes
     * — and changing what it is made of would invalidate every installation's for nothing.
     */
    protected function connectionIdentity(): string
    {
        try {
            $settings = (array) Settings::getSetting('database');
        } catch (\Throwable) {
            return '';
        }

        if ($settings === []) {
            return '';
        }

        return implode('|', [
            (string) ($settings['type']     ?? ''),
            (string) ($settings['hostname'] ?? ''),
            (string) ($settings['port']     ?? ''),
            (string) ($settings['database'] ?? ''),
        ]);
    }

    /**
     * The marker file for a fingerprint, or null when there is nowhere to put one.
     *
     * @param  string $fingerprint
     * @return string|null
     */
    protected function fingerprintCacheFile(string $fingerprint): ?string
    {
        if (!defined('VAR_PATH') && !defined('ROOT')) {
            return null;
        }

        $base = defined('VAR_PATH') ? VAR_PATH : ROOT . DIRECTORY_SEPARATOR . 'var';

        // The connection is in the name for the same reason it is in the APCu key: one
        // checkout now has two databases, and a file named after the migration files
        // alone answers for both. See connectionIdentity().
        return $base . DIRECTORY_SEPARATOR . 'migrations'
            . DIRECTORY_SEPARATOR . md5($fingerprint . '|' . $this->connectionIdentity())
            . '.verified';
    }

    /**
     * Runs pending framework-level migrations with autoExecute=true.
     *
     * Called once per Application instance from exec() (guarded by
     * $autoMigrationsChecked).  Uses a three-phase approach:
     *
     *  Phase 1 — fingerprint check (filesystem + one PK lookup, no PHP loading):
     *    Derives a fingerprint from the migration filenames (count + latest
     *    timestamp).  Looks up this fingerprint in the history table with a
     *    single primary-key SELECT — identical in cost to the old checkversion().
     *    If the fingerprint is found: nothing changed since last check → return.
     *
     *  Phase 2 — pending check (one full-table SELECT, no PHP loading):
     *    Only reached when the fingerprint is absent (new migrations may exist).
     *    Reads all ran slugs from the history table and compares with the file-
     *    derived slug list.  If nothing is actually pending: records the
     *    fingerprint and returns.
     *
     *  Phase 3 — full load + run (only when Phase 2 confirms something pending):
     *    Loads migration PHP files, applies autoExecute and cutoff filters, runs
     *    via MigrationRunner, then records the fingerprint for next time.
     *
     * The fingerprint key format is:
     *   __fw_auto_{count}_{latestTimestamp}[_{cutoff}]
     * It changes only when new migration files are added or the cutoff changes,
     * ensuring a clean re-check without false positives.
     *
     * Protected so test subclasses can override getFrameworkMigrationDirs() or
     * call this method directly to verify the wiring.
     */
    protected function runAutoMigrations(): void
    {
        if ($this->autoMigrationsChecked || $this->database === null) {
            return;
        }
        $this->autoMigrationsChecked = true;

        // Switched off in app.php: this installation applies its migrations by
        // hand. The explicit paths ignore this and still run everything.
        if (!$this->autoMigrationsForced && !$this->autoMigrationsEnabled()) {
            return;
        }

        /*
         * Not while the site is deliberately down.
         *
         * Raising maintenance to run a heavy migration by hand, and having the
         * next request start migrating underneath you, is the opposite of what
         * the flag is for. An explicit `migrate` is unaffected — it goes through
         * MigrationRunner directly, and clears only a flag it raised itself.
         *
         * A flag the runner raised for its own batch is also a reason to stand
         * down: it means another process is mid-migration, which the batch lock
         * would refuse anyway.
         */
        if ($this->isInMaintenance()) {
            return;
        }

        // Framework feature migrations (unless the app opts out) plus any
        // application-declared directories, and the cutoff — resolved by
        // migrationScope(), which is also what the CLI reads, so the two cannot
        // drift apart on which migrations apply here.
        $scope  = $this->migrationScope();
        $dirs   = $scope['dirs'];
        $cutoff = $scope['cutoff'];
        if (empty($dirs)) {
            return;
        }

        // Phase 1: build slug→timestamp map from filenames (no PHP loading).
        $slugTimestamps = \Pramnos\Database\MigrationLoader::slugsFromDirectories($dirs);
        if (empty($slugTimestamps)) {
            return;
        }

        // Excluded slugs leave the map before the fingerprint is taken, so changing the list
        // changes the key and the next request looks again.
        foreach ($scope['exclude'] ?? [] as $slug) {
            unset($slugTimestamps[$slug]);
        }

        // Apply cutoff filter at the filename level so the fingerprint only
        // covers migrations that are actually eligible to run.
        if ($cutoff !== '') {
            $slugTimestamps = array_filter(
                $slugTimestamps,
                static fn(string $ts) => $ts === '' || strcmp($ts, $cutoff) > 0
            );
            if (empty($slugTimestamps)) {
                return; // All migrations are pre-cutoff
            }
        }

        /*
         * Compute the fingerprint: count, latest timestamp, and a digest of the whole map.
         *
         * The count and the timestamp are kept because this string ends up as a row in the
         * ledger and somebody eventually reads it there, but neither is what makes it
         * correct. A count misses a deploy that removes one migration and adds another, and
         * a latest timestamp misses anything added behind it — so the set that ran and the
         * set on disk could differ while the key stayed the same, and the fast path would go
         * on answering "up to date" for ever.
         *
         * The digest covers slug *and* timestamp for every eligible file, so adding,
         * removing or renaming any of them changes the key, and nothing has to be guessed
         * about which changes matter. It still loads no PHP.
         */
        $timestamps  = array_filter(array_values($slugTimestamps)); // drop empty-ts entries
        $latestTs    = !empty($timestamps) ? max($timestamps) : '0';
        $count       = count($slugTimestamps);
        $ordered     = $slugTimestamps;
        ksort($ordered);
        $digest      = substr(sha1(json_encode($ordered) ?: ''), 0, 12);
        $fingerprint = "__fw_auto_{$count}_{$latestTs}_{$digest}"
            . ($cutoff !== '' ? "_{$cutoff}" : '');

        $histTable = $this->getMigrationHistoryTable();
        $quote     = $this->database->type === 'postgresql' ? '"' : '`';

        // Phase 1a: has this exact fingerprint already been verified?
        //
        // The guard above is per Application instance, which means per request —
        // so a page making ten API calls asked the database ten times whether
        // its migrations were up to date, and got the same answer each time.
        //
        // A plain time-based cache would be wrong here: after a deploy that adds
        // a migration, a stale "all applied" would leave the schema behind the
        // code, which is the one failure this check exists to prevent. But the
        // fingerprint already describes the migration files — their count and
        // the latest timestamp — so using it as the *key* makes the cache
        // invalidate itself. A deploy that adds a migration changes the key, and
        // the next request misses and does the real work. No lifetime has to be
        // guessed, and there is no window in which the code is ahead of the
        // schema.
        if ($this->fingerprintAlreadyVerified($fingerprint)) {
            return;
        }

        // Phase 1b: one PK lookup — same pattern as old checkversion().
        try {
            $sql    = $this->database->prepareQuery(
                "SELECT 1 FROM {$quote}{$histTable}{$quote} WHERE {$quote}key{$quote} = %s LIMIT 1",
                $fingerprint
            );
            $result = $this->database->query($sql);
            if ($result && $result->numRows > 0) {
                // Nothing changed since last check. Remembered so that the rest
                // of this request — and the next few minutes of requests — do
                // not ask again.
                $this->rememberVerifiedFingerprint($fingerprint);

                return;
            }
        } catch (\Throwable) {
            // History table does not yet exist — fall through to full run
        }

        // Phase 2: fingerprint absent → check which slugs are genuinely pending.
        $runner = new \Pramnos\Database\MigrationRunner($this->database, $histTable, $this);
        // Let an app migration pull in a framework migration it depends on, even
        // when the framework dirs are not otherwise scanned (loaded lazily, only
        // if a missing dependency is actually hit).
        $runner->setDependencyPool(fn(): array => $this->frameworkMigrationPool());
        if (!$runner->hasPendingFromSlugs($slugTimestamps, $cutoff)) {
            // No pending migrations — record fingerprint for future fast-path.
            $this->insertFingerprintRow($fingerprint, $histTable, $quote);
            $this->rememberVerifiedFingerprint($fingerprint);
            return;
        }

        // Phase 3: load PHP files and run pending autoExecute=true migrations.
        $migrations = \Pramnos\Database\MigrationLoader::loadFromDirectories($dirs, $this);
        $options    = [];
        if ($cutoff !== '') {
            $options['cutoff'] = $cutoff;
        }
        if (!empty($scope['exclude'])) {
            $options[\Pramnos\Database\MigrationRunner::OPTION_EXCLUDE] = $scope['exclude'];
        }

        $result = $runner->run($migrations, $options, static function(string $event, string $slug, string $error, float $ms = 0.0): void {
            \Pramnos\Debug\DebugBar::recordMigration($slug, $ms, $event === 'ran' ? 'ran' : 'failed');
        });

        if (!empty($result['failed'])) {
            $failures = [];
            foreach ($result['failed'] as $slug => $error) {
                $failures[] = $slug . ': ' . strtok(trim((string) $error), "\n");
            }
            $message = count($failures) . ' migration(s) failed, and whatever depends on them did not run — '
                . implode('; ', $failures);

            /*
             * An explicit run (a deploy, the test bootstrap) records no fingerprint and
             * raises, so the next run tries again and the caller sees which one failed. Until
             * this, the fingerprint was recorded either way: a test database built from
             * nothing stopped at the first failure, every later run found it "up to date",
             * and nothing said so.
             */
            if ($this->autoMigrationsForced) {
                throw new \RuntimeException($message);
            }

            // A request logs it and keeps the fingerprint, so a migration that fails is not
            // retried on every request; `migrate` retries it, since only successes count there.
            \Pramnos\Logs\Logger::logError('Automatic migrations: ' . $message);
        }

        // Record fingerprint so the next request uses the fast path.
        $this->insertFingerprintRow($fingerprint, $histTable, $quote);
    }

    /**
     * Inserts the "all-up-to-date" fingerprint row into the history table.
     * Uses INSERT IGNORE (MySQL) / INSERT … ON CONFLICT DO NOTHING (PG) so
     * concurrent requests never cause duplicate-key errors.
     */
    private function insertFingerprintRow(string $fingerprint, string $histTable, string $quote): void
    {
        try {
            if ($this->database->type === 'postgresql') {
                $sql = $this->database->prepareQuery(
                    "INSERT INTO {$quote}{$histTable}{$quote} ({$quote}key{$quote}, {$quote}scope{$quote}, {$quote}result{$quote})
                     VALUES (%s, 'framework', 1)
                     ON CONFLICT ({$quote}key{$quote}) DO NOTHING",
                    $fingerprint
                );
            } else {
                $sql = $this->database->prepareQuery(
                    "INSERT IGNORE INTO {$quote}{$histTable}{$quote} ({$quote}key{$quote}, {$quote}scope{$quote}, {$quote}result{$quote})
                     VALUES (%s, 'framework', 1)",
                    $fingerprint
                );
            }
            $this->database->query($sql);
        } catch (\Throwable) {
            // Non-fatal: the next request will simply redo the check.
        }
    }

    /**
     * Converts a datetime string from app.php format ('YYYY-MM-DD HH:mm:ss')
     * to the YYYY_MM_DD_HHmmss format used by MigrationRunner::filterCutoff().
     * Returns an empty string when the input is empty or unparseable.
     */
    private function normalizeMigrationCutoff(string $raw): string
    {
        if ($raw === '') {
            return '';
        }
        // A migration's own timestamp shape — `2020_01_02_000000`, as the cutoff is written in
        // the docs and the project rules — is already the answer. DateTime does not read it, and
        // an unread cutoff is no cutoff: a legacy installation would replay its baseline.
        if (preg_match('/^\d{4}_\d{2}_\d{2}_\d{6}$/', trim($raw)) === 1) {
            return trim($raw);
        }
        try {
            return (new \DateTime($raw))->format('Y_m_d_His');
        } catch (\Throwable) {
            return '';
        }
    }

    /**
     * The schema version this database is actually on, read from the migration ledger.
     *
     * `applicationInfo['database_version']` is a *declaration*: the version the code expects.
     * This is the *observation*: the highest version among the application migrations the
     * ledger records as having run successfully. The two drift the moment a migration runs
     * without somebody also editing the settings file, which is the normal case — and a
     * footer or an API field printing the declaration then reports a version the database
     * left behind several deploys ago.
     *
     * Returns null when nothing versioned has been applied, which is the honest answer for a
     * fresh install and for an application whose migrations declare no `$version` at all.
     * Callers that need a string should decide their own fallback rather than have one
     * invented here.
     *
     * Deliberately **not** written back into `applicationInfo['database_version']`: that key
     * is the gate {@see checkversion()} opens, and it only opens when the key is set. Filling
     * it from here would switch the legacy `upgrade()` path back on for every installation
     * that had switched it off by leaving the key alone.
     *
     * @param string $scope Migration scope to report on; the application's by default.
     * @return string|null The applied version, or null when the ledger holds none.
     */
    public function databaseVersion(string $scope = 'app'): ?string
    {
        if (!$this->database) {
            return null;
        }

        try {
            $runner = new \Pramnos\Database\MigrationRunner(
                $this->database,
                $this->getMigrationHistoryTable(),
                $this
            );

            return $runner->latestVersion($scope);
        } catch (\Throwable) {
            // No history table yet, or a connection that cannot answer. A version nobody can
            // read is not a reason to fail the request that only wanted to print it.
            return null;
        }
    }

    /**
     * Check if there is a new version of the database available
     * Return true if we are in current version
     * @var string $version Version to check. Leave empty for latest
     */
    public function checkversion($version = null)
    {
        if ($version == null) {
            if (isset($this->applicationInfo['database_version'])) {
                $version = $this->applicationInfo['database_version'];
            }
        }
        if ($version == null) {
            return true;
        }
        if (!$this->database) {
            return true;
        }

        $sql = $this->database->prepareQuery(
            "select * from `#PREFIX#schemaversion` "
            . " where `key` = %s limit 1",
            $version
        );
        $result = $this->database->query($sql);
        if ($result->numRows == 0) {
            return false;
        }
        return true;
    }


    /**
     * Adds an extra path to the application to look for models and views
     * @param string $path
     * @return pramnos_application
     */
    public function addExtraPath($path)
    {
        $this->extraPaths[$path] = $path;
        return $this;
    }

    /**
     * Return the array with all paths
     * @return array
     */
    public function getExtraPaths()
    {
        return $this->extraPaths;
    }


    /**
     * Switch to maintenance mode. Mostly used by the upgrade script
     * @param   string  $reason Reason of maintainance mode
     */
    public function startMaintenance($reason = '', $origin = self::MAINTENANCE_AUTOMATIC)
    {
        if (file_exists($this->maintenanceFlagFile())) {
            return;
        }
        if (!file_exists(ROOT . '/var')) {
            mkdir(ROOT . '/var');
        }
        $file = @fopen($this->maintenanceFlagFile(), "w+");
        if ($file === false) {
            return; // Cannot write maintenance flag (e.g. permission denied) — skip silently
        }
        if ($reason != '') {
            fwrite(
                $file,
                "Maintenance started at: "
                . date('d/m/Y H:i')
                . ". Reason: " . $reason
            );
        } else {
            fwrite($file, "Maintenance started at: " . date('d/m/Y H:i') . ".");
        }
        // Who raised it, on its own line. `maintenanceOrigin()` reads it back and
        // `maintenanceMessage()` keeps it off the page: it is bookkeeping for
        // whoever might take the flag down, not something a visitor needs.
        fwrite($file, "\n" . self::MAINTENANCE_ORIGIN_PREFIX . $origin);
        fclose($file);
    }

    /**
     * Stop the maintenance mode
     */
    public function stopMaintenance()
    {
        if (file_exists($this->maintenanceFlagFile())) {
                unlink($this->maintenanceFlagFile());
        }
        //@codeCoverageIgnoreStart
        if (file_exists($this->maintenanceFlagFile())) {
            sleep(2);
            $this->stopMaintenance();
        }
        //@codeCoverageIgnoreEnd
    }

    /**
     * Registers the framework's built-in health checks with HealthRegistry.
     *
     * Called once during init().  Uses HealthRegistry::register() which is
     * idempotent — re-registering a check with the same name replaces it.
     *
     * Database connectivity check is skipped when the database failed to connect
     * (to avoid a redundant "not connected" error on top of the real error).
     */
    protected function registerBuiltInHealthChecks(): void
    {
        \Pramnos\Health\HealthRegistry::registerBuiltIns(
            $this->database !== null && $this->database->connected ? $this->database : null
        );
    }


}
