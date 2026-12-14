<?php
namespace Pramnos\Console\Commands;

use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Question\Question;
use Symfony\Component\Console\Question\ChoiceQuestion;
use Symfony\Component\Console\Question\ConfirmationQuestion;
use Symfony\Component\Console\Input\InputOption;

/**
 * Initialize a new Pramnos Application project.
 *
 * Steps:
 *  1. Project metadata (name, namespace)
 *  2. Framework features (auth, authserver, queue, messaging, devpanel)
 *  3. UI system (plain-css, bootstrap, tailwind)
 *  4. Extra libraries (local asset download into public/assets/vendor/)
 *  5. Extra resources (favicon set, base CSS reset, print stylesheet)
 *  6. Docker startup → composer install → migrate --scope=framework → summary
 */
class Init extends Command
{
    // The spinner, the slow-step escalation and the dry-run short-circuit, shared with
    // project:setup — which runs the same docker-compose, composer and migrate steps
    // against a checkout instead of a new scaffold.
    use \Pramnos\Console\Commands\Concerns\RunsProcesses;

    /** Application styles offered by --app-style. */
    public const APP_STYLES = ['mvc', 'spa', 'hybrid'];

    /**
     * What turns a list of icons into an installable web app manifest.
     *
     * The favicon generator produces `name` and `icons` and nothing else, so the
     * scaffolded manifest was detected by a browser and then rejected — "'start_url' is
     * not valid", "'display' property must be one of 'standalone', 'fullscreen', or
     * 'minimal-ui'" — and the application was not installable. That mattered the moment
     * the framework also began shipping a service worker: the two together are what an
     * installable application is.
     *
     * `'./'` rather than `'/'` for both URLs. They resolve against the manifest's own
     * location, so an application served from a subdirectory gets its own root instead
     * of the origin's — a literal `/` is correct exactly once and silently wrong
     * everywhere else.
     *
     * A constant because two commands add these: `init` when it generates the file and
     * `project:resync` when it merges them into one that predates them.
     */
    public const MANIFEST_DEFAULTS = [
        'start_url'        => './',
        'scope'            => './',
        'display'          => 'standalone',
        'background_color' => '#ffffff',
        // The same value faviconLinks() emits as <meta name="theme-color">. Two places
        // saying different things about one colour is a bug nobody reports; they are
        // wrong together or right together.
        'theme_color'      => '#ffffff',
    ];

    /** Front-end stacks offered by --spa-stack. */
    public const SPA_STACKS = ['svelte', 'vanilla-vite', 'vanilla'];

    /** Web-root-relative directory a Vite build writes into. */
    private const SPA_BUILD_DIR = 'assets/spa';

    /**
     * The shared front-end files every generated Svelte screen imports.
     *
     * One list, three readers: {@see scaffoldSpaComponents()} writes them at
     * init, {@see \Pramnos\Console\Commands\MakeCommandBase::ensureSpaComponents()}
     * fills them in for a project scaffolded before they existed, and
     * `project:resync --spa-components` takes a newer version deliberately.
     * Three copies of the list would drift the first time one gained a file.
     *
     * @var array<string, string> destination, relative to the SPA source root,
     *                            => stub name
     */
    public const SPA_SHARED_COMPONENTS = [
        'components/DataTable.svelte'     => 'spa-datatable.svelte',
        'components/Pagination.svelte'    => 'spa-pagination.svelte',
        'components/ConfirmDialog.svelte' => 'spa-confirm-dialog.svelte',
        'components/Field.svelte'         => 'spa-field.svelte',
        'components/Omnibox.svelte'       => 'spa-omnibox.svelte',
        'components/HelpPanel.svelte'     => 'spa-help-panel.svelte',
        'components/NotificationBell.svelte' => 'spa-notification-bell.svelte',
        'components/Skeleton.svelte'      => 'spa-skeleton.svelte',
        'components/HistoryPanel.svelte'  => 'spa-history-panel.svelte',
        'lib/i18n.svelte.js'              => 'spa-i18n.js',
        'lib/live.js'                     => 'spa-live.js',
        'lib/section.js'                  => 'spa-section.js',
        'lib/ui.js'                       => 'spa-ui.js',
        'lib/page.js'                     => 'spa-page.js',
    ];

    /**
     * The tests for those components.
     *
     * Separate from the list above because they are written at init and by
     * `project:resync --spa-components`, but **not** by
     * `ensureSpaComponents()`: that runs from `create:crud` in a project that
     * may have no test runner configured at all, and writing a Vitest file into
     * a project without Vitest is a red suite rather than a gift.
     *
     * @var array<string, string>
     */
    public const SPA_SHARED_COMPONENT_TESTS = [
        '__tests__/DataTable.test.js'     => 'spa-datatable.test.js',
        '__tests__/Pagination.test.js'    => 'spa-pagination.test.js',
        '__tests__/ConfirmDialog.test.js' => 'spa-confirm-dialog.test.js',
        '__tests__/Field.test.js'         => 'spa-field.test.js',
        '__tests__/Omnibox.test.js'       => 'spa-omnibox.test.js',
        '__tests__/HelpPanel.test.js'     => 'spa-help-panel.test.js',
        '__tests__/NotificationBell.test.js' => 'spa-notification-bell.test.js',
        '__tests__/Skeleton.test.js'      => 'spa-skeleton.test.js',
        '__tests__/HistoryPanel.test.js'  => 'spa-history-panel.test.js',
        '__tests__/ui.test.js'            => 'spa-ui.test.js',
        '__tests__/i18n.test.js'          => 'spa-i18n.test.js',
        '__tests__/router.test.js'        => 'spa-router.test.js',
    ];

    /**
     * The conversation screens over `Pramnos\Llm\Chat\Api` — Chat, Scheduled and the
     * agreement — with what they share and their tests.
     *
     * Only for a Svelte SPA with the `llm` feature: at init, and by
     * `project:resync --spa-components`. Never by `create:crud`, which has nothing to do with
     * them. They draw an answer with {@see self::SPA_CHAT_PACKAGES}. Under `llm/`, so they
     * cannot land on an application's own Chat screen, its tests or its markdown helper.
     *
     * @var array<string, string>
     */
    public const SPA_CHAT_COMPONENTS = [
        'components/llm/Chat.svelte'      => 'spa-chat.svelte',
        'components/llm/Scheduled.svelte' => 'spa-scheduled.svelte',
        'components/llm/AiConsent.svelte' => 'spa-ai-consent.svelte',
        'lib/llm/chat.js'                 => 'spa-chat.js',
        'lib/llm/markdown.js'             => 'spa-markdown.js',
        '__tests__/llm/Chat.test.js'      => 'spa-chat.test.js',
        '__tests__/llm/Scheduled.test.js' => 'spa-scheduled.test.js',
        '__tests__/llm/AiConsent.test.js' => 'spa-ai-consent.test.js',
    ];

    /**
     * Markdown to HTML, and the sanitiser that makes a model's HTML safe to draw.
     *
     * @var array<string, string>
     */
    public const SPA_CHAT_PACKAGES = [
        'dompurify' => '^3.4.0',
        'marked'    => '^18.0.0',
    ];

    /**
     * What the rich text editor runs on in a SPA — the TipTap the framework's own bundle is built
     * from (`npm run build:editor`), added by `project:resync --rich-editor`.
     *
     * @var array<string, string>
     */
    public const SPA_RICH_EDITOR_PACKAGES = [
        '@tiptap/core'           => '^3.32.0',
        '@tiptap/extension-list' => '^3.32.0',
        '@tiptap/pm'             => '^3.32.0',
        '@tiptap/starter-kit'    => '^3.32.0',
    ];

    /** Target directory for scaffolding. */
    public string $targetBaseDir = '';

    /** When true, docker-compose up is skipped (test mode). */
    public bool $skipDockerRun = false;


    /** Path to the scaffolding/ directory inside the framework package. */
    public string $scaffoldingDir = '';

    /**
     * Path to the brand/ directory inside the framework package (logos + favicon
     * set). Defaults to the sibling of scaffoldingDir; overridable for testing.
     */
    public string $brandDir = '';

    /** Web-root-relative directory for the sized favicon/app-icon files. */
    private string $faviconSubdir = 'assets/favicons';

    /** True once `npm run build` produced the SPA bundle during init. */
    private bool    $spaBuilt          = false;
    /** True when the SPA's status service/controller were scaffolded. */
    private bool    $spaStatusEndpoint = false;

    /**
     * Whether the SPA translation endpoint was scaffolded, so `scaffoldRestApi()`
     * registers a route for it in `src/Api/routes.php`.
     *
     * The same mechanism `$spaStatusEndpoint` uses, and it exists because the language
     * endpoint did not: it declared its own `#[Route('/api/1.0/language')]` attribute
     * while every other endpoint was registered in `routes.php` under the `/1.0` group.
     * The web server strips `/api` before the API application sees the request, so that
     * path could never match and the endpoint answered nothing from the day it was
     * written — in every environment, invisibly, because the SPA's i18n client treats a
     * non-ok answer as "no translation available" and falls back to English.
     *
     * **The endpoint that was not declared where the others are is the one that did not
     * work**, which is the argument for declaring it there.
     */
    private bool    $spaLanguageEndpoint = false;
    private bool    $dockerSuccess     = false;
    private bool    $autoloadSuccess   = true;
    private bool    $migrationsSuccess = false;
    /** @var array{username: string, email: string, password: string}|null */
    private ?array  $adminCredentials  = null;

    protected function configure(): void
    {
        $this->setName('init');
        $this->setDescription('Initialize a new Pramnos project structure');
        $this->addOption('app-name',      null, InputOption::VALUE_OPTIONAL, 'Application name');
        $this->addOption('namespace',     null, InputOption::VALUE_OPTIONAL, 'PHP namespace');
        $this->addOption('features',      null, InputOption::VALUE_OPTIONAL, 'Comma-separated feature list (auth,authserver,queue,messaging,devpanel,usergroups,licensing,help)');
        $this->addOption('ui-system',     null, InputOption::VALUE_OPTIONAL, 'UI system (plain-css, bootstrap, tailwind)');
        $this->addOption('docker',        null, InputOption::VALUE_OPTIONAL, 'Setup Docker environment (y/n)');
        $this->addOption('docker-port',   null, InputOption::VALUE_OPTIONAL, 'Local port for Docker mapping');
        $this->addOption('cache-system',  null, InputOption::VALUE_OPTIONAL, 'Cache system (none, redis, memcached)');
        $this->addOption('db-type',       null, InputOption::VALUE_OPTIONAL, 'Database type (mysql, postgresql, timescaledb)');
        $this->addOption('db-host',       null, InputOption::VALUE_OPTIONAL, 'Database host');
        $this->addOption('db-name',       null, InputOption::VALUE_OPTIONAL, 'Database name');
        $this->addOption('db-user',       null, InputOption::VALUE_OPTIONAL, 'Database user');
        $this->addOption('db-pass',       null, InputOption::VALUE_OPTIONAL, 'Database password');
        $this->addOption('db-prefix',     null, InputOption::VALUE_OPTIONAL, 'Database table prefix');
        $this->addOption('libraries',     null, InputOption::VALUE_OPTIONAL, 'Comma-separated extra library list');
        $this->addOption('no-download',   null, InputOption::VALUE_NONE,     'Skip asset download (record in assets.json only)');
        $this->addOption('no-migrations', null, InputOption::VALUE_NONE,     'Skip migrate --scope=framework after Docker startup');
        $this->addOption('no-install',    null, InputOption::VALUE_NONE,     'Skip composer update / dump-autoload (scaffold files only)');
        $this->addOption('web-root',      null, InputOption::VALUE_OPTIONAL, 'Directory served as the document root (default: www)');
        $this->addOption('rest-api',      null, InputOption::VALUE_OPTIONAL, 'Scaffold REST API layer (y/n)');
        $this->addOption('api-docs',      null, InputOption::VALUE_OPTIONAL, 'Generate API documentation tooling (OpenAPI + RapiDoc) (y/n)');
        $this->addOption('service-worker', null, InputOption::VALUE_OPTIONAL, 'Cache static assets in the browser with a service worker (y/n)');
        $this->addOption('cookie-consent', null, InputOption::VALUE_OPTIONAL, 'Show the EU cookie consent banner (y/n, default y)');
        $this->addOption('push', null, InputOption::VALUE_OPTIONAL, 'Web push notifications (y/n) — implies the service worker');
        $this->addOption('api-url',       null, InputOption::VALUE_OPTIONAL, 'Production API base URL for documentation');
        $this->addOption('api-color',     null, InputOption::VALUE_OPTIONAL, 'Primary color for API docs UI (hex, e.g. #4CAF50)');
        $this->addOption('webhook',       null, InputOption::VALUE_OPTIONAL, 'Generate <web-root>/webhook.php git webhook receiver (y/n)');
        $this->addOption('app-style',     null, InputOption::VALUE_OPTIONAL, 'Application style (mvc, spa, hybrid)');
        $this->addOption('spa-stack',     null, InputOption::VALUE_OPTIONAL, 'SPA front-end stack (svelte, vanilla-vite, vanilla)');
        $this->addOption('spa-dev-port',  null, InputOption::VALUE_OPTIONAL, 'Port for the Vite dev server');
        $this->addOption('force',         null, InputOption::VALUE_NONE,     'Initialise even though this directory already holds an application');
        $this->addOption('dry-run',       null, InputOption::VALUE_NONE,     'Report every file that would be written, and write none of them');
    }

    /**
     * Files an init writes unconditionally, which an existing project cannot lose.
     *
     * Not the full list — that runs to hundreds — but the ones whose loss is
     * unrecoverable without version control, and enough to make the refusal
     * concrete. `app/app.php` is the marker itself: a directory that has one has
     * been initialised.
     *
     * @var list<string>
     */
    private const OVERWRITES = [
        'app/app.php',
        'composer.json',
        'CLAUDE.md',
        'README.md',
        'Dockerfile',
        'docker-compose.yml',
        'phpunit.xml',
    ];

    /**
     * Whether this run may write anything at all.
     *
     * @var bool
     */

    /**
     * Whether to skip installing dependencies (`--no-install`).
     *
     * Scaffolding files and installing dependencies are separate jobs, and there are
     * several reasons to want only the first: a CI job that scaffolds a project and
     * installs from a lockfile of its own, a machine with no network, a project whose
     * `vendor/` is committed, and this framework's own test suite — which scaffolded
     * 61 projects per run and therefore ran `composer update` 61 times, for **85% of
     * that suite's runtime** and a dependency on the network inside a unit test.
     *
     * The skip is reported rather than silent, for the same reason `--dry-run` reports
     * what it would have done: "no autoloader was generated" is something the reader
     * needs to know before wondering why the app does not boot.
     *
     * @var bool
     */
    private bool $skipInstall = false;

    /**
     * The directory served as the document root, without a trailing slash.
     *
     * `www` by convention, and hardcoded in 38 places until 2026-08-14. A consumer reported it
     * through the one that hurt: the SPA build wrote to `www/assets/spa` whatever the project's
     * real document root was, so a project served from anywhere else built its front end into a
     * directory nothing serves — and the failure is a blank page rather than an error, because
     * the manifest is simply not where the shell looks for it.
     *
     * Everything the scaffold writes under the document root goes through this: the directory
     * itself, the front controller, `.htaccess`, assets, favicons, the API entry point, the SPA
     * shell and build output, the `.gitignore` lines, and the Docker `DocumentRoot`. Setting it
     * and having one of those still say `www` would be worse than not having it at all.
     *
     * @var string
     */
    private string $webRoot = 'www';

    /**
     * Whether this project caches its static assets in the browser.
     *
     * A property rather than a parameter threaded through six methods: the theme's
     * foot assets need to know, and {@see themeFootAssets()} is reached from three
     * places that have no business carrying the flag.
     *
     * @var bool
     */
    private bool $withServiceWorker = false;

    /** Whether the EU cookie banner is wired in; "no" writes `'cookie_consent' => false`. */
    private bool $withCookieConsent = true;

    /**
     * Web push, which is a superset of the service worker rather than a neighbour of it.
     *
     * Saying yes here says yes to the worker too: push is *delivered to* one, and offering the
     * two as independent choices offers a combination — push without a worker — that cannot
     * work and would be discovered as silence.
     */
    private bool $withPush = false;

    /**
     * Leave a file alone when the project already has one.
     *
     * Set by `scaffold:spa`, which adds a front end to an application that exists.
     * `init` never sets it: a fresh scaffold writes everything.
     *
     * @var bool
     */
    public bool $skipExisting = false;

    /**
     * Paths left alone because the project already had them.
     *
     * @var array<string, true>
     */
    private array $keptFiles = [];

    /**
     * Paths actually written.
     *
     * @var array<string, true>
     */
    private array $writtenFiles = [];

    /**
     * What the last run wrote and what it left alone.
     *
     * @return array{written: list<string>, kept: list<string>}
     */
    public function report(): array
    {
        $written = array_keys($this->writtenFiles);
        $kept    = array_keys($this->keptFiles);
        sort($written);
        sort($kept);

        return ['written' => $written, 'kept' => $kept];
    }

    /**
     * Paths a dry run would have written, and whether each already exists.
     *
     * @var array<string, bool> Relative path => it exists today
     */
    private array $plannedWrites = [];

    /**
     * Refuse to scaffold over an application that is already here.
     *
     * `init` writes `app/app.php`, `composer.json`, `CLAUDE.md`, `README.md`, the
     * Docker files, `phpunit.xml` and `src/Console.php` unconditionally, and drops
     * ~18 stock MVC controllers into `src/Controllers/` — which in an
     * attribute-routed application become **live routes**, because the loader
     * takes whatever is in that directory. None of it is recoverable without git,
     * and a scaffolding tool is exactly what somebody runs optimistically in the
     * wrong directory.
     *
     * Three things here were already non-destructive by design — the `.gitignore`
     * append, the `package.json` merge, the screens-registry edit — so the intent
     * existed; it was simply not applied to the rest.
     *
     * @param  OutputInterface $output
     * @param  bool            $force Proceed anyway (`--force`)
     * @return bool True when it is safe to continue.
     */
    private function refuseToOverwriteExistingProject(OutputInterface $output, bool $force): bool
    {
        $marker = $this->targetBaseDir . '/app/app.php';
        if (!is_file($marker)) {
            return true;
        }

        if ($force) {
            $output->writeln('<comment>This directory already holds an application; --force was given, '
                . 'so it will be overwritten.</comment>');
            $output->writeln('');
            return true;
        }

        $output->writeln('');
        $output->writeln('<error>This directory already holds an application.</error>');
        $output->writeln('  Found: <comment>app/app.php</comment>');
        $output->writeln('');
        $output->writeln('  Running init here would overwrite files including:');
        foreach (self::OVERWRITES as $path) {
            $exists = is_file($this->targetBaseDir . '/' . $path);
            $output->writeln('    ' . ($exists ? '<comment>' . $path . '</comment>' : $path));
        }
        $output->writeln('  …and add stock controllers to <comment>src/Controllers/</comment>, which in an');
        $output->writeln('  attribute-routed application become live routes.');
        $output->writeln('');
        $output->writeln('  <info>--dry-run</info> lists everything that would be written, and writes nothing.');
        $output->writeln('  <info>--force</info>   proceeds anyway.');
        $output->writeln('');

        return false;
    }

    /**
     * Print what a dry run would have done.
     *
     * @param  OutputInterface $output
     * @return void
     */
    private function reportDryRun(OutputInterface $output): void
    {
        $created   = array_keys(array_filter($this->plannedWrites, fn($exists) => !$exists));
        $overwrite = array_keys(array_filter($this->plannedWrites, fn($exists) => $exists));
        sort($created);
        sort($overwrite);

        $output->writeln('');
        $output->writeln('<info>Dry run — nothing was written.</info>');
        $output->writeln('');

        if ($overwrite !== []) {
            $output->writeln('<comment>Would overwrite ' . count($overwrite) . ' existing file(s):</comment>');
            foreach ($overwrite as $path) {
                $output->writeln('  <comment>' . $path . '</comment>');
            }
            $output->writeln('');
        }

        $output->writeln('Would create ' . count($created) . ' file(s):');
        foreach ($created as $path) {
            $output->writeln('  ' . $path);
        }
        $output->writeln('');
        $output->writeln('External steps (composer, Docker, migrations, asset downloads) were skipped.');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        if ($this->targetBaseDir === '') {
            // tests always pre-set targetBaseDir
            $this->targetBaseDir = defined('ROOT') ? ROOT : getcwd(); // @codeCoverageIgnore
        }

        if ($this->scaffoldingDir === '') {
            $this->scaffoldingDir = $this->resolveScaffoldingDir();
        }

        if ($this->brandDir === '') {
            // brand/ is a sibling of scaffolding/ inside the framework package.
            $this->brandDir = dirname($this->scaffoldingDir) . '/brand';
        }

        $this->dryRun        = (bool) $input->getOption('dry-run');
        $this->skipInstall   = (bool) $input->getOption('no-install');

        $webRoot = trim((string) ($input->getOption('web-root') ?? ''), " \t\n\r/");
        if ($webRoot !== '') {
            $this->webRoot = $webRoot;
        }
        $this->plannedWrites = [];

        // Before anything is written, and before any question is asked: the one
        // failure this command can cause that a person cannot undo.
        if (!$this->dryRun
            && !$this->refuseToOverwriteExistingProject($output, (bool) $input->getOption('force'))
        ) {
            return Command::FAILURE;
        }

        if ($this->dryRun) {
            $output->writeln('<comment>Dry run — no file will be written and no external command will run.</comment>');
        }

        $helper = $this->getHelper('question');

        // Put the terminal's line discipline into UTF-8 mode so backspace at an
        // interactive prompt erases a whole multibyte character instead of a
        // single byte (the latter — the default on e.g. WSL — leaves broken
        // sequences/leftover bytes in answers like passwords).
        $this->enableUtf8TerminalInput();

        $output->writeln([
            '',
            ' <info>╔══════════════════════════════════════════════╗</info>',
            ' <info>║       Pramnos Framework Initialization       ║</info>',
            ' <info>╚══════════════════════════════════════════════╝</info>',
            '',
        ]);

        // ── Step 1: Project metadata ──────────────────────────────────────────
        $defaultAppName = basename($this->targetBaseDir);
        $appName = $input->getOption('app-name')
            ?: $helper->ask($input, $output, new Question("Application Name [$defaultAppName]: ", $defaultAppName));

        $defaultNamespace = str_replace(' ', '', ucwords(str_replace(['-', '_'], ' ', $appName)));
        $namespace = $input->getOption('namespace')
            ?: $helper->ask($input, $output, new Question("Namespace [$defaultNamespace]: ", $defaultNamespace));

        // ── Step 1b: Application style ────────────────────────────────────────
        // Asked before everything else it influences: an SPA needs the JSON API,
        // and (unless the app also keeps server-rendered pages) it needs no theme
        // or MVC views at all.
        $appStyle = $this->askAppStyle($input, $output, $helper);
        $spaStack = $appStyle === 'mvc'
            ? ''
            : $this->askSpaStack($input, $output, $helper);

        // ── Step 2: Framework features ────────────────────────────────────────
        $enabledFeatures = $this->askFeatures($input, $output, $helper);
        // A SPA talks to the JSON API and nothing else, so the API layer is not
        // optional there — asking would only offer a broken combination.
        $withRestApi     = $appStyle === 'mvc'
            ? $this->askRestApi($input, $output, $helper)
            : true;
        $withWebhook     = $this->askWebhook($input, $output, $helper);
        $withApiDocs     = false;
        $apiUrl          = 'https://api.example.com';
        $apiColor        = '#4CAF50';
        if ($withRestApi) {
            [$withApiDocs, $apiUrl, $apiColor] = $this->askApiDocs($input, $output, $helper, $appName);
        }
        // Asked before the theme is written: themeFootAssets() emits the registration.
        $this->withServiceWorker = $this->askServiceWorker($input, $output, $helper);

        /*
         * And push, which turns the worker on whether it was asked for or not.
         *
         * A notification is delivered *to* a service worker. Letting somebody answer yes to
         * push and no to the worker would produce a project with keys, a table, endpoints and
         * nothing that can receive — which is exactly the state this question exists to prevent.
         */
        $this->withPush = $this->askPush($input, $output, $helper);

        if ($this->withPush) {
            $this->withServiceWorker = true;
        }

        // Asked before app.php and the SPA shell are written: both depend on it.
        $this->withCookieConsent = $this->askCookieConsent($input, $output, $helper);

        // A ready-to-use, stable API key for the seed "Development" application,
        // created after migrations. Fixed value (not random) so it is predictable
        // for local testing: pre-filled into the API docs (RapiDoc "Authorize")
        // and reported in the final summary. Only with the OAuth server, whose
        // migrations create the `applications` table.
        $apiKey = in_array('authserver', $enabledFeatures, true) ? 'localtestkey' : '';

        // ── Step 3: UI system ─────────────────────────────────────────────────
        $uiSystem = $this->askUiSystem($input, $output, $helper);

        // ── Step 4: Extra libraries ───────────────────────────────────────────
        $selectedLibraries = $this->askLibraries($input, $output, $helper, $uiSystem);
        // The scaffolded DataTables CRUD views load the Pramnos REST adapter
        // (pramnos-datatable.js, shipped in the bundled `pramnos-adapters`
        // library). Pull it in automatically whenever DataTables is selected so
        // generated controllers always have the script handle they enqueue —
        // otherwise the page fatals with "Cannot find script: pramnos-adapters".
        if (in_array('datatables', $selectedLibraries, true)
            && !in_array('pramnos-adapters', $selectedLibraries, true)) {
            $selectedLibraries[] = 'pramnos-adapters';
        }

        // ── Docker setup ──────────────────────────────────────────────────────
        $dockerOption = $input->getOption('docker');
        if ($dockerOption !== null) {
            $useDocker = in_array(strtolower($dockerOption), ['y', 'yes', '1', 'true']);
        } else {
            $useDocker = $helper->ask($input, $output, new ConfirmationQuestion('Setup Docker environment? [Y/n] ', true));
        }

        $dockerPort  = 8080;
        // An explicit --cache-system always wins. Otherwise default to redis
        // with Docker (a cache container is provisioned) and none without it
        // (no backend to connect to).
        $cacheSystemOption = $input->getOption('cache-system');
        $cacheSystem = $cacheSystemOption !== null
            ? $cacheSystemOption
            : ($useDocker ? 'redis' : 'none');

        if ($useDocker) {
            $dockerPort = $this->resolveDockerPort($input, $output, $helper);

            if ($cacheSystemOption === null) {
                $cacheSystem = $helper->ask($input, $output, new ChoiceQuestion('Cache System [redis]: ', ['redis', 'none', 'memcached'], 0));
            }
        }

        // When a cache backend is selected, enable the 'cache' feature too, so the
        // CacheServiceProvider boots and feature-aware tooling (DevPanel, health)
        // recognises caching as on — not just the settings.php connection config.
        if ($cacheSystem !== 'none' && !in_array('cache', $enabledFeatures, true)) {
            $enabledFeatures[] = 'cache';
        }

        // ── Database config ───────────────────────────────────────────────────
        $randomPass  = bin2hex(random_bytes(10));
        $dbRootPass  = bin2hex(random_bytes(10));
        $dbTypeChoices = ['mysql', 'postgresql', 'timescaledb'];

        $dbTypeOption = $input->getOption('db-type');
        $dbType = $dbTypeOption !== null
            ? $dbTypeOption
            : $helper->ask($input, $output, new ChoiceQuestion('Database Type [timescaledb]: ', $dbTypeChoices, 2));

        $defaultDbHost = $useDocker ? 'db' : 'localhost';
        $dbHost = $input->getOption('db-host')
            ?: $helper->ask($input, $output, new Question("Database Host [$defaultDbHost]: ", $defaultDbHost));

        $dbSuffix      = strtolower(str_replace(['-', ' '], '_', $appName));
        $dbNameDefault = $dbSuffix . '_db';
        $dbUserDefault = $dbSuffix . '_user';

        $dbName   = $input->getOption('db-name')   ?: $helper->ask($input, $output, new Question("Database Name [$dbNameDefault]: ", $dbNameDefault));
        $dbUser   = $input->getOption('db-user')   ?: $helper->ask($input, $output, new Question("Database User [$dbUserDefault]: ", $dbUserDefault));
        $dbPass   = $input->getOption('db-pass')   ?: $helper->ask($input, $output, new Question("Database Password [$randomPass]: ", $randomPass));
        $dbPrefix = $input->getOption('db-prefix') !== null
            ? $input->getOption('db-prefix')
            : $helper->ask($input, $output, new Question('Database Table Prefix [optional]: ', ''));

        // ── Step 5: Author info ───────────────────────────────────────────────
        $userName  = $helper->ask($input, $output, new Question('Author Name [Pramnos Developer]: ', 'Pramnos Developer'));
        $userEmail = '';
        while (true) {
            $userEmail = $helper->ask($input, $output, new Question('Author Email [developer@pramnos.net]: ', 'developer@pramnos.net'));
            if (\Pramnos\Validation\Validator::checkEmail($userEmail)) {
                break;
            }
            // tests always provide valid email addresses
            $output->writeln('<error>Invalid email address. Please try again.</error>'); // @codeCoverageIgnore
        }

        // API base path — the one place it is decided, so app.php, the routes
        // group prefix and the SPA client all agree.
        $apiPrefix = '/api/1.0';

        // Vite's dev server needs its own host port. Default to two above the
        // application (the port right above it belongs to the database tool),
        // and step over anything already taken.
        $spaDevPort = 0;
        if ($appStyle !== 'mvc' && self::spaNeedsNode($spaStack)) {
            $spaDevPort = (int) ($input->getOption('spa-dev-port')
                ?: $this->findAvailablePortPair($dockerPort + 2));
        }

        // ── Scaffold ──────────────────────────────────────────────────────────
        $output->writeln("\n<info>Scaffolding project structure...</info>");

        $this->mkdir($this->webRoot);
        $this->mkdir($this->webRoot . '/assets');
        $this->mkdir($this->webRoot . '/assets/css');
        $this->mkdir($this->webRoot . '/assets/js');
        $this->mkdir($this->webRoot . '/assets/img');
        $this->mkdir($this->webRoot . '/assets/vendor');
        $this->mkdir('src/Controllers');
        $this->mkdir('src/Models');
        $this->mkdir('src/Views/home');
        $this->mkdir('app/config');
        $this->mkdir('app/Migrations');
        $this->mkdir('app/themes/default');
        $this->mkdir('app/language');
        $this->mkdir('var/cache');
        $this->mkdir('var/logs');

        // CLI entry-point name: lowercase alphanumeric, e.g. "myapp" → myapp.php / ./myapp
        $cliName = strtolower(preg_replace('/[^a-zA-Z0-9]/', '', $namespace));

        // Before the settings file, because that file is now only a reader of these.
        $this->scaffoldEnvFiles(
            $dbType, $dbHost, $dbName, $dbUser, $dbPass, $dbPrefix,
            // MySQL's image needs a root password of its own, and it was being written
            // straight into the committed docker-compose.yml.
            //
            // The cache host joins it for the reason `.env.example` exists: it is the
            // answer to "I have just cloned this, what do I need?", and until now the
            // cache was not in the answer — it was the Compose service name, written
            // literally into settings.php, failing on every host that is not that
            // Compose file and falling back to the file driver in silence.
            array_merge(
                $dbType === 'mysql' ? ['APP_DB_ROOT_PASSWORD' => [$dbRootPass, '']] : [],
                self::cacheEnvKeys($cacheSystem)
            ),
            $useDocker
        );
        $this->scaffoldSettings('app/config/settings.php', $dbType, $dbHost, $dbName, $dbUser, $dbPass, $dbPrefix, true, $cacheSystem);
        $this->scaffoldAppConfig(
            'app/app.php', $appName, $namespace, $enabledFeatures, $uiSystem, $withRestApi,
            $apiPrefix, $appStyle, $spaStack
        );
        $this->writeFile('app/language/en.php', "<?php\n\$lang = [\n    'CHARSET' => 'UTF-8',\n    'LangShort' => 'en'\n];\nreturn \$lang;\n");
        $this->writeFile('app/schedule.php', $this->getScheduleTemplate());
        $this->writeFile('app/search.php', $this->getSearchTemplate($enabledFeatures));
        $this->writeFile($this->webRoot . '/index.php', $this->getIndexTemplate($namespace));
        $this->writeFile(
            $this->webRoot . '/.htaccess',
            "RewriteEngine On\n"
            . self::commonRewriteRules($enabledFeatures)
            . "\nRewriteRule ^$ index.php [L]\n"
            . "RewriteCond %{REQUEST_FILENAME} !-f\n"
            . "RewriteCond %{REQUEST_FILENAME} !-d\n"
            . "RewriteRule ^(.*)$ index.php?r=\$1 [QSA,L]\n"
        );
        $catalog = $this->loadAssetCatalog();
        $this->writeFile('src/Application.php', $this->getApplicationTemplate($namespace, $selectedLibraries, $catalog));
        $withDaemons = self::needsDaemonSupervisor($enabledFeatures);

        if ($withDaemons) {
            $this->writeFile('src/ConsoleCommands/Daemons.php', $this->renderStub('daemons', [
                'namespace' => $namespace,
                'appName'   => strtoupper($appName),
                'cliName'   => $cliName,
                'workers'   => self::daemonWorkerLines($enabledFeatures),
            ]));
        }

        $this->writeFile('src/Console.php', $this->getConsoleTemplate($namespace, $appName, $withDaemons));
        $this->writeFile("$cliName.php", $this->getCliEntryPointTemplate($namespace, $appName));
        $this->writeFile(
            'src/Controllers/Home.php',
            $this->getHomeControllerTemplate($namespace)
        );
        $this->writeFile('src/Views/home/home.tpl.php', $this->getHomepageView(
            $appName, $namespace, $enabledFeatures, $selectedLibraries, $useDocker, $dockerPort, $dbType, $cliName,
            $withRestApi, $apiPrefix, $appStyle
        ));

        $this->scaffoldTheme($uiSystem, $appName, $catalog, $enabledFeatures);
        $this->scaffoldAdminTheme($uiSystem);
        $this->scaffoldFavicons($appName);
        $this->scaffoldLogo();

        if (in_array('auth', $enabledFeatures, true)) {
            $this->scaffoldAuthWiring($namespace, $uiSystem);
        }

        if (in_array('authserver', $enabledFeatures, true)) {
            $this->scaffoldAuthServerWiring($namespace);
        }

        $this->scaffoldLogsWiring($namespace);
        $this->scaffoldHealthWiring($namespace);
        $this->scaffoldMachineReadableWiring($namespace);
        $this->scaffoldUsersWiring($namespace);
        $this->scaffoldSettingsWiring($namespace);
        $this->scaffoldDashboardWiring($namespace);
        if (in_array('help', $enabledFeatures, true)) {
            $this->scaffoldHelpWiring($namespace);
        }
        $this->scaffoldServicesWiring($namespace);
        $this->scaffoldOrganizationsWiring($namespace);
        $this->scaffoldEmailsWiring($namespace);
        // Every theme's head names /ClientErrors, so the address exists whatever the features.
        $this->scaffoldClientErrorsWiring($namespace);

        if ($withWebhook) {
            $this->scaffoldWebhookWiring($cliName);
        }

        if (in_array('auth', $enabledFeatures, true)) {
            $this->scaffoldNotificationsWiring($namespace);
            $this->scaffoldTokenActionsWiring($namespace);
        }

        // The page's realtime channels are signed at /broadcasting/auth: Document's tag names it.
        if (in_array('broadcasting', $enabledFeatures, true)) {
            $this->scaffoldBroadcastingWiring($namespace);
        }

        if (in_array('authserver', $enabledFeatures, true)) {
            $this->scaffoldPermissionsWiring($namespace);
        }

        if (in_array('queue', $enabledFeatures, true)) {
            $this->scaffoldQueueWiring($namespace);
        }

        if (in_array('messaging', $enabledFeatures, true)) {
            $this->scaffoldMailTemplatesWiring($namespace);
            $this->scaffoldMassMessagesWiring($namespace);
        }

        if (in_array('llm', $enabledFeatures, true)) {
            $this->scaffoldLlmWiring($namespace);
        }

        if (!empty($selectedLibraries)) {
            $skipDownload = (bool) $input->getOption('no-download');
            $this->scaffoldLibraries($selectedLibraries, $uiSystem, $skipDownload, $output);
        }

        // ── SPA front end ─────────────────────────────────────────────────────
        // Written after the MVC scaffold so its .htaccess and shell win: a pure
        // SPA replaces the front-controller catch-all, a hybrid app keeps it and
        // mounts the SPA under /app.
        if ($appStyle !== 'mvc') {
            $this->scaffoldSpa(
                $appName, $spaStack, $appStyle, $apiPrefix, $cliName, $spaDevPort, $dockerPort,
                $enabledFeatures, $namespace, $uiSystem
            );
        }

        if ($useDocker) {
            // Node/npm goes into the app image when anything needs it: the
            // OpenAPI/RapiDoc generator, or a SPA stack with a Vite build.
            $needsNode = $withApiDocs || ($appStyle !== 'mvc' && self::spaNeedsNode($spaStack));
            $this->scaffoldDocker(
                $namespace, $dockerPort, $dbType, $dbName, $dbUser, $dbPass, $cacheSystem,
                $dbRootPass, $cliName, $needsNode,
                $appStyle !== 'mvc' && self::spaNeedsNode($spaStack) ? $spaDevPort : 0,
                $enabledFeatures
            );
        }

        $this->scaffoldTests($namespace, $dbType, $dbHost, $dbName, $dbUser, $dbPass, $dbPrefix, $useDocker, $enabledFeatures);
        $this->scaffoldGitignore($enabledFeatures);

        if ($this->withServiceWorker) {
            $this->scaffoldServiceWorker($appName);
        }

        if ($this->withPush) {
            $this->scaffoldPush($appName);
        }

        if ($withRestApi) {
            $this->scaffoldRestApi($namespace, $enabledFeatures);
            if ($withApiDocs) {
                // The generated OpenAPI is enriched (via openapi-overrides.json)
                // with the endpoints of the feature-scaffolded API controllers —
                // whose actions are inherited from framework controllers and so are
                // invisible to apidoc — plus the OAuth2 security scheme when the
                // server is enabled.
                $this->scaffoldApiDocs(
                    $appName, $namespace, $apiUrl, $apiColor, $enabledFeatures,
                    $useDocker ? "http://localhost:{$dockerPort}/api" : '',
                    $apiKey, $userEmail
                );
            }
        }

        $this->scaffoldAiGuidelines(
            $appName, $namespace, $dbType, $dbName, $dbUser, $dbPass, $dockerPort, $cliName,
            $enabledFeatures, $appStyle, $spaStack, $apiPrefix, $useDocker
        );
        $this->scaffoldReadme(
            $appName, $namespace, $cliName, $dbType, $enabledFeatures, $useDocker, $dockerPort,
            $appStyle, $spaStack, $apiPrefix, $withRestApi
        );

        if (in_array('authserver', $enabledFeatures, true)) {
            $this->generateOAuth2KeyPair($output);
        }

        $this->updateComposerJson($appName, $namespace, $userName, $userEmail, $output);

        $output->writeln("\n<info>Project initialized successfully!</info>");

        // ── Step 6: Docker startup + migrations ───────────────────────────────
        if ($useDocker && !$this->skipDockerRun) {
            // @codeCoverageIgnoreStart
            // All tests set skipDockerRun = true; the Docker compose lifecycle (up --build,
            // waitForDatabase, container composer sync, migrate, createAdminUser) is never
            // exercised in the unit test suite.
            // Pull the image-only services (db, cache) as an explicit,
            // retryable step *before* building/starting. Large images (e.g.
            // TimescaleDB ~1.4GB) can fail or time out on the first fetch; folding
            // the pull into "up --build" turns such a failure into a confusing
            // "No such image" at container-create time (the pull is skipped and the
            // create then finds nothing locally). A dedicated pull surfaces progress
            // (stderr is intentionally kept so the spinner's slow-step escalation can
            // show it) and retries transient network/registry hiccups. The "app"
            // build service has no image and is simply skipped by "pull".
            $pullOk = false;
            for ($attempt = 1; $attempt <= 3; $attempt++) {
                $label = $attempt === 1
                    ? 'Pulling Docker images'
                    : "Pulling Docker images (retry $attempt/3)";
                if ($this->runProcessWithSpinner('docker-compose pull', $label, $output) === 0) {
                    $pullOk = true;
                    break;
                }
                $output->writeln('  <comment>Image pull failed — retrying...</comment>');
            }
            if (!$pullOk) {
                $output->writeln('  <comment>Warning: could not pre-pull all Docker images; "up" will attempt the pull again.</comment>');
            }

            $this->dockerSuccess = ($this->runProcessWithSpinner(
                'docker-compose up -d --build 2>/dev/null', 'Starting Docker environment', $output
            ) === 0);

            if ($this->dockerSuccess) {
                $this->waitForDatabase($dbType, $output);

                // Everything below runs as www-data (mapped to the host user).
                // Anything left over from an earlier run — or from a project
                // scaffolded before that mapping existed — is still root-owned
                // and would make composer/npm fail with EACCES on their own
                // directories. Hand the tree back once, as root.
                $this->runProcessWithSpinner(
                    'docker-compose exec -T -u root app chown -R www-data:www-data /var/www/html 2>/dev/null',
                    'Fixing file ownership',
                    $output
                );

                if ($this->skipInstall) {
                    $this->reportSkippedInstall($output);
                } else {
                    // Retried, because this step is not reliably deterministic and
                    // its failure is expensive. Composer extracts ~30 packages into
                    // the bind-mounted vendor/, and Docker Desktop's macOS bind
                    // mount intermittently reports a directory it has just created
                    // as missing: composer's ArchiveDownloader::install() does
                    // emptyDirectory($path) (which mkdirs it), then file_exists()
                    // says yes, then isDirEmpty() opens it and gets ENOENT —
                    // "RecursiveDirectoryIterator: Failed to open directory" on one
                    // arbitrary package. That is a filesystem metadata race, not a
                    // dependency problem, and it clears on the next attempt. Without
                    // the retry it takes down the whole rest of init: no autoloader,
                    // so no migrations, so no admin user.
                    $syncStatus = 1;
                    for ($attempt = 1; $attempt <= 3 && $syncStatus !== 0; $attempt++) {
                        $syncStatus = $this->runProcessWithSpinner(
                            'docker-compose exec -T -u www-data -e COMPOSER_HOME=/tmp/composer app composer update --no-interaction 2>/dev/null',
                            $attempt === 1 ? 'Syncing dependencies (in container)' : "Syncing dependencies (retry $attempt/3)",
                            $output
                        );
                    }
                    $syncAutoloadStatus = $this->runProcessWithSpinner('docker-compose exec -T -u www-data -e COMPOSER_HOME=/tmp/composer app composer dump-autoload --no-interaction 2>/dev/null', 'Regenerating autoloader (in container)',  $output);

                    if ($syncStatus !== 0 || $syncAutoloadStatus !== 0) {
                        $this->autoloadSuccess = false;
                    }
                }

                // Migrations run the new application's own CLI, which needs the
                // autoloader that --no-install just declined to generate.
                if ($this->autoloadSuccess && !$this->skipInstall && !$input->getOption('no-migrations')) {
                    $migStatus = $this->runProcessWithSpinner(
                        "docker-compose exec -T -u www-data app php $cliName.php migrate --scope=framework 2>/dev/null",
                        'Running framework migrations',
                        $output,
                        true // always show migration output — the per-migration list is always informative
                    );
                    $this->migrationsSuccess = ($migStatus === 0);

                    if ($this->migrationsSuccess && in_array('auth', $enabledFeatures, true)) {
                        $this->createAdminUser($input, $output, $helper, $userEmail, $cliName, $userName);
                    } elseif (!$this->migrationsSuccess) {
                        $output->writeln('  <comment>Admin user creation skipped — migrations did not complete successfully.</comment>');
                        $output->writeln("  Run manually after fixing migrations: docker-compose exec -u www-data app php $cliName.php migrate --scope=framework");
                    }

                    // Seed a "Development" OAuth application with the pre-generated
                    // API key so the REST API can be exercised immediately (the key
                    // is pre-filled into the docs and printed in the summary).
                    if ($this->migrationsSuccess && $apiKey !== '') {
                        $this->createApiApplication($output, $apiKey);
                    }
                }

                // Generate the API documentation now that Node is available in the
                // container (installed only when API docs are enabled). Best-effort:
                // a failure here must never fail init. doc.sh runs docs:build in the
                // container; the generator handles an empty API gracefully.
                if ($withApiDocs) {
                    $this->runProcessWithSpinner('bash scripts/doc.sh 2>&1', 'Generating API documentation', $output);
                }

                // Install the front-end toolchain and produce a first build, so
                // the SPA is actually visible the moment init finishes rather
                // than after a manual npm dance.
                if ($appStyle !== 'mvc' && self::spaNeedsNode($spaStack)) {
                    $this->buildSpa('docker-compose exec -T -u www-data -e HOME=/tmp app sh -lc', $output);
                }
            }
            // @codeCoverageIgnoreEnd
        } elseif (!$useDocker) {
            if ($this->skipInstall) {
                $this->reportSkippedInstall($output);
            } else {
                $syncStatus         = $this->runProcessWithSpinner('composer update --no-interaction --ignore-platform-reqs 2>/dev/null', 'Syncing dependencies',      $output);
                $syncAutoloadStatus = $this->runProcessWithSpinner('composer dump-autoload --no-interaction 2>/dev/null',                 'Regenerating autoloader',   $output);

                if ($syncStatus !== 0 || $syncAutoloadStatus !== 0) {
                    // composer sync always exits 0 in the test environment
                    $this->autoloadSuccess = false; // @codeCoverageIgnore
                }
            }

            // Generate the API documentation on the host (best-effort; requires a
            // local Node/npm). Guarded by skipDockerRun so the unit-test scaffold
            // never shells out to npm.
            if ($withApiDocs && !$this->skipDockerRun) {
                // never exercised: tests set skipDockerRun
                // @codeCoverageIgnoreStart
                $this->runProcessWithSpinner('bash scripts/doc.sh --host 2>&1', 'Generating API documentation', $output);
                // @codeCoverageIgnoreEnd
            }

            if ($appStyle !== 'mvc' && self::spaNeedsNode($spaStack) && !$this->skipDockerRun) {
                // never exercised: tests set skipDockerRun
                // @codeCoverageIgnoreStart
                $this->buildSpa('sh -lc', $output);
                // @codeCoverageIgnoreEnd
            }
        }

        if ($this->dryRun) {
            // The usual summary tells you how to start the application that now
            // exists. Nothing exists, so it would be a lie; the plan is the answer.
            $this->reportDryRun($output);

            return 0;
        }

        $this->printSummary(
            $output, $useDocker, $dockerPort, $dbType, $dbUser, $dbPass, $dbRootPass, $cliName,
            (bool) $input->getOption('no-migrations'), $withRestApi, $withApiDocs, $apiKey,
            $apiPrefix, $appStyle, $spaStack, $spaDevPort
        );

        return 0;
    }

    // ── Step 2: Feature selection ─────────────────────────────────────────────

    /**
     * Ask which framework features to enable. Returns array of feature keys.
     *
     * @return list<string>
     */
    private function askFeatures(InputInterface $input, OutputInterface $output, mixed $helper): array
    {
        $featureOption = $input->getOption('features');
        if ($featureOption !== null) {
            return array_filter(array_map('trim', explode(',', $featureOption)));
        }

        $output->writeln("\n<comment>Step 2 — Framework features</comment>");
        $output->writeln("Core System is always enabled. Select optional features:");

        $choices = [
            'auth'       => 'Basic Auth System    [auth]',
            'authserver' => 'OAuth Server         [authserver]',
            'queue'      => 'Queue System         [queue]',
            'messaging'  => 'Messaging            [messaging]',
            'devpanel'   => 'Developer Panel      [devpanel]',
        ];

        $enabled = [];
        foreach ($choices as $key => $label) {
            $default = true;
            $answer  = $helper->ask($input, $output, new ConfirmationQuestion("  Enable $label? [Y/n] ", $default));
            if ($answer) {
                $enabled[] = $key;
            }
        }

        /*
         * User groups, off unless asked for, and only with `auth` — membership rows reference
         * users. Most applications never need them; one that does gets the tables, the admin
         * screen and group audiences for mail.
         */
        if (in_array('auth', $enabled, true)) {
            $answer = $helper->ask($input, $output, new ConfirmationQuestion(
                '  Enable User groups         [usergroups]? [y/N] ', false
            ));
            if ($answer) {
                $enabled[] = 'usergroups';
            }
        }

        /*
         * Licensing, off unless asked for, and only with `authserver`: a licence is a ceiling
         * over what an organisation's roles grant in the applications the server serves.
         */
        if (in_array('authserver', $enabled, true)) {
            $answer = $helper->ask($input, $output, new ConfirmationQuestion(
                '  Enable Licensing           [licensing]? [y/N] ', false
            ));
            if ($answer) {
                $enabled[] = 'licensing';
            }
        }

        // Help pages are on in a new project without a question: they cost nothing until a page
        // is written, and the framework's own screens come with theirs. `--features` lists them
        // explicitly, as every other feature.
        $enabled[] = 'help';

        return $enabled;
    }

    // ── Step 3: UI system ─────────────────────────────────────────────────────

    private function askUiSystem(InputInterface $input, OutputInterface $output, mixed $helper): string
    {
        $uiOption = $input->getOption('ui-system');
        if ($uiOption !== null) {
            return $uiOption;
        }

        $output->writeln("\n<comment>Step 3 — UI system</comment>");
        $question = new ChoiceQuestion(
            'Select UI system [plain-css]: ',
            ['plain-css', 'bootstrap', 'tailwind'],
            0
        );
        return $helper->ask($input, $output, $question);
    }

    // ── Step 4: Extra libraries ───────────────────────────────────────────────

    /**
     * The always-included mandatory libraries, read from the asset catalog
     * (single source of truth — see LibraryManager::mandatoryFromCatalog()).
     *
     * @return list<string>
     */
    private function mandatoryLibraries(): array
    {
        return \Pramnos\Application\LibraryManager::mandatoryFromCatalog($this->loadAssetCatalog());
    }

    /**
     * Merge the always-included mandatory libraries into a selection, preserving
     * order and removing duplicates. Mandatory libraries are appended so they
     * are present regardless of what the user picked.
     *
     * @param list<string> $selected
     * @return list<string>
     */
    private function withMandatoryLibraries(array $selected): array
    {
        return array_values(array_unique(array_merge($selected, $this->mandatoryLibraries())));
    }

    /**
     * @return list<string>
     */
    private function askLibraries(InputInterface $input, OutputInterface $output, mixed $helper, string $uiSystem): array
    {
        $libOption = $input->getOption('libraries');
        if ($libOption !== null) {
            $picked = $libOption === '' ? [] : array_filter(array_map('trim', explode(',', $libOption)));
            return $this->withMandatoryLibraries($picked);
        }

        $output->writeln("\n<comment>Step 4 — Extra libraries</comment>");
        $wantLibraries = $helper->ask($input, $output, new ConfirmationQuestion('Configure extra libraries? [Y/n] ', true));
        if (!$wantLibraries) {
            // tests that reach this path use the --libraries CLI option (line 396 path)
            return $this->withMandatoryLibraries([]); // @codeCoverageIgnore
        }

        $catalog = $this->loadAssetCatalog();
        if (empty($catalog['libraries'])) {
            return $this->withMandatoryLibraries([]);
        }

        $output->writeln("Select which libraries to include (assets downloaded locally):");
        $output->writeln("  <info>chart.js is always included (required by the log analytics dashboard).</info>");

        // Libraries we use across the framework and the reference application — default yes
        $defaultEnabled = ['jquery', 'datatables', 'select2', 'leaflet', 'chartjs', 'ckeditor'];

        // These UI-framework libraries are bundled automatically by their theme
        // (ensureBootstrapAssets / ensureTailwindAssets), so never offer them as
        // an "extra" library — the user already picked them via the UI system.
        // `pramnos-adapters` is not a standalone choice either: it is the REST
        // adapter for scaffolded DataTables views and is auto-included alongside
        // DataTables (see execute()). Mandatory libraries are never prompted for.
        $skipAlways = array_merge(['bootstrap', 'tailwind', 'pramnos-adapters'], $this->mandatoryLibraries());
        $selected   = [];

        foreach ($catalog['libraries'] as $key => $lib) {
            if (in_array($key, $skipAlways, true)) {
                continue;
            }
            $requiredUi = $lib['requires_ui'] ?? [];
            if (!empty($requiredUi) && !in_array($uiSystem, $requiredUi, true)) {
                // ui-filtered libraries not exercised in tests
                continue; // @codeCoverageIgnore
            }
            $requires = $lib['requires'] ?? [];
            if (!empty($requires)) {
                $missingDeps = array_diff($requires, $selected);
                if (!empty($missingDeps)) {
                    // dependency-skip path not exercised in tests
                    continue; // @codeCoverageIgnore
                }
            }
            $default = in_array($key, $defaultEnabled, true);
            $answer  = $helper->ask($input, $output, new ConfirmationQuestion(
                "  Include $key@{$lib['version']}? [" . ($default ? 'Y/n' : 'y/N') . '] ',
                $default
            ));
            if ($answer) {
                $selected[] = $key;
                // auto-include hard dependencies
                foreach ($requires as $dep) {
                    if (!in_array($dep, $selected, true)) {
                        $selected[] = $dep;
                    }
                }
            }
        }
        return $selected;
    }

    // ── Scaffold helpers ──────────────────────────────────────────────────────

    /** Render a .stub template with token substitution. */
    public function renderStub(string $stubName, array $tokens): string
    {
        $stubFile = $this->scaffoldingDir . '/templates/' . $stubName . '.stub';
        if (file_exists($stubFile)) {
            $content = file_get_contents($stubFile);
        } else {
            $content = $this->getFallbackStub($stubName);
        }

        // Always available, because a stub's prose names the document root as often as its
        // code does — and a comment that names the wrong directory is the same defect as a
        // path that points at one. Supplied here rather than at 30 call sites.
        $tokens['webRoot'] = $tokens['webRoot'] ?? $this->webRoot;

        foreach ($tokens as $key => $value) {
            $content = str_replace('{{ ' . $key . ' }}', $value, $content);
        }
        return $content;
    }

    private function getFallbackStub(string $name): string
    {
        // @codeCoverageIgnoreStart
        // getFallbackStub is only called when no .stub file exists on disk; the
        // scaffolding directory is present in the test environment so stub files
        // are always found and this method is never reached in unit tests.
        return match ($name) {
            'controller' => "<?php\nnamespace {{ namespace }}\\Controllers;\n\nuse Pramnos\\Application\\Controller;\n\nclass {{ class }} extends Controller\n{\n    public function display() {}\n}\n",
            'model'      => "<?php\nnamespace {{ namespace }}\\Models;\n\nuse Pramnos\\Application\\Model;\n\nclass {{ class }} extends Model\n{\n    protected \$_dbtable = '{{ table }}';\n}\n",
            'migration'  => "<?php\nnamespace {{ namespace }}\\Migrations;\n\nfinal class {{ class }} extends \\Pramnos\\Database\\Migration\n{\n    public function up(): void {}\n    public function down(): void {}\n}\n",
            'middleware' => "<?php\nnamespace {{ namespace }}\\Middleware;\n\nuse Pramnos\\Http\\MiddlewareInterface;\nuse Pramnos\\Http\\Request;\n\nclass {{ class }} implements MiddlewareInterface\n{\n    public function handle(Request \$r, callable \$next): mixed { return \$next(\$r); }\n}\n",
            'test'       => "<?php\nnamespace Tests\\Unit;\n\nuse PHPUnit\\Framework\\TestCase;\n\nclass {{ class }}Test extends TestCase\n{\n    public function testItWorks(): void { \$this->assertTrue(true); }\n}\n",
            'CLAUDE.md'  => "# {{ APP_NAME }}\n\nStack: PHP, {{ DB_TYPE }}, Docker\nNamespace: `{{ NAMESPACE }}`\nCLI: `./{{ CLI_NAME }}`\n\nFeatures: {{ FEATURES_LIST }}\n",
            'mcp.json'   => "{\n  \"mcpServers\": {}\n}\n",
            default      => '',
        };
        // @codeCoverageIgnoreEnd
    }

    private function scaffoldAppConfig(
        string $path,
        string $appName,
        string $namespace,
        array  $features,
        string $scaffoldTheme = '',
        bool   $withApi = false,
        string $apiPrefix = '/api/1.0',
        string $appStyle = 'mvc',
        string $spaStack = ''
    ): void {
        $featuresPhp = empty($features)
            ? "    'features' => [],\n"
            : "    'features' => ['" . implode("', '", $features) . "'],\n";

        $scaffoldLine = $scaffoldTheme !== ''
            ? "    'scaffold_theme' => '$scaffoldTheme',\n"
            : '';

        // How this application is built. The make:* commands read it so a
        // `create:crud` in a SPA project also produces the API endpoints and the
        // front-end screen, instead of only server-rendered views.
        /*
         * The class-name overrides, commented out.
         *
         * Present so somebody finds the key by reading their own config rather than the framework,
         * and commented because the answer is almost always CSS: the components emit neutral
         * `pf-*` hooks and the theme's stylesheet dresses them. This is for markup that has to
         * carry a specific name because something other than a stylesheet is looking for it — a
         * jQuery plugin selecting `.breadcrumb` reads the name, not the CSS.
         */
        $classLines = "    // Class names on the shipped components. Defaults are the `pf-*` hooks\n"
            . "    // each theme's stylesheet already styles; override only when a name itself\n"
            . "    // matters, e.g. third-party JavaScript selecting on it.\n"
            . "    // 'component_classes' => [\n"
            . "    //     'breadcrumb'         => 'breadcrumb',\n"
            . "    //     'pagination'         => 'pagination',\n"
            . "    //     'pagination.current' => 'active',\n"
            . "    // ],\n";

        /*
         * **The block that mounts `src/Admin/`.**
         *
         * `init` writes sixteen controllers into `src/Admin/Controllers/` and, until this,
         * nothing that put them in scope. `Application::enterAdminAreaIfRequested()`
         * returns immediately when this key is absent, and two things follow: the prefix
         * stays `''`, so `adminUrl('Users')` renders `/Users`, and `src/Admin/` is never
         * added to the controller scope — by design, per the Routing Guide. So **every
         * administration screen in a freshly scaffolded project answered 404**, while the
         * menu still listed them, because the navigation is built from the registry rather
         * than from routes. The area looked present and nothing in it opened.
         *
         * `min_usertype` is 98, the floor of every bundled screen (AdminAccess::defaultUsertype()).
         * Somebody below it reaches the area when a role opens a screen to them, under
         * `admin_access = mixed` or `permissions`.
         */
        // A Tailwind/daisyUI or plain-css project gets a dedicated admin theme (a
        // sidebar/rail nav instead of the site's flat top nav — see
        // scaffoldAdminTheme()); bootstrap keeps using the site theme for the area,
        // as before.
        $adminThemeLine = in_array($scaffoldTheme, ['tailwind', 'plain-css'], true)
            ? "        'theme'              => 'admin',\n" : '';
        $adminSection = "    // The administration area: mounts src/Admin/ under this prefix.\n"
            . "    // Remove this block and every screen under it becomes unreachable —\n"
            . "    // the controllers are only in scope while the area is.\n"
            . "    'admin' => [\n"
            . "        'prefix'             => 'admin',\n"
            . "        'min_usertype'       => 98,\n"
            . "        'default_controller' => 'Dashboard',\n"
            . "{$adminThemeLine}"
            . "    ],\n";

        $styleLines = "    'app_style' => '$appStyle',\n"
            // The side panel takes its look from the theme's stylesheet, which has its rules.
            . "    'assist' => ['styles' => 'theme'],\n";
        if ($spaStack !== '') {
            $styleLines .= "    'spa_stack' => '$spaStack',\n";
        }

        // 'api_version' (top-level) is what Api::__construct reads to define the
        // APIVERSION constant — used for version checks and the routes.php group
        // prefix. Keep it in sync with the 'api' section + the routes prefix.
        $apiSection = $withApi
            ? "    'api_version' => '1.0',\n"
              . "    'api' => [\n        'prefix'       => '$apiPrefix',\n        'cors_origins' => ['*'],\n        'version'      => '1.0',\n    ],\n"
            : '';
        // The capabilities and permissions endpoints authenticate the calling application by its
        // own client credentials, so the API key check in front of every route would answer
        // 403 APIKeyMissing to a client that sends only those. Exact paths, with the version
        // written above: fnmatch's `*` crosses `/`, so a pattern would open unrelated routes too.
        if ($withApi && in_array('authserver', $features, true)) {
            $apiSection .= "    'public_api_paths' => ['/1.0/capabilities/sync', '/1.0/capabilities/sync/*', '/1.0/permissions'],\n";
        }
        // The grants and client authentication methods an application without a policy of its
        // own may use; written out so they can be changed here rather than per application.
        if (in_array('authserver', $features, true)) {
            $apiSection .= "    'authserver' => [\n"
                . "        'default_grants'       => ['authorization_code', 'client_credentials', 'device_code', 'password', 'refresh_token', 'exchange_token'],\n"
                . "        'default_auth_methods' => ['client_secret_basic', 'client_secret_post', 'private_key_jwt'],\n"
                . "        'default_scopes'       => [],\n"
                . "    ],\n";
        }

        // No auth or user addon is registered, with the auth feature or without it.
        //
        //   - Signing in goes to Auth's built-in DatabaseAuthDriver when no auth addon is
        //     registered, and "remember me" to Auth::rememberLogin() — a rotating token per
        //     sign-in (Auth\RememberTokens) — which Auth::authCheck() runs from
        //     SessionTrackingMiddleware. The UserDatabase addon only delegated to both.
        //   - The deprecated Addon\User\User (type=user) is not registered either: with no user
        //     addon, Auth's built-in login/logout lifecycle runs, which is the path that records
        //     login and logout into the activity log (Auth\ActivityLog).
        //
        // An application that still registers UserDatabase keeps working: it calls the same code.
        $addonsSection = '';

        // HTTP middleware, run explicitly by www/index.php around the dispatch.
        // SessionTrackingMiddleware populates the `sessions` table (active
        // devices + force-logout). Declaring it here also makes the framework's
        // built-in auto-run (Application::bootSessionTracking) stand down, so it
        // runs exactly once — through this pipeline.
        $middlewareSection = "    'middleware' => [\n"
            . "        'Pramnos\\\\Http\\\\Middleware\\\\SessionTrackingMiddleware',\n"
            . "    ],\n";

        // API bearer tokens expire after a week in a new project. The framework
        // default is 0 — never — which is what existing installations rely on
        // and what they keep; a project starting today has no such history, and
        // a token that never expires is one an attacker keeps for ever. Raise or
        // remove it here if the application needs longer-lived tokens.
        // `newsignin_policy` starts at `optout` in a new project, where the framework
        // default is `optin` — because that is what existing installations rely on, and
        // changing it under them would start sending mail nobody asked for. A project
        // starting today has no such history. Under `optin` the people who most need to be
        // told their credentials were used from a new device are the ones who will never
        // find the checkbox, so the protection reaches the users who were already careful.
        // The account still owns the decision; `optout` only changes where it starts from,
        // and `/admin/Settings` overrides this line.
        $authSection = in_array('auth', $features, true)
            ? "    'auth' => [\n"
              . "        'token_ttl' => 604800, // 7 days; 0 = never expires\n"
              . "        // optin | optout | always | off — see the Authentication guide\n"
              . "        'newsignin_policy' => 'optout',\n"
              . "    ],\n"
            : '';

        // A remote MCP client (Claude.ai, ChatGPT) registers itself before it signs in, so the
        // endpoint `authserver` scaffolds is unreachable without this. It admits public clients
        // only — every token still passes through a person's consent.
        if (in_array('authserver', $features, true)) {
            $authSection .= "    // RFC 7591: lets an MCP client register itself — see the MCP guide\n"
                . "    'oauth_dynamic_registration' => true,\n";
        }

        // Tailwind's browser build generates CSS at runtime by injecting a
        // <style> element, which a nonce-based style-src blocks. Allowing
        // 'unsafe-inline' makes the framework drop the style nonce (see
        // Application::sendCspHeader), so the generated styles apply.
        // Scoped to the tailwind theme only; bootstrap/plain-css keep the strict
        // nonce-based policy. For production, compile Tailwind to a static CSS
        // file and remove this relaxation.
        $styleSrc = $scaffoldTheme === 'tailwind'
            ? "        'style-src'  => [\"'unsafe-inline'\"]\n"
            : "        'style-src'  => []\n";

        // Only when declined: an absent key means "on, and the settings screen decides".
        $consentLine = $this->withCookieConsent
            ? ''
            : "    // No cookie banner. Delete this line to turn it on — see the Cookie Consent guide.\n"
              . "    'cookie_consent' => false,\n";

        $content = "<?php\nreturn [\n    'name' => '$appName',\n    'namespace' => '$namespace',\n    'theme' => 'default',\n{$scaffoldLine}{$classLines}{$styleLines}{$adminSection}{$featuresPhp}{$consentLine}{$addonsSection}{$authSection}{$middlewareSection}{$apiSection}    'csp' => [\n        'script-src' => [],\n{$styleSrc}    ]\n];\n";
        $this->writeFile($path, $content);
    }

    /**
     * Which application style is being scaffolded?
     *
     *  - `mvc`    — server-rendered controllers, views and themes (the default,
     *               and exactly what init produced before this question existed).
     *  - `spa`    — Services + JSON API + a JavaScript single-page app. No
     *               server-rendered view layer: the API is the contract.
     *  - `hybrid` — both: MVC pages (typically the admin area) plus a SPA mounted
     *               under a sub-path for the public/app side.
     *
     * @return string One of mvc|spa|hybrid
     */
    private function askAppStyle(InputInterface $input, OutputInterface $output, mixed $helper): string
    {
        $option = $input->getOption('app-style');
        if ($option !== null) {
            return in_array($option, self::APP_STYLES, true) ? $option : 'mvc';
        }

        $output->writeln("\n<comment>Step 1b — Application style</comment>");

        // Numbered choices: answering is typing "1", not spelling "hybrid".
        // Keys are strings so Symfony prints [1]/[2]/[3] rather than starting
        // at zero, and the answer is mapped back to the internal style name.
        return $this->askNumberedChoice(
            $input,
            $output,
            $helper,
            'How is this application built?',
            [
                'mvc'    => 'MVC + Models        — server-rendered controllers, views and themes',
                'spa'    => 'Services + API + SPA — JSON API with a JavaScript front end',
                'hybrid' => 'Hybrid              — MVC pages plus a SPA mounted under /app',
            ]
        );
    }

    /**
     * Ask a choice question the user answers with a number.
     *
     * Symfony numbers a plain list from 0 and expects the *value* back, so an
     * associative array with '1', '2', '3' keys is what produces a familiar
     * "[1] …" menu. The label the helper returns is mapped back to the caller's
     * own key, so the rest of init keeps switching on names like `spa`.
     *
     * @param  array<string, string> $options Internal key => human label, in order
     * @return string The internal key of the chosen option
     */
    private function askNumberedChoice(
        InputInterface  $input,
        OutputInterface $output,
        mixed           $helper,
        string          $prompt,
        array           $options
    ): string {
        $keys      = array_keys($options);
        $numbered  = [];
        foreach (array_values($options) as $index => $label) {
            $numbered[(string) ($index + 1)] = $label;
        }

        $answer = $helper->ask($input, $output, new ChoiceQuestion(
            "$prompt [1]: ",
            $numbered,
            '1'
        ));

        // The helper returns the label; find which option it belongs to. An
        // unrecognisable answer falls back to the first (documented default).
        $number = array_search($answer, $numbered, true);

        return $number === false ? $keys[0] : $keys[(int) $number - 1];
    }

    /**
     * Which front-end stack should the SPA be built with?
     *
     * @return string One of svelte|vanilla-vite|vanilla
     */
    private function askSpaStack(InputInterface $input, OutputInterface $output, mixed $helper): string
    {
        $option = $input->getOption('spa-stack');
        if ($option !== null) {
            return in_array($option, self::SPA_STACKS, true) ? $option : 'svelte';
        }

        $output->writeln("\n<comment>Step 1c — SPA front-end stack</comment>");

        return $this->askNumberedChoice(
            $input,
            $output,
            $helper,
            'Front-end stack',
            [
                'svelte'       => 'Svelte 5 + Vite + Tailwind/daisyUI — components, HMR, Vitest',
                'vanilla-vite' => 'Vanilla JS + Vite                  — no framework, still bundled + Vitest',
                'vanilla'      => 'Vanilla JS, no build               — zero dependencies, node --test',
            ]
        );
    }

    // ── SPA scaffolding ───────────────────────────────────────────────────────

    /**
     * Install the front-end dependencies and produce the first build.
     *
     * Best-effort, exactly like the API docs step: a project is still perfectly
     * usable if npm is unavailable — the PHP shell falls back to the unbuilt
     * asset paths and the summary says what to run. Failures are reported, not
     * fatal.
     *
     * @param string $runner Shell prefix that runs a command where npm lives
     *                       (inside the container, or on the host)
     */
    private function buildSpa(string $runner, OutputInterface $output): void
    {
        // shells out to npm; never run in unit tests
        // @codeCoverageIgnoreStart
        $install = $this->runProcessWithSpinner(
            $runner . ' "cd /var/www/html 2>/dev/null || cd .; npm install --no-audit --no-fund" 2>&1',
            'Installing front-end dependencies',
            $output
        );
        if ($install !== 0) {
            $output->writeln('  <comment>npm install failed — run ./dockernpm install once the environment is up.</comment>');
            return;
        }

        $build = $this->runProcessWithSpinner(
            $runner . ' "cd /var/www/html 2>/dev/null || cd .; npm run build" 2>&1',
            'Building the SPA',
            $output
        );
        if ($build !== 0) {
            $output->writeln('  <comment>The SPA build failed — run ./dockernpm run build to see the error.</comment>');
        } else {
            $this->spaBuilt = true;
        }
        // @codeCoverageIgnoreEnd
    }

    /**
     * Does this stack need a Node toolchain (npm install / vite build)?
     *
     * The build-less `vanilla` stack deliberately does not: its JavaScript is
     * served exactly as written, which is the whole point of offering it.
     */
    public static function spaNeedsNode(string $spaStack): bool
    {
        return in_array($spaStack, ['svelte', 'vanilla-vite'], true);
    }

    /**
     * Where a project keeps its front-end sources, with a trailing slash, or
     * '' when it has no SPA at all.
     *
     * One rule, three callers. `ProjectResync` and `MakeApiClient` each had a
     * copy of it, and `MakeCommandBase` was about to receive a third — which
     * would not have been the same rule: the version written for the CRUD
     * generator answered `frontend/` unconditionally, so a `vanilla` project
     * (no build step, sources served straight from the web root) would have had
     * its generated screens written into a directory nothing serves.
     *
     * The rule itself mirrors {@see scaffoldSpa()}: a build stack keeps sources
     * out of the web root, the build-less stack serves them from it, and an
     * explicit `spa_source_dir` wins over both — so a project whose front end
     * lives somewhere else is helped without a repo-wide rename.
     *
     * @param  array<string,mixed> $config The decoded app/app.php
     * @return string Trailing-slashed directory, relative to the project root,
     *                or '' for an application with no SPA.
     */
    public static function spaSourceDirFor(array $config): string
    {
        if ((string) ($config['app_style'] ?? 'mvc') === 'mvc') {
            return '';
        }

        $configured = trim((string) ($config['spa_source_dir'] ?? ''));
        if ($configured !== '') {
            return rtrim($configured, '/') . '/';
        }

        return self::spaNeedsNode((string) ($config['spa_stack'] ?? ''))
            ? 'frontend/'
            : 'www/assets/js/';
    }

    /**
     * Scaffold the single-page-application front end.
     *
     * Three stacks share one shape: an API client, an entry point, a PHP shell
     * that serves them with correct cache-busting, and tests. What differs is
     * whether a build step exists — which decides where the sources live
     * (`frontend/` vs straight into the web root), how assets are cache-busted
     * (Vite's content hashes vs file mtime) and which test runner is wired up.
     *
     * @param string $spaStack   svelte|vanilla-vite|vanilla
     * @param string $appStyle   spa|hybrid — hybrid mounts the SPA under /app
     * @param string $apiPrefix  API base path the client calls
     * @param int    $devPort    Port for the Vite dev server
     * @param int    $appPort    Host port Apache is published on (proxy target)
     * @param list<string> $features Enabled framework features, so the routing
     *                               rules keep every scaffolded MVC area reachable
     */
    /**
     * Write the SPA front end into this project.
     *
     * Public because it is the whole of `scaffold:spa`, which exists for the case
     * `init` cannot serve: an application that already exists and wants a front end.
     * Copying fifteen stubs by hand with the right token substitutions was the
     * documented path, and a reviewer did exactly that.
     *
     * Paired with {@see $skipExisting}, which is what makes calling this on a live
     * project safe.
     */
    public function scaffoldSpa(
        string $appName,
        string $spaStack,
        string $appStyle,
        string $apiPrefix,
        string $cliName,
        int    $devPort,
        int    $appPort,
        array  $features = [],
        string $namespace = 'App',
        string $uiSystem = 'plain-css'
    ): void {
        $needsBuild = self::spaNeedsNode($spaStack);
        $shellFile  = $appStyle === 'hybrid' ? 'app.php' : 'spa.php';
        // Where the JS sources live: a build stack keeps them out of the web
        // root (only build output is published); the build-less stack serves
        // its sources directly, so they belong under www/.
        $sourceDir  = $needsBuild ? 'frontend' : $this->webRoot . '/assets/js';

        $tokens = [
            'appName'       => $appName,
            'cliName'       => $cliName,
            'apiPrefix'     => rtrim($apiPrefix, '/'),
            'probeEndpoint' => '/status',
            'shellFile'     => $shellFile,
            // The SPA shell is not an MVC view — it emits its own HTML and never sees
            // the theme footer — so the registration has to be repeated here, or a SPA
            // project gets the worker file and nothing that installs it.
            //
            // Unlike the theme's copy this one carries **no CSP nonce**, and cannot:
            // the shell renders nothing through Document\DocumentTypes\Html, so the
            // post-process that stamps inline scripts never runs over it — and the
            // shell boots no application, so no policy is sent either. It is in the
            // same position as the `window.__PRAMNOS__` script already beside it. An
            // application that adds a nonce policy in front of its SPA has to account
            // for both.
            //
            // For the same reason it cannot use `sURL`: that constant is defined when
            // the application boots, and the shell requires only the autoloader. It
            // gets `$siteUrl`, which the shell already computes from `getUrl()` a few
            // lines above for the API key — the same value, and still correct for an
            // application served from a subdirectory.
            'serviceWorkerRegistration' => $this->serviceWorkerRegistration('$siteUrl'),
            // The shell does not boot the application, so the banner fetches its settings.
            // Declined, the script still loads — configured off inline, so it asks for nothing
            // and releases every `data-consent` script, as `CookieConsent::tag()` does on an MVC
            // page. Left out, those scripts never ran in a SPA while they ran everywhere else.
            'cookieConsentScript' => "    <script src=\"<?php echo htmlspecialchars(\$siteUrl, ENT_QUOTES) . \$stamp('assets/js/pf-consent.js'); ?>\""
                . ($this->withCookieConsent
                    ? " data-config-url=\"<?php echo htmlspecialchars(\$siteUrl . 'cookieconsent', ENT_QUOTES); ?>\""
                    : " data-config=\"{&quot;enabled&quot;:false}\"")
                . " defer></script>\n",
            'devPort'       => (string) $devPort,
            'appPort'       => (string) $appPort,
            // Where the pages actually live — printed by the dev server, since
            // Vite's own banner advertises a URL that has no page behind it.
            'appUrl'        => 'http://localhost:' . $appPort . ($appStyle === 'hybrid' ? '/app' : '/'),
            'sourceDir'     => $sourceDir,
            'assetBase'     => '/' . self::SPA_BUILD_DIR . '/',
            'outDir'        => $this->webRoot . '/' . self::SPA_BUILD_DIR,
            'manifestPath'  => self::SPA_BUILD_DIR . '/.vite/manifest.json',
            // Written by the dev server while it runs (see vite.config.js).
            'hotPath'       => self::SPA_BUILD_DIR . '/.vite/hot',
            'hasAuth'       => in_array('auth', $features, true) ? 'true' : 'false',
            'hasHelp'       => in_array('help', $features, true) ? 'true' : 'false',
            'tokenStorageKey' => strtolower(preg_replace('/[^a-z0-9]+/i', '-', $appName)) . '-token',
            'entryKey'      => $sourceDir . '/main.js',
            'entry'         => $sourceDir . '/main.js',
            // Root-relative on purpose: the shell also answers deep client
            // routes (/things/42), where a relative URL would resolve against
            // the wrong directory and 404.
            'fallbackCss'   => '/assets/css/app.css',
            'fallbackJs'    => '/assets/js/main.js',
            'pluginImports' => '',
            'pluginList'    => '',
            // Only a bundler can consume a CSS import from JavaScript. In the
            // build-less stack the shell links the stylesheet directly, and an
            // import here would break both the browser and `node --test`.
            'cssImport'     => $needsBuild ? "import './app.css';\n" : '',
            // Where the application is mounted, so client-side URLs match the
            // paths the server actually routes to the shell.
            'routerBase'    => $appStyle === 'hybrid' ? '/app' : '',
            // Which BCP-47 locale each of the framework's language names maps
            // to, for Intl formatting. The project's to extend as it adds
            // languages; the fallback is the source language, which is always a
            // correct answer.
            'localeMapJson' => json_encode(['english' => 'en-GB']),
        ];

        if ($spaStack === 'svelte') {
            $tokens['pluginImports'] = "import { svelte } from '@sveltejs/vite-plugin-svelte';\n"
                . "import tailwindcss from '@tailwindcss/vite';\n";
            // Trailing comma: the stub appends pramnosHotFile() after this.
            $tokens['pluginList'] = 'svelte(), tailwindcss(), ';
        } elseif ($spaStack === 'vanilla-vite') {
            $tokens['pluginImports'] = '';
            $tokens['pluginList']    = '';
        }

        // ── The backend half ──────────────────────────────────────────────────
        // A SPA whose first screen calls an endpoint that does not exist is not
        // a scaffold, it is a demo of a 403. Generate the service + controller +
        // route the front end talks to, in the shape the style prescribes.
        $this->scaffoldSpaStatusEndpoint($namespace, $appName);
        $this->scaffoldSpaLanguageEndpoint($namespace, $tokens);

        // ── Shared pieces ─────────────────────────────────────────────────────
        $this->mkdir($sourceDir . '/lib');
        $this->mkdir($sourceDir . '/screens');
        $this->writeFile($sourceDir . '/lib/api.js', $this->renderStub('spa-api-client.js', $tokens));
        // The debug panel is inert unless a response carries debug data, so it
        // ships in every project rather than being a development-only file the
        // client would have to import conditionally.
        // From the framework's single toolbar source, not a SPA-only copy of it:
        // two renderers drifted, and the same bug then had to be fixed twice.
        $this->writeFile(
            $sourceDir . '/lib/debug.js',
            \Pramnos\Debug\DebugBarAsset::spaModule($appName)
        );
        // The WebAuthn ceremony, from the same source the server-rendered login
        // page is served — for the same reason as the panel above. A passkey
        // ceremony is exact in a way that does not survive being written twice:
        // the failure of a mistyped field is `authentication_failed`, which says
        // nothing about which field it was. lib/api.js imports this and gives it
        // a transport that carries the API key and the bearer token.
        $this->writeFile(
            $sourceDir . '/lib/webauthn.js',
            \Pramnos\Auth\Passkey\PasskeyAsset::spaModule($appName)
        );
        // Real URLs for every screen: without them the back button leaves the
        // application and no page can be linked to or bookmarked.
        $this->writeFile($sourceDir . '/lib/router.js', $this->renderStub('spa-router.js', $tokens));
        // Empty registry: `create:crud` appends its screens here, and the app
        // imports it unconditionally so a generated screen becomes reachable
        // without touching App.svelte.
        $this->writeFile($sourceDir . '/screens/registry.js', $this->renderStub('spa-screens-registry.js', $tokens));
        // The components a generated screen imports, written before anything
        // imports them. `create:crud` writes a screen that imports DataTable,
        // Pagination, ConfirmDialog and Field; a project whose components
        // directory does not exist gets a build error several minutes after the
        // command that reported success.
        if ($spaStack === 'svelte') {
            $this->scaffoldSpaComponents($sourceDir, $tokens);
        }
        $this->scaffoldSpaTestingGuide($spaStack, $tokens);
        if (in_array('auth', $features, true)) {
            $this->scaffoldSpaAdmin($spaStack, $sourceDir, $tokens);
        }
        $this->writeFile($this->webRoot . '/' . $shellFile, $this->renderStub('spa-shell.php', $tokens));

        if ($needsBuild) {
            $this->scaffoldSpaBuildStack($spaStack, $sourceDir, $tokens, $uiSystem);
        } else {
            $this->scaffoldSpaBuildlessStack($sourceDir, $tokens);
        }

        if ($spaStack === 'svelte' && in_array('llm', $features, true)) {
            $this->scaffoldSpaChat($sourceDir);
        }

        $this->scaffoldSpaRouting($appStyle, $shellFile, self::mvcRoutePrefixes($features), $features);
        $this->scaffoldSpaGitignore($needsBuild);
    }

    /**
     * The conversation screens and the two packages they need, after package.json exists.
     *
     * @param string $sourceDir Front-end source root, relative
     */
    private function scaffoldSpaChat(string $sourceDir): void
    {
        foreach (self::SPA_CHAT_COMPONENTS as $relative => $stub) {
            $this->writeShipped($sourceDir . '/' . $relative, $this->renderStub($stub, []));
        }

        $path = $this->targetBaseDir . '/package.json';

        if (is_file($path) && !$this->skipWrite('package.json')) {
            $pkg = json_decode((string) file_get_contents($path), true) ?: [];
            file_put_contents($path, json_encode(self::mergeChatPackageJson($pkg), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
        }
    }

    /**
     * Add {@see self::SPA_CHAT_PACKAGES} to a package.json array, leaving a version the project
     * already chose — in either list — alone.
     *
     * @param  array<string, mixed> $pkg
     * @return array<string, mixed>
     */
    public static function mergeChatPackageJson(array $pkg): array
    {
        $dev = $pkg['devDependencies'] ?? [];

        foreach (self::SPA_CHAT_PACKAGES as $name => $version) {
            if (!isset($pkg['dependencies'][$name])) {
                $dev[$name] ??= $version;
            }
        }

        ksort($dev);
        $pkg['devDependencies'] = $dev;

        return $pkg;
    }

    /**
     * Generate the endpoint the SPA's first screen calls.
     *
     * A service plus a thin controller — the layering this application style is
     * named after — so a new project starts with a working example of it rather
     * than a front end pointing at a route that does not exist. The route
     * itself is registered by scaffoldRestApi(), which writes routes.php later.
     */
    /**
     * Serve the framework's own translation catalogue to the front end.
     *
     * The framework already owns translation: `Language` loads
     * `app/language/<lang>.php` and `_()` looks a source string up in it. A SPA
     * cannot call `_()`, so without an endpoint a front end either ships no
     * translation at all or grows a **second** catalogue — and a second
     * catalogue means a string that moves between a component and a controller
     * loses its translation, silently, in whichever direction it moved.
     *
     * `lib/i18n.svelte.js` is a client for this: same key (the English source),
     * same fallback (the key itself), same `%s` substitution.
     *
     * **Only when there is a catalogue to serve.** A project with no
     * `app/language/` does not need an endpoint over an empty array, and `t()`
     * returning its own key is already the right behaviour with no endpoint at
     * all.
     *
     * @param array<string, string> $tokens Shared SPA stub tokens
     */
    private function scaffoldSpaLanguageEndpoint(string $namespace, array $tokens): void
    {
        if (!is_dir($this->targetBaseDir . '/app/language')) {
            return;
        }

        $this->mkdir('src/Api/Controllers');
        $this->writeFile(
            'src/Api/Controllers/LanguageController.php',
            $this->renderStub('spa-language-controller.php', $tokens + [
                'namespace' => $namespace,
            ])
        );

        // Tells scaffoldRestApi() to register the route for it.
        $this->spaLanguageEndpoint = true;
    }

    private function scaffoldSpaStatusEndpoint(string $namespace, string $appName): void
    {
        $this->mkdir('src/Services');
        $this->mkdir('src/Api/Controllers');

        $tokens = ['namespace' => $namespace, 'appName' => $appName];

        $this->writeFile('src/Services/StatusService.php', $this->renderStub('spa-status-service.php', $tokens));
        $this->writeFile('src/Api/Controllers/Status.php', $this->renderStub('spa-status-controller.php', $tokens));

        // Tells scaffoldRestApi() to register the route for it.
        $this->spaStatusEndpoint = true;
    }




    /**
     * Build the daisyUI palette from the project's server-rendered theme.
     *
     * The theme declares its colours as CSS custom properties; daisyUI 5 reads
     * its palette from custom properties too. Mapping one onto the other means
     * the SPA and the server-rendered pages share a palette by construction,
     * instead of being coloured twice by hand and drifting apart.
     *
     * A theme that declares nothing (bootstrap and tailwind bring their own
     * systems) falls back to that framework's own brand colour, which is what
     * its pages actually render — not to daisyUI's default purple, which would
     * match nothing on screen.
     *
     * @param  string $uiSystem plain-css|bootstrap|tailwind
     * @return array<string, string> Stub tokens for spa-theme.css
     */
    private function spaThemeTokens(string $uiSystem, string $sourceDir): array
    {
        return [
            // The theme's stylesheet is published to the web root, not left in
            // app/themes/ — that is where the browser loads it from, and where
            // an author edits the palette.
            'themePath'   => $this->webRoot . '/assets/css/style.css',
            'themeOutput' => $sourceDir . '/theme.css',
            // The palette itself, which is what the script prefers: the tokens in
            // it are already daisyUI's, so there is nothing to map and nothing to
            // guess. The scrape below it is the path for a project that predates
            // this file.
            'palettePath'  => 'app/themes/theme.css',
            // The colour this UI framework actually paints with, for a theme
            // that declares no custom properties of its own.
            'fallbackPrimary' => match ($uiSystem) {
                'bootstrap' => '#0d6efd',
                default     => '#2563eb',
            },
            'fontFamily'  => "'Inter', system-ui, -apple-system, sans-serif",
        ];
    }

    /**
     * Scaffold the SPA administration screen and its endpoints.
     *
     * The MVC scaffold generates whole admin areas; a SPA project got none of
     * them, so parity meant hand-writing each one. This gives a SPA the same
     * starting point: who is signed up, what the logs say, and the numbers a
     * dashboard opens with — served by a framework controller so the screen is
     * the only generated part.
     *
     * Only with the auth feature: an administration screen in a project with no
     * users is a screen that can only ever say 401.
     *
     * @param array<string, string> $tokens Shared SPA stub tokens
     */
    private function scaffoldSpaAdmin(string $spaStack, string $sourceDir, array $tokens): void
    {
        if ($spaStack !== 'svelte') {
            // The **admin** screen is Svelte-only: three tabs of hand-written DOM
            // is not a starting point anybody wants, and the endpoints behind it
            // are framework-side, so a vanilla project can still reach them.
            //
            // This is not true of generated CRUD screens any more — `create:crud`
            // writes a working screen for the vanilla stacks and `main.js` walks
            // `screens/registry.js` to render it.
            return;
        }

        $this->mkdir($sourceDir . '/screens');
        $this->writeFile(
            $sourceDir . '/screens/Admin.svelte',
            $this->renderStub('spa-admin.svelte', $tokens)
        );

        // Register it the same way create:crud does, so it appears in the
        // navigation without anyone editing App.svelte.
        $registry = $this->targetBaseDir . '/' . $sourceDir . '/screens/registry.js';
        if (!file_exists($registry)) {
            return;
        }
        $contents = (string) file_get_contents($registry);
        if (str_contains($contents, "name: 'admin'")) {
            return;
        }
        $contents = str_replace(
            "\nexport const screens = [",
            "\nimport Admin from './Admin.svelte';\n\nexport const screens = [",
            $contents
        );
        $contents = str_replace(
            "export const screens = [\n",
            "export const screens = [\n    { name: 'admin', label: 'Admin', component: Admin, admin: true },\n",
            $contents
        );
        if (!$this->skipWrite('frontend/screens/registry.js')) {
            file_put_contents($registry, $contents);
        }
    }

    /**
     * Write the shared Svelte components, and the tests that render them.
     *
     * These are the files `create:crud`'s generated screen imports, and the
     * reason the SPA generator can now produce a screen worth keeping rather
     * than a demo: a table that sorts and pages against the framework's own
     * `ApiListResponse::paginated()` envelope, a pager, a confirmation dialog
     * that is not `window.confirm()`, a form field that renders the control a
     * column's *type* calls for, and a translation lookup.
     *
     * **Each ships with its test.** The framework's own JS suite is
     * `node --test` and has no Svelte compiler; a scaffolded project has Vitest
     * and `@testing-library/svelte` already. So the components are tested where
     * they run, in every generated project, rather than nowhere — and the same
     * lever `create:component` pulls when it writes a test beside a component.
     *
     * @param string                $sourceDir Front-end source root, relative
     * @param array<string, string> $tokens    Shared SPA stub tokens
     */
    private function scaffoldSpaComponents(string $sourceDir, array $tokens): void
    {
        $this->mkdir($sourceDir . '/components');
        $this->mkdir($sourceDir . '/__tests__');

        foreach (self::SPA_SHARED_COMPONENTS as $relative => $stub) {
            $this->writeShipped(
                $sourceDir . '/' . $relative,
                $this->renderStub($stub, $tokens)
            );
        }

        foreach (self::SPA_SHARED_COMPONENT_TESTS as $relative => $stub) {
            $this->writeShipped(
                $sourceDir . '/' . $relative,
                $this->renderStub($stub, $tokens)
            );
        }

        // Two rules DataTable needs. Appended rather than written: app.css is
        // the project's file and carries its theme block at the top.
        $css = $this->targetBaseDir . '/' . $sourceDir . '/app.css';
        if (is_file($css)
            && !str_contains((string) file_get_contents($css), '.table-sticky')) {
            file_put_contents(
                $css,
                "\n" . $this->renderStub('spa-app-css-tables.css', []),
                FILE_APPEND
            );
        }
    }

    /**
     * Write the front-end testing guide into the project.
     *
     * The scaffold ships a working test setup and real tests; without a guide
     * beside them the next person adds screens with no tests, because the
     * examples are not obviously extensible. It lives in the project (not only
     * in the framework docs) so it describes *this* project's runner, paths and
     * commands.
     *
     * @param array<string, string> $tokens Shared SPA stub tokens
     */
    private function scaffoldSpaTestingGuide(string $spaStack, array $tokens): void
    {
        $needsBuild = self::spaNeedsNode($spaStack);

        $tokens['runnerName'] = $needsBuild ? 'Vitest' : 'node --test';
        $tokens['testDir']    = $needsBuild ? 'frontend/__tests__' : 'tests/js';
        $tokens['coverageCommand'] = $needsBuild
            ? './dockernpm run test:coverage  # coverage report'
            : './testjs                 # there is no coverage tool without a toolchain';

        // Only the Svelte stack has components to mount.
        $tokens['componentRow'] = $spaStack === 'svelte'
            ? "| The root component (`App.svelte`) | `frontend/__tests__/App.test.js` | Vitest + @testing-library/svelte |\n"
            : '';

        $tokens['stubExample'] = $needsBuild
            ? "vi.stubGlobal('fetch', vi.fn(async () => ({\n"
                . "    ok: true, status: 200, json: async () => ({ status: 'ok' }),\n"
                . "})));\n\n"
                . "await api.get('/status');\n\n"
                . "const [url, options] = fetch.mock.calls[0];\n"
                . "expect(url).toBe('" . $tokens['apiPrefix'] . "/status');\n"
                . "expect(options.headers.apiKey).toBeDefined();"
            : "globalThis.fetch = async (url, options) => {\n"
                . "    calls.push([url, options]);\n"
                . "    return { ok: true, status: 200, json: async () => ({ status: 'ok' }) };\n"
                . "};\n\n"
                . "await api.get('/status');\n\n"
                . "assert.equal(calls[0][0], '" . $tokens['apiPrefix'] . "/status');\n"
                . "assert.ok(calls[0][1].headers.apiKey);";

        $tokens['screenExample'] = $spaStack === 'svelte'
            ? "render(Thing);\n\n"
                . "// the row the API returned is on screen…\n"
                . "await waitFor(() => expect(screen.getByText('first')).toBeTruthy());\n\n"
                . "// …and the request asked the server for one page\n"
                . "const [url] = fetch.mock.calls[0];\n"
                . "expect(url).toContain('page=1');\n"
                . "expect(url).toContain('limit=20');"
            : "const target = document.createElement('div');\n"
                . "mount(target);\n\n"
                . "// the row the API returned is on screen…\n"
                . "await waitFor(() => expect(target.textContent).toContain('first'));\n\n"
                . "// …and the request asked the server for one page\n"
                . "expect(fetch.mock.calls[0][0]).toContain('limit=20');";

        $tokens['cleanupNote'] = $needsBuild
            ? 'The scaffolded tests do it in `afterEach` with `vi.unstubAllGlobals()`.'
            : 'The scaffolded tests restore the original `fetch` in `afterEach`.';

        $this->writeFile('docs/FRONTEND_TESTING.md', $this->renderStub('spa-testing-guide.md', $tokens));
    }

    /**
     * Sources, build config, dependencies and Vitest wiring for a Vite stack.
     *
     * @param array<string, string> $tokens
     */
    private function scaffoldSpaBuildStack(string $spaStack, string $sourceDir, array $tokens, string $uiSystem = 'plain-css'): void
    {
        $this->mkdir($sourceDir . '/__tests__');
        $this->writeFile('vite.config.js',   $this->renderStub('spa-vite.config.js', $tokens));
        $this->writeFile('vitest.config.js', $this->renderStub('spa-vitest.config.js', $tokens));
        $this->writeFile(
            $sourceDir . '/__tests__/api.test.js',
            $this->renderStub('spa-api-client.test.js', $tokens)
        );

        if ($spaStack === 'svelte') {
            $this->writeFile('svelte.config.js',         $this->renderStub('spa-svelte.config.js', $tokens));
            $this->writeFile($sourceDir . '/main.js',    $this->renderStub('spa-svelte-main.js', $tokens));
            $this->writeFile($sourceDir . '/App.svelte', $this->renderStub('spa-svelte-app.svelte', $tokens));
            $this->writeFile($sourceDir . '/app.css',    $this->renderStub('spa-app.css', $tokens));
            $this->installSpaUiCss($uiSystem, $sourceDir);
            // daisyUI's palette is derived from the server-rendered theme by
            // scripts/build-theme.mjs, which runs from prebuild/predev — off the
            // request path, and re-derived whenever the CSS is rebuilt anyway.
            $this->mkdir('scripts');
            $this->writeFile(
                'scripts/build-theme.mjs',
                $this->renderStub('spa-build-theme.mjs', $this->spaThemeTokens($uiSystem, $sourceDir))
            );
            // A placeholder so `@import "./theme.css"` resolves before the first
            // build; the generator overwrites it with the real palette.
            $this->writeFile(
                $sourceDir . '/theme.css',
                "/* Generated by scripts/build-theme.mjs on every build.\n"
                . " * This placeholder exists so the stylesheet resolves before the\n"
                . " * first build; run `npm run build` to derive the real palette. */\n"
            );
            $this->writeFile(
                $sourceDir . '/__tests__/App.test.js',
                $this->renderStub('spa-svelte-app.test.js', $tokens)
            );
        } else {
            $this->writeFile($sourceDir . '/main.js', $this->renderStub('spa-vanilla-main.js', $tokens));
            $this->writeFile($sourceDir . '/app.css', $this->getSpaPlainCss());
            $this->writeFile(
                $sourceDir . '/__tests__/main.test.js',
                $this->renderStub('spa-vanilla-main.test.js', $tokens)
            );
        }

        $this->ensureSpaPackageJson($spaStack, $tokens);
        $this->writeExecutable('testjs',    $this->renderStub('spa-testjs', $tokens + ['testCommand' => 'npm test --']));
        $this->writeExecutable('dockernpm', $this->renderStub('dockernpm', $tokens));
    }

    /**
     * Sources and zero-dependency tests for the build-less stack.
     *
     * @param array<string, string> $tokens
     */
    private function scaffoldSpaBuildlessStack(string $sourceDir, array $tokens): void
    {
        $this->mkdir('tests/js');
        $this->writeFile($sourceDir . '/main.js', $this->renderStub('spa-vanilla-main.js', $tokens));
        $this->writeFile($this->webRoot . '/assets/css/app.css', $this->getSpaPlainCss());
        $this->writeFile('tests/js/api.test.js', $this->renderStub('spa-api-client.node-test.js', $tokens));

        // A package.json with no dependencies at all — it exists so Node treats
        // the .js files as ES modules (the same modules the browser loads) and
        // so `npm test` has something to run.
        $this->ensureSpaPackageJson('vanilla', $tokens);
        $this->writeExecutable('testjs', $this->renderStub('spa-testjs', $tokens + [
            'testCommand' => 'node --test tests/js/*.test.js',
        ]));
    }

    /**
     * Serve the shell for SPA page requests.
     *
     * A pure SPA answers every non-file, non-API GET with the shell so client
     * routing works on a refresh or a deep link. A hybrid app keeps the MVC
     * front controller in charge and mounts the SPA under /app only.
     */
    private function scaffoldSpaRouting(
        string $appStyle,
        string $shellFile,
        array $mvcPrefixes = [],
        array $features = []
    ): void
    {
        if ($appStyle === 'spa') {
            // Even a SPA-first project keeps server-rendered areas: the login
            // screens, the admin CRUD and the OAuth endpoints are all scaffolded
            // as MVC controllers. Those paths stay with the front controller;
            // everything else is a client-side route and gets the shell. The
            // list is not guesswork — init generated exactly these wirings.
            // The document root itself is a directory, so the catch-all rule
            // below (guarded by !-d) never fires for "/". Without this the site
            // root would serve the MVC index.php instead of the SPA.
            $rules = "DirectoryIndex $shellFile index.php\n"
                . "RewriteEngine On\n"
                . self::commonRewriteRules($features)
                . "# Server-rendered areas scaffolded by init stay with the front controller.\n"
                . "RewriteCond %{REQUEST_FILENAME} !-f\n"
                . "RewriteCond %{REQUEST_FILENAME} !-d\n"
                . 'RewriteRule ^(' . implode('|', $mvcPrefixes) . ")(/.*)?$ index.php?r=\$1\$2 [QSA,L]\n"
                . "# Every other page request renders the SPA shell, so client-side\n"
                . "# routes survive a refresh or a deep link.\n"
                . "RewriteCond %{REQUEST_FILENAME} !-f\n"
                . "RewriteCond %{REQUEST_FILENAME} !-d\n"
                . "RewriteRule ^(.*)$ $shellFile [L]\n";

            $this->writeFile($this->webRoot . '/.htaccess', $rules);
            return;
        }

        if ($appStyle === 'hybrid') {
            $rules = "RewriteEngine On\n"
                . self::commonRewriteRules($features)
                . "# SPA mounted under /app — client-side routes fall through to the shell.\n"
                . "RewriteCond %{REQUEST_FILENAME} !-f\n"
                . "RewriteCond %{REQUEST_FILENAME} !-d\n"
                . "RewriteRule ^app(/.*)?$ $shellFile [L]\n"
                . "# Everything else stays with the MVC front controller.\n"
                . "RewriteRule ^$ index.php [L]\n"
                . "RewriteCond %{REQUEST_FILENAME} !-f\n"
                . "RewriteCond %{REQUEST_FILENAME} !-d\n"
                . "RewriteRule ^(.*)$ index.php?r=\$1 [QSA,L]\n";
        }

        $this->writeFile($this->webRoot . '/.htaccess', $rules);
    }

    /**
     * Paths that must keep reaching the MVC front controller in a SPA project.
     *
     * Everything init scaffolds as a server-rendered controller belongs here —
     * the API, plus whichever feature wirings were generated. Anything missing
     * from this list would be swallowed by the SPA shell.
     *
     * @param  list<string> $features Enabled framework features
     * @return list<string>
     */
    public static function mvcRoutePrefixes(array $features): array
    {
        // Always scaffolded by init, regardless of feature selection.
        $prefixes = [
            'api', 'health', 'logs', 'users', 'settings', 'dashboard',
            'services', 'organizations', 'emails',
            // Reached from a mail or a landing-page form, never from the SPA itself.
            'mailinglist',
            // The cookie banner's settings and consent trail, fetched by pf-consent.js.
            'cookieconsent',
        ];

        if (in_array('auth', $features, true)) {
            array_push($prefixes, 'login', 'logout', 'register', 'account', 'token');
        }
        if (in_array('authserver', $features, true)) {
            array_push($prefixes, 'oauth', 'permissions', 'roles');
        }
        if (in_array('queue', $features, true)) {
            $prefixes[] = 'queue';
        }
        if (in_array('devpanel', $features, true)) {
            $prefixes[] = 'devpanel';
        }

        return array_values(array_unique($prefixes));
    }

    /**
     * The SPA build output is committed; the dev server's hot file is not.
     *
     * `www/assets/spa/` used to be ignored outright, as build output usually is. But
     * **nothing in a deploy builds it**: the scaffolded deploy is `git fetch`,
     * `git reset --hard`, `composer install`, `migrate`. So an ignored bundle is a
     * production site with no front end at all — the same failure the API document had,
     * with a larger blast radius, and just as invisible locally where the files are on
     * disk and everything works.
     *
     * An application that would rather build on the server puts the line back in its own
     * `.gitignore` and adds the build to its deploy. Committing is the default because it
     * is the one that works with the deploy this framework actually scaffolds.
     *
     * **`.vite/hot` stays ignored, and that part is load-bearing.** `npm run dev` writes
     * this machine's dev-server origin into it, and the shell switches to loading modules
     * from whatever it says. Committed, it would point every visitor's browser at a
     * developer's laptop. `.vite/manifest.json` beside it is the opposite — production
     * reads it to emit the content-hashed filenames — so the rule names the one file
     * rather than the directory.
     *
     * `node_modules/` used to be added here, which meant only a SPA project had a rule
     * for it — see {@see scaffoldGitignore()}, which now owns it for every project.
     */
    private function scaffoldSpaGitignore(bool $needsBuild): void
    {
        if (!$needsBuild || $this->skipWrite('.gitignore')) {
            return;
        }

        $line     = $this->webRoot . '/' . self::SPA_BUILD_DIR . '/.vite/hot';
        $path     = $this->targetBaseDir . '/.gitignore';
        $existing = file_exists($path) ? (string) file_get_contents($path) : '';

        if (!str_contains($existing, $line)) {
            file_put_contents(
                $path,
                "\n# Front end\n"
                . "# The build output under " . $this->webRoot . '/' . self::SPA_BUILD_DIR
                . "/ IS committed: no deploy step builds it.\n"
                . "# This one file is not — it carries the dev server's origin.\n"
                . $line . "\n",
                FILE_APPEND
            );
        }
    }

    /** Minimal stylesheet for the stacks that do not pull in Tailwind. */
    private function getSpaPlainCss(): string
    {
        return <<<CSS
/* Baseline styles for the SPA shell. Replace with your own design system. */
:root { color-scheme: light dark; }
body {
    margin: 0;
    font-family: system-ui, -apple-system, "Segoe UI", sans-serif;
    line-height: 1.5;
}
#app { max-width: 48rem; margin: 3rem auto; padding: 0 1rem; }
.status { padding: 0.75rem 1rem; border-radius: 0.5rem; }
.status-ok { background: #e6f6ec; color: #14532d; }
.status-error { background: #fdeaea; color: #7f1d1d; }
CSS;
    }

    /**
     * Write a file and mark it executable (helper scripts).
     */
    private function writeExecutable(string $path, string $content): void
    {
        $this->writeFile($path, $content);
        @chmod($this->targetBaseDir . '/' . $path, 0755);
    }

    /**
     * Create or extend package.json with the front-end scripts and dependencies.
     *
     * @param array<string, string> $tokens
     */
    private function ensureSpaPackageJson(string $spaStack, array $tokens): void
    {
        $path = $this->targetBaseDir . '/package.json';
        $pkg  = file_exists($path)
            ? (json_decode((string) file_get_contents($path), true) ?: [])
            : ['name' => strtolower(preg_replace('/[^a-zA-Z0-9]+/', '-', $tokens['appName'])), 'version' => '1.0.0', 'private' => true];

        $pkg = self::mergeSpaPackageJson($pkg, $spaStack);
        if (!$this->skipWrite('package.json')) {
            file_put_contents($path, json_encode($pkg, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
        }
    }

    /**
     * Merge the front-end scripts and dependencies for a stack into a
     * package.json array.
     *
     * Public + static so `project:resync` can reuse it and keep existing
     * projects aligned with what `init` writes. Existing keys are preserved:
     * only the entries this stack needs are added.
     *
     * @param  array<string, mixed> $pkg Decoded package.json (may be empty)
     * @param  string $spaStack svelte|vanilla-vite|vanilla
     * @return array<string, mixed>
     */
    public static function mergeSpaPackageJson(array $pkg, string $spaStack): array
    {
        // The build-less stack stays dependency-free on purpose. "type": module
        // is what lets Node run the very same ES modules the browser loads.
        if (!self::spaNeedsNode($spaStack)) {
            $pkg['type']    = 'module';
            $pkg['scripts'] = array_merge($pkg['scripts'] ?? [], [
                // Explicit glob rather than a directory argument: passing a
            // directory makes Node 24 try to *load* it as a module and fail.
            'test' => 'node --test tests/js/*.test.js',
            ]);
            return $pkg;
        }

        $pkg['type']    = 'module';
        $pkg['scripts'] = array_merge($pkg['scripts'] ?? [], [
            // npm runs pre<script> automatically, so the palette is re-derived
            // from the theme before every build and every dev-server start —
            // and never on a request.
            'prebuild'      => 'node scripts/build-theme.mjs',
            'predev'        => 'node scripts/build-theme.mjs',
            'theme'         => 'node scripts/build-theme.mjs',
            'dev'           => 'vite',
            'build'         => 'vite build',
            'preview'       => 'vite preview',
            'test'          => 'vitest run',
            'test:watch'    => 'vitest',
            'test:coverage' => 'vitest run --coverage',
        ]);

        $dev = array_merge($pkg['devDependencies'] ?? [], [
            'vite'   => '^7.0.0',
            'vitest' => '^3.0.0',
            'jsdom'  => '^26.0.0',
            '@vitest/coverage-v8' => '^3.0.0',
        ]);

        if ($spaStack === 'svelte') {
            $dev = array_merge($dev, [
                'svelte'                      => '^5.0.0',
                '@sveltejs/vite-plugin-svelte' => '^6.0.0',
                '@testing-library/svelte'     => '^5.2.0',
                'tailwindcss'                 => '^4.0.0',
                '@tailwindcss/vite'           => '^4.0.0',
                'daisyui'                     => '^5.0.0',
                // For `scaffold_theme` bootstrap, which ui.css imports from npm. Always
                // listed, so `project:switch-ui` needs no npm install to change system.
                'bootstrap'                   => '^5.3.0',
            ]);
        }

        ksort($dev);
        $pkg['devDependencies'] = $dev;

        return $pkg;
    }

    private function askRestApi(InputInterface $input, OutputInterface $output, mixed $helper): bool
    {
        $option = $input->getOption('rest-api');
        if ($option !== null) {
            return in_array(strtolower($option), ['y', 'yes', '1', 'true'], true);
        }
        // `--rest-api` on its own, with no value, is a yes — not a question.
        if ($input->hasParameterOption('--rest-api')) {
            return true;
        }
        $output->writeln("\n<comment>Step 2b — REST API</comment>");
        return $helper->ask($input, $output, new ConfirmationQuestion('Scaffold a REST API layer? [Y/n] ', true));
    }

    private function askWebhook(InputInterface $input, OutputInterface $output, mixed $helper): bool
    {
        $option = $input->getOption('webhook');
        if ($option !== null) {
            return in_array(strtolower($option), ['y', 'yes', '1', 'true'], true);
        }
        $output->writeln("\n<comment>Step 2c — Git webhook</comment>");
        return $helper->ask($input, $output, new ConfirmationQuestion('Generate git webhook receiver (' . $this->webRoot . '/webhook.php)? [y/N] ', false));
    }

    /**
     * @return array{0: bool, 1: string, 2: string}  [withApiDocs, apiUrl, apiColor]
     */
    private function askApiDocs(InputInterface $input, OutputInterface $output, mixed $helper, string $appName): array
    {
        $option = $input->getOption('api-docs');
        if ($option !== null) {
            // @codeCoverageIgnoreStart
            // When --api-docs is provided as a CLI option, tests use the interactive path;
            // this option-shortcut branch is never exercised in the current test suite.
            $enabled  = in_array(strtolower($option), ['y', 'yes', '1', 'true'], true);
            $apiUrl   = $input->getOption('api-url')   ?: 'https://api.example.com';
            $apiColor = $input->getOption('api-color') ?: '#4CAF50';
            return [$enabled, $apiUrl, $apiColor];
            // @codeCoverageIgnoreEnd
        }
        $output->writeln("\n<comment>Step 2d — API Documentation</comment>");
        $enabled = $helper->ask($input, $output, new ConfirmationQuestion(
            'Generate API documentation tooling (OpenAPI + RapiDoc)? [Y/n] ', true
        ));
        if (!$enabled) {
            // tests always answer 'y' (default) to api-docs prompt
            return [false, '', '']; // @codeCoverageIgnore
        }
        $defaultUrl   = 'https://api.example.com';
        $defaultColor = '#4CAF50';
        $apiUrl = $input->getOption('api-url')
            ?: $helper->ask($input, $output, new Question("Production API base URL [$defaultUrl]: ", $defaultUrl));
        $apiColor = $input->getOption('api-color')
            ?: $helper->ask($input, $output, new Question("Primary color for docs UI [$defaultColor]: ", $defaultColor));
        return [$enabled, $apiUrl, $apiColor];
    }

    /**
     * Ask whether this project caches its assets in the browser.
     *
     * Off by default, and that is the important part. A service worker is the most
     * persistent thing an application can install on a visitor's machine — it keeps
     * itself alive across reloads, so a mistake in one is not fixed by the next
     * deployment the way a mistake in a page is. Shipping one to every scaffolded
     * project by default would be handing that to people who did not ask for it.
     *
     * What it caches makes it safe to say yes to: static assets, same origin, GET
     * only. HTML is never touched, so it cannot store one visitor's page for another
     * and it cannot lock anybody out of the site.
     */
    private function askServiceWorker(InputInterface $input, OutputInterface $output, mixed $helper): bool
    {
        $option = $input->getOption('service-worker');
        if ($option !== null) {
            return in_array(strtolower((string) $option), ['y', 'yes', '1', 'true'], true);
        }

        $output->writeln("\n<comment>Step 2e — Browser asset cache</comment>");
        $output->writeln('  A service worker that caches CSS, JS, fonts and images in the browser.');
        $output->writeln('  Static assets only — HTML and API responses are never cached.');

        return (bool) $helper->ask($input, $output, new ConfirmationQuestion(
            'Install a service worker for asset caching? [y/N] ', false
        ));
    }

    /**
     * The EU cookie banner.
     *
     * Yes by default: a site that sets any analytics or marketing cookie needs it in the EU,
     * and finding out after launch is the expensive way. "No" is for a site that sets only
     * strictly necessary cookies — an internal tool, an API with an admin screen — and
     * writes `'cookie_consent' => false` into `app/app.php`, which turning it back on is a
     * matter of deleting.
     */
    private function askCookieConsent(InputInterface $input, OutputInterface $output, mixed $helper): bool
    {
        $option = $input->getOption('cookie-consent');
        if ($option !== null) {
            return !in_array(strtolower((string) $option), ['n', 'no', '0', 'false'], true);
        }

        $output->writeln("\n<comment>Step 2g — Cookie consent</comment>");
        $output->writeln('  An EU cookie banner: Accept / Reject / Customise, scripts held until allowed,');
        $output->writeln('  Google Consent Mode v2. Say no only if the site sets no analytics or marketing cookies.');

        return (bool) $helper->ask($input, $output, new ConfirmationQuestion(
            'Show an EU cookie consent banner? [Y/n] ', true
        ));
    }

    /**
     * Web push notifications.
     *
     * Asked separately from the asset cache because it is a different decision with different
     * consequences — a key pair to keep, a table, an extra dependency, and a permission prompt
     * the visitor sees — and asked *after* it because saying yes here answers that one too.
     */
    private function askPush(InputInterface $input, OutputInterface $output, mixed $helper): bool
    {
        $option = $input->getOption('push');

        if ($option !== null) {
            return in_array(strtolower((string) $option), ['y', 'yes', '1', 'true'], true);
        }

        $output->writeln("\n<comment>Step 2f — Web push notifications</comment>");
        $output->writeln('  Tell a person on their device even when the site is closed.');
        $output->writeln('  Adds a VAPID key pair, a subscriptions table, three endpoints, and a');
        $output->writeln('  prompt on signed-in pages. Turns on the service worker as well: a');
        $output->writeln('  notification is delivered to one.');

        return (bool) $helper->ask($input, $output, new ConfirmationQuestion(
            'Enable web push notifications? [y/N] ', false
        ));
    }

    /**
     * Everything push needs beyond the service worker.
     *
     * The worker can receive a notification and nothing in it can ask to show one, so the
     * browser script goes with it — and a project that answered yes to this question and got
     * four of the five parts would be a project with no subscriptions and no explanation.
     */
    private function scaffoldPush(string $appName): void
    {
        $this->writeFile($this->webRoot . '/assets/js/push.js', $this->renderStub('push-notifications.js', [
            'APP_NAME' => $appName,
        ]));
    }

    /**
     * Write the service worker and remember to register it.
     *
     * The file goes at the **web root**, not under `assets/`, and it has to: a service
     * worker's default scope is the directory it is served from, so one at
     * `assets/sw.js` could only ever see requests for `assets/…`. Its own file is the
     * only thing that decides what it is allowed to intercept.
     *
     * The cache name is derived from the application name, so two projects sharing an
     * origin — a staging path, a subdirectory install — do not share one cache and serve
     * each other's assets.
     */
    private function scaffoldServiceWorker(string $appName): void
    {
        $this->writeFile($this->webRoot . '/sw.js', $this->renderStub('service-worker.js', self::serviceWorkerValues($appName)));
    }

    /**
     * What the service worker's placeholders are filled with — here, and by `push:setup` when it
     * writes a worker for an installation that has none.
     *
     * @return array{APP_NAME: string, APP_SLUG: string, SPA_BUILD_DIR_REGEX: string}
     */
    public static function serviceWorkerValues(string $appName): array
    {
        return [
            'APP_NAME'             => $appName,
            'APP_SLUG'             => strtolower(preg_replace('/[^a-z0-9]+/i', '-', $appName) ?: 'app'),
            // The build directory only exists for a stack that builds; the pattern is
            // harmless either way, and hard-coding it keeps the worker readable.
            'SPA_BUILD_DIR_REGEX'  => str_replace('/', '\\/', self::SPA_BUILD_DIR),
        ];
    }

    /**
     * The inline script that registers the worker.
     *
     * Inline and PHP-built rather than a static file, for one reason: the URL has to be
     * right. A worker registered at `/sw.js` is wrong for an application served from a
     * subdirectory, and its scope — which is what decides the requests it sees — comes
     * from that path.
     *
     * `Document\DocumentTypes\Html::render()` stamps the CSP nonce into every inline
     * script, so this needs nothing of its own to survive a nonce policy.
     *
     * @param string $base The PHP expression that evaluates to the site's base URL, in
     *                     the scope this snippet is emitted into. `sURL` for a theme
     *                     template, which runs inside a booted application; the SPA
     *                     shell passes `$siteUrl`, its own `getUrl()` call, because it
     *                     boots nothing and `sURL` there is an undefined constant —
     *                     a fatal, and the registration never ran.
     */
    private function serviceWorkerRegistration(string $base = 'sURL'): string
    {
        // **Two sources, and the second is not redundant.** The flag answers for `init`,
        // where the theme is written (line ~589) before the worker file is (line ~657),
        // so there is nothing on disk to look at yet. The file answers for every *later*
        // command that rewrites the theme — `project:switch-ui` and `project:resync` go
        // through `installUiFramework()`, which never sets the flag.
        //
        // Without the second check `project:switch-ui` silently deleted the registration
        // from a project that still had `sw.js` sitting in its web root, leaving a worker
        // nothing installed. Found by running it against a real project and looking at
        // the served page, which is the only place the absence shows.
        if (!$this->withServiceWorker
            && !file_exists($this->targetBaseDir . '/' . $this->webRoot . '/sw.js')) {
            return '';
        }

        // **The rejection is logged, not swallowed.** The first version of this
        // discarded it, with a comment arguing that a browser which declines to
        // register is simply a browser without the cache. That was wrong, and it cost
        // a real debugging session: the framework's own policy said
        // `worker-src 'none'`, every registration was refused by CSP, and the only
        // thing that would have said so was the line this had thrown away. A refused
        // registration is a misconfiguration somebody can fix, not a status quo.
        //
        // `console.warn`, not an unhandled rejection: the message is for whoever is
        // building the site, and an uncaught error in the console reads as a broken
        // page to everybody else.
        // Inside a booted application the address carries the worker's modification time
        // (`ServiceWorker::url()`), so a deploy needs no version bumped by hand. The SPA shell
        // boots nothing and keeps the plain address.
        $address = $base === 'sURL' ? "<?php echo \\Pramnos\\Push\\ServiceWorker::url('sw.js'); ?>" : "<?php echo " . $base . "; ?>sw.js";

        return "    <script>if('serviceWorker' in navigator){addEventListener('load',"
            . "function(){navigator.serviceWorker.register('" . $address . "')"
            . ".catch(function(e){console.warn('Service worker not registered:',e);});"
            . "});}</script>\n";
    }

    private function scaffoldApiDocs(string $appName, string $namespace, string $apiUrl, string $apiColor, array $enabledFeatures = [], string $localServerUrl = '', string $defaultApiKey = '', string $supportEmail = ''): void
    {
        $this->mkdir('scripts');
        $this->mkdir($this->webRoot . '/api/docs');

        $appKey = strtolower(preg_replace('/[^a-zA-Z0-9]+/', '-', $namespace));

        // localServer (when set — e.g. the Docker environment) becomes the default
        // server in the generated docs; an empty value is ignored by the generator.
        // defaultApiKey pre-fills RapiDoc's "Authorize" api key for instant testing.
        $this->writeFile('src/Api/apidoc.json', $this->renderStub('api-doc.json', [
            'APP_NAME'        => $appName,
            'API_URL'         => rtrim($apiUrl, '/'),
            'PRIMARY_COLOR'   => $apiColor,
            'APP_KEY'         => $appKey,
            'LOCAL_SERVER'    => rtrim($localServerUrl, '/'),
            'DEFAULT_API_KEY' => $defaultApiKey,
        ]));

        // The scaffolded API controllers (Me/Session/Account/Capabilities) inherit
        // their actions from framework controllers, and the OAuth server lives on
        // the main web front controller — so apidoc (which only scans
        // src/Api/Controllers) never sees any of these endpoints. When a relevant
        // feature is enabled we pre-fill openapi-overrides.json — deep-merged over
        // the generated spec — with those paths (and, for the OAuth server, an
        // oauth2 security scheme). Otherwise we keep the empty stub.
        $hasAuth       = in_array('auth', $enabledFeatures, true);
        $hasAuthServer = in_array('authserver', $enabledFeatures, true);
        if ($hasAuth || $hasAuthServer) {
            $this->writeFile(
                'src/Api/openapi-overrides.json',
                json_encode(
                    self::buildApiOverrides($appName, $apiUrl, $hasAuth, $hasAuthServer, $localServerUrl, $supportEmail),
                    JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES
                ) . "\n"
            );
        } else {
            $this->writeFile('src/Api/openapi-overrides.json', $this->renderStub('openapi-overrides.json', [
                'APP_NAME' => $appName,
            ]));
        }

        $scriptSrc = $this->scaffoldingDir . '/scripts/apidoc-to-openapi.cjs';
        if (file_exists($scriptSrc)) {
            $this->writeFile('scripts/apidoc-to-openapi.cjs', (string) file_get_contents($scriptSrc));
        }

        $this->writeFile('scripts/doc.sh', $this->renderStub('doc.sh', []));
        $docShPath = $this->targetBaseDir . '/scripts/doc.sh';
        if (file_exists($docShPath)) {
            chmod($docShPath, 0755);
        }

        $this->ensurePackageJsonApiScripts($namespace);

        /*
         * The API document and its viewer are **committed**, not ignored.
         *
         * They used to be appended to `.gitignore` as "generated output", and the result
         * was `/api/openapi.json` and `/api/docs/` answering **403 on every live site the
         * scaffold has ever made**. Nobody sees it locally, because both files are on disk
         * and both work; it is only wrong on the server, where nobody is reading the API
         * documentation of their own application.
         *
         * Neither is build output in the sense that word usually carries. The document is
         * written by a CLI command that a deploy does not run — a deploy is
         * `git reset --hard`, `composer install`, `migrate` — and the viewer is a static
         * page with a `<script src>` to a CDN and a `spec-url` to its sibling. There is
         * nothing to build and nothing machine-specific in either. **A file that is not in
         * the commit is a file production does not have.**
         *
         * What keeps a committed artefact honest is a test that fails when it has drifted
         * from the routes, not an ignore rule; the generated `.gitignore` says so.
         */
    }

    /**
     * Build the openapi-overrides.json payload that documents the OAuth2 server.
     *
     * The overrides are deep-merged over the auto-generated OpenAPI spec by
     * scripts/apidoc-to-openapi.cjs, so this only has to contribute the pieces
     * apidoc cannot infer: an oauth2 security scheme (which drives RapiDoc's
     * "Authorize" button) and the machine OAuth endpoints. Scopes come from the
     * framework Scopes registry so the docs stay in sync with what the server
     * actually grants. Endpoint URLs are derived from the API base URL's origin;
     * adjust them in the generated file if the auth server is hosted elsewhere.
     *
     * @return array<string, mixed>
     */
    /**
     * Build the openapi-overrides.json payload documenting the feature-scaffolded
     * API controllers' endpoints (whose actions are inherited from framework
     * controllers, so apidoc can't see them). Public + static so `project:resync`
     * can reuse it and keep old projects' docs in sync with `init`.
     *
     * @param string $supportEmail Developer/author email captured at init; used
     *                             as the docs support contact; no contact at all
     *                             when empty — a placeholder address would be
     *                             published in the docs.
     * @return array<string, mixed>
     */
    public static function buildApiOverrides(string $appName, string $apiUrl, bool $hasAuth, bool $hasAuthServer, string $localServerUrl = '', string $supportEmail = ''): array
    {
        // The OAuth server lives on the main web front controller at the site
        // ROOT (/oauth/*), NOT under the API base — so its URLs use the plain
        // origin (scheme://host[:port]). Prefer the local (Docker) origin when set
        // so the "Authorize" flow works during local testing; else the API host.
        $originOf = static function (string $url): string {
            $p = parse_url(rtrim($url, '/'));
            $scheme = $p['scheme'] ?? 'https';
            $host   = $p['host']   ?? 'api.example.com';
            $port   = isset($p['port']) ? ':' . $p['port'] : '';
            return "$scheme://$host$port";
        };
        $origin = $originOf($localServerUrl !== '' ? $localServerUrl : $apiUrl);

        $authorizeUrl = "$origin/oauth/authorize";
        $tokenUrl     = "$origin/oauth/token";

        // scope => description, straight from the framework registry.
        $scopes = \Pramnos\Auth\Scopes::getScopeDescriptions();

        $formToken = static function (array $properties, array $required = []): array {
            $schema = ['type' => 'object', 'properties' => $properties];
            if ($required !== []) {
                $schema['required'] = $required;
            }
            return ['required' => true, 'content' => ['application/x-www-form-urlencoded' => ['schema' => $schema]]];
        };
        $jsonResponse = static function (string $description, array $properties = []): array {
            $schema = ['type' => 'object'];
            if ($properties !== []) {
                $schema['properties'] = $properties;
            }
            return ['description' => $description, 'content' => ['application/json' => ['schema' => $schema]]];
        };

        $paths = [];

        // ── auth feature: the scaffolded /me, /session and /account wrappers ──
        // Their endpoints are inherited from framework controllers, so apidoc
        // (which scans only src/Api/Controllers) can't see them — document them
        // here instead.
        if ($hasAuth) {
            // Per-resource groups (@apiGroup) with short titles (summary) and
            // camelCase names (operationId) — matching the apidoc house style.
            $paths['/me'] = [
                'get' => [
                    'tags'        => ['Me'],
                    'operationId' => 'getMe',
                    'summary'     => 'Get',
                    'description' => "The current authenticated user's public profile.",
                    'responses'   => [
                        '200' => $jsonResponse('Current user', ['data' => ['type' => 'object']]),
                        '401' => ['description' => 'not_authenticated'],
                    ],
                ],
            ];
            $paths['/me/tokens'] = [
                'get' => [
                    'tags'        => ['Me'],
                    'operationId' => 'getMeTokens',
                    'summary'     => 'Get Tokens',
                    'description' => "The current user's active tokens.",
                    'responses'   => [
                        '200' => $jsonResponse('Active tokens', ['data' => ['type' => 'array', 'items' => ['type' => 'object']]]),
                        '401' => ['description' => 'not_authenticated'],
                    ],
                ],
            ];
            $paths['/me/tokens/{tokenid}'] = [
                'delete' => [
                    'tags'        => ['Me'],
                    'operationId' => 'deleteMeToken',
                    'summary'     => 'Revoke Token',
                    'description' => "Revoke one of the current user's tokens.",
                    'parameters'  => [
                        ['name' => 'tokenid', 'in' => 'path', 'required' => true, 'schema' => ['type' => 'integer']],
                    ],
                    'responses'   => [
                        '200' => $jsonResponse('Token revoked', ['status' => ['type' => 'string']]),
                        '400' => ['description' => 'invalid_request'],
                        '401' => ['description' => 'not_authenticated'],
                    ],
                ],
            ];
            $paths['/session/info'] = [
                'get' => [
                    'tags'        => ['Session'],
                    'operationId' => 'getSessionInfo',
                    'summary'     => 'Info',
                    'description' => 'Detailed session + user info.',
                    'responses'   => [
                        '200' => $jsonResponse('Session info'),
                        '401' => ['description' => 'Not authenticated'],
                    ],
                ],
            ];
            $paths['/session/check'] = [
                'get' => [
                    'tags'        => ['Session'],
                    'operationId' => 'getSessionCheck',
                    'summary'     => 'Check',
                    'description' => 'Is the session / token still valid?',
                    'responses'   => ['200' => $jsonResponse('Validity')],
                ],
            ];
            $paths['/session/heartbeat'] = [
                'get' => [
                    'tags'        => ['Session'],
                    'operationId' => 'sessionHeartbeat',
                    'summary'     => 'Heartbeat',
                    'description' => 'Extend session last_activity.',
                    'responses'   => ['200' => $jsonResponse('Heartbeat')],
                ],
            ];
            $paths['/session/refresh'] = [
                'post' => [
                    'tags'        => ['Session'],
                    'operationId' => 'sessionRefresh',
                    'summary'     => 'Refresh',
                    'description' => 'Extend session lifetime (session-cookie clients only).',
                    'responses'   => [
                        '200' => $jsonResponse('Refreshed'),
                        '400' => ['description' => 'Bearer clients must use the refresh_token grant'],
                    ],
                ],
            ];
            $paths['/account/login'] = [
                'post' => [
                    'tags'        => ['Account'],
                    'operationId' => 'login',
                    'summary'     => 'Login',
                    'description' => 'Authenticate with credentials (JSON) and receive a bearer access token. Send the token back in the accessToken header on subsequent requests.',
                    'security'    => [],
                    'requestBody' => [
                        'required' => true,
                        'content'  => ['application/json' => ['schema' => [
                            'type'       => 'object',
                            'required'   => ['username', 'password'],
                            'properties' => [
                                'username' => ['type' => 'string'],
                                'password' => ['type' => 'string', 'format' => 'password'],
                            ],
                        ]]],
                    ],
                    'responses' => [
                        '200' => $jsonResponse('Authenticated', [
                            'status'       => ['type' => 'string', 'example' => 'success'],
                            'access_token' => ['type' => 'string'],
                            'token_type'   => ['type' => 'string', 'example' => 'Bearer'],
                            'user'         => ['type' => 'object'],
                        ]),
                        '400' => ['description' => 'missing_credentials'],
                        '401' => ['description' => 'invalid_credentials'],
                    ],
                ],
            ];
            /*
             * The second step, documented because it is routed — and it was neither.
             * `ApiAccount::login2fa()` has always existed and the shipped SPA client has
             * always posted here; a reader of the generated API docs had no way to know.
             */
            $paths['/account/login2fa'] = [
                'post' => [
                    'tags'        => ['Account'],
                    'operationId' => 'login2fa',
                    'summary'     => 'Login — second factor',
                    'description' => 'Finish a login that answered two_factor_required. The pending login is held server-side, so only the code is sent. A wrong code leaves it pending so the user can try again.',
                    'security'    => [],
                    'requestBody' => [
                        'required' => true,
                        'content'  => ['application/json' => ['schema' => [
                            'type'       => 'object',
                            'required'   => ['code'],
                            'properties' => [
                                'code' => ['type' => 'string'],
                            ],
                        ]]],
                    ],
                    'responses' => [
                        '200' => $jsonResponse('Authenticated', [
                            'status'       => ['type' => 'string', 'example' => 'success'],
                            'access_token' => ['type' => 'string'],
                            'token_type'   => ['type' => 'string', 'example' => 'Bearer'],
                            'user'         => ['type' => 'object'],
                        ]),
                        '400' => ['description' => 'missing_code'],
                        '401' => ['description' => 'invalid_code'],
                        '429' => ['description' => 'too_many_attempts — carries retry_after'],
                    ],
                ],
            ];
            $paths['/account/logout'] = [
                'post' => [
                    'tags'        => ['Account'],
                    'operationId' => 'logout',
                    'summary'     => 'Logout',
                    'description' => 'Revoke the presented access token (accessToken header).',
                    'responses'   => ['200' => $jsonResponse('Logged out', ['status' => ['type' => 'string']])],
                ],
            ];

            /*
             * Passkeys. Two calls per ceremony, and the order is the whole contract:
             * the challenge issued by the first is held server-side and consumed by the
             * second, so neither half means anything alone. Saying so here is what stops
             * a reader from posting an assertion to /passkey/login and wondering why the
             * answer is `no_ceremony`.
             */
            $ceremonyBody = [
                'required' => true,
                'content'  => ['application/json' => ['schema' => [
                    'type'        => 'object',
                    'description' => 'The credential as serialised by the framework\'s WebAuthn client — base64url id, rawId and response. Built by lib/webauthn.js; not something to assemble by hand.',
                ]]],
            ];

            $paths['/passkey/loginOptions'] = [
                'post' => [
                    'tags'        => ['Passkey'],
                    'operationId' => 'passkeyLoginOptions',
                    'summary'     => 'Passkey sign-in — request options',
                    'description' => 'Start a passwordless sign-in. With a username the ceremony is pinned to that account; without one it is usernameless (discoverable credentials) and the authenticator decides who is signing in. The issued challenge is held server-side for the verify call.',
                    'security'    => [],
                    'requestBody' => [
                        'required' => false,
                        'content'  => ['application/json' => ['schema' => [
                            'type'       => 'object',
                            'properties' => ['username' => ['type' => 'string']],
                        ]]],
                    ],
                    'responses' => [
                        '200' => $jsonResponse('Request options', ['options' => ['type' => 'object']]),
                    ],
                ],
            ];
            $paths['/passkey/login'] = [
                'post' => [
                    'tags'        => ['Passkey'],
                    'operationId' => 'passkeyLogin',
                    'summary'     => 'Passkey sign-in — verify',
                    'description' => 'Verify the authenticator\'s assertion and, on success, issue a bearer token — the same envelope /account/login returns, so a client stores it with the same code. Requires a ceremony started by /passkey/loginOptions.',
                    'security'    => [],
                    'requestBody' => $ceremonyBody,
                    'responses'   => [
                        '200' => $jsonResponse('Authenticated', [
                            'status'       => ['type' => 'string', 'example' => 'success'],
                            'access_token' => ['type' => 'string'],
                            'token_type'   => ['type' => 'string', 'example' => 'Bearer'],
                            'user'         => ['type' => 'object'],
                        ]),
                        '400' => ['description' => 'no_ceremony — nothing was started, or it was already consumed'],
                        '401' => ['description' => 'authentication_failed'],
                    ],
                ],
            ];
            $paths['/passkey/registerOptions'] = [
                'post' => [
                    'tags'        => ['Passkey'],
                    'operationId' => 'passkeyRegisterOptions',
                    'summary'     => 'Add a passkey — creation options',
                    'description' => 'Start enrolling a passkey for the authenticated caller. The optional label is what the passkey will be listed as.',
                    'requestBody' => [
                        'required' => false,
                        'content'  => ['application/json' => ['schema' => [
                            'type'       => 'object',
                            'properties' => ['label' => ['type' => 'string']],
                        ]]],
                    ],
                    'responses' => [
                        '200' => $jsonResponse('Creation options', ['options' => ['type' => 'object']]),
                        '401' => ['description' => 'unauthorized'],
                    ],
                ],
            ];
            $paths['/passkey/register'] = [
                'post' => [
                    'tags'        => ['Passkey'],
                    'operationId' => 'passkeyRegister',
                    'summary'     => 'Add a passkey — verify',
                    'description' => 'Verify the attestation and store the credential against the authenticated caller.',
                    'requestBody' => $ceremonyBody,
                    'responses'   => [
                        '200' => $jsonResponse('Stored', [
                            'status'     => ['type' => 'string', 'example' => 'ok'],
                            'credential' => ['type' => 'object'],
                        ]),
                        '400' => ['description' => 'no_ceremony / registration_failed'],
                        '401' => ['description' => 'unauthorized'],
                    ],
                ],
            ];
            $paths['/passkey/list'] = [
                'get' => [
                    'tags'        => ['Passkey'],
                    'operationId' => 'passkeyList',
                    'summary'     => 'List passkeys',
                    'description' => 'The authenticated caller\'s active passkeys.',
                    'responses'   => [
                        '200' => $jsonResponse('Passkeys', ['passkeys' => ['type' => 'array', 'items' => ['type' => 'object']]]),
                        '401' => ['description' => 'unauthorized'],
                    ],
                ],
            ];
            $paths['/passkey/rename'] = [
                'post' => [
                    'tags'        => ['Passkey'],
                    'operationId' => 'passkeyRename',
                    'summary'     => 'Rename a passkey',
                    'description' => 'Rename one of the caller\'s passkeys. A passkey belonging to somebody else answers not_found, not forbidden — the caller has no way to learn it exists.',
                    'requestBody' => [
                        'required' => true,
                        'content'  => ['application/json' => ['schema' => [
                            'type'       => 'object',
                            'required'   => ['id', 'name'],
                            'properties' => [
                                'id'   => ['type' => 'integer'],
                                'name' => ['type' => 'string'],
                            ],
                        ]]],
                    ],
                    'responses' => [
                        '200' => $jsonResponse('Renamed', ['status' => ['type' => 'string', 'example' => 'ok']]),
                        '400' => ['description' => 'invalid_request'],
                        '401' => ['description' => 'unauthorized'],
                        '404' => ['description' => 'not_found'],
                    ],
                ],
            ];
            $paths['/passkey/revoke'] = [
                'post' => [
                    'tags'        => ['Passkey'],
                    'operationId' => 'passkeyRevoke',
                    'summary'     => 'Revoke a passkey',
                    'description' => 'Revoke one of the caller\'s passkeys. Revoking the last one leaves the account on its password, so a client that hides the password form should check what is left first.',
                    'requestBody' => [
                        'required' => true,
                        'content'  => ['application/json' => ['schema' => [
                            'type'       => 'object',
                            'required'   => ['id'],
                            'properties' => ['id' => ['type' => 'integer']],
                        ]]],
                    ],
                    'responses' => [
                        '200' => $jsonResponse('Revoked', ['status' => ['type' => 'string', 'example' => 'ok']]),
                        '400' => ['description' => 'invalid_request'],
                        '401' => ['description' => 'unauthorized'],
                        '404' => ['description' => 'not_found'],
                    ],
                ],
            ];
        }

        // ── authserver feature: OAuth2 endpoints + capability sync ──
        if ($hasAuthServer) {
            // The OAuth server lives on the web front controller at the site ROOT
            // (/oauth/*), NOT under the API base (/api/<version>). So each OAuth
            // path carries its own `servers` override pointing at the root origin,
            // so the docs list them AND "Try it" targets the correct URL. Local
            // (Docker) first so it is the default; production second.
            $oauthServers = [];
            if ($localServerUrl !== '') {
                $oauthServers[] = ['url' => $originOf($localServerUrl), 'description' => 'Local development (Docker)'];
            }
            $oauthServers[] = ['url' => $originOf($apiUrl), 'description' => 'Authorization server'];

            $paths['/oauth/token'] = [
                'servers' => $oauthServers,
                'post'    => [
                    'tags'        => ['OAuth2'],
                    'operationId' => 'oauthToken',
                    'summary'     => 'Token',
                    'description' => 'OAuth2 token endpoint (RFC 6749). Lives at the site root, not under the API base. Accepts application/x-www-form-urlencoded; the client authenticates via credentials in the body or the Authorization header.',
                    'security'    => [],
                    'requestBody' => $formToken([
                        'grant_type'    => ['type' => 'string', 'example' => 'client_credentials', 'description' => 'authorization_code | client_credentials | refresh_token | urn:ietf:params:oauth:grant-type:device_code'],
                        'client_id'     => ['type' => 'string'],
                        'client_secret' => ['type' => 'string'],
                        'code'          => ['type' => 'string', 'description' => 'Authorization code (authorization_code grant)'],
                        'redirect_uri'  => ['type' => 'string'],
                        'refresh_token' => ['type' => 'string'],
                        'scope'         => ['type' => 'string'],
                    ], ['grant_type']),
                    'responses' => [
                        '200' => $jsonResponse('Token issued', [
                            'access_token'  => ['type' => 'string'],
                            'token_type'    => ['type' => 'string', 'example' => 'Bearer'],
                            'expires_in'    => ['type' => 'integer'],
                            'refresh_token' => ['type' => 'string'],
                            'scope'         => ['type' => 'string'],
                            'id_token'      => ['type' => 'string', 'description' => 'Present when the openid scope is granted'],
                        ]),
                        '400' => ['description' => 'invalid_request / invalid_grant'],
                        '401' => ['description' => 'invalid_client'],
                    ],
                ],
            ];
            $paths['/oauth/userinfo'] = [
                'servers' => $oauthServers,
                'get'     => [
                    'tags'        => ['OAuth2'],
                    'operationId' => 'oauthUserinfo',
                    'summary'     => 'UserInfo',
                    'description' => 'OpenID Connect UserInfo. Requires a Bearer access token carrying the openid scope.',
                    'security'    => [['OAuth2' => ['openid', 'profile', 'email']]],
                    'responses'   => [
                        '200' => $jsonResponse('User claims'),
                        '401' => ['description' => 'invalid_token'],
                    ],
                ],
            ];
            $paths['/oauth/introspect'] = [
                'servers' => $oauthServers,
                'post'    => [
                    'tags'        => ['OAuth2'],
                    'operationId' => 'oauthIntrospect',
                    'summary'     => 'Introspect',
                    'description' => 'Token introspection (RFC 7662). Requires client authentication; form-encoded.',
                    'requestBody' => $formToken(['token' => ['type' => 'string']], ['token']),
                    'responses'   => [
                        '200' => $jsonResponse('Introspection result', ['active' => ['type' => 'boolean']]),
                        '401' => ['description' => 'invalid_client'],
                    ],
                ],
            ];
            $paths['/oauth/revoke'] = [
                'servers' => $oauthServers,
                'post'    => [
                    'tags'        => ['OAuth2'],
                    'operationId' => 'oauthRevoke',
                    'summary'     => 'Revoke',
                    'description' => 'Token revocation (RFC 7009); form-encoded. The client authenticates as at the token endpoint, and revokes only its own tokens.',
                    'requestBody' => $formToken(['token' => ['type' => 'string'], 'token_type_hint' => ['type' => 'string']], ['token']),
                    'responses'   => [
                        '200' => $jsonResponse('Token revoked', ['success' => ['type' => 'boolean']]),
                        '400' => ['description' => 'invalid_request, or unauthorized_client for another client\'s token'],
                        '401' => ['description' => 'invalid_client'],
                    ],
                ],
            ];
            $paths['/oauth/deviceauthorization'] = [
                'servers' => $oauthServers,
                'post'    => [
                    'tags'        => ['OAuth2'],
                    'operationId' => 'oauthDeviceAuthorization',
                    'summary'     => 'Device Authorization',
                    'description' => 'Device authorization (RFC 8628); form-encoded.',
                    'requestBody' => $formToken([
                        'client_id' => ['type' => 'string'],
                        'scope'     => ['type' => 'string'],
                    ]),
                    'responses' => [
                        '200' => $jsonResponse('Device and user codes', [
                            'device_code'      => ['type' => 'string'],
                            'user_code'        => ['type' => 'string'],
                            'verification_uri' => ['type' => 'string'],
                            'expires_in'       => ['type' => 'integer'],
                            'interval'         => ['type' => 'integer'],
                        ]),
                    ],
                ],
            ];
        }

        // ── authserver: what an application declares, and what a user may do in it ──
        // Both authenticate with the calling application's own client credentials, not the API key.
        if ($hasAuthServer) {
            $clientAuth = 'Authenticates with the calling application\'s own client credentials: HTTP Basic (client_id:client_secret) or client_id and client_secret as form fields. No API key.';
            $sync = [
                'tags'        => ['Capabilities'],
                'summary'     => 'Sync',
                'description' => 'Declare the resources, scopes and ABAC condition keys this application understands. An unchanged manifest answers status "unchanged"; anything no longer declared is deactivated, never deleted. PUT is accepted as well as POST. ' . $clientAuth,
                'security'    => [],
                'requestBody' => ['required' => true, 'content' => ['application/json' => ['schema' => ['type' => 'object', 'properties' => [
                    'resources'  => ['type' => 'object', 'description' => 'name => {description, scopes: {scope => description}}'],
                    'conditions' => ['type' => 'object', 'description' => 'key => {value_type, description}'],
                ]]]]],
                'responses'   => [
                    '200' => $jsonResponse('Synced, or unchanged', [
                        'status'      => ['type' => 'string', 'example' => 'synced'],
                        'resources'   => ['type' => 'integer'],
                        'scopes'      => ['type' => 'integer'],
                        'conditions'  => ['type' => 'integer'],
                        'deactivated' => ['type' => 'integer'],
                    ]),
                    '400' => ['description' => 'Malformed manifest'],
                    '401' => ['description' => 'Bad client credentials'],
                    '403' => ['description' => 'The clientId in the path is not the authenticated client'],
                ],
            ];
            $paths['/capabilities/sync'] = ['post' => $sync + ['operationId' => 'capabilitiesSync']];
            $paths['/capabilities/sync/{clientId}'] = ['post' => $sync + [
                'operationId' => 'capabilitiesSyncClient',
                'parameters'  => [['name' => 'clientId', 'in' => 'path', 'required' => true, 'schema' => ['type' => 'string'], 'description' => 'Must be the authenticated client']],
            ]];
            $paths['/permissions'] = [
                'get' => [
                    'tags'        => ['Permissions'],
                    'operationId' => 'permissionsIndex',
                    'summary'     => 'For a user',
                    'description' => 'What a user may do in the calling application: the grants are resolved here rather than carried in the token, so revoking one takes effect at the next call. ' . $clientAuth,
                    'security'    => [],
                    'parameters'  => [
                        ['name' => 'user_id', 'in' => 'query', 'required' => true, 'schema' => ['type' => 'integer']],
                        ['name' => 'client_id', 'in' => 'query', 'required' => false, 'schema' => ['type' => 'string']],
                        ['name' => 'organization_id', 'in' => 'query', 'required' => false, 'schema' => ['type' => 'integer']],
                    ],
                    'responses'   => [
                        '200' => $jsonResponse('The user\'s permissions in this application'),
                        '401' => ['description' => 'Bad client credentials'],
                    ],
                ],
            ];
        }

        $overrides = [
            '_comment' => 'Optional manual overrides deep-merged over the auto-generated OpenAPI spec.',
            '_usage'   => 'Endpoints for the scaffolded API controllers were pre-filled from the enabled features (their actions are inherited from framework controllers, so apidoc cannot see them). Adjust or extend as needed; for OAuth, update the oauth URLs if the authorization server is hosted on a different host than the API.',
            // A contact only with a real address: a placeholder would be published in the docs.
            'info' => $supportEmail !== '' ? ['contact' => ['name' => "$appName Support", 'email' => $supportEmail]] : (object) [],
            'paths'      => $paths,
            'components' => [
                'schemas' => (object) [],
            ],
        ];

        // The OAuth2 security scheme (and the global security requirement that
        // drives RapiDoc's "Authorize" button) only make sense with the server.
        if ($hasAuthServer) {
            $overrides['security'] = [
                ['OAuth2' => array_keys($scopes)],
            ];
            $overrides['components']['securitySchemes'] = [
                'OAuth2' => [
                    'type'        => 'oauth2',
                    'description' => 'OAuth2 / OpenID Connect authorization server for this application.',
                    'flows'       => [
                        'authorizationCode' => [
                            'authorizationUrl' => $authorizeUrl,
                            'tokenUrl'         => $tokenUrl,
                            'refreshUrl'       => $tokenUrl,
                            'scopes'           => $scopes,
                        ],
                        'clientCredentials' => [
                            'tokenUrl' => $tokenUrl,
                            'scopes'   => $scopes,
                        ],
                    ],
                ],
            ];
        }

        return $overrides;
    }

    private function ensurePackageJsonApiScripts(string $namespace): void
    {
        $pkgPath = $this->targetBaseDir . '/package.json';
        if (file_exists($pkgPath)) {
            // no package.json in the scaffolded temp dir during tests
            $pkg = json_decode((string) file_get_contents($pkgPath), true) ?: []; // @codeCoverageIgnore
        } else {
            $pkg = [
                'name'        => strtolower(preg_replace('/[^a-zA-Z0-9]+/', '-', $namespace)),
                'version'     => '1.0.0',
                'private'     => true,
                'description' => 'Node tooling for ' . $namespace,
            ];
        }
        $pkg = self::mergeApiDocsPackageJson($pkg);
        if (!$this->skipWrite('package.json')) {
            file_put_contents($pkgPath, json_encode($pkg, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
        }
    }

    /**
     * Merge the API-docs npm scripts + dev-dependencies into a package.json array.
     *
     * Single source of truth shared by `init` (first scaffold) and
     * `project:resync` (refresh an existing project), so the two never drift.
     * Existing keys are preserved; only the API-docs entries are added/updated.
     *
     * @param array<string, mixed> $pkg Decoded package.json (may be empty)
     * @return array<string, mixed>
     */
    public static function mergeApiDocsPackageJson(array $pkg): array
    {
        $pkg['scripts'] = array_merge($pkg['scripts'] ?? [], [
            'openapi:generate' => 'node scripts/apidoc-to-openapi.cjs',
            'docs:build'       => 'npm run openapi:generate',
            // Wrapper: runs docs:build inside the Docker container by default, or
            // on the host with `bash scripts/doc.sh --host`.
            'docs'             => 'bash scripts/doc.sh',
        ]);
        // No viewer package: RapiDoc and Scalar both load from a CDN, pinned in the page.
        return $pkg;
    }

    /**
     * Creates www/webhook.php and adds WEBHOOK_SECRET to .env.example.
     *
     * The generated file loads `.env` through the framework's own `loadDotenv()` helper
     * (symfony/dotenv), and uses WebhookHandler
     * for HMAC verification — exactly as the `project:git-webhook` command produces.
     */
    private function scaffoldWebhookWiring(string $cliName): void
    {
        $content = <<<PHP
<?php

/**
 * Git webhook receiver.
 *
 * Point your GitHub / Bitbucket webhook at:
 *   https://yourapp.example.com/webhook.php
 *
 * Set WEBHOOK_SECRET in .env to match the secret configured in your webhook provider.
 */

define('ROOT', dirname(__DIR__));
require ROOT . '/vendor/autoload.php';

// The framework's own helper, autoloaded by the line above. `\\Dotenv\\Dotenv` is
// vlucas/phpdotenv, which neither this project nor the framework requires — calling it
// here was a fatal on the first delivery, recorded by the provider as a 500 and by nobody
// else. What the framework ships is symfony/dotenv, wrapped in this.
loadDotenv(ROOT);

/*
 * The PHP binary to deploy with, not whatever `php` happens to be.
 *
 * On a multi-version host the unversioned `php` is the *system* default, which can be
 * years older than the one serving the site — and composer inherits it through its own
 * `#!/usr/bin/env php`, so `composer install` refuses to run before anything else does.
 *
 * `PHP_BINARY` here is php-fpm's, which cannot run a script, so the version it reports is
 * used to name the CLI beside it. Falls back to plain `php` on a host that has only one.
 */
\$phpBinary = 'php' . PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION;
if (!is_executable('/usr/bin/' . \$phpBinary)) {
    \$phpBinary = PHP_SAPI === 'cli' ? PHP_BINARY : 'php';
}

\$handler = new \\Pramnos\\Webhook\\WebhookHandler(
    secret:     \$_ENV['WEBHOOK_SECRET'] ?? '',
    repoDir:    ROOT,
    logChannel: 'webhook',
);

\$handler->onBranch('main', [
    'git fetch --all',
    'git reset --hard origin/main',
    'composer install --no-dev --optimize-autoloader',
    // An explicit binary, not `php`. On a multi-version host the unversioned one is
    // the system default — which can be old enough that composer, inheriting it
    // through its own `#!/usr/bin/env php`, refuses to run at all.
    \$phpBinary . ' {$cliName} migrate',
]);

// Add more branches as needed:
// \$handler->onBranch('develop', [
//     'git fetch --all',
//     'git reset --hard origin/develop',
// ]);

\$handler->handle();
PHP;

        $this->writeFile($this->webRoot . '/webhook.php', $content);

        // Append WEBHOOK_SECRET to .env.example if it exists
        $envExample = $this->targetBaseDir . '/.env.example';
        if (file_exists($envExample)) {
            // @codeCoverageIgnoreStart
            // .env.example is not scaffolded into the temp dir during tests, so
            // this branch is never entered in the unit test suite.
            $envContents = (string) file_get_contents($envExample);
            if (!str_contains($envContents, 'WEBHOOK_SECRET') && !$this->skipWrite('.env.example')) {
                file_put_contents($envExample, "\n# Git webhook HMAC secret\nWEBHOOK_SECRET=\n", FILE_APPEND);
            }
            // @codeCoverageIgnoreEnd
        }
    }

    private function scaffoldRestApi(string $namespace, array $enabledFeatures = []): void
    {
        $this->mkdir('src/Api/Controllers');

        // Default API controllers (thin wrappers over framework Auth controllers)
        // + their route registrations, gated by the enabled features.
        $routeBlock = $this->scaffoldApiControllers($namespace, $enabledFeatures);
        if (trim($routeBlock) === '') {
            // No auth-related features: leave a working commented example. The API
            // Router executes closures (not [Class, 'method'] arrays), so the
            // example instantiates the controller and calls the action directly.
            $routeBlock = "        // Example:\n"
                . "        // \$r->get('/hello', function () {\n"
                . "        //     return (new \\{$namespace}\\Api\\Controllers\\HelloController(\$this))->index();\n"
                . "        // });";
        }

        $routesStub = <<<'ROUTES'
<?php
declare(strict_types=1);

// API routes — included by Api::_executeCore() with $this bound to the Api instance.
// Return value of this file is the dispatched response (passed back to the caller).

$router     = new \Pramnos\Routing\Router($this);
$newRequest = new \Pramnos\Http\Request();

$router->group(
    // Version prefix from the APIVERSION constant (set from app.php 'api_version'),
    // so routing and version checks share one source of truth.
    ['prefix' => '/' . (defined('APIVERSION') ? APIVERSION : '1.0')],
    function (\Pramnos\Routing\Router $r): void {
{{ routes }}
    }
);

return $router->dispatch($newRequest);
ROUTES;

        if (in_array('authserver', $enabledFeatures, true)) {
            $controllers = '\\' . $namespace . '\\Api\\Controllers\\';
            $routeBlock .= <<<AUTHSERVER


        // An application declares its resources, scopes and condition keys, with its own client
        // credentials. PUT too; the sync is idempotent. A clientId in the path must be the caller.
        foreach (['post', 'put'] as \$method) {
            \$r->\$method('/capabilities/sync', function () {
                return (new {$controllers}Capabilities(\$this))->sync();
            });
            \$r->\$method('/capabilities/sync/{clientId}', function (\$clientId) {
                return (new {$controllers}Capabilities(\$this))->sync(\$clientId);
            });
        }
        // An application asks what a user may do in it, with its own client credentials.
        \$r->get('/permissions', function () {
            return (new {$controllers}InternalPermissions(\$this))->index();
        });
AUTHSERVER;
        }

        $this->writeFile(
            'src/Api/routes.php',
            str_replace('{{ routes }}', $routeBlock, $routesStub)
        );

        $apiClass = <<<PHP
<?php
namespace $namespace;

class Api extends \\Pramnos\\Application\\Api
{
    // Add app-specific API behaviour here.
}
PHP;
        $this->writeFile('src/Api.php', $apiClass);

        $apiIndex = <<<PHP
<?php
define('ROOT', dirname(dirname(__DIR__)));
define('SP', 1);
require ROOT . '/vendor/autoload.php';

\$app = new \\$namespace\\Api();
\$app->init();
\$app->exec();
echo \$app->render();
PHP;
        $this->mkdir($this->webRoot . '/api');
        $this->writeFile($this->webRoot . '/api/index.php', $apiIndex);

        /**
         * The API directory needs the Authorization passthrough of its own.
         *
         * The web root's `.htaccess` sets `HTTP_AUTHORIZATION` from the request
         * header, but rewriting is per-directory: a request under `/api/` is
         * rewritten again here, in a new pass, and the environment variable the
         * outer pass set does not survive it. So Apache handed PHP-FPM no
         * Authorization header for anything under `/api/` — which is every
         * endpoint that authenticates with a bearer token or with client
         * credentials, in the one place an API client is most likely to send one.
         *
         * It failed as `invalid_client` / `Client credentials required`, which
         * reads as wrong credentials rather than as credentials that never
         * arrived — so the obvious next step is to re-check the secret, and that
         * never helps.
         */
        $apiHtaccess = "RewriteEngine On\n"
            . "\n# Apache does not hand the Authorization header to PHP-FPM or CGI on its\n"
            . "# own, and the web root's copy of this rule does not carry into this\n"
            . "# directory's rewrite pass.\n"
            . "RewriteCond %{HTTP:Authorization} .\n"
            . "RewriteRule .* - [E=HTTP_AUTHORIZATION:%{HTTP:Authorization}]\n\n"
            . "RewriteRule ^\$ index.php [L]\n"
            . "RewriteCond %{REQUEST_FILENAME} !-f\n"
            . "RewriteCond %{REQUEST_FILENAME} !-d\n"
            . "RewriteRule ^(.*)\$ index.php?r=\$1 [QSA,L]\n";
        $this->writeFile($this->webRoot . '/api/.htaccess', $apiHtaccess);
    }

    /**
     * Scaffold default API controllers as thin wrappers over framework Auth
     * controllers, gated by the enabled features, and return the PHP source for
     * their route registrations (to be injected into src/Api/routes.php).
     *
     * The routes use closures that instantiate the controller and call the action
     * directly — the API Router executes closures, and this targets the app's
     * Api\Controllers namespace explicitly (getController() resolves the web
     * Controllers namespace, not Api\Controllers).
     *
     * @param list<string> $features
     */
    private function scaffoldApiControllers(string $namespace, array $features): string
    {
        $fqcn = static fn(string $class): string => '\\' . $namespace . '\\Api\\Controllers\\' . $class;
        $lines = [];

        // The SPA's first screen calls this; it is public on purpose, so the
        // front end can show that the backend is reachable before anyone signs in.
        if ($this->spaStatusEndpoint) {
            $status = $fqcn('Status');
            $lines[] = "        // Public status snapshot — used by the SPA's first screen";
            $lines[] = "        \$r->get('/status', function () {";
            $lines[] = "            return (new {$status}(\$this))->display();";
            $lines[] = "        });";
            $lines[] = "";
        }

        // The translation catalogue, for the SPA. Public for the same reason as the
        // status endpoint and one more: the sign-in screen needs its labels, and it
        // renders before there is anybody to authenticate.
        if ($this->spaLanguageEndpoint) {
            $language = $fqcn('LanguageController');
            $lines[] = "        // Translation catalogue — the SPA's client for Pramnos\\Translator\\Language";
            $lines[] = "        \$r->get('/language', function () {";
            $lines[] = "            return (new {$language}())->show();";
            $lines[] = "        });";
            $lines[] = "";
        }

        // The help pages as JSON — the site's to anybody, the administration's to its
        // administrators — for a front end that draws its own pages.
        if (in_array('help', $features, true)) {
            $lines[] = "        // Help pages: GET /help, /help/page?p=, /help/screen?screen=";
            $lines[] = "        \\Pramnos\\Assist\\HelpApi::routes(\$r);";
            $lines[] = "";
        }

        // The signed-in person's notifications as JSON, for the SPA's bell.
        if (in_array('auth', $features, true)) {
            $lines[] = "        // Notifications: GET /notifications, /notifications/count, POST /notifications/read, /readall";
            $lines[] = "        \\Pramnos\\Notification\\FeedApi::routes(\$r);";
            $lines[] = "";
            // The account's own pages, for an app: sessions, password, profile, export, deletion.
            $lines[] = "        // Account: /me/sessions, /me/password, /me/profile, /me/photo, /me/export, /me/delete, /me/applications, /me/devices";
            $lines[] = "        \\Pramnos\\Auth\\Controllers\\AccountApi::routes(\$r);";
            $lines[] = "";
        }

        // The conversations, for a client that is not the administration's page — a desktop or
        // mobile application, a SPA: the screen's actions with the API's credentials.
        if (in_array('conversations', $features, true)) {
            $lines[] = "        // Conversations: GET /conversations/{action}/{id}, POST for a write";
            $lines[] = "        \\Pramnos\\Conversations\\ConversationsApi::routes(\$r);";
            $lines[] = "";
        }

        // Realtime channels authorized for a client signed in with a token: an app, a SPA.
        if (in_array('broadcasting', $features, true)) {
            $lines[] = "        // Realtime: POST /broadcasting/auth — a Pusher client's authEndpoint";
            $lines[] = "        \\Pramnos\\Broadcasting\\BroadcastingApi::routes(\$r);";
            $lines[] = "";
        }

        // The assistant's conversations, for the SPA's chat screens (scaffolded with `llm`).
        if (in_array('llm', $features, true)) {
            $lines[] = "        // Assistant: /chat, /chat/{id}, /chat/routines, /chat/skills, …";
            $lines[] = "        \\Pramnos\\Llm\\Chat\\Api\\Routes::register(\$r);";
            $lines[] = "";
        }

        // The organisations a person manages, for an app or a SPA.
        if (in_array('authserver', $features, true)) {
            $lines[] = "        // Organisations: /organizations, /organizations/{id}, POST …/{id}/add|remove|giverole|takerole|withdraw";
            $lines[] = "        \\Pramnos\\Application\\Api\\OrganizationApi::routes(\$r);";
            $lines[] = "";
        }

        // The metrics and the to-do list are not features: an application turns them on when it
        // declares metrics or installs the to-dos, and their API with them. Offered beside the
        // framework's other routes, not in an API that has none yet (it shows its example).
        if ($lines !== []) {
            $lines[] = "        // Metrics and goals, once the application declares metrics: /metrics, /metrics/goals";
            $lines[] = "        // \\Pramnos\\Metrics\\MetricsApi::routes(\$r);";
            $lines[] = "        // The to-do list, once its migration has run: /todos";
            $lines[] = "        // \\Pramnos\\Todos\\TodosApi::routes(\$r);";
            $lines[] = "        // The administration's screens, for a SPA of a part of it — opt in: an administrator's";
            $lines[] = "        // token then reaches them too. /admin/rules, /admin/segments, … (or only some: ['rules'])";
            $lines[] = "        // \\Pramnos\\Application\\Api\\AdminApi::routes(\$r);";
            $lines[] = "";
        }

        // A record's history as JSON, for the SPA's HistoryPanel.
        if (in_array('changelog', $features, true)) {
            $lines[] = "        // History: GET /history?entity=&itemid=";
            $lines[] = "        \\Pramnos\\Changelog\\HistoryApi::routes(\$r);";
            $lines[] = "";
        }

        if (in_array('authserver', $features, true)) {
            /*
             * The Model Context Protocol endpoint.
             *
             * Scaffolded with `authserver` rather than with `auth`, because it is only reachable
             * with an access token this installation issued — an application that authenticates
             * people but issues nobody a token has no caller for it.
             *
             * It serves nothing until the application registers a tool:
             * `PublicRegistry::add(new \Pramnos\Mcp\Tools\SearchTool())`. An address that
             * exists and offers an empty list is the right default — enabling an endpoint should
             * not also decide what it exposes.
             */
            $this->writeApiWrapper(
                $namespace,
                'Mcp',
                '\\Pramnos\\Mcp\\Controllers\\McpController',
                'Model Context Protocol endpoint — JSON-RPC over POST, authenticated with an '
                . 'access token, serving the tools this application has offered publicly.'
            );

            $lines[] = "        // Model Context Protocol — JSON-RPC in, JSON-RPC out";
            $lines[] = "        \$r->post('/mcp', function () {";
            $lines[] = "            return (new " . $fqcn('Mcp') . "(\$this))->display();";
            $lines[] = "        });";
            $lines[] = "";
        }

        if (in_array('auth', $features, true)) {
            $this->writeApiWrapper(
                $namespace,
                'Session',
                '\\Pramnos\\Auth\\Controllers\\Session',
                'Session API — current session state (check / info / heartbeat / refresh).'
            );
            $this->writeApiWrapper(
                $namespace,
                'Me',
                '\\Pramnos\\Auth\\Controllers\\Me',
                'Me API — the current authenticated user: profile + personal token management.'
            );
            $this->writeApiWrapper(
                $namespace,
                'Account',
                '\\Pramnos\\Auth\\Controllers\\ApiAccount',
                'Account API — token-based auth (login issues a bearer token; logout revokes it). JSON-only, distinct from the web Account controller.'
            );
            $this->writeApiWrapper(
                $namespace,
                'Passkey',
                '\\Pramnos\\Auth\\Controllers\\ApiPasskey',
                'Passkey API — passwordless sign-in and passkey management. Sign-in issues a bearer token, exactly as /account/login does.'
            );
            $this->writeApiWrapper(
                $namespace,
                'Admin',
                '\\Pramnos\\Auth\\Controllers\\ApiAdmin',
                'Administration API — read-only user list, log viewer and dashboard summary for the admin screen. Each action is permission-checked separately.'
            );

            $me      = $fqcn('Me');
            $session = $fqcn('Session');
            $account = $fqcn('Account');
            $admin   = $fqcn('Admin');
            $passkey = $fqcn('Passkey');

            $lines[] = "        // Current authenticated user (profile + personal tokens)";
            $lines[] = "        \$r->get('/me', function () {";
            $lines[] = "            return (new {$me}(\$this))->display();";
            $lines[] = "        });";
            $lines[] = "        \$r->get('/me/tokens', function () {";
            $lines[] = "            return (new {$me}(\$this))->tokens();";
            $lines[] = "        });";
            $lines[] = "        \$r->delete('/me/tokens/{tokenid}', function (\$tokenid) {";
            $lines[] = "            return (new {$me}(\$this))->deleteTokens(\$tokenid);";
            $lines[] = "        });";
            $lines[] = "";
            $lines[] = "        // Session state";
            $lines[] = "        \$r->get('/session/info', function () {";
            $lines[] = "            return (new {$session}(\$this))->info();";
            $lines[] = "        });";
            $lines[] = "        \$r->get('/session/check', function () {";
            $lines[] = "            return (new {$session}(\$this))->check();";
            $lines[] = "        });";
            $lines[] = "        \$r->get('/session/heartbeat', function () {";
            $lines[] = "            return (new {$session}(\$this))->heartbeat();";
            $lines[] = "        });";
            $lines[] = "        \$r->post('/session/refresh', function () {";
            $lines[] = "            return (new {$session}(\$this))->refresh();";
            $lines[] = "        });";
            $lines[] = "";
            $lines[] = "        // Administration — read-only lists for an admin screen";
            $lines[] = "        \$r->get('/admin/summary', function () {";
            $lines[] = "            return (new {$admin}(\$this))->summary();";
            $lines[] = "        });";
            $lines[] = "        \$r->get('/admin/users', function () {";
            $lines[] = "            return (new {$admin}(\$this))->users();";
            $lines[] = "        });";
            $lines[] = "        \$r->get('/admin/logs', function () {";
            $lines[] = "            return (new {$admin}(\$this))->logs();";
            $lines[] = "        });";
            $lines[] = "        // Cross-entity search — sources declared in app/search.php";
            $lines[] = "        \$r->get('/admin/search', function () {";
            $lines[] = "            return (new {$admin}(\$this))->search();";
            $lines[] = "        });";
            $lines[] = "";
            $lines[] = "        // Account — token-based auth (login issues a bearer token)";
            $lines[] = "        \$r->post('/account/login', function () {";
            $lines[] = "            return (new {$account}(\$this))->login();";
            $lines[] = "        });";
            /*
             * The second step of a two-factor sign-in, and it was the missing one.
             *
             * `ApiAccount` has always registered the action — `addaction(['login',
             * 'login2fa', 'logout'])` — and the shipped client has always called it:
             * `loginTwoFactor()` posts to `/account/login2fa`. Only the route was absent,
             * so a user with two-factor enabled could not sign in to a scaffolded SPA at
             * all: the password was accepted, the API answered `two_factor_required`, the
             * client asked for the code as designed, and posting it hit a 404.
             *
             * Three places have to agree on this name — the controller, the client and
             * this generator — and the generator was the one that did not.
             */
            $lines[] = "        \$r->post('/account/login2fa', function () {";
            $lines[] = "            return (new {$account}(\$this))->login2fa();";
            $lines[] = "        });";
            $lines[] = "        \$r->post('/account/logout', function () {";
            $lines[] = "            return (new {$account}(\$this))->logout();";
            $lines[] = "        });";
            $lines[] = "";
            /*
             * Passkeys, the same treatment /account/login2fa got.
             *
             * The ceremony endpoints have always existed and the shipped WebAuthn client
             * has always been able to drive them — but only over the session cookie, from
             * a server-rendered page. A SPA had the controller, the client and no routes,
             * so the one authentication method that needs no password was the one it could
             * not offer.
             *
             * `/passkey/login` answers with a bearer token rather than a session, which is
             * why it is ApiPasskey and not the web controller behind these.
             */
            $lines[] = "        // Passkeys — passwordless sign-in (issues a bearer token) + management";
            $lines[] = "        \$r->post('/passkey/loginOptions', function () {";
            $lines[] = "            return (new {$passkey}(\$this))->loginOptions();";
            $lines[] = "        });";
            $lines[] = "        \$r->post('/passkey/login', function () {";
            $lines[] = "            return (new {$passkey}(\$this))->login();";
            $lines[] = "        });";
            $lines[] = "        \$r->post('/passkey/registerOptions', function () {";
            $lines[] = "            return (new {$passkey}(\$this))->registerOptions();";
            $lines[] = "        });";
            $lines[] = "        \$r->post('/passkey/register', function () {";
            $lines[] = "            return (new {$passkey}(\$this))->register();";
            $lines[] = "        });";
            $lines[] = "        \$r->get('/passkey/list', function () {";
            $lines[] = "            return (new {$passkey}(\$this))->list();";
            $lines[] = "        });";
            $lines[] = "        \$r->post('/passkey/rename', function () {";
            $lines[] = "            return (new {$passkey}(\$this))->rename();";
            $lines[] = "        });";
            $lines[] = "        \$r->post('/passkey/revoke', function () {";
            $lines[] = "            return (new {$passkey}(\$this))->revoke();";
            $lines[] = "        });";
        }

        if (in_array('authserver', $features, true)) {
            $this->writeApiWrapper(
                $namespace,
                'Capabilities',
                '\\Pramnos\\Auth\\Controllers\\Capabilities',
                'Capabilities API — OAuth client capability sync.'
            );
            // Routed outside the version prefix — see scaffoldRestApi().
            $this->writeApiWrapper(
                $namespace,
                'InternalPermissions',
                '\\Pramnos\\Auth\\Controllers\\InternalPermissions',
                'Internal permissions API — what a user may do in the calling application.'
            );
        }

        return implode("\n", $lines);
    }

    /**
     * Write one thin API-controller wrapper: a class in the app's
     * Api\Controllers namespace that extends a framework controller, so the app
     * inherits its behaviour and can override actions in place.
     */
    private function writeApiWrapper(string $namespace, string $class, string $baseFqcn, string $summary): void
    {
        $content = "<?php\n\n"
            . "declare(strict_types=1);\n\n"
            . "namespace {$namespace}\\Api\\Controllers;\n\n"
            . "/**\n"
            . " * {$summary}\n"
            . " *\n"
            . " * Thin wrapper over {$baseFqcn}. Override any action to customise the\n"
            . " * JSON payload for this application.\n"
            . " */\n"
            . "class {$class} extends {$baseFqcn}\n"
            . "{\n"
            . "}\n";
        $this->writeFile("src/Api/Controllers/{$class}.php", $content);
    }

    /**
     * Write a settings file that reads its secrets from the environment.
     *
     * This used to interpolate the values, so `app/config/settings.php` was committed
     * with the database password in plain text and `'development' => true` — and a real
     * scaffolded project was found in exactly that state. `.gitignore` has always
     * covered `/.env`, and nothing was in it.
     *
     * So the file is now the same for every checkout and the values come from `.env`,
     * which is not. Three details are deliberate:
     *
     * - **`envvar()`, not `env()`.** The confusingly-named `env()` reads *constants*;
     *   `envvar()` reads `getenv()`, `$_ENV` and `$_SERVER`, and parses `true`/`false`
     *   into booleans — which `'development'` needs, because `'false'` is truthy.
     * - **Non-secret defaults are inline; the password's default is empty.** A clone
     *   with no `.env` still knows which host and database to try, which makes the
     *   failure "authentication failed" rather than "no such database" — and no
     *   committed file ever carries a real credential.
     * - **`dirname(__DIR__, 2)`, not `ROOT`.** The file is read from a web request, a
     *   CLI command and a test bootstrap, and this way it does not care whether any of
     *   them defined the constant yet.
     *
     * A real environment variable wins over `.env`: Symfony's Dotenv does not overwrite
     * what is already set, so a platform that injects `DB_PASSWORD` needs no file.
     *
     * @param string $nameVar Which env key holds the database name — the test settings
     *                        point at a different database on the same server.
     */
    private function scaffoldSettings(string $path, string $type, string $host, string $name, string $user, string $pass, string $prefix, bool $dev, string $cacheSystem = 'none', string $nameVar = 'APP_DB_NAME'): void
    {
        $realType      = ($type === 'timescaledb') ? 'postgresql' : $type;
        $timescaleFlag = ($type === 'timescaledb') ? "\n        'timescale' => true," : '';

        $cacheConfig = '';
        if ($cacheSystem !== 'none') {
            /*
             * Through `envvar()`, like every other value in this file.
             *
             * `'hostname' => 'cache'` is the Docker Compose service name, written literally.
             * On any host that is not that Compose file the connection fails — and the cache
             * layer falls back to the file driver without raising anything, so the
             * application is simply slower, for ever. The only place it is stated is one line
             * of `health:check`: `Running on file, configured for redis`.
             *
             * The Compose name stays as the default, so development keeps working with no
             * `.env` at all.
             */
            $port    = ($cacheSystem === 'redis') ? 6379 : 11211;
            $hostVar = ($cacheSystem === 'redis') ? 'APP_REDIS_HOST' : 'APP_MEMCACHED_HOST';
            $portVar = ($cacheSystem === 'redis') ? 'APP_REDIS_PORT' : 'APP_MEMCACHED_PORT';

            $cacheConfig = "\n    'cache' => [\n"
                . "        'method'   => envvar('APP_CACHE_METHOD', '$cacheSystem'),\n"
                . "        'hostname' => envvar('$hostVar', 'cache'),\n"
                . "        'port'     => (int) envvar('$portVar', $port),\n"
                . "    ],";
        }

        // The test settings are never the development environment: the suite asserts
        // behaviour, and debug output in the middle of it is noise at best.
        $development = $dev
            ? "envvar('APP_DEBUG', false)"
            : 'false';

        $content = <<<PHP
<?php

/**
 * Connection and environment settings.
 *
 * **Values live in `.env`, which is not committed.** This file is the same in every
 * checkout; the credentials, the database name and the debug flag are not. Copy
 * `.env.example` to `.env` and fill it in, or run `<cli> project:setup`.
 *
 * A real environment variable takes precedence over `.env`, so a host that injects
 * `DB_PASSWORD` itself needs no file at all.
 *
 * The defaults below are the non-secret ones only. `DB_PASSWORD` has no default on
 * purpose: a missing `.env` should fail to authenticate, not fall back to something.
 */

loadDotenv(dirname(__DIR__, 2));

return [
    'database' => [
        'type'     => envvar('APP_DB_TYPE', '$realType'),
        'hostname' => envvar('APP_DB_HOST', '$host'),
        'database' => envvar('$nameVar', '$name'),
        'user'     => envvar('APP_DB_USER', '$user'),
        'password' => (string) envvar('APP_DB_PASSWORD', ''),
        'prefix'   => (string) envvar('APP_DB_PREFIX', '$prefix'),$timescaleFlag
    ],
    'dbsettings'  => true,
    'language'    => 'en',
    'development' => $development,
    'forcessl'    => false,$cacheConfig
];

PHP;
        $this->writeFile($path, $content);
    }

    /**
     * Write `.env` (this machine's values) and `.env.example` (the shape of them).
     *
     * `.env` is in `.gitignore` and always was; what changed is that it now carries
     * something worth keeping out of the repository. `.env.example` is committed and is
     * the answer to "I have just cloned this, what do I need?" — it lists every key
     * with its non-secret value filled in and the secrets blank, so a diff of the two
     * is the list of things a new checkout has to be told.
     *
     * `APP_DEBUG` differs between them on purpose: `true` in the `.env` init writes,
     * because init is setting up a development machine, and `false` in the example,
     * because the next place that file is copied might not be one.
     *
     * @param list<string> $extra Additional `KEY=value` lines (the MySQL root password)
     */
    /**
     * The `.env` keys the cache block reads, or none when there is no cache.
     *
     * The Compose service name is the default in both files: development works with no
     * `.env` change, and a deployment that is not Compose has a key to set rather than a
     * literal to find in `settings.php`.
     *
     * @param  string $cacheSystem 'redis', 'memcached' or 'none'
     * @return array<string, array{0: string, 1: string}>
     */
    private static function cacheEnvKeys(string $cacheSystem): array
    {
        if ($cacheSystem === 'none') {
            return [];
        }

        $port   = $cacheSystem === 'redis' ? '6379' : '11211';
        $prefix = $cacheSystem === 'redis' ? 'APP_REDIS' : 'APP_MEMCACHED';

        return [
            'APP_CACHE_METHOD'   => [$cacheSystem, $cacheSystem],
            $prefix . '_HOST'    => ['cache', 'cache'],
            $prefix . '_PORT'    => [$port, $port],
        ];
    }

    private function scaffoldEnvFiles(
        string $dbType, string $dbHost, string $dbName, string $dbUser, string $dbPass,
        string $dbPrefix, array $extra = [], bool $useDocker = false
    ): void {
        $realType = ($dbType === 'timescaledb') ? 'postgresql' : $dbType;

        $header = "# Local environment. NOT committed — see .gitignore.\n"
            . "# .env.example is the committed copy of this file's shape.\n"
            . "# A real environment variable set by the host wins over anything here.\n\n";

        // **`APP_DB_*`, not `DB_*`.** The bare names are the convention, and they are
        // also the ones a hosting image, a CI runner or a sibling container is most
        // likely to have set already — for a different database. Since a real
        // environment variable deliberately wins over `.env`, that collision connects
        // the application to somebody else's database and says nothing.
        //
        // Not a hypothesis: this framework's own dev container exports `DB_HOST`,
        // `DB_USER` and `DB_NAME`, and the first run of the scaffolding tests after
        // this change read `pramnos_test` out of a project configured for
        // `my_auto_app_db`. If it can happen inside the repository that introduced the
        // convention, it can happen on a host.
        /*
         * `APP_URL` is the site's public root, and it is here rather than only in
         * `app.php` because the process that needs it cannot infer it.
         *
         * `sURL` is the *script's* base — `dirname(SCRIPT_NAME)` — so in a request served
         * by `www/api/index.php` it is `https://site/api/`, and an asset built on it is a
         * 404 that is nevertheless absolute and well-formed, so every "is this fetchable"
         * guard passes it. And from cron there is no `SERVER_NAME` at all, so a scheduled
         * job putting a public URL in an email has nothing to build one from.
         *
         * `\Pramnos\Http\SiteUrl` prefers this value and falls back to the request;
         * `health:check` reports `site_url` as degraded until it is set.
         *
         * Blank rather than guessed. A development URL written here would be copied to
         * production by the first person who copies `.env`, and a wrong absolute URL is
         * accepted by everything and fetched by something — which is the failure this
         * whole key exists to prevent. Blank means the web falls back to the request and
         * the health check says what is missing.
         */
        $lines = [
            'APP_DEBUG'        => ['true', 'false'],
            'APP_URL'          => ['', 'https://example.com/'],
            'APP_DB_TYPE'      => [$realType, $realType],
            'APP_DB_HOST'      => [$dbHost, $dbHost],
            'APP_DB_NAME'      => [$dbName, $dbName],
            'APP_DB_TEST_NAME' => [$dbName . '_test', $dbName . '_test'],
            'APP_DB_USER'      => [$dbUser, $dbUser],
            'APP_DB_PASSWORD'  => [$dbPass, ''],
            'APP_DB_PREFIX'    => [$dbPrefix, $dbPrefix],
        ];

        $env     = $header;
        $example = "# Copy to .env and fill in the blanks, or run project:setup.\n"
            . "# Every key the application reads is listed here; the blank ones are the\n"
            . "# secrets, which is why this file can be committed and .env cannot.\n\n";

        foreach ($lines as $key => [$real, $sample]) {
            $env     .= "$key=$real\n";
            $example .= "$key=$sample\n";
        }

        foreach ($extra as $key => [$real, $sample]) {
            $env     .= "$key=$real\n";
            $example .= "$key=$sample\n";
        }

        // The host user ids belong in **both** files, and they are the one pair whose
        // example value is a guess rather than a blank. docker-compose defaults them to
        // 1000 when unset, which is the first non-root user on a Debian host and wrong
        // on plenty of others — and getting it wrong means everything the container
        // writes into the bind mount is owned by somebody who is not you. So the
        // example carries 1000 and says how to find your own; `project:setup` fills in
        // the real pair without asking.
        if ($useDocker) {
            $note = "\n# Host user ids, so files the container writes into the bind mount\n"
                . "# (vendor/, node_modules/, var/logs) belong to you and not to root.\n";
            $env     .= $note;
            $example .= $note . "# Yours: `id -u` and `id -g`. project:setup fills these in.\n";

            foreach (self::hostUserIds() as $key => $value) {
                $env     .= "$key=$value\n";
                $example .= "$key=1000\n";
            }
        }

        // Appended rather than written: ensureHostUserEnv() may already have put the
        // host user ids here, and docker-compose needs both sets in the one file.
        $path     = $this->targetBaseDir . '/.env';
        $existing = file_exists($path) ? (string) file_get_contents($path) : '';

        if (!$this->skipWrite('.env')) {
            file_put_contents($path, $existing === '' ? $env : $existing . "\n" . $env);
        }

        $this->writeFile('.env.example', $example);
    }

    /**
     * Scaffold the theme. header/footer include only layout-critical assets
     * (bootstrap CSS+JS for the bootstrap theme). All other libraries are
     * registered in Application::registerVendorLibraries() and enqueued
     * per-page by controllers via addScript()/addStyle().
     */
    /**
     * The name this project's themes are declared under.
     *
     * Named after the application rather than `light`/`dark`, because daisyUI already
     * ships those two: a project overriding them by name can no longer put its own
     * beside theirs, and every consumer of a theme name — the toggle, the pre-paint
     * script, `data-theme` in the markup — has to agree with the palette file. This is
     * where they agree.
     */
    private function paletteSlug(string $appName): string
    {
        $slug = strtolower((string) preg_replace('/[^a-z0-9]+/i', '-', $appName));
        $slug = trim($slug, '-');

        return $slug === '' ? 'app' : $slug;
    }

    /**
     * The project's palette, and the generated forms of it.
     *
     * One file — `app/themes/theme.css`, in the format daisyUI's theme generator emits — and
     * everything else derived from it: plain custom properties for a build without
     * npm, JSON for a SPA's own components. Before this, a project's colours lived
     * wherever its UI system kept them, which for an application with a
     * server-rendered side and a SPA meant the same palette written twice and drifting
     * apart in whichever theme nobody develops in.
     *
     * The theme is named after the application rather than "light"/"dark", because
     * daisyUI already ships those two and a project overriding them by name can no
     * longer put its own beside theirs.
     *
     * @see \Pramnos\Theme\ThemeTokens
     * @see \Pramnos\Console\Commands\ThemeBuild
     */
    private function scaffoldPalette(string $appName): void
    {
        $existing = $this->targetBaseDir . '/app/themes/theme.css';

        /*
         * **A palette that exists is the project's, and is never rewritten.**
         *
         * This is reached twice: from `init`, which refuses to run over an existing
         * application, and from `installUiFramework()` — `project:switch-ui`, a command
         * whose whole job is to be run against a live project. It used to write the
         * scaffold's template unconditionally and then derive the tokens *from the
         * template*, so switching UI framework replaced a project's colours with the
         * framework's default blue and renamed both its themes. Nothing said so: the
         * command reports the files it installed, and the palette is one of them.
         *
         * Deriving from `$css` is the other half. Reading the project's file and then
         * generating from the template would leave `theme-tokens.css` describing a
         * palette that is not the one on disk — the same failure, one file along.
         */
        if (is_file($existing)) {
            $css = (string) file_get_contents($existing);
        } else {
            $source = $this->scaffoldingDir . '/theme.css';
            if (!file_exists($source)) {
                // scaffolding/theme.css ships with the package
                return; // @codeCoverageIgnore
            }

            $slug = $this->paletteSlug($appName);
            $css  = (string) file_get_contents($source);
            // The two theme names, so a project's themes are its own rather than a
            // generic pair every scaffolded project shares.
            $css = str_replace(['name: "app";', 'name: "app-dark";'], [
                'name: "' . $slug . '";',
                'name: "' . $slug . '-dark";',
            ], $css);

            $this->writeFile('app/themes/theme.css', $css);
        }

        // Generated here rather than left for the developer to run: a project whose
        // stylesheet references tokens no file declares renders in black and white,
        // and "run theme:build" is not discoverable from that symptom.
        $themes = \Pramnos\Theme\ThemeTokens::parse($css);
        if ($themes === []) {
            // A palette that declares nothing readable. Leaving the existing outputs
            // alone is the safe answer — overwriting them with the empty string would
            // turn an unparsable file into a colourless site, and `theme:build` is the
            // command that reports the problem properly.
            return;
        }

        $this->writeFile(
            $this->webRoot . '/assets/css/theme-tokens.css',
            \Pramnos\Theme\ThemeTokens::toCss($themes)
        );
        $this->writeFile(
            $this->webRoot . '/assets/theme-tokens.json',
            \Pramnos\Theme\ThemeTokens::toJson($themes)
        );
    }

    /**
     * Re-install a scaffolding UI framework into an existing project (in place).
     *
     * Public entry point used by the project:switch-ui command so a project can
     * flip between plain-css / bootstrap / tailwind. Rewrites the theme chrome
     * (app/themes/default: theme.html.php, header, footer), www/assets/css/
     * style.css and the pf-*.js helpers, and pulls the CSS/JS vendor assets the
     * chosen framework needs (bootstrap / tailwind). Does NOT touch app.php —
     * the caller updates scaffold_theme and the CSP.
     *
     * @param string   $uiSystem plain-css | bootstrap | tailwind
     * @param string   $appName  Application display name (theme header).
     * @param string[] $features Enabled feature keys (nav rendering).
     * @return void
     */
    /**
     * The directory, relative to the project, that this project serves — `www`, `public`, … — for
     * a command that installs into an existing project rather than scaffolding a new one.
     */
    public function useWebRoot(string $webRoot): void
    {
        $webRoot = trim($webRoot, " \t\n\r/");
        if ($webRoot !== '') {
            $this->webRoot = $webRoot;
        }
    }

    /**
     * Write a built SPA's `ui.css` — the stylesheet of the UI system it draws with — into its
     * source directory: daisyUI for tailwind, Bootstrap and the theme's stylesheet for bootstrap,
     * the theme's stylesheet for plain-css.
     *
     * Public so `project:switch-ui` rewrites it with the system it switches to.
     *
     * @param string $uiSystem  plain-css | bootstrap | tailwind
     * @param string $sourceDir The SPA's sources, relative to the project: `frontend`
     */
    public function installSpaUiCss(string $uiSystem, string $sourceDir): void
    {
        if ($this->scaffoldingDir === '') {
            $this->scaffoldingDir = $this->resolveScaffoldingDir();
        }
        $sourceDir = trim($sourceDir, '/');
        // From the source directory back to the project root, then into the web root.
        $webRootRel = str_repeat('../', substr_count($sourceDir, '/') + 1) . $this->webRoot;
        $stub       = in_array($uiSystem, ['bootstrap', 'plain-css'], true) ? $uiSystem : 'tailwind';

        $this->writeFile($sourceDir . '/ui.css', $this->renderStub('spa-ui-' . $stub . '.css', ['webRootRel' => $webRootRel]));
    }

    public function installUiFramework(string $uiSystem, string $appName, array $features = []): void
    {
        if ($this->scaffoldingDir === '') {
            $this->scaffoldingDir = $this->resolveScaffoldingDir();
        }
        if ($this->targetBaseDir === '') {
            $this->targetBaseDir = defined('ROOT') ? ROOT : getcwd();
        }
        $this->scaffoldTheme($uiSystem, $appName, $this->loadAssetCatalog(), $features);
    }

    private function scaffoldTheme(string $uiSystem, string $appName, array $catalog = [], array $features = []): void
    {
        $themeDir = $this->scaffoldingDir . '/themes/' . $uiSystem;
        $dest     = 'app/themes/default';

        $src = $themeDir . '/theme.html.php';
        if (file_exists($src)) {
            $this->writeFile($dest . '/theme.html.php', file_get_contents($src));
        }

        $this->writeFile($dest . '/head.php', $this->themeHeadAssets($uiSystem, $catalog));
        $this->writeFile($dest . '/header.php', $this->buildThemeHeader($uiSystem, $appName, $catalog, $features));
        $this->writeFile($dest . '/footer.php', $this->buildThemeFooter($uiSystem, $appName, $catalog));
        $this->writeFile($dest . '/login.php', $this->buildThemeLoginLayout($uiSystem, $catalog));

        $cssFile = $themeDir . '/style.css';
        if (file_exists($cssFile)) {
            $this->writeFile($this->webRoot . '/assets/css/style.css', file_get_contents($cssFile));
        }
        // The framework components' styles, which a theme's style.css imports from beside it.
        if (file_exists($themeDir . '/components.css')) {
            // Recorded, so project:resync --css can tell the framework's copy from the project's.
            $this->writeShipped($this->webRoot . '/assets/css/components.css', (string) file_get_contents($themeDir . '/components.css'));
        }

        $this->scaffoldPalette($appName);

        /*
         * Every `pf-*.js`, by glob rather than by name.
         *
         * Three were listed here individually, and `pf-humancheck.js` — added later — was not
         * among them. So a scaffolded project got the markup for the proof-of-work check, the
         * server-side verification of it, and no script to solve it: the form submitted an
         * empty solution, the server refused it, and the visitor was told their browser needed
         * JavaScript. `project:resync --js` had already learned to glob for exactly this
         * reason; this is the same list, in the place that writes it first.
         */
        foreach (glob($this->scaffoldingDir . '/assets/js/pf-*.js') ?: [] as $script) {
            $this->writeFile(
                $this->webRoot . '/assets/js/' . basename($script),
                (string) file_get_contents($script)
            );
        }

        if ($uiSystem === 'bootstrap') {
            $this->ensureBootstrapAssets();
        } elseif ($uiSystem === 'tailwind') {
            $this->ensureTailwindAssets();
        } else {
            $this->ensureWebFontAssets();
        }
    }

    /**
     * The administration area's own theme — a sidebar/rail nav instead of the site theme's
     * flat top nav — for Tailwind/daisyUI and plain-css projects. `scaffoldAppConfig()` points
     * `admin.theme` at it in the same run (see `$adminThemeLine`), per the contract in
     * `docs/Pramnos_Theme_Admin_Guide.md`.
     *
     * Bootstrap is left as it was — the area keeps using the site theme — because it has no
     * rail/sidebar layout of its own yet to generate this from.
     *
     * @param string $uiSystem plain-css | bootstrap | tailwind
     */
    private function scaffoldAdminTheme(string $uiSystem): void
    {
        if (!in_array($uiSystem, ['tailwind', 'plain-css'], true)) {
            return;
        }

        $src  = $this->scaffoldingDir . '/themes/' . $uiSystem . '/admin';
        $dest = 'app/themes/admin';

        foreach (['theme.html.php', 'head.php', 'header.php', 'footer.php', 'sidebar.php'] as $file) {
            $path = $src . '/' . $file;
            if (file_exists($path)) {
                $this->writeFile($dest . '/' . $file, (string) file_get_contents($path));
            }
        }
    }

    /**
     * Vendor the plain-css theme's typeface instead of linking Google's.
     *
     * The theme wants Inter, and it used to get it with three tags pointing at
     * `fonts.googleapis.com`. In a project whose generated CSP restricts `style-src`
     * to `'self'` — which is every project this command writes — the browser refuses
     * that stylesheet outright, so the theme rendered in the fallback stack with two
     * console errors and no other sign of what happened.
     *
     * Widening the policy for two hosts is the wrong end of it. We already download
     * assets at scaffold time; a typeface is an asset. Self-hosted it is also one
     * fewer third-party request per page, one fewer dependency on somebody else's
     * uptime, and one fewer visitor IP address handed to Google — which for an
     * application under the GDPR is not a stylistic preference.
     *
     * Best-effort, like every other download here: with no network the link 404s and
     * the theme falls back to its font stack, which is what it did before anyway.
     */
    private function ensureWebFontAssets(): void
    {
        $catalog = $this->loadAssetCatalog();
        $lib     = $catalog['libraries']['inter'] ?? null;
        if ($lib === null) {
            // assets.json has an 'inter' entry
            return; // @codeCoverageIgnore
        }

        $this->downloadLibraryAssets('inter', $lib, false);
    }

    private function buildThemeHeader(string $uiSystem, string $appName, array $catalog, array $features = []): string
    {
        // NavRegistry snippet — identical for all features/themes.
        // Application::init() calls registerDefaultNavItems() which registers
        // Login/Logout/Account/Logs/OAuth items based on enabled features.
        // The header just iterates over the filtered result — no hardcoded URLs.
        $navSetup = <<<'PHP'
    <?php
    $_navUser     = \Pramnos\User\User::getCurrentUser() ?: null;
    $_navFeatures = \Pramnos\Application\Application::currentInstance()?->applicationInfo['features'] ?? [];
    $_nav         = \Pramnos\Application\NavRegistry::getForUser($_navUser, $_navFeatures);
    ?>
PHP;

        $nav = match ($uiSystem) {
            'bootstrap' => <<<'HTML'
    <nav class="navbar navbar-expand-lg navbar-dark bg-primary">
        <div class="container">
            {{BRAND_LOGO}}
            <button class="navbar-toggler" type="button" data-bs-toggle="collapse" data-bs-target="#navbarNav">
                <span class="navbar-toggler-icon"></span>
            </button>
            <div class="collapse navbar-collapse" id="navbarNav">
                <ul class="navbar-nav me-auto">
                    <?php foreach ($_nav[\Pramnos\Application\NavSection::Main->value] ?? [] as $_item): ?>
                    <li class="nav-item"><a class="nav-link" href="<?php echo htmlspecialchars($_item->url, ENT_QUOTES, 'UTF-8'); ?>"><?php echo htmlspecialchars($_item->label, ENT_QUOTES, 'UTF-8'); ?></a></li>
                    <?php endforeach; ?>
                    <?php foreach ($_nav[\Pramnos\Application\NavSection::Feature->value] ?? [] as $_item): ?>
                    <li class="nav-item"><a class="nav-link" href="<?php echo htmlspecialchars($_item->url, ENT_QUOTES, 'UTF-8'); ?>"><?php echo htmlspecialchars($_item->label, ENT_QUOTES, 'UTF-8'); ?></a></li>
                    <?php endforeach; ?>
                </ul>
                <ul class="navbar-nav ms-auto">
                    <?php foreach ($_nav[\Pramnos\Application\NavSection::User->value] ?? [] as $_item): ?>
                    <li class="nav-item"><a class="nav-link" href="<?php echo htmlspecialchars($_item->url, ENT_QUOTES, 'UTF-8'); ?>"><?php echo htmlspecialchars($_item->label, ENT_QUOTES, 'UTF-8'); ?><?php echo $_item->badgeHtml((int) ($_navUser->userid ?? 0)); ?></a></li>
                    <?php endforeach; ?>
                    <?php if (!empty($_nav[\Pramnos\Application\NavSection::Admin->value]) && \Pramnos\Search\Registry::loadDefinitions()): ?>
                    <li class="pf-omnibox-item"><?php echo (new \Pramnos\Html\SearchBox())->render(); ?></li>
                    <?php endif; ?>
                    <?php echo \Pramnos\Llm\Analyst\Analyst::headerButton('<li class="nav-item">', '</li>'); ?>
                    <?php echo \Pramnos\Assist\WhatsNew::button('<li class="nav-item">', '</li>'); ?>
                    <?php echo \Pramnos\Html\NotificationBell::headerButton('<li class="nav-item">', '</li>', ['class' => 'nav-link']); ?>
                    <?php echo \Pramnos\Todos\Html::headerButton('<li class="nav-item">', '</li>', ['class' => 'nav-link']); ?>
                    <?php if (!empty($_nav[\Pramnos\Application\NavSection::Admin->value])): ?>
                    <li class="nav-item dropdown">
                        <a class="nav-link dropdown-toggle" href="#" role="button" data-bs-toggle="dropdown">Admin</a>
                        <ul class="dropdown-menu dropdown-menu-end">
                            <?php foreach ($_nav[\Pramnos\Application\NavSection::Admin->value] as $_item): ?>
                            <li><a class="dropdown-item" href="<?php echo htmlspecialchars($_item->url, ENT_QUOTES, 'UTF-8'); ?>"><?php echo htmlspecialchars($_item->label, ENT_QUOTES, 'UTF-8'); ?></a></li>
                            <?php endforeach; ?>
                        </ul>
                    </li>
                    <?php endif; ?>
                </ul>
            </div>
        </div>
    </nav>
HTML,
            'tailwind' => <<<'HTML'
    <?php
    // Admin items may declare a parent, which renders as a nested submenu. A flat
    // list of thirty administration screens is a list nobody reads.
    // A child whose parent this user may not see is shown at the top level: allowed the child and
    // not the parent must not hide the child.
    $_adminTop = [];
    $_adminSub = [];
    $_adminIds = array_map(static fn ($i) => $i->id, $_nav[\Pramnos\Application\NavSection::Admin->value] ?? []);
    foreach ($_nav[\Pramnos\Application\NavSection::Admin->value] ?? [] as $_item) {
        if ($_item->parent === null || !in_array($_item->parent, $_adminIds, true)) {
            $_adminTop[] = $_item;
        } else {
            $_adminSub[$_item->parent][] = $_item;
        }
    }
    $_e = static fn (string $v): string => htmlspecialchars($v, ENT_QUOTES, 'UTF-8');
    ?>
    <header class="navbar bg-base-100 shadow-sm sticky top-0 z-50 px-4">
        <div class="navbar-start">
            <div class="dropdown lg:hidden">
                <div tabindex="0" role="button" class="btn btn-ghost btn-square" aria-label="Menu">
                    <svg xmlns="http://www.w3.org/2000/svg" class="h-5 w-5" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 6h16M4 12h16M4 18h16"/></svg>
                </div>
                <ul tabindex="0" class="menu menu-sm dropdown-content mt-3 z-50 p-2 shadow-lg bg-base-100 rounded-box w-60">
                    <?php foreach (array_merge($_nav[\Pramnos\Application\NavSection::Main->value] ?? [], $_nav[\Pramnos\Application\NavSection::Feature->value] ?? []) as $_item): ?>
                    <li><a href="<?php echo $_e($_item->url); ?>"><?php echo $_e($_item->label); ?></a></li>
                    <?php endforeach; ?>
                    <?php if (!empty($_adminTop)): ?>
                    <li>
                        <details open>
                            <summary>Administration</summary>
                            <ul>
                                <?php foreach ($_adminTop as $_item): ?>
                                <li><a href="<?php echo $_e($_item->url); ?>"><?php echo $_e($_item->label); ?></a></li>
                                <?php foreach ($_adminSub[$_item->id] ?? [] as $_child): ?>
                                <li><a href="<?php echo $_e($_child->url); ?>" class="pl-6"><?php echo $_e($_child->label); ?></a></li>
                                <?php endforeach; ?>
                                <?php endforeach; ?>
                            </ul>
                        </details>
                    </li>
                    <?php endif; ?>
                </ul>
            </div>
            {{BRAND_LOGO}}
        </div>

        <div class="navbar-center hidden lg:flex">
            <ul class="menu menu-horizontal gap-1 px-1">
                <?php foreach (array_merge($_nav[\Pramnos\Application\NavSection::Main->value] ?? [], $_nav[\Pramnos\Application\NavSection::Feature->value] ?? []) as $_item): ?>
                <li><a href="<?php echo $_e($_item->url); ?>"><?php echo $_e($_item->label); ?></a></li>
                <?php endforeach; ?>
                <?php if (!empty($_adminTop)): ?>
                <li>
                    <details>
                        <summary>Administration</summary>
                        <ul class="bg-base-100 rounded-box shadow-lg z-50 w-56">
                            <?php foreach ($_adminTop as $_item): ?>
                                <?php $_children = $_adminSub[$_item->id] ?? []; ?>
                                <?php if ($_children): ?>
                            <li>
                                <details>
                                    <summary><?php echo $_e($_item->label); ?></summary>
                                    <ul class="bg-base-100 rounded-box shadow-lg z-50 w-48">
                                        <li><a href="<?php echo $_e($_item->url); ?>"><?php echo $_e($_item->label); ?></a></li>
                                        <?php foreach ($_children as $_child): ?>
                                        <li><a href="<?php echo $_e($_child->url); ?>"><?php echo $_e($_child->label); ?></a></li>
                                        <?php endforeach; ?>
                                    </ul>
                                </details>
                            </li>
                                <?php else: ?>
                            <li><a href="<?php echo $_e($_item->url); ?>"><?php echo $_e($_item->label); ?></a></li>
                                <?php endif; ?>
                            <?php endforeach; ?>
                        </ul>
                    </details>
                </li>
                <?php endif; ?>
            </ul>
        </div>

        <div class="navbar-end gap-1">
            <?php if (!empty($_adminTop) && \Pramnos\Search\Registry::loadDefinitions()): ?>
            <div class="pf-omnibox-item"><?php echo (new \Pramnos\Html\SearchBox())->render(); ?></div>
            <?php endif; ?>
            <?php echo \Pramnos\Llm\Analyst\Analyst::headerButton(); ?>
            <?php echo \Pramnos\Assist\WhatsNew::button('<span class="btn btn-ghost btn-sm">', '</span>'); ?>
            <?php echo \Pramnos\Html\NotificationBell::headerButton('', '', ['class' => 'btn btn-ghost btn-sm btn-circle']); ?>
            <?php echo \Pramnos\Todos\Html::headerButton('', '', ['class' => 'btn btn-ghost btn-sm btn-circle']); ?>

            <?php
            /**
             * Light/dark, remembered.
             *
             * daisyUI reads `data-theme` off the root element, so the choice has
             * to be applied before the first paint — head.php does that. This is
             * only the control: it reflects what is stored and writes back.
             */
            ?>
            <label class="swap swap-rotate btn btn-ghost btn-square" aria-label="Toggle dark mode">
                <input type="checkbox" id="pf-theme-toggle" class="hidden">
                <svg class="swap-off h-5 w-5" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M20.354 15.354A9 9 0 018.646 3.646 9.003 9.003 0 0012 21a9.003 9.003 0 008.354-5.646z"/></svg>
                <svg class="swap-on h-5 w-5" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 3v1m0 16v1m9-9h-1M4 12H3m15.364 6.364l-.707-.707M6.343 6.343l-.707-.707m12.728 0l-.707.707M6.343 17.657l-.707.707M16 12a4 4 0 11-8 0 4 4 0 018 0z"/></svg>
            </label>
            <script>
            (function () {
                var box = document.getElementById('pf-theme-toggle');
                if (!box) { return; }
                var stored = null;
                try { stored = localStorage.getItem('pf-theme'); } catch (e) { /* private mode */ }
                box.checked = stored
                    ? stored === '{{THEME_DARK}}'
                    : window.matchMedia('(prefers-color-scheme: dark)').matches;
                box.addEventListener('change', function () {
                    var theme = box.checked ? '{{THEME_DARK}}' : '{{THEME_LIGHT}}';
                    document.documentElement.setAttribute('data-theme', theme);
                    try { localStorage.setItem('pf-theme', theme); } catch (e) { /* private mode */ }
                });
            })();
            </script>

            <?php foreach ($_nav[\Pramnos\Application\NavSection::User->value] ?? [] as $_item): ?>
            <a href="<?php echo $_e($_item->url); ?>" class="btn btn-ghost btn-sm"><?php echo $_e($_item->label); ?><?php echo $_item->badgeHtml((int) ($_navUser->userid ?? 0)); ?></a>
            <?php endforeach; ?>
        </div>
    </header>
HTML,
            default => <<<'HTML'
    <header class="main-header">
        <div class="container">
            {{BRAND_LOGO}}
            <nav class="main-nav">
                <ul>
                    <?php foreach ($_nav[\Pramnos\Application\NavSection::Main->value] ?? [] as $_item): ?>
                    <li><a href="<?php echo htmlspecialchars($_item->url, ENT_QUOTES, 'UTF-8'); ?>"><?php echo htmlspecialchars($_item->label, ENT_QUOTES, 'UTF-8'); ?></a></li>
                    <?php endforeach; ?>
                    <?php foreach ($_nav[\Pramnos\Application\NavSection::User->value] ?? [] as $_item): ?>
                    <li><a href="<?php echo htmlspecialchars($_item->url, ENT_QUOTES, 'UTF-8'); ?>"><?php echo htmlspecialchars($_item->label, ENT_QUOTES, 'UTF-8'); ?><?php echo $_item->badgeHtml((int) ($_navUser->userid ?? 0)); ?></a></li>
                    <?php endforeach; ?>
                    <?php foreach ($_nav[\Pramnos\Application\NavSection::Feature->value] ?? [] as $_item): ?>
                    <li><a href="<?php echo htmlspecialchars($_item->url, ENT_QUOTES, 'UTF-8'); ?>"><?php echo htmlspecialchars($_item->label, ENT_QUOTES, 'UTF-8'); ?></a></li>
                    <?php endforeach; ?>
                    <?php if (!empty($_nav[\Pramnos\Application\NavSection::Admin->value]) && \Pramnos\Search\Registry::loadDefinitions()): ?>
                    <li class="pf-omnibox-item"><?php echo (new \Pramnos\Html\SearchBox())->render(); ?></li>
                    <?php endif; ?>
                    <?php echo \Pramnos\Llm\Analyst\Analyst::headerButton('<li class="nav-item">', '</li>'); ?>
                    <?php echo \Pramnos\Assist\WhatsNew::button('<li class="nav-item">', '</li>'); ?>
                    <?php echo \Pramnos\Html\NotificationBell::headerButton('<li class="nav-item">', '</li>', ['class' => 'nav-link']); ?>
                    <?php echo \Pramnos\Todos\Html::headerButton('<li class="nav-item">', '</li>', ['class' => 'nav-link']); ?>
                    <?php if (!empty($_nav[\Pramnos\Application\NavSection::Admin->value])): ?>
                    <li class="nav-admin">
                        <span>Admin</span>
                        <ul>
                            <?php foreach ($_nav[\Pramnos\Application\NavSection::Admin->value] as $_item): ?>
                            <li><a href="<?php echo htmlspecialchars($_item->url, ENT_QUOTES, 'UTF-8'); ?>"><?php echo htmlspecialchars($_item->label, ENT_QUOTES, 'UTF-8'); ?></a></li>
                            <?php endforeach; ?>
                        </ul>
                    </li>
                    <?php endif; ?>
                </ul>
            </nav>
        </div>
    </header>
HTML,
        };

        // The brand element (logo image) is theme-specific and PHP-bearing, so it
        // is injected here rather than written literally into the single-quoted
        // heredocs above.
        $nav = str_replace('{{BRAND_LOGO}}', $this->brandLogo($uiSystem), $nav);

        /**
         * The toggle switches between *this project's* two themes.
         *
         * It used to write `light` and `dark`, which are daisyUI's own stock themes —
         * so a project with a palette of its own lost it the first time a visitor
         * pressed the button, and got it back by reloading. The names come from
         * `app/themes/theme.css` through the same slug that generated them.
         */
        $slug = $this->paletteSlug($appName);
        $nav  = str_replace(
            ['{{THEME_LIGHT}}', '{{THEME_DARK}}'],
            [$slug, $slug . '-dark'],
            $nav
        );

        // The head assets are **not** here any more: they go to head.php, which
        // theme.html.php includes inside a real <head>. While they lived in this file
        // they were emitted after <body> — a browser hoists a stylesheet link from
        // there, but ignores `<link rel="manifest">`, so every scaffolded project had a
        // manifest the browser never read.
        return $navSetup . "\n" . $nav . "\n";
    }

    /**
     * Everything a page needs in `<head>`, with no site chrome attached.
     *
     * Split out of {@see buildThemeHeader()} so the standalone login layout can have
     * the same stylesheets, the same favicons and the same `renderCss()` call without
     * a second copy of the list. A copy is the wrong shape here for a specific reason:
     * these lines change when the UI system changes, and a login page that quietly
     * kept the previous theme's stylesheet is the kind of drift nobody reports —
     * it looks like a design decision.
     *
     * @param array<string,mixed> $catalog
     */
    private function themeHeadAssets(string $uiSystem, array $catalog): string
    {
        // Only layout-critical CSS lives here. Per-page libraries are enqueued by
        // controllers and output via renderCss().
        $themeCss = '';
        if ($uiSystem === 'bootstrap') {
            $bsDef = $catalog['libraries']['bootstrap'] ?? null;
            if ($bsDef) {
                $filename = basename(parse_url($bsDef['css'][0] ?? '', PHP_URL_PATH));
                $themeCss = "    <link rel=\"stylesheet\" href=\"<?php echo sURL; ?>"
                    . $bsDef['local_path'] . '/' . $filename . "\">\n";
            }
        } elseif ($uiSystem === 'tailwind') {
            // Tailwind's browser build is a script that scans the DOM and injects
            // styles at runtime — load it before style.css so custom rules can still
            // override generated utilities. The v4 border-color compatibility rule
            // lives in style.css, because the browser build only processes inline
            // <style type="text/tailwindcss"> blocks.
            $twDef = $catalog['libraries']['tailwind'] ?? null;
            if ($twDef) {
                $filename = basename(parse_url($twDef['js'][0] ?? '', PHP_URL_PATH));
                $themeCss = "    <script src=\"<?php echo sURL; ?>"
                    . $twDef['local_path'] . '/' . $filename . "\"></script>\n";
            }

            /**
             * daisyUI, as its prebuilt stylesheet.
             *
             * daisyUI 5 is a Tailwind *plugin*, and a plugin needs module
             * resolution — which the browser build cannot do. So a scaffolded
             * project cannot reach it through `@plugin "daisyui"`, and a
             * scaffolded project has no npm. What it can use is the distribution
             * daisyUI publishes for exactly this case: one stylesheet carrying
             * every component and the light/dark token sets.
             *
             * Loaded after the browser build and before `style.css`, which is the
             * order the cascade needs: daisyUI puts its components in a `daisyui`
             * sublayer of `utilities`, so Tailwind's own utilities — written
             * directly into that layer — still win over a component's defaults,
             * and the project's own CSS wins over both.
             */
            $dsDef = $catalog['libraries']['daisyui'] ?? null;
            if ($dsDef) {
                $filename = basename(parse_url($dsDef['css'][0] ?? '', PHP_URL_PATH));
                $themeCss .= "    <link rel=\"stylesheet\" href=\"<?php echo sURL; ?>"
                    . $dsDef['local_path'] . '/' . $filename . "\">\n";
            }

            /**
             * The remembered light/dark choice, applied before the first paint.
             *
             * daisyUI reads `data-theme` off the root element, and `<html>` is
             * written by `Document` rather than by the theme — so it cannot be set
             * in the markup. Inline and synchronous on purpose: deferring it to a
             * loaded script paints the light theme first and then flips, which is
             * the flash this exists to avoid. With nothing stored the OS
             * preference stands, which daisyUI's own `prefers-color-scheme` rules
             * already answer.
             *
             * No `nonce` here — `Document` stamps the request's nonce onto every
             * inline script, and a hand-written one would be a stale duplicate.
             */
            $themeCss .= "    <script>\n"
                . "    (function () {\n"
                . "        try {\n"
                . "            var t = localStorage.getItem('pf-theme');\n"
                . "            if (t) { document.documentElement.setAttribute('data-theme', t); }\n"
                . "        } catch (e) { /* private mode: keep the OS preference */ }\n"
                . "    })();\n"
                . "    </script>\n";
        } else {
            /**
             * The typeface, from this project rather than from Google.
             *
             * The plain-css theme is designed on Inter, and the bundled theme used to
             * reach for it with three `fonts.googleapis.com` tags — which this same
             * command's generated CSP (`style-src 'self'`) refuses outright. The page
             * then rendered in the fallback stack, with two console errors and nothing
             * else to say so.
             *
             * `ensureWebFontAssets()` vendors it, `url()` references and all. With
             * `--no-download` the link 404s and the font stack in `style.css` stands,
             * which is what the theme did anyway.
             */
            $interDef = $catalog['libraries']['inter'] ?? null;
            if ($interDef) {
                $themeCss .= "    <link rel=\"stylesheet\" href=\"<?php echo sURL; ?>"
                    . $interDef['local_path'] . "/inter.css\">\n";
            }
        }

        /**
         * The project's palette, before anything that uses it.
         *
         * Generated from `app/themes/theme.css` by `pramnos theme:build`, and linked for every
         * UI system rather than only the ones without a build step: a project that
         * later drops npm keeps its colours, and one that adds npm is simply setting
         * the same values twice from the same source.
         */
        $tokens = "    <link rel=\"stylesheet\" href=\"<?php echo sURL; ?>assets/css/theme-tokens.css\">\n";

        return "    <meta name=\"viewport\" content=\"width=device-width, initial-scale=1.0\">\n"
            // Where pf-utils.js reports the errors a page hits — ClientErrorsController, which
            // this command wires at /ClientErrors.
            . "    <meta name=\"pf-client-errors\" content=\"<?php echo sURL; ?>ClientErrors\">\n"
            . $this->faviconLinks()
            . $themeCss
            . $tokens
            . "    <link rel=\"stylesheet\" href=\"<?php echo assetUrl('assets/css/style.css'); ?>\">\n"
            . "    <?php \$this->document->renderCss(); ?>\n";
    }

    /**
     * The script tags that close a page, with no footer attached.
     *
     * The counterpart of {@see themeHeadAssets()}, and needed for the same reason: a
     * standalone login page still enqueues scripts — the passkey flow is one — and
     * `renderJs()` is where they come out.
     *
     * @param array<string,mixed> $catalog
     */
    private function themeFootAssets(string $uiSystem, array $catalog): string
    {
        // Only layout-critical JS lives here. Per-page libraries are enqueued by
        // controllers and output via renderJs().
        $themeJs = '';
        if ($uiSystem === 'bootstrap') {
            $bsDef = $catalog['libraries']['bootstrap'] ?? null;
            if ($bsDef) {
                $filename = basename(parse_url($bsDef['js'][0] ?? '', PHP_URL_PATH));
                $themeJs  = "    <script src=\"<?php echo sURL; ?>"
                    . $bsDef['local_path'] . '/' . $filename . "\"></script>\n";
            }
        }

        return $themeJs
            // What's new, for whoever has something unseen or lately announced (Assist\WhatsNew).
            . "    <?php echo \\Pramnos\\Assist\\WhatsNew::window(); ?>\n"
            . "    <?php echo \\Pramnos\\Security\\CookieConsent::tag(sURL); ?>\n"
            // Core Web Vitals from real visitors: prints nothing until app.php sets vitals.sample.
            . "    <?php echo \\Pramnos\\Logs\\ClientVitals::tag(); ?>\n"
            . "    <script src=\"<?php echo assetUrl('assets/js/pf-utils.js'); ?>\"></script>\n"
            // The team's conversations over the administration's pages (Conversations\Dock).
            . "    <?php echo \\Pramnos\\Conversations\\Dock::render(); ?>\n"
            . $this->serviceWorkerRegistration()
            . "    <?php \$this->document->renderJs(); ?>\n";
    }

    /**
     * The theme's standalone layout — `<theme>/login.php`.
     *
     * Every built-in auth view is written as a full-page centred card
     * (`min-height: 100vh`, or `min-h-screen` under Tailwind), which only makes sense
     * with nothing above it. Without this file they were wrapped in
     * `theme.html.php` all the same, so `/login` arrived with the site header, the
     * navigation and a "Sign in" link pointing at the page you were already on, and
     * then a full viewport of centred card underneath.
     *
     * `Theme::$elements` has mapped `'login'` to `login.php` since the class was
     * written, and `loadtheme()` falls back to `theme.html.php` when the file is not
     * there — so this is the mechanism finally being used rather than a new one, and
     * a hand-written theme that has no `login.php` keeps rendering as it always did.
     * {@see \Pramnos\Auth\Controllers\Account::useStandaloneLayout()} selects it.
     *
     * `<head>` and `<body>` are written explicitly, unlike `theme.html.php`. That is
     * what `Theme::getheader()` looks for when deciding which part belongs in the
     * document's real `<head>`, and what keeps the split at `[MODULE]` from picking up
     * the stylesheet links as body content.
     *
     * @param array<string,mixed> $catalog
     */
    private function buildThemeLoginLayout(string $uiSystem, array $catalog): string
    {
        return "<head>\n"
            . $this->themeHeadAssets($uiSystem, $catalog)
            . "</head>\n<body>\n"
            . $this->themeLoginBackLink($uiSystem)
            . "[MODULE]\n"
            . $this->themeFootAssets($uiSystem, $catalog)
            . "</body>\n";
    }

    /**
     * "← <app name>", top left of the standalone layout.
     *
     * The layout has no header — that is what lets the auth card sit alone in the middle of
     * the page — and the header carried the only link back to the site. Without this,
     * somebody who reached `/login` by mistake had the browser's back button and nothing
     * else. Positioned out of the flow, so the centred card does not move.
     */
    private function themeLoginBackLink(string $uiSystem): string
    {
        $class = match ($uiSystem) {
            'bootstrap' => ' class="btn btn-link btn-sm position-absolute top-0 start-0 m-3"',
            'tailwind'  => ' class="btn btn-ghost btn-sm absolute left-4 top-4 z-10"',
            default     => ' class="pf-back-link" style="position:absolute;left:16px;top:16px"',
        };

        return "    <a href=\"<?php echo sURL; ?>\"{$class}>&larr; <?php echo htmlspecialchars("
            . "(string) (\\Pramnos\\Application\\Application::currentInstance()?->applicationInfo['name'] ?? 'Home'),"
            . " ENT_QUOTES, 'UTF-8'); ?></a>\n";
    }

    private function buildThemeFooter(string $uiSystem, string $appName, array $catalog): string
    {
        $footer = match ($uiSystem) {
            'bootstrap' => <<<HTML
    <footer class="bg-dark text-light py-4 mt-auto">
        <div class="container text-center">
            <p class="mb-0">&copy; <?php echo date('Y'); ?> <?php echo htmlspecialchars((string) (\Pramnos\Application\Application::currentInstance()?->applicationInfo['name'] ?? ''), ENT_QUOTES, 'UTF-8'); ?>. All rights reserved.<?php if (\Pramnos\Security\CookieConsent::enabled()): ?> · <a href="#" class="link-light" data-consent-open><?php echo htmlspecialchars((string) \Pramnos\Framework\Factory::getLanguage()->_('Cookie settings'), ENT_QUOTES, 'UTF-8'); ?></a><?php endif; ?></p>
        </div>
    </footer>
HTML,
            'tailwind' => <<<HTML
    <footer class="footer footer-center bg-base-200 text-base-content/70 p-6 mt-auto">
        <aside>
            <p>&copy; <?php echo date('Y'); ?> <?php echo htmlspecialchars((string) (\Pramnos\Application\Application::currentInstance()?->applicationInfo['name'] ?? ''), ENT_QUOTES, 'UTF-8'); ?>. All rights reserved.<?php if (\Pramnos\Security\CookieConsent::enabled()): ?> · <a href="#" class="link link-hover" data-consent-open><?php echo htmlspecialchars((string) \Pramnos\Framework\Factory::getLanguage()->_('Cookie settings'), ENT_QUOTES, 'UTF-8'); ?></a><?php endif; ?></p>
        </aside>
    </footer>
HTML,
            default => <<<HTML
    <footer class="main-footer">
        <div class="container">
            <p>&copy; <?php echo date('Y'); ?> <?php echo htmlspecialchars((string) (\Pramnos\Application\Application::currentInstance()?->applicationInfo['name'] ?? ''), ENT_QUOTES, 'UTF-8'); ?>. All rights reserved.<?php if (\Pramnos\Security\CookieConsent::enabled()): ?> · <a href="#" data-consent-open><?php echo htmlspecialchars((string) \Pramnos\Framework\Factory::getLanguage()->_('Cookie settings'), ENT_QUOTES, 'UTF-8'); ?></a><?php endif; ?></p>
        </div>
    </footer>
HTML,
        };

        return $footer . "\n" . $this->themeFootAssets($uiSystem, $catalog);
    }

    /**
     * Copy the framework favicon set into the generated project.
     *
     * Layout produced in the project's web root (www/):
     *   - www/favicon.ico            — the classic icon browsers auto-request at /favicon.ico
     *   - www/manifest.json          — PWA manifest (icon paths rewritten to the subdir below)
     *   - www/browserconfig.xml      — Windows tile config (tile paths rewritten likewise)
     *   - www/assets/favicons/*.png  — all sized app icons (apple-*, android-*, ms-*, favicon-16/32/96)
     *
     * The master set lives in the framework's brand/favicons/ directory (the
     * single source of truth). The generator emits root-relative ("/icon.png")
     * paths inside manifest.json / browserconfig.xml; this method rewrites them
     * to point at the assets/favicons/ subdir and stamps the real app name into
     * the manifest. The matching <link>/<meta> tags are emitted by faviconLinks().
     *
     * No-op when the brand directory is absent (e.g. a trimmed dist install that
     * export-ignored it) so scaffolding still succeeds without the artwork.
     */
    private function scaffoldFavicons(string $appName): void
    {
        $src = $this->brandDir . '/favicons';
        if (!is_dir($src)) {
            // brand/favicons is always present in the test tree
            return; // @codeCoverageIgnore
        }

        // Sized app icons → subdir. favicon.ico stays at the web root.
        $this->mkdir($this->webRoot . '/' . $this->faviconSubdir);
        foreach (glob($src . '/*.png') ?: [] as $file) {
            $target = $this->webRoot . '/' . $this->faviconSubdir . '/' . basename($file);
            if (!$this->skipWrite($target)) {
                copy($file, $this->targetBaseDir . '/' . $target);
            }
        }

        $ico = $src . '/favicon.ico';
        if (file_exists($ico) && !$this->skipWrite($this->webRoot . '/favicon.ico')) {
            copy($ico, $this->targetBaseDir . '/' . $this->webRoot . '/favicon.ico');
        }

        // Config files → web root, with their internal icon paths rewritten.
        $manifest = $src . '/manifest.json';
        if (file_exists($manifest)) {
            $this->writeFile($this->webRoot . '/manifest.json', $this->rewriteFaviconManifest($manifest, $appName));
        }

        $browserconfig = $src . '/browserconfig.xml';
        if (file_exists($browserconfig)) {
            $this->writeFile($this->webRoot . '/browserconfig.xml', $this->rewriteBrowserconfig($browserconfig));
        }
    }

    /**
     * Read the master manifest.json, stamp the app name and rewrite each icon
     * `src` from the generator's root-relative "/icon.png" form to
     * "assets/favicons/icon.png" (relative, so it resolves correctly regardless
     * of whether the app is served from a domain root or a subdirectory).
     */
    public function rewriteFaviconManifest(string $file, string $appName): string
    {
        $data = json_decode((string) file_get_contents($file), true) ?: [];

        $data['name']       = $appName;
        $data['short_name'] = $appName;

        // **The fields that make this a web app manifest rather than a list of icons.**
        // The favicon generator produces `name` and `icons` and nothing else, so the
        // scaffolded manifest was detected and then rejected: devtools reported
        // "'start_url' is not valid" and "'display' property must be one of
        // 'standalone', 'fullscreen', or 'minimal-ui'", and the application was not
        // installable. Which mattered the moment the framework also started shipping a
        // service worker — the two together are what an installable app is.
        //
        // `"./"` rather than `"/"` for both URLs: they resolve against the manifest's own
        // location, so an application served from a subdirectory gets its own root
        // instead of the origin's. A literal `/` is correct exactly once and wrong
        // silently everywhere else.
        //
        // Only filled in when absent, so an application that has written its own values
        // keeps them. `project:resync` merges the same constant into an existing
        // manifest, which is how a project scaffolded before these fields existed gets
        // them without losing a short_name or an icon set somebody chose.
        $data += self::MANIFEST_DEFAULTS;

        foreach ($data['icons'] ?? [] as $i => $icon) {
            if (isset($icon['src'])) {
                $data['icons'][$i]['src'] = $this->faviconSubdir . '/' . ltrim($icon['src'], '/');
            }
        }

        return json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n";
    }

    /**
     * Rewrite the Windows tile image paths in browserconfig.xml from the
     * generator's root-relative "/ms-icon.png" form to the assets/favicons/
     * subdir, matching where scaffoldFavicons() copies the tiles.
     */
    public function rewriteBrowserconfig(string $file): string
    {
        $xml = (string) file_get_contents($file);
        return str_replace('src="/', 'src="' . $this->faviconSubdir . '/', $xml);
    }

    /**
     * The full <link>/<meta> favicon block that wires the scaffolded icon set
     * into the theme header — the set recommended by the favicon generator
     * (all Apple touch sizes, Android, the 16/32/96 icons, manifest and Windows
     * tile metadata).
     *
     * Two adaptations vs. the generator's raw snippet:
     *   - Paths are sURL-prefixed (not root-relative "/…") so they resolve under
     *     any base path, and the sized icons point at the assets/favicons/ subdir
     *     where scaffoldFavicons() copies them.
     *   - favicon.ico (web root) and a <link rel="manifest"> / msapplication-config
     *     pointing at browserconfig.xml are added, matching the scaffolded layout.
     */
    private function faviconLinks(): string
    {
        $sub  = $this->faviconSubdir;
        $icon = fn(string $file): string => "<?php echo sURL; ?>$sub/$file";

        $appleSizes = ['57x57', '60x60', '72x72', '76x76', '114x114', '120x120', '144x144', '152x152', '180x180'];

        $out = "    <link rel=\"icon\" href=\"<?php echo sURL; ?>favicon.ico\" sizes=\"any\">\n";
        foreach ($appleSizes as $size) {
            $out .= "    <link rel=\"apple-touch-icon\" sizes=\"$size\" href=\"" . $icon("apple-icon-$size.png") . "\">\n";
        }
        $out .= "    <link rel=\"icon\" type=\"image/png\" sizes=\"192x192\" href=\"" . $icon('android-icon-192x192.png') . "\">\n"
            . "    <link rel=\"icon\" type=\"image/png\" sizes=\"32x32\" href=\"" . $icon('favicon-32x32.png') . "\">\n"
            . "    <link rel=\"icon\" type=\"image/png\" sizes=\"96x96\" href=\"" . $icon('favicon-96x96.png') . "\">\n"
            . "    <link rel=\"icon\" type=\"image/png\" sizes=\"16x16\" href=\"" . $icon('favicon-16x16.png') . "\">\n"
            . "    <link rel=\"manifest\" href=\"<?php echo sURL; ?>manifest.json\">\n"
            . "    <meta name=\"msapplication-config\" content=\"<?php echo sURL; ?>browserconfig.xml\">\n"
            . "    <meta name=\"msapplication-TileColor\" content=\"#ffffff\">\n"
            . "    <meta name=\"msapplication-TileImage\" content=\"" . $icon('ms-icon-144x144.png') . "\">\n"
            . "    <meta name=\"theme-color\" content=\"#ffffff\">\n";

        return $out;
    }

    /**
     * Copy the default header logo into the project as a replaceable placeholder.
     *
     * Two ink variants are written to www/assets/img/ so the header reads on
     * either a light or a dark navbar without re-exporting artwork:
     *   - logo.png          — dark ink, for light headers (plain-css, tailwind)
     *   - logo-inverse.png  — light ink, for dark headers (bootstrap), and for the
     *                         tailwind theme under its dark theme, where the swap is
     *                         done in CSS on `.pf-logo` rather than in the markup
     *
     * The theme header (buildThemeHeader) references the variant matching its
     * default navbar background. This is framework artwork shipped as a sensible
     * default — a project replaces these files with its own brand.
     *
     * No-op when the brand directory is absent (trimmed dist install).
     */
    private function scaffoldLogo(): void
    {
        $src = $this->brandDir . '/logos';
        if (!is_dir($src)) {
            // brand/logos is always present in the test tree
            return; // @codeCoverageIgnore
        }

        $this->mkdir($this->webRoot . '/assets/img');
        $variants = [
            'pramnos-logo-wide.png'         => 'logo.png',
            'pramnos-logo-wide-inverse.png' => 'logo-inverse.png',
        ];
        foreach ($variants as $from => $to) {
            if (file_exists($src . '/' . $from) && !$this->skipWrite($this->webRoot . '/assets/img/' . $to)) {
                copy($src . '/' . $from, $this->targetBaseDir . '/' . $this->webRoot . '/assets/img/' . $to);
            }
        }
    }

    /**
     * The header brand element: the placeholder logo image linking home, with
     * the app name as its alt text. Uses the logo ink variant that reads on the
     * given theme's default navbar background.
     */
    private function brandLogo(string $uiSystem): string
    {
        $file = $uiSystem === 'bootstrap' ? 'logo-inverse.png' : 'logo.png';
        $name = "<?php echo htmlspecialchars((string) (\\Pramnos\\Application\\Application::currentInstance()?->applicationInfo['name'] ?? ''), ENT_QUOTES, 'UTF-8'); ?>";
        $img  = "<img src=\"<?php echo sURL; ?>assets/img/$file\" alt=\"$name\"";

        return match ($uiSystem) {
            'bootstrap' => "<a class=\"navbar-brand d-flex align-items-center\" href=\"<?php echo sURL; ?>\">$img height=\"34\"></a>",
            // `pf-logo` is what style.css swaps to the inverse ink under a dark theme.
            // Only this theme needs it: bootstrap's navbar is dark in both directions and
            // already gets the inverse file, and plain-css ships no dark theme at all.
            'tailwind'  => "<a href=\"<?php echo sURL; ?>\" class=\"btn btn-ghost px-2 gap-2 normal-case\">$img class=\"pf-logo h-8 w-auto\">"
                . "<span class=\"font-semibold text-base hidden sm:inline\">$name</span></a>",
            default     => "<a href=\"<?php echo sURL; ?>\" class=\"logo\">$img style=\"height:38px;display:block\"></a>",
        };
    }

    /** Download (or stub) Bootstrap assets when bootstrap theme is selected. */
    private function ensureBootstrapAssets(): void
    {
        $catalog = $this->loadAssetCatalog();
        $lib     = $catalog['libraries']['bootstrap'] ?? null;
        if ($lib === null) {
            // assets.json has a 'bootstrap' entry; null is never returned in tests
            return; // @codeCoverageIgnore
        }
        $this->downloadLibraryAssets('bootstrap', $lib, false);
    }

    /**
     * Vendor the Tailwind CSS browser build into the project so the tailwind
     * theme renders without a Node/build step (mirrors ensureBootstrapAssets).
     * The header script tag is emitted by buildThemeHeader() from the same
     * catalog entry, so the filename and version stay in sync.
     */
    private function ensureTailwindAssets(): void
    {
        $catalog = $this->loadAssetCatalog();

        // Both, or the theme is half installed: the browser build generates the
        // utilities the views use, daisyUI's stylesheet carries the components
        // and the theme tokens. With only the first, every `btn`, `card` and
        // `alert` in the scaffolded views is an unknown class — the page renders
        // as unstyled text, which reads as a broken install rather than a missing
        // stylesheet.
        foreach (['tailwind', 'daisyui'] as $key) {
            $lib = $catalog['libraries'][$key] ?? null;
            if ($lib === null) {
                // assets.json has both entries
                continue; // @codeCoverageIgnore
            }
            $this->downloadLibraryAssets($key, $lib, false);
        }
    }

    /**
     * Download selected library assets into public/assets/vendor/<lib>/<version>/
     * and write a project-level assets.json manifest.
     *
     * @param list<string> $libraries
     */
    private function scaffoldLibraries(array $libraries, string $uiSystem, bool $skipDownload, OutputInterface $output): void
    {
        $catalog  = $this->loadAssetCatalog();
        $manifest = [];

        foreach ($libraries as $key) {
            $lib = $catalog['libraries'][$key] ?? null;
            if ($lib === null) {
                // tests only pass keys that exist in the catalog
                continue; // @codeCoverageIgnore
            }
            $manifest[$key] = [
                'version'    => $lib['version'],
                'local_path' => str_replace('assets/', $this->webRoot . '/assets/', $lib['local_path']),
                'css'        => [],
                'js'         => [],
            ];

            if (!$skipDownload) {
                // @codeCoverageIgnoreStart
                // Tests always call scaffoldLibraries with skipDownload=true; the actual
                // download/copy path (requires network or bundled source files) is never
                // exercised in the unit test suite.
                if (!empty($lib['bundled'])) {
                    $output->writeln("  <comment>→ Copying $key@{$lib['version']} (bundled)...</comment>");
                    [$copiedCss, $copiedJs] = $this->copyBundledAssets($lib);
                    $manifest[$key]['css'] = $copiedCss;
                    $manifest[$key]['js']  = $copiedJs;
                } else {
                    $output->writeln("  <comment>→ Downloading $key@{$lib['version']}...</comment>");
                    [$downloadedCss, $downloadedJs] = $this->downloadLibraryAssets($key, $lib, true);
                    $manifest[$key]['css'] = $downloadedCss;
                    $manifest[$key]['js']  = $downloadedJs;
                }
                // @codeCoverageIgnoreEnd
            }
        }

        // Scaffolding directory creation removed (assets.json not needed in runtime app)
    }

    /**
     * Download CSS + JS files for a single library.
     *
     * @return array{list<string>, list<string>}  [downloaded_css_paths, downloaded_js_paths]
     */
    private function downloadLibraryAssets(string $key, array $lib, bool $verbose): array
    {
        $localBase = $this->targetBaseDir . '/' . $this->webRoot . '/' . $lib['local_path'];
        if (!is_dir($localBase)) {
            @mkdir($localBase, 0777, true);
        }

        $downloadedCss = [];
        $downloadedJs  = [];
        // A catalog entry may name the agent to fetch as — see downloadFile().
        $userAgent = isset($lib['user_agent']) ? (string) $lib['user_agent'] : null;

        foreach ($lib['css'] as $url) {
            // A stylesheet URL is not always a filename: Google Fonts' is
            // `css2?family=…`, whose basename is `css2`. Named from the catalog
            // key in that case, so the project gets `<key>.css` rather than a
            // file with no extension that no server sends as CSS.
            $filename = basename((string) parse_url($url, PHP_URL_PATH));
            if ($filename === '' || !str_contains($filename, '.')) {
                $filename = $key . '.css';
            }
            $dest = $localBase . '/' . $filename;
            if ($this->downloadFile($url, $dest, $userAgent)) {
                $downloadedCss[] = $lib['local_path'] . '/' . $filename;
                $this->vendorCssReferences($dest, $url, $localBase, $userAgent);
            }
        }
        foreach ($lib['js'] as $url) {
            $filename = basename(parse_url($url, PHP_URL_PATH));
            $dest     = $localBase . '/' . $filename;
            if ($this->downloadFile($url, $dest, $userAgent)) {
                $downloadedJs[] = $lib['local_path'] . '/' . $filename;
            }
        }

        return [$downloadedCss, $downloadedJs];
    }

    /**
     * Fetch what a downloaded stylesheet points at, and repoint it locally.
     *
     * Vendoring a stylesheet and stopping there vendors half a library. FontAwesome's
     * `all.min.css` is nothing but `@font-face` rules naming `../webfonts/*.woff2`;
     * Bootstrap Icons is the same shape; a Google Fonts stylesheet is a list of
     * absolute `fonts.gstatic.com` URLs. Downloading the CSS alone leaves a
     * project whose icons are empty boxes and whose fonts silently fall back —
     * and, for anything hosted remotely, a third-party request on every page that
     * a Content Security Policy then has to be widened for. An application that
     * asked for local assets got a local file pointing at somebody else's server.
     *
     * Only `url()` targets are followed, and only the ones this can place: a
     * `data:` URI is already local, and a fragment-only reference (`url(#id)`)
     * points inside the document. Everything else is downloaded next to the
     * stylesheet, under a `files/` directory so two libraries in one folder cannot
     * collide, and the reference is rewritten to that copy.
     *
     * A failed download leaves the original reference alone. A stylesheet that
     * half-works is better than one rewritten to a file that is not there, and the
     * remote URL is at least a working fallback.
     *
     * @param string $cssPath  The stylesheet on disk, already downloaded
     * @param string $sourceUrl Where it came from, for resolving relative refs
     * @param string $localBase Directory the stylesheet lives in
     * @return int Number of referenced files vendored
     */
    private function vendorCssReferences(
        string $cssPath,
        string $sourceUrl,
        string $localBase,
        ?string $userAgent = null
    ): int
    {
        $css = @file_get_contents($cssPath);
        if ($css === false || $css === '') {
            return 0;
        }

        if (!preg_match_all('/url\(\s*([\'"]?)([^\'")]+)\1\s*\)/i', $css, $matches, PREG_SET_ORDER)) {
            return 0;
        }

        $filesDir = $localBase . '/files';
        $vendored = 0;
        $rewrites = [];

        foreach ($matches as $match) {
            $reference = trim($match[2]);
            if ($reference === ''
                || str_starts_with($reference, 'data:')
                || str_starts_with($reference, '#')) {
                continue;
            }

            // Strip a fragment or query — `?#iefix` and `#fontawesome` are how
            // font stacks disambiguate formats, and neither belongs in a filename.
            $clean = preg_replace('/[?#].*$/', '', $reference) ?? $reference;
            if ($clean === '') {
                continue;
            }

            $absolute = $this->resolveAssetUrl($clean, $sourceUrl);
            if ($absolute === null) {
                continue;
            }

            $filename = basename((string) parse_url($absolute, PHP_URL_PATH));
            if ($filename === '' || $filename === '/') {
                continue;
            }

            if (!isset($rewrites[$reference])) {
                if (!is_dir($filesDir) && !@mkdir($filesDir, 0777, true) && !is_dir($filesDir)) {
                    return $vendored;
                }
                if (!$this->downloadFile($absolute, $filesDir . '/' . $filename, $userAgent)) {
                    continue;
                }
                $rewrites[$reference] = 'files/' . $filename;
                $vendored++;
            }
        }

        if ($rewrites !== []) {
            foreach ($rewrites as $from => $to) {
                $css = str_replace($from, $to, $css);
            }
            @file_put_contents($cssPath, $css);
        }

        return $vendored;
    }

    /**
     * An absolute URL for something a stylesheet referenced.
     *
     * Handles the three shapes a CSS reference takes: already absolute,
     * protocol-relative (`//host/path`), and relative to the stylesheet — which
     * includes `../webfonts/x.woff2`, the one that matters, so the parent segments
     * have to be resolved rather than pasted.
     *
     * @return string|null null when the reference cannot be placed
     */
    private function resolveAssetUrl(string $reference, string $sourceUrl): ?string
    {
        if (preg_match('#^https?://#i', $reference)) {
            return $reference;
        }
        if (str_starts_with($reference, '//')) {
            return 'https:' . $reference;
        }

        $parts = parse_url($sourceUrl);
        if (!isset($parts['scheme'], $parts['host'])) {
            return null;
        }
        $origin = $parts['scheme'] . '://' . $parts['host']
            . (isset($parts['port']) ? ':' . $parts['port'] : '');

        if (str_starts_with($reference, '/')) {
            return $origin . $reference;
        }

        // Relative: resolve against the stylesheet's directory, collapsing `..`
        // so `../webfonts/x.woff2` under `/npm/pkg/css/` becomes
        // `/npm/pkg/webfonts/x.woff2` rather than a path no server answers.
        $base = rtrim(dirname((string) ($parts['path'] ?? '/')), '/');
        $segments = [];
        foreach (explode('/', $base . '/' . $reference) as $segment) {
            if ($segment === '' || $segment === '.') {
                continue;
            }
            if ($segment === '..') {
                array_pop($segments);
                continue;
            }
            $segments[] = $segment;
        }

        return $origin . '/' . implode('/', $segments);
    }

    /**
     * Copy framework-bundled asset files from scaffolding/resources to the project's www/ dir.
     *
     * Used for libraries with `"bundled": true` in assets.json — these ship with the
     * framework itself and are copied rather than downloaded from a CDN.
     *
     * @param array $lib  Library entry from assets.json (must have source_path, local_path, js, css)
     * @return array{list<string>, list<string>}  [copied_css_paths, copied_js_paths]
     */
    private function copyBundledAssets(array $lib): array
    {
        // @codeCoverageIgnoreStart
        // copyBundledAssets is only called from scaffoldLibraries when skipDownload=false
        // and the library has "bundled": true — tests always use skipDownload=true.
        $sourceBase = $this->scaffoldingDir . DIRECTORY_SEPARATOR . ($lib['source_path'] ?? '');
        $localBase  = $this->targetBaseDir . '/' . $this->webRoot . '/' . $lib['local_path'];

        if (!is_dir($localBase)) {
            @mkdir($localBase, 0777, true);
        }

        $copiedCss = [];
        $copiedJs  = [];

        foreach ($lib['css'] as $filename) {
            $src  = $sourceBase . DIRECTORY_SEPARATOR . $filename;
            $dest = $localBase . '/' . $filename;
            if (!$this->dryRun && file_exists($src) && @copy($src, $dest)) {
                $copiedCss[] = $lib['local_path'] . '/' . $filename;
            }
        }
        foreach ($lib['js'] as $filename) {
            $src  = $sourceBase . DIRECTORY_SEPARATOR . $filename;
            $dest = $localBase . '/' . $filename;
            if (!$this->dryRun && file_exists($src) && @copy($src, $dest)) {
                $copiedJs[] = $lib['local_path'] . '/' . $filename;
            }
        }

        return [$copiedCss, $copiedJs];
        // @codeCoverageIgnoreEnd
    }

    /**
     * @param string|null $userAgent Sent instead of the framework's own.
     *
     *                    Some hosts serve different bytes per user agent, and the
     *                    one that matters is Google Fonts: it answers a stylesheet
     *                    naming `woff2` files to a browser and one naming `ttf` to
     *                    anything else. Vendoring fonts with the framework's own
     *                    agent therefore downloads the legacy format — several
     *                    times the size, and no variable-font axes — while looking
     *                    like it worked. A catalog entry can name a browser agent
     *                    for exactly this.
     */
    private function downloadFile(string $url, string $dest, ?string $userAgent = null): bool
    {
        // A dry run must not reach the network. Recorded by the caller, which knows
        // the project-relative path; here only the write is refused.
        if ($this->dryRun) {
            return true;
        }

        if (defined('PRAMNOS_TESTING') && PRAMNOS_TESTING) {
            return file_put_contents($dest, "/* mocked download of $url */\n") !== false;
        }

        // @codeCoverageIgnoreStart
        // PRAMNOS_TESTING is always true in the test suite, so the real HTTP download
        // path (stream_context_create, file_get_contents, file_put_contents) is never reached.
        $ctx = stream_context_create([
            'http' => [
                'timeout'    => 15,
                'user_agent' => $userAgent
                    ?? 'PramnosFramework/1.2 (+https://github.com/mrpc/PramnosFramework)',
            ],
        ]);
        $data = @file_get_contents($url, false, $ctx);
        if ($data === false) {
            return false;
        }
        return file_put_contents($dest, $data) !== false;
        // @codeCoverageIgnoreEnd
    }

    private function loadAssetCatalog(): array
    {
        $file = $this->scaffoldingDir . '/assets.json';
        if (!file_exists($file)) {
            return ['libraries' => []];
        }
        return json_decode(file_get_contents($file), true) ?? ['libraries' => []];
    }

    private function scaffoldTests(string $namespace, string $dbType, string $dbHost, string $dbName, string $dbUser, string $dbPass, string $dbPrefix, bool $useDocker, array $features = []): void
    {
        $this->mkdir('tests/Unit/Controllers');
        $this->mkdir('tests/Integration');

        $testDbName = $dbName . '_test';
        $this->scaffoldSettings(
            'app/config/testsettings.php', $dbType, $dbHost, $testDbName,
            $dbUser, $dbPass, $dbPrefix, false, 'none', 'APP_DB_TEST_NAME'
        );

        $bootstrapContent = <<<'PHP'
<?php
define('ROOT', dirname(__DIR__));
if (!defined('DS')) {
    define('DS', DIRECTORY_SEPARATOR);
}
require ROOT . '/vendor/autoload.php';

\Pramnos\Framework\Testing\TestEnvironment::setup(
    ROOT . '/app/config/testsettings.php'
);

// Fallback constants for unit tests that run without a live HTTP request.
// Application::init() defines these when a real request is processed; in
// the CLI/test environment they may be absent.
if (!defined('sURL')) {
    define('sURL', 'http://localhost/');
}
if (!defined('URL')) {
    define('URL', 'http://localhost/');
}
PHP;
        $this->writeFile('tests/bootstrap.php', $bootstrapContent);
        $this->writeFile('tests/BaseTestCase.php', "<?php\nnamespace Tests;\n\nclass BaseTestCase extends \\Pramnos\\Framework\\Testing\\BaseTestCase\n{\n}\n");
        $this->writeFile('phpunit.xml', $this->getPhpunitXml());

        $this->writeFile('tests/Unit/Controllers/HomeControllerTest.php',
            $this->buildHomeControllerTest($namespace));
        $this->writeFile('tests/Unit/Controllers/ControllersContractTest.php',
            $this->buildControllersContractTest());

        /*
         * The screen sweep: every controller's default action, and every read action on
         * every controller, requested through the in-memory `TestClient`.
         *
         * `ControllersContractTest` above checks that a controller *loads*. This checks
         * that its screens *render*, which is a different half and the one a project has
         * no coverage of: a scaffolded project starts around 78%, and almost all of the
         * gap is views and the actions that render them.
         *
         * Every application writes this eventually or ships a view that fatals. One found
         * an entire admin area answering 404 — `init` had written no `admin` block — a
         * `/Debugbar` that ended the run with a bare `exit`, and two account views nobody
         * had ever rendered. All three render perfectly in whichever screen somebody
         * happened to open.
         *
         * The stub is written to be edited in exactly two places, both marked: what to
         * seed, and how to sign in. Everything else is discovery.
         */
        $this->writeFile(
            'tests/Integration/ScreenSweepTest.php',
            $this->renderStub('screen-sweep-test', [
                'namespace'   => $namespace,
                'adminPrefix' => 'admin',
            ])
        );

        if (in_array('auth', $features, true)) {
            $this->writeFile('tests/Unit/Controllers/LoginControllerTest.php',
                $this->buildLoginControllerTest($namespace));
            $this->writeFile('tests/Integration/AuthFlowTest.php',
                $this->buildAuthFlowIntegrationTest($namespace));
        }
    }

    /**
     * Build the source for the scaffolded Home controller.
     *
     * Home is a schema-less welcome-page controller — it is NOT a CRUD artifact,
     * so it does not go through create:controller (which now always generates a
     * full CRUD controller from a database table). It registers no special
     * actions; a single display() action renders the 'home' view.
     *
     * @param string $namespace Application root namespace (e.g. "App")
     * @return string PHP source for src/Controllers/Home.php
     */
    private function getHomeControllerTemplate(string $namespace): string
    {
        return <<<PHP
<?php

namespace {$namespace}\\Controllers;

/**
 * Home Controller
 *
 * Schema-less welcome page shown at the application root. Renders the 'home'
 * view. Add your own actions and views as the application grows.
 */
class Home extends \\Pramnos\\Application\\Controller
{
    public function __construct(?\\Pramnos\\Application\\Application \$application = null)
    {
        parent::__construct(\$application);
    }

    public function display(): string
    {
        \$doc = \\Pramnos\\Framework\\Factory::getDocument();
        \$doc->title = 'Home';
        return \$this->getView('home')->display();
    }
}

PHP;
    }

    private function buildHomeControllerTest(string $namespace): string
    {
        return <<<PHP
<?php

declare(strict_types=1);

namespace Tests\\Unit\\Controllers;

use PHPUnit\\Framework\\TestCase;
use {$namespace}\\Controllers\\Home;

/**
 * Unit tests for the Home controller.
 *
 * Home is a schema-less welcome-page controller: it registers no special
 * actions and exposes a single display() action that renders the 'home' view.
 * Tests cover its class structure and the display() action. No database or web
 * server is required — view rendering is mocked.
 */
class HomeControllerTest extends TestCase
{
    // -------------------------------------------------------------------------
    // Structure
    // -------------------------------------------------------------------------

    /**
     * The Home controller class must exist and be loadable.
     *
     * A missing or broken autoload entry is the most common reason a newly
     * scaffolded controller silently returns a 404 on every request.
     */
    public function testHomeControllerClassExists(): void
    {
        // Assert — the class resolves via Composer autoload
        \$this->assertTrue(
            class_exists(Home::class),
            '{$namespace}\\Controllers\\Home must be loadable via autoload'
        );
    }

    /**
     * Home must extend \\Pramnos\\Application\\Controller so that exec() and
     * addaction() are available to the router dispatcher.
     */
    public function testHomeControllerExtendsFrameworkController(): void
    {
        // Act
        \$home = new Home(null);

        // Assert
        \$this->assertInstanceOf(
            \\Pramnos\\Application\\Controller::class,
            \$home,
            'Home must extend \\Pramnos\\Application\\Controller'
        );
    }

    // -------------------------------------------------------------------------
    // Actions — view-rendering methods
    // -------------------------------------------------------------------------

    /**
     * display() must return the string produced by the 'home' view.
     *
     * The view layer is mocked so the test does not require template files on
     * disk.  This proves the method body executes without errors and correctly
     * returns the view output instead of printing it or returning void.
     */
    public function testDisplayReturnsViewContent(): void
    {
        // Arrange — partial mock intercepts getView() only
        \$home = \$this->getMockBuilder(Home::class)
            ->setConstructorArgs([null])
            ->onlyMethods(['getView'])
            ->getMock();

        \$mockView = \$this->createMock(\\Pramnos\\Application\\View::class);
        \$mockView->method('display')->willReturn('<h1>Home</h1>');
        \$home->method('getView')->willReturn(\$mockView);

        // Act
        \$result = \$home->display();

        // Assert — action returns the view's rendered string
        \$this->assertSame('<h1>Home</h1>', \$result,
            'display() must return the string produced by the view');
    }
}
PHP;
    }

    /**
     * Every controller this scaffold wrote, as class name => the parent it was given.
     *
     * Both directories, because the scaffold uses both: the public-facing controllers
     * are `src/Controllers`, and the administration screens are `src/Admin/Controllers`
     * under an `Admin\` namespace segment. A roster that knew only the first is what
     * produced 24 "class not found" errors in a freshly generated project.
     *
     * Read from the emitted source rather than from a list maintained beside the code
     * that writes them: a list cannot be wrong about a file that is not there, and this
     * one was wrong in both directions for as long as it existed.
     *
     * @return array<string, string> Controller FQN => parent FQN, sorted by name
     */
    private function scaffoldedControllers(): array
    {
        $found = [];

        foreach (['src/Controllers', 'src/Admin/Controllers'] as $relative) {
            $directory = $this->targetBaseDir . '/' . $relative;
            if (!is_dir($directory)) {
                continue;
            }

            foreach ((array) glob($directory . '/*.php') as $file) {
                $source = (string) @file_get_contents((string) $file);

                if (!preg_match('/^\s*namespace\s+([^;]+);/m', $source, $ns)
                    || !preg_match('/^\s*(?:final\s+|abstract\s+)?class\s+(\w+)\s+extends\s+(\\\\?[\w\\\\]+)/m', $source, $class)
                ) {
                    // Not a controller declaring a parent — nothing to assert about.
                    continue;
                }

                $found[trim($ns[1]) . '\\' . $class[1]] = $this->resolveParent(
                    $source,
                    trim($ns[1]),
                    $class[2]
                );
            }
        }

        ksort($found);

        return $found;
    }

    /**
     * The fully-qualified name behind an `extends` token.
     *
     * Three forms appear in what the scaffold emits, and the aliased one is the common
     * one — a wrapper imports `Pramnos\Auth\Controllers\Account as FrameworkAccount`
     * precisely so the app class can keep the plain name:
     *
     *   - already absolute (`\Pramnos\…`) — take it as it is;
     *   - an import, with or without `as` — resolve through the `use` statement;
     *   - neither — the parent is in the file's own namespace.
     *
     * @param string $source    The controller's source
     * @param string $namespace The namespace it declares
     * @param string $token     Whatever followed `extends`
     */
    private function resolveParent(string $source, string $namespace, string $token): string
    {
        if (str_starts_with($token, '\\')) {
            return ltrim($token, '\\');
        }

        preg_match_all(
            '/^\s*use\s+([\w\\\\]+)(?:\s+as\s+(\w+))?\s*;/m',
            $source,
            $imports,
            PREG_SET_ORDER
        );

        foreach ($imports as $import) {
            $alias = $import[2] ?? '';
            if ($alias === '') {
                $alias = substr((string) strrchr('\\' . $import[1], '\\'), 1);
            }
            if ($alias === $token) {
                return $import[1];
            }
        }

        return $namespace . '\\' . $token;
    }

    /**
     * Builds ControllersContractTest.php — structural smoke tests for the controllers
     * this run actually wrote.
     *
     * Every app controller must:
     *   (1) load via autoload without fatal errors,
     *   (2) extend the correct framework parent.
     *
     * These tests give instant feedback when a namespace, use-statement,
     * or extends clause is wrong in a freshly generated project.
     *
     * **The roster is read off the disk, not written down here.** It used to be a
     * hand-maintained list guarded by feature flags, and it drifted in both directions
     * at once: it named twelve controllers under `{$namespace}\Controllers` that the
     * scaffold writes to `{$namespace}\Admin\Controllers`, so a generated project
     * opened with 24 errors of the form `Class "App\Controllers\Dashboard" not found`
     * — and it missed four it had written, which were therefore never checked at all.
     * Twelve false failures are worse than the four real gaps: they say the scaffold is
     * broken on the first command a developer runs.
     *
     * {@see scaffoldTests()} runs after every controller is written, so the files are
     * there to be read. The expected parent is resolved from each controller's own
     * `extends` clause and imports — a generated file, so this is the generator's
     * intent rather than an independent opinion, and the assertion is still worth
     * making: it fails when the named parent does not exist, and it fails in the
     * project when somebody re-parents a controller by hand without saying so.
     */
    private function buildControllersContractTest(): string
    {
        $rows = '';
        $seen = [];
        foreach ($this->scaffoldedControllers() as $class => $parent) {
            // The short name reads best in PHPUnit's output. `Admin\Users` beside
            // `Users` would collide, so a repeat keeps its last two segments.
            $parts = explode('\\', $class);
            $label = end($parts);
            if (isset($seen[$label])) {
                $label = $parts[count($parts) - 2] . '\\\\' . $label;
            }
            $seen[$label] = true;

            $rows .= "            '" . $label . "' => ['" . addslashes($class) . "', '"
                . addslashes($parent) . "'],\n";
        }

        return <<<PHP
<?php

declare(strict_types=1);

namespace Tests\\Unit\\Controllers;

use PHPUnit\\Framework\\TestCase;
use PHPUnit\\Framework\\Attributes\\DataProvider;

/**
 * Structural contract tests for all thin-delegation controllers.
 *
 * Every generated controller must:
 *   1. Be loadable via autoload without causing a fatal error.
 *   2. Extend the correct framework parent so it inherits the expected actions.
 *
 * These tests prove no class-name, namespace, or extends clause is wrong.
 * They run in pure PHP (no database, no HTTP) and are extremely fast.
 *
 * The rows were generated from the controllers that existed when this project was
 * scaffolded — class names as strings, so a controller that does not load fails the
 * assertion rather than erroring in the data provider. If you add a controller, add a
 * row; if you re-parent one, update its row, which is the point of the second column.
 */
class ControllersContractTest extends TestCase
{
    /**
     * Every controller must be instantiable and extend the right framework class.
     *
     * A wrong extends clause (e.g. a typo, removed use-import, or renamed class)
     * would cause a fatal error on the first real HTTP request but might otherwise
     * go undetected until production.
     */
    #[DataProvider('provideControllers')]
    public function testControllerCanBeInstantiatedAndExtendsCorrectParent(
        string \$class,
        string \$expectedParent
    ): void {
        // Act — instantiate with null application (no DB or HTTP needed)
        \$controller = new \$class(null);

        // Assert — correct inheritance so the framework can dispatch requests
        \$this->assertInstanceOf(
            \$expectedParent,
            \$controller,
            "\$class must extend or implement \$expectedParent"
        );
    }

    /**
     * Every controller must expose only valid, callable action methods.
     *
     * A controller that registers an action via addaction() but does not
     * define the corresponding method would throw a fatal error when the
     * router tries to dispatch that URL.
     */
    #[DataProvider('provideControllers')]
    public function testControllerHasNoUnreachableRegisteredActions(
        string \$class,
        string \$expectedParent
    ): void {
        // Arrange
        \$controller = new \$class(null);
        \$ref        = new \\ReflectionClass(\$controller);
        \$prop       = \$ref->getProperty('actions');
        \$actions    = \$prop->getValue(\$controller);

        // Assert — every registered action maps to a real method
        foreach (\$actions as \$action) {
            \$this->assertTrue(
                \$ref->hasMethod(\$action),
                "\$class registers action '\$action' via addaction() but the method does not exist"
            );
        }
    }

    // -------------------------------------------------------------------------
    // Data provider
    // -------------------------------------------------------------------------

    public static function provideControllers(): array
    {
        return [
{$rows}        ];
    }
}
PHP;
    }

    private function buildLoginControllerTest(string $namespace): string
    {
        return <<<PHP
<?php

declare(strict_types=1);

namespace Tests\\Unit\\Controllers;

use PHPUnit\\Framework\\TestCase;
use {$namespace}\\Controllers\\Login;
use Pramnos\\Auth\\Controllers\\Account;

/**
 * Unit tests for the Login controller.
 *
 * The scaffolded Login controller is a thin alias that binds the /login URL to
 * the framework's Account login flow (password -> 2FA/passkey step-up -> session,
 * via LoginFlow). It reimplements no login logic, so these tests only pin the
 * alias contract; the flow itself is covered by the framework's own test suite.
 */
class LoginControllerTest extends TestCase
{
    /** Login must delegate to the framework Account controller. */
    public function testExtendsFrameworkAccountController(): void
    {
        \$this->assertTrue(
            is_subclass_of(Login::class, Account::class),
            'Login must extend the framework Account controller'
        );
    }

    /** Form actions post under /login (routeBase). */
    public function testUsesLoginRouteBase(): void
    {
        \$ref   = new \\ReflectionClass(Login::class);
        \$login = \$ref->newInstanceWithoutConstructor();
        \$prop  = \$ref->getProperty('routeBase');
        // Note: ReflectionProperty::setAccessible() is a no-op since PHP 8.1 and
        // deprecated in 8.5 — reading the value needs no accessibility toggle.
        \$this->assertSame('login', \$prop->getValue(\$login),
            'Login form actions must post under /login');
    }

    /** The bare /login URL shows the sign-in form (not the account dashboard). */
    public function testDisplayIsOverriddenToShowLoginForm(): void
    {
        \$ref = new \\ReflectionMethod(Login::class, 'display');
        \$this->assertSame(Login::class, \$ref->getDeclaringClass()->getName(),
            'Login::display() must override the inherited dashboard display');
    }
}
PHP;
    }

    private function buildAuthFlowIntegrationTest(string $namespace): string
    {
        return <<<PHP
<?php

declare(strict_types=1);

namespace Tests\\Integration;

use Tests\\BaseTestCase;
use {$namespace}\\Controllers\\Login;

/**
 * Integration test for the authentication flow.
 *
 * These tests run against the real test database (configured in
 * app/config/testsettings.php) and verify that the full login/logout
 * lifecycle works end-to-end.
 *
 * To run these tests you need the test database to be migrated first:
 *   php pramnos migrate:framework --env=test
 *
 * Then run:
 *   ./dockertest --testsuite Integration
 */
class AuthFlowTest extends BaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        if (session_status() === PHP_SESSION_NONE) {
            session_start();
        }
    }

    protected function tearDown(): void
    {
        \$_POST = [];
        \$_SERVER['REQUEST_METHOD'] = 'GET';
        unset(\$_SESSION['user'], \$_SESSION['logged'], \$_SESSION['login_error']);
        parent::tearDown();
    }

    // -----------------------------------------------------------------------
    // Auth::auth() — low-level tests
    // -----------------------------------------------------------------------

    /**
     * Auth::auth() returns false for a non-existent user.
     *
     * This is the baseline check: the auth system must be wired up and
     * the users table must exist. A misconfigured addon stack or missing
     * migration will throw an exception instead of returning false.
     */
    public function testAuthReturnsFalseForUnknownUser(): void
    {
        // Arrange
        \$auth = \\Pramnos\\Auth\\Auth::getInstance();

        // Act
        \$result = \$auth->auth('no_such_user_' . bin2hex(random_bytes(4)), 'wrongpassword');

        // Assert — must return false, not throw
        \$this->assertFalse(\$result, 'auth() must return false for unknown users, not throw an exception');
    }

    /**
     * Auth::auth() returns true and sets \$_SESSION['logged'] for a valid user.
     *
     * This is the golden path: correct credentials → authenticated session.
     * With no user addon registered, Auth's built-in login lifecycle
     * (executeDefaultLogin) sets \$_SESSION['logged'] after a successful auth().
     */
    public function testAuthReturnsTrueAndSetsSessionForValidUser(): void
    {
        // Arrange — create a test user via the User model so all NOT NULL columns
        // get correct default values regardless of which columns have DB-level DEFAULTs.
        \$user            = new \\Pramnos\\User\\User();
        \$user->username  = 'testuser_auth';
        \$user->email     = 'testuser@example.com';
        \$user->usertype  = 50;
        \$user->validated = 1;
        \$user->save();

        // setPassword() must be called after save() because it salts with the
        // real userid — which is only known after the INSERT returns.
        \$userId = (int) \$user->userid;
        \$user->setPassword('testpass123');
        \$user->save();

        \$auth = \\Pramnos\\Auth\\Auth::getInstance();
        unset(\$_SESSION['logged']);

        // Act
        \$result = \$auth->auth('testuser_auth', 'testpass123');

        // Assert — authentication must succeed
        \$this->assertTrue(\$result, 'auth() must return true for valid credentials');

        // Assert — session must be marked as logged in (built-in login lifecycle)
        \$this->assertNotEmpty(\$_SESSION['logged'] ?? null,
            '\$_SESSION[logged] must be set after successful auth via Auth::executeDefaultLogin()');

        // Cleanup. The builder resolves the prefix and quotes per driver.
        \$db = \\Pramnos\\Database\\Database::getInstance();
        \$db->queryBuilder()->table('#PREFIX#users')->where('userid', \$userId)->delete();
    }

    // -----------------------------------------------------------------------
    // Login::login() — controller-level integration tests
    //
    // login() is CSRF-protected and reads the request method from
    // \$_SERVER['REQUEST_METHOD']; we set POST and mock the checkCsrf() seam to
    // true so the test drives the credential path directly. redirect() is mocked
    // so no HTTP headers are sent in the runner.
    // -----------------------------------------------------------------------

    /**
     * login() redirects to the application root on successful authentication.
     *
     * Creates a real user, submits valid credentials via \$_POST, and confirms
     * the controller calls redirect() with the site root URL (the true branch of
     * presentResult()).
     */
    public function testLoginRedirectsToHomeOnSuccessfulLogin(): void
    {
        // Arrange — a disposable test user with a known password
        \$user            = new \\Pramnos\\User\\User();
        \$user->username  = 'testuser_login_ok';
        \$user->email     = 'login_ok@example.com';
        \$user->usertype  = 50;
        \$user->validated = 1;
        \$user->save();
        \$userId = (int) \$user->userid;
        \$user->setPassword('correctpass');
        \$user->save();

        unset(\$_SESSION['user'], \$_SESSION['logged']);
        \$_SERVER['REQUEST_METHOD'] = 'POST';
        \$_POST = ['username' => 'testuser_login_ok', 'password' => 'correctpass'];

        \$login = \$this->getMockBuilder(Login::class)
            ->setConstructorArgs([null])
            ->onlyMethods(['redirect', 'checkCsrf'])
            ->getMock();
        \$login->method('checkCsrf')->willReturn(true);

        // Assert — on success the controller sends the user to the site root (sURL)
        \$login->expects(\$this->once())
            ->method('redirect')
            ->with(\$this->stringContains(sURL));

        // Act
        \$login->login();

        // Cleanup
        \$db = \\Pramnos\\Database\\Database::getInstance();
        \$db->queryBuilder()->table('#PREFIX#users')->where('userid', \$userId)->delete();
    }

    /**
     * login() re-renders the sign-in form and does NOT authenticate when the
     * password is wrong (the invalid-credentials branch of presentResult()).
     */
    public function testLoginRejectsInvalidCredentials(): void
    {
        // Arrange — a real user, but submit the wrong password
        \$user            = new \\Pramnos\\User\\User();
        \$user->username  = 'testuser_login_fail';
        \$user->email     = 'login_fail@example.com';
        \$user->usertype  = 50;
        \$user->validated = 1;
        \$user->save();
        \$userId = (int) \$user->userid;
        \$user->setPassword('rightpassword');
        \$user->save();

        unset(\$_SESSION['user'], \$_SESSION['logged']);
        \$_SERVER['REQUEST_METHOD'] = 'POST';
        \$_POST = ['username' => 'testuser_login_fail', 'password' => 'wrongpassword'];

        \$login = \$this->getMockBuilder(Login::class)
            ->setConstructorArgs([null])
            ->onlyMethods(['redirect', 'checkCsrf'])
            ->getMock();
        \$login->method('checkCsrf')->willReturn(true);

        // Assert — a rejected login never redirects
        \$login->expects(\$this->never())->method('redirect');

        // Act — login() returns the re-rendered form on failure
        \$result = \$login->login();

        // Assert — the form is returned and no logged-in session was established
        \$this->assertIsString(\$result, 'a rejected login must re-render the login form');
        \$this->assertEmpty(\$_SESSION['logged'] ?? null,
            'invalid credentials must not establish a logged-in session');

        // Cleanup
        \$db = \\Pramnos\\Database\\Database::getInstance();
        \$db->queryBuilder()->table('#PREFIX#users')->where('userid', \$userId)->delete();
    }
}
PHP;
    }

    private function getPhpunitXml(): string
    {
        return <<<XML
<?xml version="1.0" encoding="UTF-8"?>
<phpunit xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance"
         xsi:noNamespaceSchemaLocation="https://schema.phpunit.de/11.0/phpunit.xsd"
         bootstrap="tests/bootstrap.php"
         colors="true"
         displayDetailsOnTestsThatTriggerDeprecations="true"
         displayDetailsOnTestsThatTriggerWarnings="true">
    <extensions>
        <!--
            Request state — the identity, the document, the gate, the server globals — is
            per-request in production and process-wide in a test run. Without these, state left by one test answers
            for every test after it — and the failure surfaces in some unrelated test
            far away, where it looks like a bug in that test. This cost the framework
            itself 135 failures once, and three more on a separate occasion.

            Keep them. If a test needs a specific identity or document type, it still
            establishes one in setUp(): the reset runs before that.
        -->
        <!--
            And per test class, the process as tests/bootstrap.php left it: settings, the
            connection, the application, Auth, Permissions, the registries, the superglobals.
            What the bootstrap set up stays; what a class added is gone before the next one.
        -->
        <bootstrap class="Pramnos\\Framework\\Testing\\ProcessStateIsolation"/>
        <bootstrap class="Pramnos\\Framework\\Testing\\RequestIdentityIsolation"/>
        <bootstrap class="Pramnos\\Framework\\Testing\\DocumentIsolation"/>
        <bootstrap class="Pramnos\\Framework\\Testing\\GateIsolation"/>
        <bootstrap class="Pramnos\\Framework\\Testing\\ServerGlobalIsolation"/>
    </extensions>

    <testsuites>
        <testsuite name="Unit">
            <directory>tests/Unit</directory>
        </testsuite>
        <testsuite name="Integration">
            <directory>tests/Integration</directory>
        </testsuite>
    </testsuites>
    <source>
        <include>
            <directory suffix=".php">./src</directory>
        </include>
    </source>
</phpunit>
XML;
    }

    /**
     * The app/search.php stub — the official place to declare searchable entities.
     *
     * Loaded by `Search\Registry::loadDefinitions()`, which the `/admin/search`
     * endpoint calls. The same convention as `app/schedule.php`: declarations live in
     * code, not in a table, so they are reviewable in a diff.
     *
     * `User` is registered when the auth feature is on, because it is the one entity the
     * framework itself owns — an omnibox that starts out searching nothing is
     * indistinguishable from a broken one.
     *
     * @param  array<int, string> $features Enabled feature flags
     */
    private function getSearchTemplate(array $features): string
    {
        $userBlock = in_array('auth', $features, true)
            ? <<<'PHP'

// The framework's own entity. Users are searched by username and email — the columns
// User::apiListSearchConditions() looks at.
Registry::register('Users', \Pramnos\User\User::class, [
    'display' => ['username', 'email'],
    'url'     => '/users/edit/:id',
]);

PHP
            : <<<'PHP'

// Nothing is registered yet: the search box renders only once something is.

PHP;

        return <<<PHP
<?php

/**
 * Searchable entities.
 *
 * This file is loaded by `Pramnos\Search\Registry::loadDefinitions()`, which the
 * `GET /admin/search` endpoint calls. Each registered source is queried with the same
 * term and its results come back as a group.
 *
 * Per-entity search needs nothing here: every model implements `ApiListSource`, so a
 * `Datatable` or a generated CRUD list already searches. This file is only about the
 * cross-entity box — one term, several entities.
 *
 * Options:
 *   display    — columns to show. First is the title, the rest become the subtitle.
 *   url        — link pattern; `:id` is replaced with the primary key.
 *   limit      — cap for this source (default: 5).
 *   permission — an ability name (checked with Gate) or fn(\$user): bool. A source the
 *                viewer may not see is left out of the response entirely. Without one, a
 *                source shows only to administrators; open it to everybody with
 *                fn(\$user) => true.
 *   filter     — a WHERE body applied before the term. As a callable it receives the
 *                current user, which is how a per-viewer scope is written.
 *
 * Both permission and filter fail closed: a source whose permission cannot be evaluated,
 * or whose filter callable returns no scope, is dropped rather than returned unscoped.
 */

use Pramnos\Search\Registry;
{$userBlock}
// Add your own:
//
// Registry::register('Orders', \\Your\\App\\Models\\Order::class, [
//     'display'    => ['reference', 'customer_name'],
//     'url'        => '/orders/edit/:id',
//     'permission' => 'orders.list',
//     'filter'     => static fn(\$user) => 'deleted = 0 AND tenant_id = ' . (int) \$user->tenantid,
// ]);

PHP;
    }

    /**
     * The app/schedule.php stub — the official place to declare scheduled tasks.
     * Loaded by `pramnos schedule:run` / `schedule:list`.
     */
    private function getScheduleTemplate(): string
    {
        return <<<'PHP'
<?php

/**
 * Scheduled tasks.
 *
 * This file is loaded by `pramnos schedule:run` and `pramnos schedule:list`.
 * Register tasks with the Scheduler API; a system cron should run schedule:run
 * every minute:
 *
 *   * * * * * cd /path/to/app && php <cli> schedule:run >> /dev/null 2>&1
 *
 * Tasks are defined here in code (not stored in a database).
 */

use Pramnos\Scheduling\Scheduler;

// Examples — uncomment/edit:
//
// Scheduler::command('cache:clear')->daily()->at('03:00');
// Scheduler::command('queue:cleanup')->hourly();
// Scheduler::call(function () {
//     // ... custom work ...
// })->everyFifteenMinutes()->withoutOverlapping();

PHP;
    }

    /**
     * The rewrite rules a web root needs regardless of application style.
     *
     * Two things belong here rather than in each of the three places that write
     * an `.htaccess`, because both were missing from all three.
     *
     * **The Authorization header.** Apache does not pass it to PHP-FPM or CGI
     * unless it is copied into the environment first. Every request that
     * authenticates with `Authorization: Bearer …` — which is every generic HTTP
     * client, every OpenAPI console, every `curl` in a support ticket — arrives
     * looking anonymous. That reads as a rejected token, so the time goes into
     * the token and not into the header that never got there.
     *
     * **The well-known paths.** `init` scaffolds a `Discovery` controller
     * whenever the authserver feature is on, and its endpoints are named by
     * specification: `/.well-known/openid-configuration`, `jwks.json`,
     * `oauth-authorization-server`, `oauth-protected-resource`. None of those fit
     * the controller/action URL
     * shape, so without an explicit rule the scaffolded controller answers 404
     * on every documented address it has. The underscore spelling of
     * `openid_configuration` is in no specification and in plenty of clients;
     * answering it costs one line.
     *
     * `robots.txt` and `llms.txt` are **not** among them: they were written only for an
     * authserver, which is a feature about issuing tokens and has nothing to say about what
     * a crawler may read. Every site answers those two addresses, and a site that answers
     * 404 has not declined to have a policy — it has left the policy to whichever crawler
     * asked.
     *
     * @param  list<string> $features Enabled framework features
     * @return string Rules to place directly after `RewriteEngine On`
     */
    private static function commonRewriteRules(array $features): string
    {
        $rules = "\n# Apache does not hand the Authorization header to PHP-FPM or CGI on its\n"
            . "# own, so a bearer token would arrive as no token at all.\n"
            . "RewriteCond %{HTTP:Authorization} .\n"
            . "RewriteRule .* - [E=HTTP_AUTHORIZATION:%{HTTP:Authorization}]\n"
            . "\n# What a crawler and a language model read when they arrive uninvited.\n"
            . "# Generated rather than static files: the one line that matters in each is\n"
            . "# derived from this installation's own URL.\n"
            . "RewriteRule ^robots\\.txt$ index.php?r=MachineReadable/robots [L]\n"
            . "RewriteRule ^llms\\.txt$ index.php?r=MachineReadable/llms [L]\n";

        if (!in_array('authserver', $features, true)) {
            return $rules;
        }

        return $rules
            . "\n# OAuth2 and OpenID Connect fix these paths by specification, so they\n"
            . "# cannot be reached through the controller/action URL shape.\n"
            . "RewriteRule ^\\.well-known/openid-configuration$ index.php?r=Discovery/configuration [L]\n"
            . "RewriteRule ^\\.well-known/openid_configuration$ index.php?r=Discovery/configuration [L]\n"
            . "RewriteRule ^\\.well-known/jwks\\.json$ index.php?r=Discovery/jwks [L]\n"
            . "RewriteRule ^\\.well-known/oauth-authorization-server$ index.php?r=Discovery/oauth2Metadata [L]\n"
            . "RewriteRule ^\\.well-known/oauth-protected-resource$ index.php?r=Discovery/oauthProtectedResource [L]\n"
            . "RewriteRule ^\\.well-known/oauth-protected-resource/(.+)$ index.php?r=Discovery/oauthProtectedResource&resource_path=$1 [L]\n"
            . "RewriteRule ^\\.well-known/health$ index.php?r=Discovery/health [L]\n";
    }

    private function getIndexTemplate(string $namespace = 'Pramnos'): string
    {
        return <<<PHP
<?php
define('ROOT', dirname(__DIR__));
define('SP', 1);
require ROOT . '/vendor/autoload.php';

\$app = new \\$namespace\\Application();
\$app->init();

// Run the HTTP middleware declared in app.php ('middleware' => [...]) around
// the dispatch. SessionTrackingMiddleware lives here so session/device tracking
// is explicit and opt-in rather than a hidden boot side-effect. When the stack
// is empty the pipeline is a straight passthrough.
\$pipeline = new \\Pramnos\\Http\\MiddlewarePipeline();
foreach (\$app->getMiddleware() as \$middleware) {
    \$pipeline->pipe(\$middleware);
}

echo \$pipeline->run(
    \\Pramnos\\Http\\Request::getInstance(),
    static function () use (\$app) {
        \$app->exec();
        return \$app->render();
    }
);
PHP;
    }

    /**
     * @param bool $withNode   Install Node/npm in the app image (API docs generator
     *                         and/or a SPA stack with a Vite build need it)
     * @param int  $spaDevPort When non-zero, publish this port too so Vite's dev
     *                         server is reachable from the host
     */
    private function scaffoldDocker(string $namespace, int $port, string $dbType, string $dbName, string $dbUser, string $dbPass, string $cacheSystem, string $dbRootPass, string $cliName = '', bool $withNode = false, int $spaDevPort = 0, array $features = []): void
    {
        $isPostgres = ($dbType === 'postgresql' || $dbType === 'timescaledb');
        $slug       = strtolower(str_replace([' ', '_'], '-', $namespace));

        /*
         * Pinned, not `latest-pg17`.
         *
         * `latest` is a moving target that is always at least as new as any real host and
         * usually newer, so development could not be behind production and therefore could
         * not reproduce it. That is not hypothetical: three framework migrations failed
         * permanently on a production host with `invalid continuous aggregate view`, and
         * every suite run had passed — a continuous aggregate containing
         * `percentile_cont(…)` or `COUNT(DISTINCT …)` is accepted by 2.30.0 and refused by
         * 2.26.4.
         *
         * 2.26.4 is a platform fact rather than an old choice: Timescale stopped building
         * for Debian 11, so on bullseye with PostgreSQL 17 it is the newest installable
         * package and upgrading the extension means upgrading the operating system. A
         * project that knows its hosts are newer can raise this line; one that does not
         * now develops against the oldest version the framework still supports.
         */
        $image = match ($dbType) {
            'timescaledb' => 'timescale/timescaledb:2.26.4-pg17',
            'mysql'       => 'mysql:8.0',
            default       => 'postgres:latest',
        };

        $extraVolumes = $this->detectFrameworkDevVolume();

        // Vite's dev server runs inside the same container (npm run dev), so its
        // port is published alongside Apache's when a SPA build stack is in play.
        $devPortMapping = $spaDevPort > 0
            ? "      - \"$spaDevPort:$spaDevPort\"\n"
            : '';

        // UID/GID come from .env (written by init with the host user's ids), so
        // the image's www-data matches the person who owns the checkout.
        $compose  = "services:\n  app:\n    container_name: {$slug}_php\n"
            . "    build:\n      context: .\n      args:\n"
            . "        UID: \${UID:-1000}\n        GID: \${GID:-1000}\n"
            . "    ports:\n      - \"$port:80\"\n$devPortMapping    volumes:\n      - .:/var/www/html\n$extraVolumes    depends_on:\n      - db\n";

        if ($cacheSystem !== 'none') {
            $compose .= "      - cache\n";
        }

        $compose .= "  db:\n    container_name: {$slug}_db\n    image: $image\n";

        if ($dbType === 'mysql') {
            $compose .= "    volumes:\n      - ./docker/mysql-init:/docker-entrypoint-initdb.d\n";
        }

        // `${...}`, not the values: docker-compose.yml is committed, and this is where
        // the database password used to be written in plain text. Compose interpolates
        // from the same .env the application reads, so there is one place to change a
        // credential and one place it can leak from. An unset variable interpolates
        // empty and the database image refuses to start, which is the right kind of
        // loud — a silently password-less database would be worse.
        $compose .= "    environment:\n";
        if ($isPostgres) {
            $compose .= "      POSTGRES_DB: \${APP_DB_NAME}\n      POSTGRES_USER: \${APP_DB_USER}\n      POSTGRES_PASSWORD: \${APP_DB_PASSWORD}\n";
        } else {
            $compose .= "      MYSQL_DATABASE: \${APP_DB_NAME}\n      MYSQL_USER: \${APP_DB_USER}\n      MYSQL_PASSWORD: \${APP_DB_PASSWORD}\n      MYSQL_ROOT_PASSWORD: \${APP_DB_ROOT_PASSWORD}\n";
            // No general log. It wrote every statement the server ran to a file that was never
            // rotated, on every project, including the test runs that issue tens of thousands.
            // The debug bar shows a request's queries; the comment says how to turn the log on
            // for a session that needs the server's own view.
            $compose .= "    # To log every statement while debugging, append to the command below:\n"
                . "    #   --general-log=1 --general-log-file=/var/lib/mysql/general-log.log\n";
            $compose .= "    command: mysqld --default-authentication-plugin=mysql_native_password --sql_mode=\"NO_AUTO_VALUE_ON_ZERO\"\n";
            $this->mkdir('docker/mysql-init');
            $this->writeFile('docker/mysql-init/init.sql', "GRANT ALL PRIVILEGES ON *.* TO '$dbUser'@'%';\nFLUSH PRIVILEGES;\n");
        }

        // A healthcheck, so the supervisor below can wait for a database that accepts
        // connections rather than one whose container has merely started. 127.0.0.1 for
        // MySQL: the image's first-run init server listens on the socket only, so a TCP ping
        // does not pass before the real server is up.
        $compose .= $isPostgres
            ? "    healthcheck:\n      test: [\"CMD-SHELL\", \"pg_isready -U \$\${POSTGRES_USER} -d \$\${POSTGRES_DB}\"]\n"
            : "    healthcheck:\n      test: [\"CMD\", \"mysqladmin\", \"ping\", \"-h\", \"127.0.0.1\", \"--silent\"]\n";
        $compose .= "      interval: 5s\n      timeout: 5s\n      retries: 30\n";

        if ($cacheSystem !== 'none') {
            $compose .= "  cache:\n    container_name: {$slug}_cache\n    image: $cacheSystem:latest\n";
        }

        /*
         * The supervisor, when the enabled features give it something to supervise.
         *
         * Without it, development runs no background work at all: the queue fills and nobody
         * empties it, the schedule's periodic jobs never run, and both look like the code
         * being wrong rather than absent. The bugs then wait for production, which is the one
         * place they cannot be looked at — and the first symptom is usually a screen with no
         * rows on it, which reads as a broken query.
         *
         * It shares the app image and the app's volume, so it runs the code the site is
         * running rather than a copy that drifts.
         *
         * No restart policy. This is a development compose file, and `unless-stopped` brought
         * the supervisor — and with it the database and cache it depends on — back up on every
         * boot of the developer's machine, whether or not they were working on this project.
         * The container's worst failure is a *clean* exit: started before the database accepts
         * connections, the framework boots into its maintenance page and returns 0, so no
         * restart policy would bring it back anyway. `condition: service_healthy` removes that
         * race instead: the supervisor starts only once the database answers.
         *
         * `user: www-data`, like every `exec` the wrappers run: the image maps that user to the
         * host's ids. As root, this container is usually the first thing to touch `var/` on a
         * fresh clone, and creates it root-owned — after which the test bootstrap's lock file
         * and the application's logs can no longer be written by anyone else.
         */
        if ($cliName !== '' && self::needsDaemonSupervisor($features)) {
            $compose .= "  daemons:\n    container_name: {$slug}_daemons\n"
                . "    build:\n      context: .\n      args:\n"
                . "        UID: \${UID:-1000}\n        GID: \${GID:-1000}\n"
                . "    user: www-data\n"
                . "    command: php /var/www/html/$cliName.php daemons:start\n"
                . "    volumes:\n      - .:/var/www/html\n$extraVolumes"
                . "    depends_on:\n      db:\n        condition: service_healthy\n";

            if ($cacheSystem !== 'none') {
                $compose .= "      cache:\n        condition: service_started\n";
            }
        }

        /*
         * No database-tool container.
         *
         * There used to be one — `adminer` for PostgreSQL, `phpmyadmin` for MySQL — on the port
         * next to the application's. The framework serves Adminer itself now, at `/adminer`,
         * behind the application's own gate: root usertype on any deployment, or a development
         * environment subject to the DevPanel's floor, and a 404 for everybody else.
         *
         * A second container is worse than redundant. It is a database administration tool on a
         * published port with no authentication of its own beyond the database password, in a
         * compose file people copy to servers — and it is the piece nobody remembers is there.
         * `composer require vrana/adminer` and the route replace it.
         */

        $this->writeFile('docker-compose.yml', $compose);
        $this->ensureHostUserEnv();

        $phpExts  = $isPostgres ? 'pdo_pgsql pgsql' : 'pdo_mysql mysqli';
        $docRoot  = '/var/www/html/' . $this->webRoot;

        $dockerfile  = "FROM php:8.5-apache\n";
        // The database command-line client matching $dbType is installed on purpose:
        // TestEnvironment::setup() imports a schema dump by shelling out to psql /
        // mysql, and it redirects all output to /dev/null — so without the client the
        // import is a silent no-op and the test database just stays empty. It also
        // makes `./dockerbash` a usable place to poke at the database by hand.
        $dbClient = $isPostgres ? 'postgresql-client' : 'default-mysql-client';
        $dockerfile .= "RUN apt-get update && apt-get install -y libpq-dev libicu-dev libonig-dev libzip-dev libxml2-dev libpng-dev libjpeg-dev libwebp-dev libfreetype6-dev git unzip $dbClient\n";
        // Everything the tooling writes into the bind-mounted project (vendor/,
        // node_modules/, var/logs, migrations output) is created by the
        // container's web user. Remap www-data to the *host* user's ids at build
        // time so those files land owned by whoever ran init — otherwise the
        // project fills up with root-owned files and even deleting it needs
        // sudo. -o allows a duplicate id, which some hosts already use.
        $dockerfile .= "ARG UID=1000\n";
        $dockerfile .= "ARG GID=1000\n";
        $dockerfile .= "RUN groupmod -o -g \$GID www-data && usermod -o -u \$UID -g \$GID www-data\n";
        $dockerfile .= "COPY --from=composer:latest /usr/bin/composer /usr/bin/composer\n";
        $dockerfile .= "RUN docker-php-ext-configure intl\n";
        $dockerfile .= "RUN docker-php-ext-configure gd --with-jpeg --with-webp --with-freetype\n";
        $dockerfile .= "RUN docker-php-ext-install pdo $phpExts intl mbstring zip bcmath gd\n";

        /**
         * The extension for the cache backend this project chose.
         *
         * Without it the image cannot talk to the container that was just added
         * to docker-compose, and `Cache` falls back to files — **silently as far
         * as the application is concerned.** It does report the fallback (the
         * DevPanel reads "file fell back from redis"), and nothing else does: the
         * settings say redis, the service is running, every test passes, and the
         * cache is on disk.
         *
         * `redis` is the default answer to the init prompt, so this affected the
         * common path. It was found in a project whose Redis-only bugs could not
         * appear because Redis was never reached.
         */
        if ($cacheSystem === 'redis') {
            $dockerfile .= "RUN pecl install redis && docker-php-ext-enable redis\n";
        } elseif ($cacheSystem === 'memcached') {
            // libmemcached-dev is a build dependency of the extension, not a
            // runtime one for anything else, so it is installed here rather than
            // in the package list above.
            $dockerfile .= "RUN apt-get update && apt-get install -y libmemcached-dev zlib1g-dev"
                . " && pecl install memcached && docker-php-ext-enable memcached"
                . " && rm -rf /var/lib/apt/lists/*\n";
        }

        $dockerfile .= "RUN pecl install xdebug && docker-php-ext-enable xdebug\n";
        $dockerfile .= "RUN echo \"xdebug.mode=coverage\" >> /usr/local/etc/php/conf.d/docker-php-ext-xdebug.ini\n";
        // Node/npm, only when something in the project needs it: the OpenAPI /
        // RapiDoc generator, or a SPA stack with a Vite build. Keeping it in the
        // app image (rather than a second container) means one place to run
        // everything — ./dockernpm, ./testjs and the docs generator all shell
        // into the same service.
        if ($withNode) {
            $dockerfile .= "RUN apt-get update && apt-get install -y nodejs npm && rm -rf /var/lib/apt/lists/*\n";
        }
        $dockerfile .= "RUN a2enmod rewrite\n";
        $dockerfile .= "ENV APACHE_DOCUMENT_ROOT $docRoot\n";
        $dockerfile .= "RUN sed -ri -e 's!/var/www/html!$docRoot!g' /etc/apache2/sites-available/*.conf\n";
        $dockerfile .= "RUN printf \"<Directory $docRoot/>\\n\\tOptions Indexes FollowSymLinks\\n\\tAllowOverride All\\n\\tRequire all granted\\n</Directory>\" > /etc/apache2/conf-available/pramnos.conf && a2enconf pramnos\n";
        $dockerfile .= "WORKDIR /var/www/html\n";
        $dockerfile .= "COPY composer.json composer.lock* ./\n";
        $dockerfile .= "RUN composer install --no-scripts --no-autoloader || true\n";
        $dockerfile .= "COPY . .\n";
        $dockerfile .= "RUN composer dump-autoload\n";

        $this->writeFile('Dockerfile', $dockerfile);

        $dockerbashScript = $this->getDockerBashTemplate();
        $this->writeFile('dockerbash', $dockerbashScript);
        @chmod($this->targetBaseDir . '/dockerbash', 0755);

        $dockertestScript = $this->getDockerTestTemplate($namespace, $port);
        $this->writeFile('dockertest', $dockertestScript);
        @chmod($this->targetBaseDir . '/dockertest', 0755);

        if ($cliName !== '') {
            $cliWrapper = "#!/usr/bin/env bash\n# -u www-data: the image maps that user to the host user (see .env),\n# so anything the command writes stays owned by you.\ndocker-compose exec -u www-data app php $cliName.php \"\$@\"\n";
            $this->writeFile($cliName, $cliWrapper);
            @chmod($this->targetBaseDir . '/' . $cliName, 0755);
        }
    }

    /**
     * The id of the host user, so the container can write as them.
     *
     * posix_* is not compiled into every PHP build, hence the `id` fallback and
     * the 1000 default (the first non-root user on a Debian/Ubuntu host, which
     * is what the vast majority of development machines use).
     */
    public static function hostUserIds(): array
    {
        $uid = function_exists('posix_getuid') ? posix_getuid() : (int) trim((string) @shell_exec('id -u'));
        $gid = function_exists('posix_getgid') ? posix_getgid() : (int) trim((string) @shell_exec('id -g'));

        return [
            'UID' => $uid > 0 ? $uid : 1000,
            'GID' => $gid > 0 ? $gid : 1000,
        ];
    }

    /**
     * Record the host user's ids in .env, where docker-compose reads them.
     *
     * Compose interpolates ${UID}/${GID} from the environment or from .env —
     * and a plain shell does NOT export UID, so relying on the environment
     * silently falls back to the defaults. Writing them once, at init, makes
     * every later `docker-compose build` reproducible for this checkout.
     *
     * An existing .env is preserved: only missing keys are appended.
     */
    private function ensureHostUserEnv(): void
    {
        $path     = $this->targetBaseDir . '/.env';
        $existing = file_exists($path) ? (string) file_get_contents($path) : '';
        $append   = '';

        foreach (self::hostUserIds() as $key => $value) {
            if (!preg_match('/^' . $key . '=/m', $existing)) {
                $append .= "$key=$value\n";
            }
        }

        if ($append === '') {
            return;
        }

        $header = $existing === ''
            ? "# Host user ids, so files the container writes into the bind mount\n"
                . "# (vendor/, node_modules/, var/logs) belong to you and not to root.\n"
            : "\n# Host user ids for docker-compose build args.\n";

        if (!$this->skipWrite('.env')) {
            file_put_contents($path, $existing . $header . $append);
        }
    }

    private function detectFrameworkDevVolume(): string
    {
        $composerPath = $this->targetBaseDir . '/composer.json';
        if (!file_exists($composerPath)) {
            return '';
        }
        $composer = json_decode(file_get_contents($composerPath), true) ?: [];
        foreach ($composer['repositories'] ?? [] as $repo) {
            if (($repo['type'] ?? '') === 'path' && str_contains($repo['url'] ?? '', 'PramnosFramework')) {
                // test composer.json has no path repo for PramnosFramework
                return "      - {$repo['url']}:/var/www/PramnosFramework\n"; // @codeCoverageIgnore
            }
        }
        return '';
    }

    private function getDockerTestTemplate(string $namespace, int $port): string
    {
        $nsLower = strtolower($namespace);
        return <<<BASH
#!/usr/bin/env bash

# Prevent concurrent test runs against the shared Docker databases.
#
# The lock is a directory, not flock: `mkdir` is atomic on Linux, macOS and WSL
# alike, while flock is Linux-only. On macOS it is simply absent, and
# `flock: command not found` made every single run report that another run was
# already in progress — the suite could not be run at all.
#
# A PID file inside the lock directory lets a later run recognise a stale lock
# left behind by a process that was hard-killed before its EXIT trap ran.

nobrowser=false
coverage=false
nocoverage=false
testdox=false
force=false
keep=false
passthrough=()
for arg in "\$@"; do
    if [[ "\$arg" == "--nobrowser" ]]; then
        nobrowser=true
    elif [[ "\$arg" == "--coverage" ]]; then
        coverage=true
    elif [[ "\$arg" == "--nocoverage" || "\$arg" == "--no-coverage" ]]; then
        # Fully disable coverage collection for this run. phpunit.xml declares a
        # <coverage> block, so PHPUnit otherwise instruments every line via
        # Xdebug on EVERY run (slow). This flag overrides that and turns Xdebug
        # off entirely, for the fastest possible run.
        nocoverage=true
    elif [[ "\$arg" == "--testdox" ]]; then
        testdox=true
    elif [[ "\$arg" == "--force" ]]; then
        force=true
    elif [[ "\$arg" == "--keep" ]]; then
        # Leave up the containers this run had to start. Without it they are stopped on
        # exit, so a test run does not leave a database stack holding memory for days
        # afterwards. Containers that were already up are never touched.
        keep=true
    else
        passthrough+=("\$arg")
    fi
done

LOCK_DIR="/tmp/dockertest-{$nsLower}.lock.d"
LOCK_PID_FILE="\$LOCK_DIR/pid"

_lock_pid()     { cat "\$LOCK_PID_FILE" 2>/dev/null; }
_release_lock() { rm -rf "\$LOCK_DIR"; }
_acquire_lock() {
    if mkdir "\$LOCK_DIR" 2>/dev/null; then
        echo \$\$ >"\$LOCK_PID_FILE"
        return 0
    fi
    return 1
}

if [[ "\$force" == true ]]; then
    existing_pid=\$(_lock_pid)
    if [[ -n "\$existing_pid" ]] && kill -0 "\$existing_pid" 2>/dev/null; then
        echo "Killing existing dockertest process (PID: \$existing_pid) due to --force..." >&2
        kill -9 "\$existing_pid" 2>/dev/null
    fi
    _release_lock
fi

if ! _acquire_lock; then
    existing_pid=\$(_lock_pid)
    if [[ -z "\$existing_pid" ]] || ! kill -0 "\$existing_pid" 2>/dev/null; then
        echo "Stale lock detected (PID \${existing_pid:-unknown} is gone). Clearing and proceeding." >&2
        _release_lock
        _acquire_lock || { echo "Could not acquire lock after clearing stale entry." >&2; exit 1; }
    else
        echo "Another ./dockertest run is already in progress (PID: \${existing_pid})." >&2
        echo "  To kill it:  kill \$existing_pid  or run with --force" >&2
        exit 1
    fi
fi

# flock released itself when the process exited; a directory does not, so the
# release is explicit. Every early exit below goes through _release_lock, and
# this catches the rest — after stopping what this run started, so the next run
# cannot start containers this one is stopping.
started_here=false
_finish() {
    if [[ "\$started_here" == true && "\$keep" == false ]]; then
        echo "Stopping the containers this run started (--keep to leave them up)..."
        timeout -k 5 "\${DOCKERTEST_DOCKER_TIMEOUT:-45}" docker-compose stop >/dev/null 2>&1
    fi
    _release_lock
}
trap '_finish' EXIT

# Portable `timeout`. The daemon-hang guards below rely on GNU coreutils
# `timeout`, which is absent on macOS by default (there was no `timeout` and no
# `gtimeout`). Prefer a real one when present; otherwise fall back to a bash
# implementation that mirrors the two call forms used here — `timeout DURATION
# cmd…` and `timeout -k KILL_AFTER DURATION cmd…` — and, like GNU timeout,
# returns 124 when the command is killed for exceeding its deadline (the callers
# test for 124 to detect a wedged daemon).
# A note on the redirection inside the timer below.
#
# The timer subshell must not inherit stdout. Every caller here that captures
# output does so with a command substitution — `ps_out=\$(timeout … docker-compose
# ps)` — and a command substitution does not return when its command exits: it
# returns when the write end of the pipe is closed by *everything* holding it.
# The timer holds it, and the timer sleeps for the full duration. So a
# `docker-compose ps` that answered in 90 ms took the whole 45-second budget, and
# a run that executed no tests at all took 45.9 seconds.
#
# The stderr-only redirection that was here silenced the timer's noise and left
# stdout open, which is the file descriptor that matters.
_bash_timeout() {
    local kill_after=""
    if [[ "\$1" == "-k" ]]; then kill_after="\$2"; shift 2; fi
    local duration="\${1%[sS]}"; shift

    # The timer touches this marker the moment the deadline is reached — a
    # reliable "did we time out?" signal that survives the -k kill-after window
    # (during which the timer is still alive, so a liveness check misclassifies).
    local marker
    marker="\$(mktemp 2>/dev/null || echo "/tmp/dockertest-timeout.\$\$.\$RANDOM")"
    rm -f "\$marker"

    ( "\$@" ) &
    local cmd_pid=\$!

    (
        sleep "\$duration"
        : >"\$marker"
        kill -TERM "\$cmd_pid" 2>/dev/null
        if [[ -n "\$kill_after" ]]; then
            sleep "\$kill_after"
            kill -KILL "\$cmd_pid" 2>/dev/null
        fi
    ) >/dev/null 2>&1 &
    local timer_pid=\$!

    wait "\$cmd_pid" 2>/dev/null
    local rc=\$?

    # Command has exited (on its own, or via the timer's TERM/KILL). Stop the
    # timer and, if it had reached the deadline, report GNU timeout's 124.
    kill -TERM "\$timer_pid" 2>/dev/null
    wait "\$timer_pid" 2>/dev/null
    [[ -e "\$marker" ]] && rc=124
    rm -f "\$marker"
    return \$rc
}

if ! command -v timeout >/dev/null 2>&1; then
    if command -v gtimeout >/dev/null 2>&1; then
        timeout() { gtimeout "\$@"; }
    else
        timeout() { _bash_timeout "\$@"; }
    fi
fi

# Docker can hang indefinitely when the daemon is wedged (a common WSL / Docker
# Desktop failure mode). Bound every Docker control call below so a stuck daemon
# fails fast with a clear message instead of an endless, silent hang. The phpunit
# run further down is intentionally NOT time-limited.
DOCKER_CTL_TIMEOUT="\${DOCKERTEST_DOCKER_TIMEOUT:-45}"

_die_docker_wedged() {
    echo "" >&2
    echo "ERROR: Docker did not respond within \${DOCKER_CTL_TIMEOUT}s while running: \$1" >&2
    echo "The Docker daemon appears to be wedged (common on WSL / Docker Desktop)." >&2
    echo "Try restarting Docker Desktop, or run 'wsl.exe --shutdown' from PowerShell, then retry." >&2
    _release_lock
    exit 1
}

# Preflight: fail fast if the daemon is unresponsive or not running.
if ! timeout 15 docker version >/dev/null 2>&1; then
    echo "" >&2
    echo "ERROR: Docker is not responding (timed out after 15s, or the daemon is not running)." >&2
    echo "Start Docker Desktop / the daemon (on WSL you may need 'wsl.exe --shutdown' then reopen) and retry." >&2
    _release_lock
    exit 1
fi

# Capture ps output separately so a timeout (124) is distinguishable from
# "containers down" — piping straight to grep would hide the timeout.
ps_out=\$(timeout -k 5 "\$DOCKER_CTL_TIMEOUT" docker-compose ps 2>/dev/null)
[[ \$? -eq 124 ]] && _die_docker_wedged "docker-compose ps"
if ! grep -q "app.*Up" <<<"\$ps_out"; then
    echo "Containers not running. Starting them..."
    started_here=true
    if ! timeout -k 10 300 docker-compose up -d; then
        rc=\$?
        [[ \$rc -eq 124 ]] && _die_docker_wedged "docker-compose up -d"
        echo "ERROR: 'docker-compose up -d' failed (exit \$rc)." >&2
        _release_lock
        exit 1
    fi
    # A database container that is up is not yet a database that answers. Wait for its
    # healthcheck; a compose file written before it had one reports none, and is given
    # the few seconds this used to sleep.
    echo "Waiting for the database..."
    db_id=\$(docker-compose ps -q db 2>/dev/null)
    for _ in \$(seq 1 120); do
        health=\$(docker inspect --format '{{if .State.Health}}{{.State.Health.Status}}{{else}}none{{end}}' "\$db_id" 2>/dev/null)
        [[ "\$health" == "healthy" ]] && break
        [[ "\$health" == "none" || -z "\$health" ]] && { sleep 5; break; }
        sleep 1
    done
fi

if [ ! -f "vendor/bin/phpunit" ]; then
    echo "Dependencies missing. Running composer install..."
    docker-compose exec -u www-data -e COMPOSER_HOME=/tmp/composer app composer install
fi

extra_flags="--display-deprecations --display-warnings --display-notices --display-phpunit-deprecations"
[[ "\$testdox" == true ]] && extra_flags="\$extra_flags --testdox"

if [[ "\$coverage" == true ]]; then
    mkdir -p coverage
    # Clover beside the HTML. The HTML report is for a person; `coverage/clover.xml` is what a
    # tool reads — the `coverage` MCP tool answers "which lines of my change are uncovered"
    # from it, and without the file that question has no answer at all.
    docker-compose exec -u www-data app vendor/bin/phpunit --coverage-html coverage \
        --coverage-clover coverage/clover.xml \$extra_flags "\${passthrough[@]}"
    phpunit_status=\$?
elif [[ "\$nocoverage" == true ]]; then
    # --no-coverage overrides any <coverage> block in phpunit.xml; XDEBUG_MODE=off
    # removes the per-line instrumentation overhead completely.
    docker-compose exec -u www-data -e XDEBUG_MODE=off app vendor/bin/phpunit --no-coverage \$extra_flags "\${passthrough[@]}"
    phpunit_status=\$?
else
    docker-compose exec -u www-data app vendor/bin/phpunit \$extra_flags "\${passthrough[@]}"
    phpunit_status=\$?
fi

if [[ "\$coverage" == true && "\$nobrowser" == false && -f ./coverage/index.html ]]; then
    if command -v wslpath > /dev/null; then
        win_path=\$(wslpath -w "\$(pwd)")
        explorer.exe "\$win_path\\coverage\\index.html"
    elif [[ "\$OSTYPE" == "linux-gnu"* ]] && command -v xdg-open > /dev/null; then
        xdg-open ./coverage/index.html
    elif [[ "\$OSTYPE" == "darwin"* ]]; then
        open ./coverage/index.html
    fi
fi

# The result of the run, not of the last thing the script happened to do. Without
# this the script's status is the coverage block's, and an `if` whose condition is
# false exits 0 — so a red suite reports success to everything that does not read
# the summary on screen: a `&&` chain, a git hook, a CI step.
exit \$phpunit_status
BASH;
    }

    private function getDockerBashTemplate(): string
    {
        return <<<BASH
#!/usr/bin/env bash

# Bound Docker control calls so a wedged daemon (common on WSL / Docker Desktop)
# fails fast with a clear message instead of hanging silently.
DOCKER_CTL_TIMEOUT="\${DOCKERTEST_DOCKER_TIMEOUT:-45}"

if ! timeout 15 docker version >/dev/null 2>&1; then
    echo "ERROR: Docker is not responding (timed out, or the daemon is not running)." >&2
    echo "Start Docker Desktop / the daemon and retry." >&2
    exit 1
fi

ps_out=\$(timeout "\$DOCKER_CTL_TIMEOUT" docker-compose ps 2>/dev/null)
if [[ \$? -eq 124 ]]; then
    echo "ERROR: Docker did not respond within \${DOCKER_CTL_TIMEOUT}s. The daemon may be wedged." >&2
    exit 1
fi
if ! grep -q "app.*Up" <<<"\$ps_out"; then
    echo "Containers not running. Starting them..."
    timeout 300 docker-compose up -d || { echo "ERROR: 'docker-compose up -d' failed or timed out." >&2; exit 1; }
    sleep 5
fi

docker-compose exec -u www-data app bash
BASH;
    }

    private function updateComposerJson(string $appName, string $namespace, string $userName, string $userEmail, OutputInterface $output): void
    {
        $composerPath = $this->targetBaseDir . '/composer.json';
        if (!file_exists($composerPath)) {
            return;
        }
        $composer = json_decode(file_get_contents($composerPath), true);
        if (!$composer) {
            // tests scaffold a valid composer.json so decode always succeeds
            return; // @codeCoverageIgnore
        }

        $slug = strtolower(str_replace([' ', '_'], '-', $appName));

        $composer['name']        = "app/$slug";
        $composer['description'] = "Pramnos Application: $appName";
        $composer['authors']     = [['name' => $userName, 'email' => $userEmail]];
        $composer['keywords']    = ['pramnos', 'framework', 'application', $slug];

        if (!isset($composer['require-dev'])) {
            // scaffold composer.json already has require-dev
            $composer['require-dev'] = []; // @codeCoverageIgnore
        }
        $composer['require-dev']['phpunit/phpunit'] = '^11.0';
        // PsySH powers a rich `pramnos tinker` REPL; without it tinker falls back
        // to a minimal built-in shell.
        $composer['require-dev']['psy/psysh'] = '^0.12';
        // TestResponse's CSS selector assertions need these. They are dev
        // dependencies of the framework, and a dependency's dev dependencies are
        // not installed downstream — so without them here, three documented
        // assertions threw a missing-class error in every project that tried
        // them. They are not in the framework's `require` on purpose: nothing in
        // production parses HTML.
        $composer['require-dev']['symfony/dom-crawler'] = '^5.4|^6.0|^7.0';
        $composer['require-dev']['symfony/css-selector'] = '^5.4|^6.0|^7.0';

        $composer['autoload']     = ['psr-4' => ["$namespace\\" => 'src/']];
        $composer['autoload-dev'] = ['psr-4' => ['Tests\\' => 'tests/']];

        unset($composer['scripts']['post-create-project-cmd']);
        // An empty PHP array serialises to a JSON array ("scripts": []), which
        // fails Composer's schema (scripts must be an object). Drop the key when
        // nothing is left so the generated composer.json stays valid.
        if (empty($composer['scripts'])) {
            unset($composer['scripts']);
        }

        if (!$this->skipWrite('composer.json')) {
            file_put_contents($composerPath, json_encode($composer, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
        }
    }

    /**
     * The "here is your front end" block of the final summary.
     *
     * Says where the SPA lives, how to build/develop it and how to test it —
     * and, when the first build did not happen, exactly which command produces
     * it, because until then the shell serves the unbuilt fallback assets.
     */
    private function spaSummaryStep(
        string $appStyle,
        string $spaStack,
        int $spaDevPort,
        string $appUrl = '',
        string $cliName = 'pramnos'
    ): string
    {
        // The URL is the first thing anyone wants after init; describing the
        // mount point and leaving them to assemble it is a small cruelty.
        $spaUrl = rtrim($appUrl, '/') . ($appStyle === 'hybrid' ? '/app' : '/');
        $where  = $appUrl === ''
            ? ($appStyle === 'hybrid' ? 'mounted at <comment>/app</comment>' : 'served at the site root')
            : "open it at <comment>$spaUrl</comment>";
        $stack = match ($spaStack) {
            'svelte'       => 'Svelte 5 + Vite + Tailwind/daisyUI',
            'vanilla-vite' => 'vanilla JS + Vite',
            default        => 'vanilla JS, no build step',
        };

        $lines = ["SPA front end ($stack), $where:"];

        if (self::spaNeedsNode($spaStack)) {
            $lines[] = '    Sources in <comment>frontend/</comment>, build output in <comment>'
                . $this->webRoot . '/' . self::SPA_BUILD_DIR . '/</comment>';
            if (!$this->spaBuilt) {
                $lines[] = '    Build it with <comment>./' . $cliName . ' spa:build</comment>';
            }
            // Deliberately not the Vite port: the dev server has no HTML to
            // serve. It only supplies modules to this app's own pages.
            $lines[] = '    Dev server with HMR: <comment>./' . $cliName . ' spa:dev</comment>, then keep browsing the app URL';
            $lines[] = '    Front-end tests: <comment>./testjs</comment> (Vitest)';
            // The npm commands still work and are what the shortcuts run; naming
            // them here means the reader can drop to npm for anything the two
            // shortcuts do not cover.
            $lines[] = '    (both wrap npm — <comment>./dockernpm run build|dev</comment> if you need other scripts)';
        } else {
            $lines[] = '    Sources in <comment>www/assets/js/</comment> — served as written, no build step';
            $lines[] = '    Front-end tests: <comment>./testjs</comment> (node --test, no dependencies)';
        }

        return implode("\n", $lines);
    }

    private function printSummary(
        OutputInterface $output,
        bool            $useDocker,
        int             $dockerPort,
        string          $dbType,
        string          $dbUser,
        string          $dbPass,
        string          $dbRootPass,
        string          $cliName       = '',
        bool            $skipMigrations = false,
        bool            $withApi        = false,
        bool            $withApiDocs    = false,
        string          $apiKey         = '',
        string          $apiPrefix      = '/api/1.0',
        string          $appStyle       = 'mvc',
        string          $spaStack       = '',
        int             $spaDevPort     = 0
    ): void {
        $output->writeln("\nNext steps:");
        $steps = [];

        if ($appStyle !== 'mvc') {
            $steps[] = $this->spaSummaryStep(
                $appStyle,
                $spaStack,
                $spaDevPort,
                $useDocker ? "http://localhost:$dockerPort" : '',
                $cliName !== '' ? $cliName : 'pramnos'
            );
        }

        if ($useDocker) {
            if (!$this->dockerSuccess && !$this->skipDockerRun) {
                // skipDockerRun=true in all tests
                $steps[] = "Run <comment>docker-compose up -d --build</comment>"; // @codeCoverageIgnore
            }
            $appUrl = "http://localhost:$dockerPort";
            $steps[] = "Access your app at <comment>$appUrl</comment>";
            if ($withApi) {
                $steps[] = "API base URL: <comment>{$appUrl}{$apiPrefix}</comment>";
            }
            if ($withApiDocs) {
                $steps[] = "API documentation: <comment>{$appUrl}/api/docs/index.html</comment>";
            }
            if ($apiKey !== '') {
                $steps[] = "Development API key (send as the <comment>apiKey</comment> header — already pre-filled in the docs):\n"
                    . "    <comment>$apiKey</comment>";
            }
            // No separate database tool to point at: the framework serves Adminer itself,
            // behind the application's own gate, once the package is installed.
            $steps[] = "Database tool: <comment>composer require vrana/adminer</comment>, then "
                . "<comment>{$appUrl}/adminer</comment> as a root account";
            $steps[] = "Use <comment>./dockerbash</comment> to enter the container";
            $steps[] = "Database:\n    User: <comment>$dbUser</comment> / Pass: <comment>$dbPass</comment>"
                . ($dbType === 'mysql' ? "\n    Root Pass: <comment>$dbRootPass</comment>" : '');

            if ($this->migrationsSuccess) {
                // migrations never run (skipDockerRun=true)
                $steps[] = "<info>✓ Framework migrations ran successfully.</info>"; // @codeCoverageIgnore
            } elseif (!$skipMigrations) {
                $steps[] = "Run <comment>./$cliName migrate --scope=framework</comment> when the container is ready.";
            }

            if ($this->adminCredentials !== null) {
                // @codeCoverageIgnoreStart
                // adminCredentials is only set by createAdminUser(), which is only called
                // in the Docker+migrations path; tests set skipDockerRun=true so this is never reached.
                $creds = $this->adminCredentials;
                $steps[] = "Admin account:\n"
                    . "    Email:    <comment>{$creds['email']}</comment>\n"
                    . "    Password: <comment>{$creds['password']}</comment>\n"
                    . "    <info>Save this password — it will not be shown again.</info>";
                // @codeCoverageIgnoreEnd
            }
        }

        if ($this->skipInstall) {
            $steps[] = "<comment>Dependencies were not installed (--no-install).</comment> Run "
                . "<comment>composer install</comment> — the application cannot boot without an autoloader.";
        } elseif (!$this->autoloadSuccess) {
            $steps[] = "<comment>Warning: autoloader sync failed.</comment> Run <comment>composer dump-autoload</comment> manually.";
        }

        foreach ($steps as $i => $step) {
            $output->writeln(' ' . ($i + 1) . '. ' . $step);
        }
    }

    // ── Utilities ─────────────────────────────────────────────────────────────

    private function getApplicationTemplate(string $namespace, array $selectedLibraries, array $catalog): string
    {
        $lines = [];
        foreach ($selectedLibraries as $lib) {
            $libDef = $catalog['libraries'][$lib] ?? null;
            if ($libDef === null) {
                // tests only pass library keys that exist in the catalog
                continue; // @codeCoverageIgnore
            }
            $version = $libDef['version'];
            $deps    = $libDef['requires'] ?? [];
            $depsPhp = $deps ? "['" . implode("', '", $deps) . "']" : '[]';

            // CSS deps: only include requires that also have CSS (skip JS-only libraries
            // like jquery which appear in requires but have no CSS registration).
            $cssDeps = array_filter($deps, function (string $d) use ($catalog) {
                return !empty($catalog['libraries'][$d]['css'] ?? []);
            });
            $cssDepsPhp = $cssDeps ? "['" . implode("', '", $cssDeps) . "']" : '[]';

            $bundled = !empty($libDef['bundled']);
            foreach ($libDef['js'] as $url) {
                $filename = basename(parse_url($url, PHP_URL_PATH));
                $path     = $libDef['local_path'] . '/' . $filename;
                // A bundled library can ship several JS files under one catalog
                // key (e.g. `pramnos-adapters` → pramnos-datatable.js +
                // pramnos-gridjs.js). registerScript() keys by handle, so reusing
                // $lib would make each file overwrite the previous one and only
                // the last would survive. Register each bundled file under its own
                // handle (filename without extension) instead.
                $handle  = $bundled ? preg_replace('/\.js$/', '', $filename) : $lib;
                $lines[] = "        \$doc->registerScript('$handle', sURL . '$path', $depsPhp, '$version', true);";
            }
            foreach ($libDef['css'] as $url) {
                $filename = basename(parse_url($url, PHP_URL_PATH));
                $path     = $libDef['local_path'] . '/' . $filename;
                $lines[]  = "        \$doc->registerStyle('$lib', sURL . '$path', $cssDepsPhp, '$version');";
            }
        }

        $registrations = $lines
            ? implode("\n", $lines)
            : '        // No vendor libraries selected during init.';

        return <<<PHP
<?php
namespace $namespace;

class Application extends \\Pramnos\\Application\\Application
{
    public function init(\$settingsFile = '')
    {
        parent::init(\$settingsFile);
        \$this->registerVendorLibraries();
        return \$this;
    }

    /**
     * Register vendor libraries with local paths.
     * Nothing is enqueued here — controllers call addScript()/addStyle()
     * for what each specific page needs.
     *
     * Example in a controller:
     *   \$doc = \\Pramnos\\Framework\\Factory::getDocument();
     *   \$doc->addScript('jquery');
     *   \$doc->addScript('datatables');
     *   \$doc->addStyle('datatables');
     */
    private function registerVendorLibraries(): void
    {
        \$doc = \\Pramnos\\Framework\\Factory::getDocument();
$registrations
    }
}
PHP;
    }

    /**
     * Which features mean this application has background work to supervise.
     *
     * `queue` and `messaging` dispatch jobs somebody has to run. `broadcasting` needs the
     * WebSocket daemon held open. `auth` and `authserver` schedule periodic work of their own
     * — expiring tokens, pruning sessions, clearing abandoned second-factor setups — and a
     * stack with nothing running the schedule runs none of it, silently, for ever.
     */
    private const DAEMON_FEATURES = ['queue', 'messaging', 'broadcasting', 'auth', 'authserver'];

    /**
     * True when the scaffold should generate a supervisor and a container to run it in.
     *
     * @param list<string> $features
     */
    public static function needsDaemonSupervisor(array $features): bool
    {
        return array_intersect($features, self::DAEMON_FEATURES) !== [];
    }

    /**
     * The body of the generated `buildDesiredProcesses()`.
     *
     * The framework's schedule worker is supervised without being declared, so this only
     * lists what the enabled features add on top of it.
     *
     * @param list<string> $features
     */
    public static function daemonWorkerLines(array $features): string
    {
        $lines = [];

        if (in_array('queue', $features, true) || in_array('messaging', $features, true)) {
            $lines[] = "        // Background jobs. The schedule worker is supervised for you;";
            $lines[] = "        // this is the one that runs what the application dispatches.";
            $lines[] = "        \$processes[] = \$this->worker('queue', 'queue:process --daemon', 'background jobs');";
        }

        if ($lines === []) {
            // Nothing beyond the schedule, and saying so beats an empty method body that
            // reads like something was forgotten.
            $lines[] = "        // Only the framework's schedule worker, which is supervised without being";
            $lines[] = "        // declared here. Add your own with \$this->worker(...).";
        }

        return implode("\n", $lines) . "\n";
    }

    private function getConsoleTemplate(string $namespace, string $appName, bool $withDaemons = false): string
    {
        $daemons = $withDaemons
            ? "        \$this->add(new \\$namespace\\ConsoleCommands\\Daemons());\n"
            : '';

        return <<<PHP
<?php
namespace $namespace;

class Console extends \\Pramnos\\Console\\Application
{
    protected function registerCommands(): void
    {
        parent::registerCommands();
$daemons        // Register your custom commands here:
        // \$this->add(new \\$namespace\\ConsoleCommands\\MyCommand());
    }
}
PHP;
    }

    private function getCliEntryPointTemplate(string $namespace, string $appName): string
    {
        return <<<PHP
#!/usr/bin/env php
<?php
declare(strict_types=1);
define('ROOT', dirname(__FILE__));
require ROOT . '/vendor/autoload.php';

\$consoleApp = new \\$namespace\\Console('$appName CLI');
\$consoleApp->internalApplication->init(ROOT . '/app/config/settings.php');
\$consoleApp->run();
PHP;
    }

    private function getHomepageView(
        string $appName,
        string $namespace,
        array  $enabledFeatures,
        array  $selectedLibraries,
        bool   $useDocker,
        int    $dockerPort,
        string $dbType,
        string $cliName,
        bool   $withApi    = false,
        string $apiPrefix  = '/api/1.0',
        string $appStyle   = 'mvc'
    ): string {
        $featureList  = $enabledFeatures ? implode(', ', $enabledFeatures) : 'none';
        $libList      = $selectedLibraries ? implode(', ', $selectedLibraries) : 'none';
        $appUrl       = $useDocker ? "http://localhost:$dockerPort" : '/';
        $apiUrl       = $useDocker ? "http://localhost:$dockerPort" . $apiPrefix : $apiPrefix;

        $sections = "<h1>Welcome to $appName</h1>\n<p>Your Pramnos Framework application is ready.</p>\n\n";

        $sections .= "<h2>Application</h2>\n<ul>\n";
        $sections .= "  <li><strong>Namespace:</strong> $namespace</li>\n";
        $sections .= "  <li><strong>Features:</strong> $featureList</li>\n";
        $sections .= "  <li><strong>Libraries:</strong> $libList</li>\n";
        $sections .= "</ul>\n\n";

        if ($useDocker) {
            $sections .= "<h2>Quick Links</h2>\n<ul>\n";
            $sections .= "  <li><a href=\"$appUrl\">Application: $appUrl</a></li>\n";
            if ($withApi) {
                $sections .= "  <li><a href=\"$apiUrl\">REST API: $apiUrl</a></li>\n";
            }
            // The database tool is a route on the application now, not a container of its own,
            // and it needs a package installed and a root account — so it is described rather
            // than linked, which is the honest thing for a link that would 404 for most people.
            $sections .= "  <li>Database tool: <code>composer require vrana/adminer</code>, "
                . "then <a href=\"$appUrl/adminer\">$appUrl/adminer</a> as a root account</li>\n";
            $sections .= "</ul>\n\n";
        }

        // In a hybrid project this page IS the front door, and the SPA is easy
        // to forget behind it — say where it is, and link to it.
        if ($appStyle === 'hybrid') {
            $spaUrl = ($useDocker ? "http://localhost:$dockerPort" : '') . '/app';
            $sections .= "<h2>Single-page application</h2>\n";
            $sections .= "<p>This project is hybrid: these pages are server-rendered, and the SPA "
                . "lives at <a href=\"$spaUrl\">$spaUrl</a>. Its sources are in "
                . "<code>frontend/</code>.</p>\n\n";
        }

        $sections .= "<h2>CLI Commands</h2>\n<ul>\n";
        if ($useDocker) {
            $sections .= "  <li><code>./$cliName migrate --scope=framework</code> — run framework migrations</li>\n";
            $sections .= "  <li><code>./dockerbash</code> — enter the container shell</li>\n";
        }
        $sections .= "  <li><code>php $cliName.php migrate</code> — run app migrations</li>\n";
        $sections .= "  <li><code>php $cliName.php migrate:status</code> — show migration status</li>\n";
        $sections .= "</ul>\n\n";

        $sections .= "<p><em>Remove or replace this view once your application is configured.</em></p>\n";

        // Wrap in .pf-home so themes can style this placeholder's bare semantic
        // HTML without affecting the rest of the page. The tailwind theme scopes
        // basic typography to .pf-home (Tailwind's Preflight otherwise strips
        // heading sizes and list markers); plain-css/bootstrap style bare
        // elements directly and are unaffected by the wrapper.
        return "<div class=\"pf-home\">\n" . $sections . "</div>\n";
    }

    /**
     * Poll the database container until it accepts connections (max 60 s).
     * Without this, migrate --scope=framework runs while MySQL/PostgreSQL is still
     * initialising and fails immediately after docker-compose up.
     */
    private function waitForDatabase(string $dbType, OutputInterface $output): void
    {
        // @codeCoverageIgnoreStart
        // waitForDatabase is only called from the Docker startup block (skipDockerRun=false);
        // all tests set skipDockerRun=true so this method body is never entered.
        $isPostgres = ($dbType === 'postgresql' || $dbType === 'timescaledb');
        $output->write('Waiting for database ');

        $symbols = ['/', '-', '\\', '|'];
        $i       = 0;
        $maxTries = 30;

        for ($try = 0; $try < $maxTries; $try++) {
            $output->write("\r\033[KWaiting for database " . $symbols[$i % 4]);
            $i++;

            if ($isPostgres) {
                $cmd = 'docker-compose exec -T db pg_isready -q 2>/dev/null';
            } else {
                $cmd = 'docker-compose exec -T db mysqladmin ping -h 127.0.0.1 --silent 2>/dev/null';
            }

            exec($cmd, $ignored, $exitCode);
            if ($exitCode === 0) {
                $output->writeln("\r\033[KWaiting for database <info>READY</info>");
                return;
            }
            sleep(2);
        }

        $output->writeln("\r\033[KWaiting for database <comment>TIMEOUT (proceeding anyway)</comment>");
        // @codeCoverageIgnoreEnd
    }

    /**
     * After a successful migration run, ask if an admin user should be created
     * and run a PHP snippet inside the app container to INSERT the user.
     */
    private function createAdminUser(InputInterface $input, OutputInterface $output, mixed $helper, string $developerEmail = '', string $cliName = 'app', string $developerName = ''): void
    {
        // @codeCoverageIgnoreStart
        // createAdminUser is only called from the Docker+migrations success path; all
        // tests set skipDockerRun=true so migrations never run and this method is never entered.
        $output->writeln('');
        $wantAdmin = $helper->ask(
            $input, $output,
            new ConfirmationQuestion('Create an admin user? [Y/n] ', true)
        );
        if (!$wantAdmin) {
            return;
        }

        $adminUsername = $helper->ask($input, $output, new Question('  Admin username [admin]: ', 'admin'));

        $emailDefault  = $developerEmail ?: 'admin@example.com';
        $emailPrompt   = "  Admin email [$emailDefault]: ";
        $adminEmail    = '';
        while (true) {
            $adminEmail = $helper->ask($input, $output, new Question($emailPrompt, $emailDefault));
            if (\Pramnos\Validation\Validator::checkEmail($adminEmail)) {
                break;
            }
            $output->writeln('  <error>Invalid email. Please try again.</error>');
        }

        // Prompt for a password; pressing enter accepts a strong generated one.
        // Deliberately a visible prompt (not setHidden) so the user can see the
        // password they type during local scaffolding.
        $randomDefault = $this->generateRandomPassword(16);
        $rawPassword = (string) $helper->ask(
            $input, $output,
            new Question("  Admin password [press enter for random: $randomDefault]: ", $randomDefault)
        );

        // A terminal's line discipline can, on a non-UTF-8-aware setup, delete
        // one byte per backspace and pass literal backspace/control bytes and
        // broken multibyte sequences straight through into the input. Sanitise
        // so the stored password only contains characters the user can actually
        // reproduce at login (otherwise the saved value silently differs from
        // what they intended).
        $adminPassword = $this->sanitizePassword($rawPassword);
        if ($adminPassword !== $rawPassword) {
            $output->writeln('  <comment>Note: removed stray/invalid characters from the entered password.</comment>');
        }
        if (trim($adminPassword) === '') {
            $adminPassword = $randomDefault;
        }
        $output->writeln("  <info>Using password:</info> <comment>$adminPassword</comment>");

        // Seed the admin's name from the developer name captured at init (the
        // "Author Name"): first token → firstname, the remainder → lastname.
        $developerName = trim($developerName);
        $nameParts     = $developerName !== '' ? preg_split('/\s+/', $developerName, 2) : [];
        $firstName     = $nameParts[0] ?? '';
        $lastName      = $nameParts[1] ?? '';

        // These are embedded in a PHP snippet, not in SQL, so they have to come out as
        // PHP literals — which is what var_export() produces and addslashes() does
        // not. addslashes() escapes the double quote as well, and inside a
        // single-quoted PHP string `\"` stays a literal backslash followed by a quote:
        // an admin password containing `"` was written to the database with a
        // backslash in front of it, and the operator could not log in with the
        // password the installer had just printed to their terminal.
        //
        // var_export() emits the surrounding quotes too, so the placeholders in the
        // snippet below are no longer quoted.
        $safeUsername  = var_export($adminUsername, true);
        $safeEmail     = var_export($adminEmail, true);
        $safePassword  = var_export($adminPassword, true);
        $safeFirstName = var_export($firstName, true);
        $safeLastName  = var_export($lastName, true);

        $phpSnippet = <<<PHP
ob_start();
define('ROOT', '/var/www/html');
define('SP', 1);
require ROOT . '/vendor/autoload.php';
\$app = \Pramnos\Application\Application::getInstance();
\$app->init();
ob_end_clean();
try {
    \$user = new \Pramnos\User\User(0);
    \$user->username  = $safeUsername;
    \$user->email     = $safeEmail;
    \$user->firstname = $safeFirstName;
    \$user->lastname  = $safeLastName;
    \$user->usertype  = 99;
    \$user->active    = 1;
    \$user->validated = 1;
    \$user->regdate   = time();
    \$user->maingroup = 1;
    \$user->setPassword($safePassword);
    \$user->save();
    if (\$user->userid > 1 && empty(\$user->_errors)) {
        \$user->setPassword($safePassword);
        \$user->save();
    }
    if (empty(\$user->_errors)) {
        echo 'OK:' . \$user->userid;
    } else {
        \$db = \Pramnos\Framework\Factory::getDatabase();
        \$dbErr = \$db->getError();
        \$dbErrText = isset(\$db->error_text) ? \$db->error_text : '';
        \$msg = implode(', ', array_filter(\$user->_errors, 'strlen'));
        if (!\$msg) {
            \$msg = \$dbErr['message'] ?: \$dbErrText ?: 'no error captured (type=' . \$db->type . ')';
        }
        echo 'FAIL:' . \$msg;
    }
} catch (\Throwable \$e) {
    echo 'FAIL:' . \$e->getMessage();
}
PHP;

        // Wrap snippet in a temp file to avoid shell quoting issues
        $tmpFile  = sys_get_temp_dir() . '/pramnos_admin_' . uniqid() . '.php';
        file_put_contents($tmpFile, '<?php ' . $phpSnippet);

        // Copy to container and execute
        $containerName = trim((string) shell_exec("docker-compose ps -q app 2>/dev/null"));
        if (empty($containerName)) {
            $output->writeln('  <error>Could not determine container name — admin user creation skipped.</error>');
            @unlink($tmpFile);
            return;
        }

        shell_exec("docker cp " . escapeshellarg($tmpFile) . " " . escapeshellarg($containerName . ":/tmp/pramnos_admin.php") . " 2>/dev/null");
        @unlink($tmpFile);

        $result = trim((string) shell_exec("docker-compose exec -T -u www-data app php /tmp/pramnos_admin.php 2>&1"));
        shell_exec("docker-compose exec -T app rm -f /tmp/pramnos_admin.php 2>/dev/null");

        if (str_starts_with($result, 'OK:')) {
            $uid = substr($result, 3);
            $output->writeln("  <info>Admin user '$adminUsername' created (userid=$uid).</info>");
            $this->adminCredentials = [
                'username' => $adminUsername,
                'email'    => $adminEmail,
                'password' => $adminPassword,
            ];
        } else {
            $msg = str_starts_with($result, 'FAIL:') ? substr($result, 5) : $result;
            $output->writeln("  <error>Admin user creation failed: $msg</error>");
            $output->writeln("  Run manually: docker-compose exec -u www-data app php $cliName.php user:create --admin");
        }
        // @codeCoverageIgnoreEnd
    }

    /**
     * Seed a "Development" OAuth application carrying the pre-generated API key,
     * so the REST API can be exercised immediately after scaffolding. Runs the
     * insert inside the app container (where the database is reachable) and is
     * idempotent (skips if an application with the key already exists).
     * Best-effort: a failure here must never fail init.
     */
    private function createApiApplication(OutputInterface $output, string $apiKey): void
    {
        // @codeCoverageIgnoreStart
        // Only reached on the Docker + migrations success path; all tests set
        // skipDockerRun = true, so this is never exercised in the unit suite.
        // PHP literals, not SQL — see createAdminAccount() for why addslashes() is the
        // wrong tool for embedding into a single-quoted PHP string. Both values here
        // are hex and neither can contain a quote, but the next value somebody adds to
        // this snippet will not be.
        $safeKey    = var_export($apiKey, true);
        $safeSecret = var_export(bin2hex(random_bytes(32)), true);

        $phpSnippet = <<<PHP
ob_start();
define('ROOT', '/var/www/html');
define('SP', 1);
require ROOT . '/vendor/autoload.php';
\$app = \Pramnos\Application\Application::getInstance();
\$app->init();
ob_end_clean();
try {
    \$db = \Pramnos\Framework\Factory::getDatabase();
    \$existing = \$db->queryBuilder()->table('#PREFIX#applications')->where('apikey', $safeKey)->count();
    if (\$existing > 0) {
        echo 'EXISTS';
    } else {
        \$db->queryBuilder()->table('#PREFIX#applications')->insert([
            'name'      => 'Development',
            'apikey'    => $safeKey,
            'apisecret' => $safeSecret,
            'status'    => 1,
            'added'     => time(),
        ]);
        echo 'OK';
    }
} catch (\Throwable \$e) {
    echo 'ERROR:' . \$e->getMessage();
}
PHP;

        $tmpFile = sys_get_temp_dir() . '/pramnos_app_' . uniqid() . '.php';
        file_put_contents($tmpFile, '<?php ' . $phpSnippet);

        $containerName = trim((string) shell_exec("docker-compose ps -q app 2>/dev/null"));
        if ($containerName === '') {
            $output->writeln('  <comment>Could not determine container — API application creation skipped.</comment>');
            @unlink($tmpFile);
            return;
        }

        shell_exec('docker cp ' . escapeshellarg($tmpFile) . ' ' . escapeshellarg($containerName . ':/tmp/pramnos_app.php') . ' 2>/dev/null');
        @unlink($tmpFile);

        $result = trim((string) shell_exec('docker-compose exec -T -u www-data app php /tmp/pramnos_app.php 2>&1'));
        shell_exec('docker-compose exec -T app rm -f /tmp/pramnos_app.php 2>/dev/null');

        if (str_starts_with($result, 'OK') || str_starts_with($result, 'EXISTS')) {
            $output->writeln('  <info>Development API application ready.</info>');
        } else {
            $msg = str_starts_with($result, 'ERROR:') ? substr($result, 6) : $result;
            $output->writeln("  <comment>API application creation skipped: $msg</comment>");
        }
        // @codeCoverageIgnoreEnd
    }

    /**
     * Write a root .gitignore (or append to an existing one) that prevents
     * committing RSA private keys and other generated secrets.
     *
     * @param list<string> $features
     */
    private function scaffoldGitignore(array $features): void
    {
        $path = $this->targetBaseDir . '/.gitignore';
        $lines = [];

        $lines[] = '/vendor/';
        // The whole of var/, not var/cache and var/logs by name. Everything under it
        // is state this machine wrote and the framework recreates: the two named
        // directories, and also `var/migrations/*.verified` (a per-database
        // verification timestamp) and `var/migrations-schemaversion.lock` (a worker
        // lock carrying a pid, a hostname and a heartbeat). Both of those turned up
        // untracked in a real scaffolded project, and neither means anything on
        // another machine. Nothing under var/ is source, and every writer mkdirs its
        // own directory, so a fresh clone with no var/ at all is fine.
        $lines[] = '/var/';
        // Machine-specific: it carries this host's user ids for the Docker build.
        $lines[] = '/.env';
        // Every project, not only the ones with a build stack. It used to be added
        // by scaffoldSpaGitignore(), which only runs for a SPA — but `npm install`
        // runs at the project root for the OpenAPI/RapiDoc generator too, and
        // ./dockernpm is scaffolded for anyone to use. An MVC project that turned on
        // API docs got a few thousand untracked files and no rule for them.
        $lines[] = 'node_modules/';

        /*
         * Every private key, by pattern, and not only for `authserver`.
         *
         * This listed `private.key` and `encryption.key` and applied only to an authserver
         * project. Web push adds a VAPID pair to any application that sends notifications, and
         * its private key matched neither the names nor the condition — so the next `git add -A`
         * would have committed the signing identity of every notification that application will
         * ever send. A list that has to be extended for each new key is a list that will be
         * forgotten once.
         */
        $lines[] = '/app/keys/*.key';

        /*
         * …and no exceptions for the public halves.
         *
         * They were un-ignored on the reasoning that a public key is public. It is — and
         * that is not the question. The question is whether it is **environment-specific**,
         * and half of a pair always is: the first deployment shipped development's
         * `public.key` to production, where nothing then generated a pair because one of
         * the two files was already there. The application served pages normally and only
         * the OAuth2 server was broken, which is found by whoever first tries to sign in
         * through it — the framework's own health check had been saying
         * `signing_keys: DOWN — The private signing key is missing or unreadable` the
         * whole time.
         *
         * `vapid_public.key` has a genuine argument for being fixed across environments —
         * browsers pin it in every push subscription, so regenerating it invalidates them
         * all. That argument is for shipping *both* halves deliberately, through whatever
         * carries the rest of an environment's secrets. It is not an argument for
         * committing one of them.
         */

        $content = implode("\n", $lines) . "\n";

        if ($this->skipWrite('.gitignore')) {
            return;
        }

        if (file_exists($path)) {
            // @codeCoverageIgnoreStart
            // .gitignore does not exist in the fresh temp dir at the point when
            // scaffoldGitignore is called; the existing-file merge path is never reached.
            $existing = file_get_contents($path);
            // Only append entries not already present
            foreach ($lines as $line) {
                if (strpos($existing, $line) === false) {
                    $existing .= $line . "\n";
                }
            }
            file_put_contents($path, $existing);
            // @codeCoverageIgnoreEnd
        } else {
            file_put_contents($path, $content);
        }
    }

    /**
     * Generate CLAUDE.md (AI assistant guidelines) and .mcp.json (MCP server
     * configuration for database access) in the project root.
     *
     * CLAUDE.md uses the stub from scaffolding/templates/CLAUDE.md.stub.
     *
     * .mcp.json is **committed**, not ignored. This said the opposite — "added to
     * .gitignore because it contains DB credentials" — and neither half was true: it
     * holds a command and its arguments, no credentials, and no code ever added it to
     * .gitignore. It is project configuration like CLAUDE.md, and the whole point of
     * it is that the next person to clone the repository gets the MCP server without
     * being told about it.
     */
    private function scaffoldAiGuidelines(
        string $appName,
        string $namespace,
        string $dbType,
        string $dbName,
        string $dbUser,
        string $dbPass,
        int    $dockerPort,
        string $cliName,
        array  $features,
        string $appStyle  = 'mvc',
        string $spaStack  = '',
        string $apiPrefix = '/api/1.0',
        bool   $useDocker = false
    ): void {
        // ── CLAUDE.md ─────────────────────────────────────────────────────────
        $featuresText = empty($features)
            ? '_(none selected)_'
            : implode("\n", array_map(fn($f) => "- `$f`", $features));

        $dbTypeLabel = match ($dbType) {
            'postgresql'  => 'PostgreSQL',
            'timescaledb' => 'TimescaleDB',
            default       => 'MySQL',
        };

        $this->writeFile('CLAUDE.md', $this->renderStub('CLAUDE.md', [
            'APP_NAME'     => $appName,
            'NAMESPACE'    => $namespace,
            'CLI_NAME'     => $cliName,
            'DB_TYPE'      => $dbType,
            'DB_TYPE_LABEL'=> $dbTypeLabel,
            'FEATURES_LIST'=> $featuresText,
            'APP_STYLE_LABEL'   => $this->appStyleLabel($appStyle, $spaStack),
            // An assistant that does not know the project has a front end will
            // happily add a server-rendered view to a SPA, or edit built output
            // under www/assets/spa/. Spell the whole loop out.
            'FRONTEND_SECTION'  => $this->aiFrontendSection($appStyle, $spaStack, $apiPrefix, $cliName),
        ]));

        // ── .mcp.json ─────────────────────────────────────────────────────────
        // Uses the framework's built-in MCP server (`<cli> mcp:serve`) instead of an
        // external npm package — no credentials needed, safe to commit.
        //
        // **The command has to be the one this project actually has.** The stub used
        // to hardcode `php ./bin/pramnos mcp:serve`, which exists in the framework's
        // own repository and nowhere in a scaffolded project — there the CLI is
        // `<cliName>.php` at the root, and `bin/pramnos` lives under `vendor/`. So
        // every scaffolded .mcp.json named a file that was not there and the server
        // never started; found in a real project rather than here, because a
        // configuration file that is never executed by the test suite cannot fail it.
        //
        // A Docker project gets the container form, because the database is only
        // reachable from inside: `mcp:serve` is a database tool above all, and one
        // running on the host would answer every query with a connection error.
        // `-T` because MCP speaks stdio over the pipe — `docker-compose exec` without
        // it allocates a TTY and the protocol never gets a clean stream. That is also
        // why the scaffolded `./<cliName>` wrapper is not reused here: it has no `-T`,
        // deliberately, so an interactive `migrate` keeps its prompts.
        $appSlug = strtolower(preg_replace('/[^a-z0-9]+/i', '-', $appName) ?: 'app');
        $mcpArgs = $useDocker
            ? ['exec', '-T', '-u', 'www-data', 'app', 'php', $cliName . '.php', 'mcp:serve']
            : [$cliName . '.php', 'mcp:serve'];
        $this->writeFile('.mcp.json', $this->renderStub('mcp.json', [
            'APP_SLUG'    => $appSlug,
            'MCP_COMMAND' => $useDocker ? 'docker-compose' : 'php',
            'MCP_ARGS'    => json_encode($mcpArgs),
        ]));
    }

    /**
     * One-line description of how this application is built.
     */
    private function appStyleLabel(string $appStyle, string $spaStack): string
    {
        if ($appStyle === 'mvc') {
            return 'MVC + Models — server-rendered controllers, views and themes';
        }

        $stack = match ($spaStack) {
            'svelte'       => 'Svelte 5 + Vite + Tailwind/daisyUI',
            'vanilla-vite' => 'vanilla JS + Vite',
            default        => 'vanilla JS, no build step',
        };

        return $appStyle === 'hybrid'
            ? "Hybrid — MVC pages plus a SPA ($stack) mounted under `/app`"
            : "Services + API + SPA ($stack)";
    }

    /**
     * The front-end chapter of CLAUDE.md.
     *
     * Empty for an MVC project. For a SPA it has to answer the questions an
     * assistant would otherwise get wrong: where the sources are, what must
     * never be edited (build output), how to run the toolchain, which endpoints
     * exist, and — the non-obvious one — that the API rejects every request
     * without an `apiKey` header.
     */
    private function aiFrontendSection(string $appStyle, string $spaStack, string $apiPrefix, string $cliName): string
    {
        if ($appStyle === 'mvc') {
            return '';
        }

        $needsBuild = self::spaNeedsNode($spaStack);
        $shell      = $appStyle === 'hybrid' ? $this->webRoot . '/app.php' : $this->webRoot . '/spa.php';
        $sourceDir  = $needsBuild ? 'frontend/' : $this->webRoot . '/assets/js/';

        $lines   = [];
        $lines[] = '## Front end (SPA)';
        $lines[] = '';
        $lines[] = 'This project has **no server-rendered views for the SPA part**: the pages are';
        $lines[] = "rendered by `$shell`, a plain PHP shell (not an MVC view — no theme, no";
        $lines[] = '`getView()`), which boots a JavaScript client that talks to the JSON API.';
        $lines[] = '';
        $lines[] = '```';
        $lines[] = "$sourceDir" . str_repeat(' ', max(1, 20 - strlen($sourceDir))) . 'front-end sources — edit these';
        $lines[] = "  lib/api.js         API client: apiKey, tokens, errors";
        $lines[] = "  lib/debug.js       FRAMEWORK-OWNED debug panel — do not rewrite";
        $lines[] = "  lib/webauthn.js    FRAMEWORK-OWNED passkey ceremony — do not rewrite";
        if ($spaStack === 'svelte') {
            $lines[] = '  App.svelte         root component';
            $lines[] = '  main.js            entry point (mounts App)';
        } else {
            $lines[] = '  main.js            entry point';
        }
        $lines[] = "$shell" . str_repeat(' ', max(1, 20 - strlen($shell))) . 'the shell — asset tags + runtime config';
        if ($needsBuild) {
            $lines[] = $this->webRoot . '/assets/spa/      BUILD OUTPUT — generated, never edit; committed, because no deploy builds it';
        }
        $lines[] = '```';
        $lines[] = '';

        if ($needsBuild) {
            $lines[] = '### Working on it';
            $lines[] = '';
            $lines[] = '```bash';
            $lines[] = './dockernpm install       # dependencies, inside the container';
            $lines[] = './dockernpm run build     # production build → www/assets/spa/';
            $lines[] = './dockernpm run dev       # dev server + HMR';
            $lines[] = './testjs                  # front-end tests (Vitest)';
            $lines[] = '```';
            $lines[] = '';
            $lines[] = '**Do not open the Vite port.** It serves no HTML. Keep browsing the';
            $lines[] = 'application URL: while the dev server runs it writes';
            $lines[] = '`www/assets/spa/.vite/hot` and the shell loads modules from it, so HMR';
            $lines[] = 'happens against the real backend. Stop it and the shell falls back to the';
            $lines[] = 'built bundle.';
        } else {
            $lines[] = '### Working on it';
            $lines[] = '';
            $lines[] = 'There is no build step: the modules under `www/assets/js/` are served';
            $lines[] = 'exactly as written, and the shell stamps their URLs with the file mtime for';
            $lines[] = 'cache-busting. Run the tests with `./testjs` (`node --test`, no npm';
            $lines[] = 'dependencies).';
        }

        $lines[] = '';
        $lines[] = '### Talking to the API';
        $lines[] = '';
        $lines[] = "All calls go through `lib/api.js`, which already handles the contract:";
        $lines[] = '';
        $lines[] = '- The API layer **rejects any request without an `apiKey` header** (403,';
        $lines[] = '  "API key is missing"). The shell derives this application\'s key and passes';
        $lines[] = '  it in `window.__PRAMNOS__`; the client attaches it. Never hard-code a key.';
        $lines[] = '- A bearer session uses the framework\'s **`accessToken`** header (a standard';
        $lines[] = '  `Authorization: Bearer` is also accepted server-side).';
        $lines[] = '- Cookies are sent, so a user signed in through the server-rendered pages is';
        $lines[] = '  already authenticated in the SPA.';
        $lines[] = '- Failures throw `ApiError` with `.status` — branch on that, not on messages.';
        $lines[] = '';
        $lines[] = '### The debug panel already exists — do not build one';
        $lines[] = '';
        $lines[] = 'In development every JSON response carries a `_debug` key (timings, queries,';
        $lines[] = 'exceptions). The panel that draws it is **`' . $sourceDir . 'lib/debug.js`, shipped and';
        $lines[] = 'maintained by the framework**, and `lib/api.js` already feeds it every response';
        $lines[] = '(`recordDebug(...)`). It is the framework toolbar rewritten for a SPA: same bar';
        $lines[] = 'along the bottom, same tabs, same tables, same copy buttons, last 50 requests,';
        $lines[] = 'secrets masked.';
        $lines[] = '';
        $lines[] = 'So:';
        $lines[] = '';
        $lines[] = '- **Do not write your own debug panel, overlay or console logger for this.**';
        $lines[] = '  Nothing about the rendering is application-specific. If the panel is missing';
        $lines[] = '  a field, add it *there*, or report it upstream to the framework.';
        $lines[] = '- If `lib/debug.js` is absent (project scaffolded before it existed), get it';
        $lines[] = '  with `./' . $cliName . ' project:resync --debug-panel --all` — never by hand.';
        $lines[] = '- Nothing is attached in production, so the file is inert there: no data, no';
        $lines[] = '  DOM, no panel. That is why it ships unconditionally instead of being';
        $lines[] = '  imported behind a flag.';
        $lines[] = '';
        $lines[] = 'The server-rendered pages get the framework\'s HTML toolbar instead, injected';
        $lines[] = 'before `</body>` — including an `ajax` tab that wraps `fetch`/`XMLHttpRequest`';
        $lines[] = 'and stays live after the render. The SPA shell cannot use it: it does not boot';
        $lines[] = 'the framework (only the autoloader), so no middleware ever sees its HTML.';
        $lines[] = '';
        $lines[] = '### Passkeys already exist — do not write a WebAuthn client';
        $lines[] = '';
        $lines[] = 'Passwordless sign-in is wired end to end: `' . $sourceDir . 'lib/webauthn.js` is the';
        $lines[] = 'framework\'s ceremony (**framework-owned, same rules as `lib/debug.js`**), and';
        $lines[] = '`lib/api.js` already wraps it against the generated `/passkey/*` routes:';
        $lines[] = '';
        $lines[] = '```js';
        $lines[] = "import { passkeySupported, loginWithPasskey, registerPasskey } from './lib/api.js';";
        $lines[] = '';
        $lines[] = 'if (passkeySupported()) {';
        $lines[] = '    const user = await loginWithPasskey();   // no argument: usernameless';
        $lines[] = '}';
        $lines[] = '```';
        $lines[] = '';
        $lines[] = 'Also `loginWithPasskeyAutofill()` / `cancelPasskeyAutofill()` for the username';
        $lines[] = 'autofill, and `listPasskeys()`, `renamePasskey(id, name)`, `revokePasskey(id)`';
        $lines[] = 'for a management screen. `loginWithPasskey()` stores the issued token exactly as';
        $lines[] = '`login()` does.';
        $lines[] = '';
        $lines[] = 'So:';
        $lines[] = '';
        $lines[] = '- **Do not write a second WebAuthn client**, and do not reach for a library.';
        $lines[] = '  The ceremony is base64url in both directions and a precise set of field names;';
        $lines[] = '  when one is wrong the server answers `authentication_failed` and names';
        $lines[] = '  nothing, so a copy that drifts does not look broken — it looks like a passkey';
        $lines[] = '  that stopped working.';
        $lines[] = '- If `lib/webauthn.js` is absent (project scaffolded before it existed), get it';
        $lines[] = '  with `./' . $cliName . ' project:resync --debug-panel --all` — never by hand.';
        $lines[] = '- The session cookie travels on these calls and is **not** the credential: it';
        $lines[] = '  correlates the two halves of a ceremony (the challenge is held server-side).';
        $lines[] = '  Authentication is the bearer token `/passkey/login` issues.';
        $lines[] = '';
        $lines[] = 'Add an endpoint the way `GET ' . $apiPrefix . '/status` is built: behaviour in a';
        $lines[] = '`src/Services/*Service.php`, a thin `src/Api/Controllers/*.php` over it, and a';
        $lines[] = 'route in `src/Api/routes.php`.';
        $lines[] = '';
        $lines[] = 'How to write front-end tests — what to assert, what to leave alone, and the';
        $lines[] = 'traps that make them pass while the app is broken — is in';
        $lines[] = '[docs/FRONTEND_TESTING.md](docs/FRONTEND_TESTING.md). Read it before adding a';
        $lines[] = 'screen without tests.';
        $lines[] = '';
        $lines[] = '### Adding a CRUD feature';
        $lines[] = '';
        $lines[] = 'Do not hand-write the four files. After the migration:';
        $lines[] = '';
        $lines[] = '```bash';
        $lines[] = "./$cliName create:crud thing --table=things";
        $lines[] = '```';
        $lines[] = '';
        $lines[] = 'It reads `app_style` from app.php and generates what this project needs: the';
        $lines[] = 'model, the API controller, its routes, and a screen under `screens/` that';
        $lines[] = 'registers itself in `screens/registry.js` and so appears in the navigation.';
        $lines[] = 'In a hybrid project it also generates the MVC controller and views — over the';
        $lines[] = '**same model**: one domain object, two controllers, never two copies of the';
        $lines[] = 'logic. `--target=mvc|spa|both` overrides the choice.';
        $lines[] = '';

        return implode("\n", $lines) . "\n";
    }

    /**
     * Write the project README, unless the project already has one.
     *
     * A scaffold that explains itself only to an AI assistant and not to the
     * person cloning the repository is half a scaffold: this is what tells them
     * how to start the thing, where it listens and what to run.
     *
     * @param list<string> $features
     */
    private function scaffoldReadme(
        string $appName,
        string $namespace,
        string $cliName,
        string $dbType,
        array  $features,
        bool   $useDocker,
        int    $dockerPort,
        string $appStyle,
        string $spaStack,
        string $apiPrefix,
        bool   $withRestApi
    ): void {
        if (file_exists($this->targetBaseDir . '/README.md')) {
            // a fresh project never has one
            return; // @codeCoverageIgnore
        }

        $featureList = $features === []
            ? '_none selected_'
            : implode(', ', array_map(static fn(string $f): string => "`$f`", $features));

        $tokens = [
            'APP_NAME'    => $appName,
            'NAMESPACE'   => $namespace,
            'CLI_NAME'    => $cliName,
            'DB_TYPE'     => $dbType,
            'FEATURES'    => $featureList,
            'APP_STYLE'   => $this->appStyleLabel($appStyle, $spaStack),
            'START'       => $useDocker
                ? "docker-compose up -d\n./$cliName migrate --scope=framework"
                : "php -S localhost:8000 -t www\nphp $cliName.php migrate --scope=framework",
            'APP_URL'     => $useDocker ? "http://localhost:$dockerPort" : 'http://localhost:8000',
            'API_SECTION' => $withRestApi
                ? "## API\n\nJSON API under `$apiPrefix`. Every request needs an `apiKey` header — the SPA\n"
                    . "shell supplies the application's own key automatically. `GET $apiPrefix/status`\n"
                    . "is public and shows the shape a new endpoint should follow: a service in\n"
                    . "`src/Services/`, a thin controller in `src/Api/Controllers/`, a route in\n"
                    . "`src/Api/routes.php`.\n"
                : '',
            'FRONTEND_SECTION' => $this->readmeFrontendSection($appStyle, $spaStack),
            'TEST_COMMAND'     => $useDocker ? './dockertest' : 'vendor/bin/phpunit',
        ];

        $this->writeFile('README.md', $this->renderStub('README.md', $tokens));
    }

    /**
     * The front-end chapter of the README (empty for an MVC project).
     */
    private function readmeFrontendSection(string $appStyle, string $spaStack): string
    {
        if ($appStyle === 'mvc') {
            return '';
        }

        $where = $appStyle === 'hybrid'
            ? 'The SPA is mounted under `/app`; the rest of the site is server-rendered.'
            : 'The SPA is served at the site root; the scaffolded server-rendered areas (login, admin) keep their own paths.';

        if (!self::spaNeedsNode($spaStack)) {
            return "## Front end\n\n$where Sources live in `www/assets/js/` and are served as\n"
                . "written — there is no build step. Run the tests with `./testjs`, and see\n"
                . "[docs/FRONTEND_TESTING.md](docs/FRONTEND_TESTING.md) for how to write them.\n\n"
                . $this->readmeDebugPanelNote($this->webRoot . '/assets/js/');
        }

        return "## Front end\n\n$where Sources live in `frontend/`; the build output in\n"
            . "`www/assets/spa/` is generated — never edit it by hand. It **is** committed:\n"
            . "no deploy step builds it, so a bundle that is not in the commit is a site\n"
            . "with no front end. Run the build before you commit.\n\n"
            . "```bash\n"
            . "./dockernpm install       # dependencies (inside the container)\n"
            . "./dockernpm run build     # production build\n"
            . "./dockernpm run dev       # dev server with HMR — keep browsing the app URL,\n"
            . "                          # not the Vite port, which serves no HTML\n"
            . "./testjs                  # front-end tests\n"
            . "```\n\n"
            . "How to write those tests: [docs/FRONTEND_TESTING.md](docs/FRONTEND_TESTING.md).\n\n"
            . $this->readmeDebugPanelNote('frontend/');
    }

    /**
     * The "these framework-owned modules are already here" note for the README.
     *
     * Stated in the README as well as CLAUDE.md because the panel is invisible
     * until a request carries debug data: without being told the file exists,
     * both people and assistants conclude the framework only ships the *data*
     * for a SPA and hand-roll a renderer next to one that already works.
     *
     * @param string $sourceDir Front-end source directory, with trailing slash.
     */
    private function readmeDebugPanelNote(string $sourceDir): string
    {
        return "### Debug panel\n\n"
            . "In development every JSON response carries a `_debug` key, and\n"
            . "`{$sourceDir}lib/debug.js` — shipped by the framework, already wired into\n"
            . "`lib/api.js` — draws it as a toolbar along the bottom: requests, queries,\n"
            . "timings, exceptions. It is the framework's HTML toolbar for a SPA, so there is\n"
            . "no reason to build another one. Inert in production (nothing is attached, so\n"
            . "no panel appears). Missing from an older project? `project:resync --debug-panel --all`.\n\n"
            . "It also has an **Errors** tab for what the browser itself threw. Anything\n"
            . "nobody caught arrives on its own; a failure your code handles should be handed\n"
            . "over, which `lib/api.js` and the root component already do:\n\n"
            . "```js\n"
            . "import { reportError } from './lib/debug.js';\n\n"
            . "try { … } catch (error) { reportError(error, { kind: 'import' }); throw error; }\n"
            . "```\n\n"
            . "### Passkeys\n\n"
            . "`{$sourceDir}lib/webauthn.js` is the framework's WebAuthn ceremony, shipped the\n"
            . "same way and equally not to be rewritten — `lib/api.js` already wraps it as\n"
            . "`loginWithPasskey()`, `registerPasskey()`, `listPasskeys()`, `renamePasskey()`\n"
            . "and `revokePasskey()`, against the generated `/passkey/*` routes. A second\n"
            . "WebAuthn client is the mistake to avoid here: the ceremony is exact and its\n"
            . "failures name no field, so a copy that drifts looks like a passkey that stopped\n"
            . "working. Missing from an older project? `project:resync --debug-panel --all`.\n";
    }

    /**
     * Generate a 2048-bit RSA key pair for the OAuth2 server (authserver feature).
     *
     * Mirrors OAuth2ServerFactory::generateKeyPair() but writes to the TARGET
     * project directory rather than ROOT, since init runs from the framework.
     *
     * - private.key  → app/keys/private.key   (chmod 0600)
     * - public.key   → app/keys/public.key    (chmod 0644)
     * - Directory    → app/keys/              (chmod 0700)
     *
     * Idempotent: does nothing if both files already exist.
     */
    private function generateOAuth2KeyPair(OutputInterface $output): void
    {
        // A dry run must not write a private key. Recorded so the plan still says
        // the keys would appear, which is worth knowing before a real run.
        if ($this->dryRun) {
            $this->skipWrite('app/keys/private.key');
            $this->skipWrite('app/keys/public.key');
            return;
        }

        $keysDir     = $this->targetBaseDir . '/app/keys';
        $privatePath = $keysDir . '/private.key';
        $publicPath  = $keysDir . '/public.key';

        if (!is_dir($keysDir)) {
            mkdir($keysDir, 0700, true);
        }

        if (file_exists($privatePath) && file_exists($publicPath)) {
            $output->writeln('  RSA keys already exist — skipping generation.');
            return;
        }

        if (!extension_loaded('openssl')) {
            // @codeCoverageIgnoreStart
            // openssl is always loaded in the test container so this warning branch is never reached.
            $output->writeln('  <comment>Warning: OpenSSL not available — RSA keys NOT generated.</comment>');
            $output->writeln('  Generate manually: openssl genrsa -out app/keys/private.key 2048');
            return;
            // @codeCoverageIgnoreEnd
        }

        // @codeCoverageIgnoreStart
        // The key files are pre-created by scaffoldAuthServer for the test tempDir, so the
        // "RSA keys already exist" guard (line above) returns early; the openssl generation
        // path below is never reached in tests.
        $privateKey = openssl_pkey_new([
            'digest_alg'       => 'sha256',
            'private_key_bits' => 2048,
            'private_key_type' => OPENSSL_KEYTYPE_RSA,
        ]);

        if ($privateKey === false) {
            $output->writeln('  <error>RSA key generation failed: ' . openssl_error_string() . '</error>');
            return;
        }

        openssl_pkey_export($privateKey, $privateKeyPem);
        file_put_contents($privatePath, $privateKeyPem);
        chmod($privatePath, 0600);

        $details = openssl_pkey_get_details($privateKey);
        file_put_contents($publicPath, $details['key']);
        chmod($publicPath, 0644);

        $output->writeln('  <info>RSA key pair generated</info> at app/keys/ (private.key 0600, public.key 0644)');
        // @codeCoverageIgnoreEnd
    }

    private function resolveScaffoldingDir(): string
    {
        return \Pramnos\Application\ScaffoldingHelper::resolveScaffoldingDir();
    }

    private function generateRandomPassword(int $length = 16): string
    {
        $chars = 'abcdefghjkmnpqrstuvwxyzABCDEFGHJKMNPQRSTUVWXYZ23456789!@#$%^&*';
        $max   = strlen($chars) - 1;
        $pass  = '';
        for ($i = 0; $i < $length; $i++) {
            $pass .= $chars[random_int(0, $max)];
        }
        return $pass;
    }

    /**
     * Enable UTF-8-aware line editing on the controlling terminal.
     *
     * By default some terminals (notably WSL) leave the line discipline in a
     * byte-oriented mode: pressing backspace deletes a single byte, so erasing
     * a two-byte character like «ι» removes only half of it and leaves a broken
     * sequence in the input buffer. `stty iutf8` tells the kernel the input is
     * UTF-8 so backspace erases a whole character. This is a no-op when stdin is
     * not an interactive terminal (pipes, CI) or when stty is unavailable
     * (Windows), so it is always safe to call.
     */
    private function enableUtf8TerminalInput(): void
    {
        if (DIRECTORY_SEPARATOR === '\\') {
            return; // Windows: no stty
        }
        if (!function_exists('shell_exec')) {
            // disabled/hardened environments
            return; // @codeCoverageIgnore
        }
        // Only touch the terminal when stdin actually is one.
        if (defined('STDIN') && function_exists('stream_isatty') && !@stream_isatty(STDIN)) {
            return;
        }
        @shell_exec('stty iutf8 2>/dev/null');
    }

    /**
     * Clean a password typed at an interactive prompt.
     *
     * When a user edits multibyte input (e.g. types in a non-Latin keyboard
     * layout, then presses backspace and retypes), some terminals pass through
     * stray control bytes and leave a broken UTF-8 sequence in the line buffer.
     * The echoed prompt shows the corrected text, but the raw value read by the
     * program still contains the garbage — so the stored password no longer
     * matches what the user believes they typed and they can never log in.
     *
     * It reconstructs the line the way a terminal would: a literal backspace
     * (0x08) or DEL (0x7F) byte deletes the previously accepted character (the
     * whole multibyte character, not a single byte), invalid UTF-8 bytes are
     * dropped with a byte-wise resync, and any remaining control characters are
     * stripped. The caller compares the result with the raw input and warns if
     * it changed.
     *
     * @param string $raw Raw value as read from the prompt.
     * @return string Sanitised password containing no control/invalid bytes.
     */
    private function sanitizePassword(string $raw): string
    {
        $chars = [];            // accepted characters, each possibly multibyte
        $len   = strlen($raw);
        $i     = 0;

        while ($i < $len) {
            $ord = ord($raw[$i]);

            // Backspace / DEL: remove the last accepted character and move on.
            if ($ord === 0x08 || $ord === 0x7F) {
                array_pop($chars);
                $i++;
                continue;
            }

            // Determine the expected UTF-8 sequence length from the lead byte.
            if ($ord < 0x80)      { $seq = 1; } // ASCII
            elseif ($ord >= 0xF0) { $seq = 4; }
            elseif ($ord >= 0xE0) { $seq = 3; }
            elseif ($ord >= 0xC0) { $seq = 2; }
            else                  { $seq = 1; } // stray continuation byte

            $chunk = substr($raw, $i, $seq);

            if (strlen($chunk) === $seq && mb_check_encoding($chunk, 'UTF-8')) {
                // A well-formed character: keep it unless it is a control char.
                if ($seq > 1 || ($ord >= 0x20 && $ord !== 0x7F)) {
                    $chars[] = $chunk;
                }
                $i += $seq;
            } else {
                // Malformed sequence (e.g. the "�" left by a half-deleted
                // multibyte char): drop one byte and resync.
                $i++;
            }
        }

        return implode('', $chars);
    }

    /**
     * Is this run forbidden from touching the filesystem?
     *
     * Used at the write sites that do not go through {@see writeFile()} — the
     * appends and merges into files the project already owns (`.gitignore`,
     * `package.json`, `composer.json`), the image copies, and the asset downloads.
     * A flag that stopped the templates but still appended to `.gitignore` and
     * pulled assets over the network would be worse than no flag at all: a "dry"
     * run that changes the working tree is a trap, not a preview.
     *
     * @param  string $path Recorded in the plan; relative to the project root.
     * @return bool True when the caller must not write.
     */
    private function skipWrite(string $path): bool
    {
        if ($this->skipExisting && is_file($this->targetBaseDir . '/' . ltrim($path, '/'))) {
            $this->keptFiles[$path] = true;
            return true;
        }

        if (!$this->dryRun) {
            return false;
        }

        $this->plannedWrites[$path] = is_file($this->targetBaseDir . '/' . ltrim($path, '/'));

        return true;
    }

    private function mkdir(string $path): void
    {
        if ($this->dryRun) {
            return;
        }
        $fullPath = $this->targetBaseDir . '/' . $path;
        if (!is_dir($fullPath)) {
            @mkdir($fullPath, 0777, true);
        }
    }

    /**
     * Write a file the project is expected to change, and record what was written, so a later
     * `project:resync` can tell the framework's copy from the project's ({@see ShippedFiles}).
     */
    private function writeShipped(string $path, string $content): void
    {
        $this->writeFile($path, $content);

        if (!$this->dryRun && isset($this->writtenFiles[$path])) {
            \Pramnos\Console\ShippedFiles::record($this->targetBaseDir, $path, $content);
        }
    }

    private function writeFile(string $path, string $content): void
    {
        // A dry run records what it would have done and touches nothing. Recorded
        // here, in the one place every scaffolded file passes through, so the
        // report cannot drift from what a real run writes.
        if ($this->dryRun) {
            $this->plannedWrites[$path] = is_file($this->targetBaseDir . '/' . $path);
            return;
        }

        // Adding a front end to a project that already exists must never overwrite
        // one of its files. Enforced here rather than at each call site, so a stub
        // added later cannot forget it.
        if ($this->skipExisting && is_file($this->targetBaseDir . '/' . $path)) {
            $this->keptFiles[$path] = true;
            return;
        }

        $this->writtenFiles[$path] = true;

        $full = $this->targetBaseDir . '/' . $path;
        // Ensure the parent directory exists. During a full init the tree is
        // pre-created, but installUiFramework() can be called standalone (e.g.
        // project:switch-ui) against a project missing a sub-directory.
        $dir = dirname($full);
        if (!is_dir($dir)) {
            @mkdir($dir, 0777, true);
        }
        file_put_contents($full, $content);
    }

    /**
     * Can Docker bind this port on the host?
     *
     * Asks the question the same way `docker-compose up` will: by binding
     * 0.0.0.0:$port. Connecting to it instead (the previous approach) answers a
     * different question — it only finds a port that something is *listening on
     * and accepting connections from us*, and it misses a port held on another
     * interface, or one reachable over IPv4 while the name `localhost` resolves
     * to ::1 first. Either miss ends the same way: "Bind for 0.0.0.0:8081
     * failed: port is already allocated", several minutes into the init.
     */
    protected function isPortAvailable(int $port): bool
    {
        $socket = @stream_socket_server(
            "tcp://0.0.0.0:$port",
            $errno,
            $errstr,
            STREAM_SERVER_BIND | STREAM_SERVER_LISTEN
        );
        if ($socket === false) {
            return false;
        }
        fclose($socket);
        return true;
    }

    /**
     * Which of the ports a Docker environment needs are already taken?
     *
     * A generated docker-compose.yml publishes two host ports: $port for the
     * application and $port + 1 for the database tool (Adminer/PHPMyAdmin).
     * Both have to be free — checking only the first is what let init run all
     * the way to "docker-compose up" before failing on the tool container.
     *
     * @return list<int> The busy ports, empty when the pair is usable
     */
    protected function busyPorts(int $port): array
    {
        return array_values(array_filter(
            [$port, $port + 1],
            fn(int $candidate): bool => !$this->isPortAvailable($candidate)
        ));
    }

    /**
     * First port at or after $start whose whole pair ($port and $port + 1) is
     * free, so the suggested default never collides with anything.
     */
    protected function findAvailablePortPair(int $start, int $limit = 200): int
    {
        for ($port = $start; $port < $start + $limit; $port++) {
            if ($this->busyPorts($port) === []) {
                return $port;
            }
        }
        // 200 consecutive busy pairs is not a real scenario
        return $start; // @codeCoverageIgnore
    }

    /**
     * Decide the host port the Docker environment maps to.
     *
     * Suggests a free pair, and checks whatever the user picks instead of
     * trusting it: an interactive answer that is taken is rejected and asked
     * again, while an explicit --docker-port is honoured (the caller may know
     * the conflict is about to clear) but warned about, naming the exact ports.
     */
    private function resolveDockerPort(InputInterface $input, OutputInterface $output, mixed $helper): int
    {
        $suggested = $this->findAvailablePortPair(8080);

        $option = $input->getOption('docker-port');
        if ($option !== null && $option !== '') {
            $port = (int) $option;
            $busy = $this->busyPorts($port);
            if ($busy !== []) {
                $output->writeln(sprintf(
                    '  <comment>Warning: port %s already in use; "docker-compose up" will fail'
                    . ' unless it is freed first (%d = application, %d = database tool).</comment>',
                    implode(' and ', $busy),
                    $port,
                    $port + 1
                ));
            }
            return $port;
        }

        // Bounded: an interactive user who keeps choosing busy ports still gets
        // out of the loop, with the last answer honoured and a warning.
        for ($attempt = 1; $attempt <= 5; $attempt++) {
            $port = (int) $helper->ask(
                $input,
                $output,
                new Question("Local mapping port [$suggested]: ", (string) $suggested)
            );
            $busy = $this->busyPorts($port);
            if ($busy === []) {
                return $port;
            }
            // reached only when the answered port is taken
            // @codeCoverageIgnoreStart
            $output->writeln(sprintf(
                '  <error>Port %s already in use.</error> The environment needs both %d'
                . ' (application) and %d (database tool).',
                implode(' and ', $busy),
                $port,
                $port + 1
            ));
            // @codeCoverageIgnoreEnd
        }

        // five busy answers in a row
        return $port; // @codeCoverageIgnore
    }


    /**
     * Says that dependencies were not installed, and what to run.
     *
     * A silent skip is the wrong shape here: the next thing that happens is somebody
     * pointing a browser at the new application and getting a fatal about a missing
     * autoloader. Naming the command turns that into a one-line fix.
     *
     * @param OutputInterface $output Where to report
     * @return void
     */
    private function reportSkippedInstall(OutputInterface $output): void
    {
        $output->writeln('  <comment>Skipped installing dependencies (--no-install).</comment>');
        $output->writeln('  Run <info>composer install</info> before serving the application.');
    }


    /**
     * Turn a known Docker failure into something the reader can act on.
     *
     * A failed pull or build prints forty lines of daemon output whose actual
     * cause is one line somewhere in the middle — and every one of these has a
     * fix that has nothing to do with the project being scaffolded. Recognising
     * them is the difference between "it broke" and "here is the command".
     *
     * Unknown failures are left alone: a guess dressed as advice is worse than
     * the raw output.
     *
     * @param string $log Combined stdout and stderr of the failed step
     */
    protected function explainDockerFailure(string $log, OutputInterface $output): void
    {
        foreach (self::dockerFailureHints($log) as $line) {
            $output->writeln($line);
        }
    }

    /**
     * The advice for a failed Docker step, as display lines.
     *
     * Separated from the printing so it can be asserted directly.
     *
     * @param  string $log Combined output of the failed command
     * @return list<string> Lines to print; empty when nothing is recognised
     */
    public static function dockerFailureHints(string $log): array
    {
        // The credential helper cannot be reached. Very common under WSL, where
        // docker-credential-desktop.exe lives on the Windows side and stops
        // answering after a sleep/resume — every pull then fails, including
        // public images that need no credentials at all.
        if (str_contains($log, 'error getting credentials')
            || str_contains($log, 'docker-credential')) {
            $lines = [
                '',
                '  <comment>Docker could not read its stored credentials.</comment>',
                '  This is a Docker configuration problem, not a problem with this project:',
                '  every pull fails the same way, including public images.',
                '',
                '  Public images need no credentials, so the usual fix is to stop using the',
                '  credential store:',
                '',
                '    <info>cp ~/.docker/config.json ~/.docker/config.json.bak</info>',
                '    <info>echo \'{}\' > ~/.docker/config.json</info>',
                '',
            ];
            if (str_contains($log, 'UtilAcceptVsock') || str_contains($log, 'WSL')) {
                $lines[] = '  The <comment>UtilAcceptVsock</comment> errors above are WSL failing to reach the';
                $lines[] = '  Windows-side helper; restarting Docker Desktop usually clears that too.';
                $lines[] = '';
            }
            $lines[] = '  Then finish the setup with: <info>docker-compose up -d --build</info>';
            $lines[] = '';

            return $lines;
        }

        // The daemon is not there at all.
        if (str_contains($log, 'Cannot connect to the Docker daemon')
            || str_contains($log, 'Is the docker daemon running')) {
            return [
                '',
                '  <comment>The Docker daemon is not reachable.</comment>',
                '  Start Docker (or Docker Desktop, including its WSL integration), then run:',
                '',
                '    <info>docker-compose up -d --build</info>',
                '',
            ];
        }

        // A port was taken between the availability check and the container
        // starting — a race init cannot prevent, only explain.
        if (str_contains($log, 'port is already allocated')
            || str_contains($log, 'address already in use')) {
            return [
                '',
                '  <comment>A published port was taken before the containers started.</comment>',
                '  Free it, or re-run init with a different <info>--docker-port</info>. The environment',
                '  publishes two ports: the application and, one above it, the database tool.',
                '',
            ];
        }

        // No space is reported as a build failure with an unhelpful exit code.
        if (str_contains($log, 'no space left on device')) {
            return [
                '',
                '  <comment>The Docker host has run out of disk space.</comment>',
                '  Reclaim some and try again:',
                '',
                '    <info>docker system prune -a --volumes</info>',
                '',
            ];
        }

        return [];
    }

    /**
     * Scaffold auth wiring for a new application: Login controller, login view,
     * and an Account controller wrapper around the framework Account controller.
     *
     * Called from execute() only when the 'auth' feature is enabled.
     */
    private function scaffoldAuthWiring(string $namespace, string $uiSystem): void
    {
        $this->mkdir('src/Controllers');

        // ── Login controller ──────────────────────────────────────────────────
        // A thin alias that binds the /login URL to the framework Account
        // controller's built-in login flow (password → 2FA/passkey step-up →
        // session, via LoginFlow). No login logic is reimplemented here: the
        // whole flow, views and branding live in the framework.
        $loginController = <<<PHP
<?php

declare(strict_types=1);

namespace {$namespace}\\Controllers;

use Pramnos\\Auth\\Controllers\\Account;

/**
 * Login entry point — delegates to the framework Account login flow.
 *
 * Routes: /login (form), /login/login (submit), /login/verify (2FA step-up),
 *         /login/logout. The actual credential handling, second-factor step-up
 *         and session bootstrap all live in {@see Account} / LoginFlow.
 */
class Login extends Account
{
    /** Form actions post under /login (not /Account). */
    protected string \$routeBase = 'login';

    /** The bare /login URL shows the sign-in form. */
    public function display()
    {
        return \$this->login();
    }

    /**
     * After a successful login, go home rather than back to /login.
     *
     * Through the parent, which also forgets the page the second step was to return to — left
     * in the session, a later sign-in would land on it.
     */
    protected function postLoginTarget(string \$return): string
    {
        return parent::postLoginTarget(\$return !== '' ? \$return : sURL);
    }
}
PHP;

        $this->writeFile('src/Controllers/Login.php', $loginController);

        // ── Account controller (wrapper for framework Account) ────────────────
        $accountController = <<<PHP
<?php

declare(strict_types=1);

namespace {$namespace}\\Controllers;

/**
 * User account controller — delegates to the framework Account controller.
 *
 * Routes: /account (display), /account/security, /account/changepassword, etc.
 * All account-management actions require authentication (inherited from the
 * framework Account controller).
 */
class Account extends \\Pramnos\\Auth\\Controllers\\Account
{
    protected string \$routeBase = 'account';
}
PHP;

        $this->writeFile('src/Controllers/Account.php', $accountController);

        // ── Register + Sso controllers ────────────────────────────────────────
        // Both bind a root-level URL to an action on the framework Account
        // controller. They exist because the views did: every bundled theme has
        // shipped register/register and sso/sso with nothing able to render
        // them, and the discovery document advertises `registration_endpoint`
        // as /register — a page that answered 404.
        //
        // Registration stays closed until the `auth_allow_registration` setting
        // is switched on, so scaffolding these does not open a sign-up page on a
        // server that did not ask for one.
        $registerController = <<<PHP
<?php

declare(strict_types=1);

namespace {$namespace}\\Controllers;

use Pramnos\\Auth\\Controllers\\Account;

/**
 * Registration entry point — delegates to the framework Account flow.
 *
 * Routes: /register (form and submission).
 *
 * Self-service registration is **off** until the `auth_allow_registration`
 * setting is enabled; until then the page renders and says so. Override
 * Account::registrationIsOpen() here to decide on something other than a global
 * flag — an invite code, a domain allow-list, an organization policy.
 */
class Register extends Account
{
    protected string \$routeBase = 'register';

    /** Both GET and POST on /register go to the registration flow. */
    public function display()
    {
        return \$this->register();
    }
}
PHP;

        $this->writeFile('src/Controllers/Register.php', $registerController);

        $ssoController = <<<PHP
<?php

declare(strict_types=1);

namespace {$namespace}\\Controllers;

use Pramnos\\Auth\\Controllers\\Account;

/**
 * Single sign-on status page — delegates to the framework Account flow.
 *
 * Route: /sso. Public: for a signed-out visitor the answer that they are not
 * signed in is the useful half of the page.
 */
class Sso extends Account
{
    protected string \$routeBase = 'sso';

    public function display()
    {
        return \$this->sso();
    }
}
PHP;

        $this->writeFile('src/Controllers/Sso.php', $ssoController);

        // ── TwoFactorAuth controller ──────────────────────────────────────────
        $twoFactorController = <<<PHP
<?php

declare(strict_types=1);

namespace {$namespace}\\Controllers;

use Pramnos\\Auth\\Controllers\\TwoFactorAuth as FrameworkTwoFactorAuth;

/**
 * Two-factor authentication controller — thin wrapper around the framework.
 *
 * Routes: /TwoFactorAuth (display), /TwoFactorAuth/setup, /TwoFactorAuth/disable,
 *         /TwoFactorAuth/backup, /TwoFactorAuth/status
 * All actions require authentication (enforced by the framework controller).
 */
class TwoFactorAuth extends FrameworkTwoFactorAuth
{
    // Override whitelist or settings here if needed.
}
PHP;

        $this->writeFile('src/Controllers/TwoFactorAuth.php', $twoFactorController);

        // ── Passkey + Session controllers ─────────────────────────────────────
        $this->writeAuthControllerWrapper(
            $namespace, 'Passkey', 'Passkey',
            'Passkey (WebAuthn/FIDO2) ceremony + management controller.'
        );
        $this->writeAuthControllerWrapper(
            $namespace, 'Session', 'Session',
            'Session status controller (check / heartbeat / info / refresh).'
        );

        // ── Login views ───────────────────────────────────────────────────────
        // Not scaffolded into the app: the framework ships themed login/2FA
        // views as fallbacks (see scaffolding/themes/*/views/login/), driven by
        // the Account/LoginFlow flow. Run `pramnos project:publish-views` to copy
        // and customise them.

        /*
         * ── No account views are written, and that is the fix for two of them ──
         *
         * `src/Views/account/dashboard.html.php` and `profile.html.php` were written
         * here and **never rendered once**. `Account::display()` calls
         * `getView('dashboard')` and `profile()` calls `getView('profile')`, which
         * resolve to `src/Views/dashboard/` and `src/Views/profile/` — so a directory
         * called `account` is one nothing ever looks in.
         *
         * Worse than dead code, because they look like the account screens: somebody
         * wanting to change the account page finds them, edits them, reloads, and nothing
         * happens. They were also raw Tailwind where every other view is daisyUI, so the
         * difference was not even visible as a hint that they are not the live ones.
         *
         * And they are not moved to the right directory either, which is the tempting
         * fix. `scaffolding/themes/*\/views/dashboard/` and `.../profile/` already ship
         * working versions in the project's own theme; a copy under `src/Views/` would
         * take precedence over them and replace a maintained screen with a frozen one.
         * `project:publish-views` is how a project takes ownership of a view it wants to
         * change, and it copies the version that actually renders.
         */
    }

    /**
     * Write a thin controller that extends a framework auth controller, so the
     * URL resolves (controller name = URL segment) while all logic stays in the
     * framework. The app opts in per controller by having this file — nothing is
     * routable that the app did not explicitly scaffold.
     *
     * @param string $namespace      App namespace.
     * @param string $appClass       Controller class name (also the URL segment).
     * @param string $frameworkClass Framework controller class under Pramnos\Auth\Controllers.
     * @param string $summary        One-line doc summary for the generated file.
     */
    private function writeAuthControllerWrapper(
        string $namespace,
        string $appClass,
        string $frameworkClass,
        string $summary
    ): void {
        $alias = 'Framework' . $frameworkClass;
        $wrapper = <<<PHP
<?php

declare(strict_types=1);

namespace {$namespace}\\Controllers;

use Pramnos\\Auth\\Controllers\\{$frameworkClass} as {$alias};

/**
 * {$summary}
 *
 * Thin wrapper delegating to the framework {$frameworkClass} controller.
 * Override actions here only if this application needs to customise them.
 */
class {$appClass} extends {$alias}
{
}
PHP;
        $this->writeFile("src/Controllers/{$appClass}.php", $wrapper);
    }

    /**
     * Scaffold the OAuth2 authorization server wiring when 'authserver' feature is enabled.
     *
     * Creates src/Controllers/Oauth.php — a thin wrapper around the framework's
     * OAuth2 controller so that /oauth/authorize, /oauth/token etc. route correctly.
     * All OAuth2 views are already provided as scaffolding fallbacks and do not need
     * to be copied into the app.
     */
    private function scaffoldAuthServerWiring(string $namespace): void
    {
        $this->mkdir('src/Controllers');
        $this->mkdir('src/Admin/Controllers');

        $oauthController = <<<PHP
<?php

declare(strict_types=1);

namespace {$namespace}\\Controllers;

/**
 * OAuth2 / OpenID Connect authorization server controller.
 *
 * Delegates all endpoint logic to the framework Oauth controller.
 * Routes: /oauth/authorize, /oauth/token, /oauth/revoke, /oauth/introspect,
 *         /oauth/userinfo, /oauth/logout, /oauth/deviceauthorization, /oauth/register
 */
class Oauth extends \\Pramnos\\Auth\\Controllers\\Oauth
{
    // Extend or override endpoints here as needed for this application.
}
PHP;

        $this->writeFile('src/Controllers/Oauth.php', $oauthController);

        // ── Webhook registration ──────────────────────────────────────────────
        // Where a relying party says where to send the events this server queues
        // for it. The delivery pipeline and its tables have always existed; until
        // this controller there was no way to register an endpoint short of an
        // INSERT by hand.
        $webhookController = <<<PHP
<?php

declare(strict_types=1);

namespace {$namespace}\\Controllers;

/**
 * Webhook endpoint registration for relying parties.
 *
 * Routes: /Webhook/register, /Webhook/list, /Webhook/stats, /Webhook/test,
 *         /Webhook/delete
 *
 * Every action authenticates with client credentials, so an application only ever
 * sees its own endpoints. Delivery is the `auth:webhook-deliver` schedule.
 */
class Webhook extends \\Pramnos\\Auth\\Controllers\\Webhook
{
    // Override validateRegistration() here to narrow which URLs are acceptable.
}
PHP;

        $this->writeFile('src/Controllers/Webhook.php', $webhookController);


        $applicationsController = <<<PHP
<?php

declare(strict_types=1);

namespace {$namespace}\\Admin\\Controllers;

use Pramnos\\Auth\\Controllers\\ApplicationsController as FrameworkApplicationsController;

/**
 * OAuth2 application (client) management controller.
 *
 * Delegates all actions to the framework ApplicationsController.
 * Override \$requiredUserType here if this application's admin hierarchy
 * uses a different threshold for OAuth2 management.
 */
class Applications extends FrameworkApplicationsController
{
}
PHP;
        $this->writeFile('src/Admin/Controllers/Applications.php', $applicationsController);

        /*
         * Roles, because the navigation offers the link whether or not this exists.
         *
         * `Application::registerAdminNav()` registers `admin.roles` unconditionally, and the
         * administration area resolves `src/Admin/Controllers` before the framework's own — so
         * without a class here every generated project has a menu entry that answers 404. It is
         * the failure mode this framework keeps producing: a screen that is complete and
         * unreachable, and reachable only for whoever reads the source.
         */
        $rolesController = <<<PHP
<?php

declare(strict_types=1);

namespace {$namespace}\\Admin\\Controllers;

use Pramnos\\Auth\\Controllers\\RolesController as FrameworkRolesController;

/**
 * Role management.
 *
 * Delegates all actions to the framework RolesController.
 */
class Roles extends FrameworkRolesController
{
}
PHP;
        $this->writeFile('src/Admin/Controllers/Roles.php', $rolesController);

        $tokensController = <<<PHP
<?php

declare(strict_types=1);

namespace {$namespace}\\Admin\\Controllers;

use Pramnos\\Auth\\Controllers\\TokensController as FrameworkTokensController;

/**
 * OAuth2 token management controller.
 *
 * Delegates all actions to the framework TokensController.
 * Override \$requiredUserType here if this application's admin hierarchy
 * uses a different threshold for token revocation.
 */
class Tokens extends FrameworkTokensController
{
}
PHP;
        $this->writeFile('src/Admin/Controllers/Tokens.php', $tokensController);
    }

    /**
     * Scaffold the application logs controller (always created for every new app).
     *
     * Creates src/Controllers/Logs.php — a thin wrapper around the framework's
     * LogController so that /logs provides the log viewer.
     * All authentication for this controller is enforced by LogController::addAuthAction().
     */
    private function scaffoldLogsWiring(string $namespace): void
    {
        $this->mkdir('src/Admin/Controllers');

        $logsController = <<<PHP
<?php

declare(strict_types=1);

namespace {$namespace}\\Admin\\Controllers;

use Pramnos\\Application\\Controllers\\LogController;

/**
 * Application log viewer — delegates to the framework LogController.
 *
 * Routes: /logs (display), /logs/stats, /logs/search, /logs/archive, etc.
 * All actions require authentication (inherited from LogController).
 *
 * Override \$whitelist and \$blacklist to control which log files are visible.
 */
class Logs extends LogController
{
    // Override whitelist/blacklist to restrict or expand visible log files:
    // protected \$whitelist = ['app.log', 'php_error.log'];
    // protected \$blacklist = ['general-log.log'];
}
PHP;

        $this->writeFile('src/Admin/Controllers/Logs.php', $logsController);
    }

    /**
     * Creates src/Controllers/Health.php — a thin wrapper around the framework's
     * Health controller so that /health provides the health dashboard and the
     * GET /health/check JSON endpoint is available to monitoring systems.
     *
     * Scaffolded in every application regardless of enabled features, with src/Controllers/Status.php
     * beside it: the public status page.
     */
    private function scaffoldHealthWiring(string $namespace): void
    {
        $this->mkdir('src/Controllers');

        $healthController = <<<PHP
<?php

declare(strict_types=1);

namespace {$namespace}\\Controllers;

use Pramnos\\Application\\Controllers\\Health as FrameworkHealth;

/**
 * Application health dashboard — delegates to the framework Health controller.
 *
 * Routes:
 *   GET /health          → display()  HTML dashboard (login required)
 *   GET /health/check    → check()    JSON endpoint  (public — for monitoring)
 *   GET /health/phpinfo  → phpinfo()  PHP Info page  (admin only)
 *
 * Register custom health checks in your Application::init() or a ServiceProvider:
 *
 *   \\Pramnos\\Health\\HealthRegistry::register(new MyCustomCheck());
 */
class Health extends FrameworkHealth
{
}
PHP;

        $this->writeFile('src/Controllers/Health.php', $healthController);

        // The public status page beside it: what a footer's "Status" link should reach.
        $statusController = <<<PHP
<?php

declare(strict_types=1);

namespace {$namespace}\\Controllers;

use Pramnos\\Application\\Controllers\\Status as FrameworkStatus;

/**
 * The public status page — delegates to the framework Status controller.
 *
 * Routes:
 *   GET /Status          → display()  the page: the verdict, and each check's by name
 *   GET /Status/check    → check()    JSON, 200 or 503 — for monitoring
 *   GET /Status/status   → status()   the verdict flattened
 *
 * It never shows a check's message or details: those are on /health, behind a sign-in.
 */
class Status extends FrameworkStatus
{
}
PHP;

        $this->writeFile('src/Controllers/Status.php', $statusController);
    }

    /**
     * Creates src/Controllers/MachineReadable.php — the wrapper `/robots.txt` and
     * `/llms.txt` are rewritten to.
     *
     * `.htaccess` has always carried the two rewrites; nothing has ever carried the
     * controller they point at, so both addresses were **404** in every scaffolded
     * project. The framework class's own doc-block says a missing robots.txt "does not
     * mean 'no policy' — it means the policy is whatever the visiting crawler decides",
     * which is precisely the state it shipped in.
     *
     * Scaffolded in every application, like Health: neither file is a feature somebody
     * opts into, and a site that answers 404 for `/robots.txt` has made a decision it
     * did not know it was making.
     */
    private function scaffoldMachineReadableWiring(string $namespace): void
    {
        $this->mkdir('src/Controllers');

        $controller = <<<PHP
<?php

declare(strict_types=1);

namespace {$namespace}\\Controllers;

use Pramnos\\Auth\\Controllers\\MachineReadable as FrameworkMachineReadable;

/**
 * `/robots.txt` and `/llms.txt` — delegates to the framework controller.
 *
 * Routes (rewritten in www/.htaccess):
 *   GET /robots.txt  → robots()  crawler policy, including the AI agents by name
 *   GET /llms.txt    → llms()    what this site is, for a model arriving cold
 *
 * Both are generated rather than served as files, because the addresses in them are
 * this installation's own. What they say is settable:
 *
 *   ai_crawler_policy   'allow' (the default) or 'disallow' — the answer given to
 *                       GPTBot, ClaudeBot, Google-Extended and the rest, each named
 *                       so the decision is visible rather than left to the crawler
 *   sitemap_url         where this site's sitemap is, when it has one. Unset, the
 *                       line is omitted rather than pointed at a 404
 *   sitename            the heading of llms.txt
 *   sitedescription     the one-line summary under it
 */
class MachineReadable extends FrameworkMachineReadable
{
}
PHP;

        $this->writeFile('src/Controllers/MachineReadable.php', $controller);
    }

    private function scaffoldUsersWiring(string $namespace): void
    {
        $this->mkdir('src/Admin/Controllers');

        $usersController = <<<PHP
<?php

declare(strict_types=1);

namespace {$namespace}\\Admin\\Controllers;

use Pramnos\\Application\\Controllers\\UsersController as FrameworkUsersController;

/**
 * User management controller.
 *
 * Delegates all actions to the framework UsersController.
 * Override \$requiredUserType or individual action methods here to customise
 * access control or behaviour for this application.
 */
class Users extends FrameworkUsersController
{
}
PHP;

        $this->writeFile('src/Admin/Controllers/Users.php', $usersController);

        $invitationsController = <<<PHP
<?php

declare(strict_types=1);

namespace {$namespace}\\Admin\\Controllers;

use Pramnos\\Auth\\Controllers\\InvitationsController as FrameworkInvitationsController;

/**
 * Invitations to register.
 *
 * Delegates all actions to the framework InvitationsController.
 */
class Invitations extends FrameworkInvitationsController
{
}
PHP;
        $this->writeFile('src/Admin/Controllers/Invitations.php', $invitationsController);
    }

    private function scaffoldSettingsWiring(string $namespace): void
    {
        $this->mkdir('src/Admin/Controllers');

        $settingsController = <<<PHP
<?php

declare(strict_types=1);

namespace {$namespace}\\Admin\\Controllers;

use Pramnos\\Application\\Controllers\\SettingsController as FrameworkSettingsController;

/**
 * Application settings management controller.
 *
 * Delegates all actions to the framework SettingsController.
 * Override \$readonlyKeys here to protect additional application-specific
 * setting keys from UI modification.
 */
class Settings extends FrameworkSettingsController
{
}
PHP;

        $this->writeFile('src/Admin/Controllers/Settings.php', $settingsController);
    }

    private function scaffoldDashboardWiring(string $namespace): void
    {
        $this->mkdir('src/Admin/Controllers');

        $dashboardController = <<<PHP
<?php

declare(strict_types=1);

namespace {$namespace}\\Admin\\Controllers;

use Pramnos\\Application\\Controllers\\DashboardController as FrameworkDashboardController;

/**
 * Admin/ops overview dashboard controller.
 *
 * Delegates all actions to the framework DashboardController.
 * Override \$requiredUserType here to raise (or lower) the minimum
 * usertype required to access the dashboard in this application.
 */
class Dashboard extends FrameworkDashboardController
{
}
PHP;

        $this->writeFile('src/Admin/Controllers/Dashboard.php', $dashboardController);
    }

    /**
     * `/Notifications`: the signed-in person's feed as JSON, for `Html\NotificationBell` and
     * `pf-utils.js` — on the site, so the bell works on every page, inside the area or not.
     */
    private function scaffoldNotificationsWiring(string $namespace): void
    {
        $this->mkdir('src/Controllers');

        $controller = <<<PHP
<?php

declare(strict_types=1);

namespace {$namespace}\\Controllers;

use Pramnos\\Application\\Controllers\\NotificationsController;

/**
 * The signed-in person's notifications, as JSON — what the bell in the header reads and marks read.
 *
 * Delegates to the framework controller. Put the bell in a header with
 * `<?php echo \\Pramnos\\Html\\NotificationBell::render(); ?>`.
 */
class Notifications extends NotificationsController
{
}
PHP;

        $this->writeFile('src/Controllers/Notifications.php', $controller);
    }

    /**
     * `/broadcasting/auth`: signs a page's private realtime channels — its user's notifications, a
     * conversation's — with the page's session. Document's `<meta name="pf-realtime">` names it;
     * without the wrapper the address answers 404 and no page joins a private channel. (A SPA or an
     * app signs at the API's own, `BroadcastingApi::routes()`.)
     */
    private function scaffoldBroadcastingWiring(string $namespace): void
    {
        $this->mkdir('src/Controllers');

        $controller = <<<PHP
<?php

declare(strict_types=1);

namespace {$namespace}\\Controllers;

use Pramnos\\Broadcasting\\Controllers\\Broadcasting as FrameworkBroadcasting;

/**
 * `POST /broadcasting/auth` — signs the page's private realtime channels with its session: the
 * signed-in person's own notifications, a conversation they are in.
 *
 * Delegates to the framework controller. Who may join which channel is its `channels()`
 * (`broadcasting.channels` in app.php); override it here for channels of the application's own.
 */
class Broadcasting extends FrameworkBroadcasting
{
}
PHP;

        $this->writeFile('src/Controllers/Broadcasting.php', $controller);
    }

    /**
     * `/ClientErrors`: where pf-utils.js and the service worker report the errors pages hit.
     */
    private function scaffoldClientErrorsWiring(string $namespace): void
    {
        $this->mkdir('src/Controllers');

        $controller = <<<PHP
<?php

declare(strict_types=1);

namespace {$namespace}\\Controllers;

use Pramnos\\Application\\Controllers\\ClientErrorsController;

/**
 * Where the pages report the errors they hit in the browser — `pf-utils.js`, through
 * `<meta name="pf-client-errors">` in the theme's head, and the service worker for its own.
 *
 * Delegates to the framework controller; the errors are listed under the log screens.
 */
class ClientErrors extends ClientErrorsController
{
}
PHP;

        $this->writeFile('src/Controllers/ClientErrors.php', $controller);
    }

    /**
     * `/admin/Help`: the wrapper that puts the framework's help pages on an address here — the
     * list and search, one page, and the pictures pages show. Pages go in `app/help/`. And `/Help`,
     * the site's own, from `app/help-site/`.
     */
    private function scaffoldHelpWiring(string $namespace): void
    {
        $this->mkdir('src/Admin/Controllers');

        $controller = <<<PHP
<?php

declare(strict_types=1);

namespace {$namespace}\\Admin\\Controllers;

use Pramnos\\Application\\Controllers\\HelpController as FrameworkHelpController;

/**
 * The help pages — `app/help/*.md`, and the framework's for its own screens.
 *
 * Delegates to the framework controller. A page added to app/help/ appears here, in the side
 * panel of the screen it is named after, and to the analyst.
 */
class Help extends FrameworkHelpController
{
}
PHP;

        $this->writeFile('src/Admin/Controllers/Help.php', $controller);

        // The site's own help, for visitors: `/Help`, from app/help-site/ — never the
        // administration's pages.
        $this->mkdir('src/Controllers');
        $site = <<<PHP
<?php

declare(strict_types=1);

namespace {$namespace}\\Controllers;

use Pramnos\\Application\\Controllers\\SiteHelpController;

/**
 * The site's help pages — `app/help-site/*.md` — open to every visitor.
 *
 * Kept apart from the administration's (`app/help/`): a page added here appears at `/Help` and in
 * the help panel of the site page it is named after, and nowhere in the administration.
 */
class Help extends SiteHelpController
{
}
PHP;

        $this->writeFile('src/Controllers/Help.php', $site);
        $this->mkdir('app/help-site');
    }

    private function scaffoldServicesWiring(string $namespace): void
    {
        $this->mkdir('src/Admin/Controllers');

        $servicesController = <<<PHP
<?php

declare(strict_types=1);

namespace {$namespace}\\Admin\\Controllers;

use Pramnos\\Application\\Controllers\\ServicesController as FrameworkServicesController;

/**
 * Daemon/worker services management controller.
 *
 * Delegates all actions to the framework ServicesController.
 * Override \$requiredUserType or \$maxLogLines here to customise
 * access requirements and log output limits for this application.
 */
class Services extends FrameworkServicesController
{
}
PHP;

        $this->writeFile('src/Admin/Controllers/Services.php', $servicesController);
    }

    private function scaffoldOrganizationsWiring(string $namespace): void
    {
        $this->mkdir('src/Admin/Controllers');

        $organizationsController = <<<PHP
<?php

declare(strict_types=1);

namespace {$namespace}\\Admin\\Controllers;

use Pramnos\\Application\\Controllers\\OrganizationsController as FrameworkOrganizationsController;

/**
 * Organizations management controller.
 *
 * Delegates all actions to the framework OrganizationsController.
 * Override \$requiredUserType here to adjust the minimum access level
 * for this application.
 */
class Organizations extends FrameworkOrganizationsController
{
}
PHP;

        $this->writeFile('src/Admin/Controllers/Organizations.php', $organizationsController);
    }

    private function scaffoldEmailsWiring(string $namespace): void
    {
        $this->mkdir('src/Admin/Controllers');

        $emailsController = <<<PHP
<?php

declare(strict_types=1);

namespace {$namespace}\\Admin\\Controllers;

use Pramnos\\Application\\Controllers\\EmailsController as FrameworkEmailsController;

/**
 * Email history controller.
 *
 * Delegates all actions to the framework EmailsController.
 */
class Emails extends FrameworkEmailsController
{
}
PHP;

        $this->writeFile('src/Admin/Controllers/Emails.php', $emailsController);

        /*
         * The push log beside it, for the same reason and in the same step.
         *
         * `/admin/Emails` answers "what was sent and what came of it" for email. Push had no
         * such screen, so the same question about a notification could not be answered from
         * anywhere — and a controller a project has no wrapper for is a controller that
         * answers on no address at all.
         */
        $pushLogController = <<<PHP
<?php

declare(strict_types=1);

namespace {$namespace}\\Admin\\Controllers;

use Pramnos\\Application\\Controllers\\PushLogController as FrameworkPushLogController;

/**
 * Push notification history controller.
 *
 * Delegates all actions to the framework PushLogController.
 */
class PushLog extends FrameworkPushLogController
{
}
PHP;

        $this->writeFile('src/Admin/Controllers/PushLog.php', $pushLogController);

        // The opt-in lists' subscribers, beside the history of what was sent to them.
        $mailingListsController = <<<PHP
<?php

declare(strict_types=1);

namespace {$namespace}\\Admin\\Controllers;

use Pramnos\\Application\\Controllers\\MailingListsController as FrameworkMailingListsController;

/**
 * Mailing list subscribers.
 *
 * Delegates all actions to the framework MailingListsController.
 */
class MailingLists extends FrameworkMailingListsController
{
}
PHP;

        $this->writeFile('src/Admin/Controllers/MailingLists.php', $mailingListsController);
    }

    private function scaffoldTokenActionsWiring(string $namespace): void
    {
        $this->mkdir('src/Admin/Controllers');

        $tokenActionsController = <<<PHP
<?php

declare(strict_types=1);

namespace {$namespace}\\Admin\\Controllers;

use Pramnos\\Auth\\Controllers\\TokenActionsController as FrameworkTokenActionsController;

/**
 * Token actions audit log controller.
 *
 * Delegates all actions to the framework TokenActionsController.
 * Override \$requiredUserType or \$maxExportRows here to customise
 * access requirements and export limits for this application.
 */
class TokenActions extends FrameworkTokenActionsController
{
}
PHP;

        $this->writeFile('src/Admin/Controllers/TokenActions.php', $tokenActionsController);
    }

    private function scaffoldPermissionsWiring(string $namespace): void
    {
        $this->mkdir('src/Admin/Controllers');

        $permissionsController = <<<PHP
<?php

declare(strict_types=1);

namespace {$namespace}\\Admin\\Controllers;

use Pramnos\\Auth\\Controllers\\PermissionsController as FrameworkPermissionsController;

/**
 * RBAC permissions management controller.
 *
 * Delegates all actions to the framework PermissionsController.
 * Override \$requiredUserType here if this application's admin hierarchy
 * uses a different threshold for RBAC management.
 */
class Permissions extends FrameworkPermissionsController
{
}
PHP;

        $this->writeFile('src/Admin/Controllers/Permissions.php', $permissionsController);

        // ── Discovery / Device / GDPR + internal (client-credentials) endpoints ─
        $this->writeAuthControllerWrapper(
            $namespace, 'Discovery', 'Discovery',
            'OpenID Connect discovery + JWKS endpoints (/.well-known).'
        );
        $this->writeAuthControllerWrapper(
            $namespace, 'Device', 'Device',
            'OAuth2 Device Authorization Grant endpoints.'
        );
        $this->writeAuthControllerWrapper(
            $namespace, 'Gdpr', 'Gdpr',
            'GDPR data-subject request endpoints (export / erase / status).'
        );
        // Internal, server-to-server endpoints — they authenticate via
        // client-credentials (not the user session), so exposing the URL is safe.
        $this->writeAuthControllerWrapper(
            $namespace, 'Capabilities', 'Capabilities',
            'Internal client capabilities manifest sync endpoint (client-credentials).'
        );
        $this->writeAuthControllerWrapper(
            $namespace, 'InternalPermissions', 'InternalPermissions',
            'Internal permissions resolution endpoint (client-credentials).'
        );
    }

    private function scaffoldQueueWiring(string $namespace): void
    {
        $this->mkdir('src/Admin/Controllers');

        $queueController = <<<PHP
<?php

declare(strict_types=1);

namespace {$namespace}\\Admin\\Controllers;

use Pramnos\\Queue\\Controllers\\QueueController as FrameworkQueueController;

/**
 * Background job queue management controller.
 *
 * Delegates all actions to the framework QueueController.
 * Override \$requiredUserType here if this application's admin hierarchy
 * uses a different threshold for queue management.
 *
 * Columns of the queue table's own to show in the list, as [label => column]:
 *
 *     protected function extraColumns(): array
 *     {
 *         return ['Sent by' => 'meta_data'];
 *     }
 */
class Queue extends FrameworkQueueController
{
}
PHP;

        $this->writeFile('src/Admin/Controllers/Queue.php', $queueController);
    }

    /**
     * Creates src/Admin/Controllers/MailTemplates.php — the message-template editor.
     *
     * The `messaging` feature ships the table and the model; without this wrapper the
     * screen has no route, so an application's own notification wording stays editable
     * only in a database client.
     */
    private function scaffoldMailTemplatesWiring(string $namespace): void
    {
        $this->mkdir('src/Admin/Controllers');

        $controller = <<<PHP
<?php

declare(strict_types=1);

namespace {$namespace}\\Admin\\Controllers;

use Pramnos\\Messaging\\Controllers\\MailTemplatesController as FrameworkMailTemplatesController;

/**
 * Message template administration.
 *
 * Delegates to the framework controller. Override \$requiredUserType here if this
 * application's admin hierarchy uses a different threshold for editing the words the
 * system says.
 */
class MailTemplates extends FrameworkMailTemplatesController
{
}
PHP;

        $this->writeFile('src/Admin/Controllers/MailTemplates.php', $controller);
    }

    /**
     * Creates src/Admin/Controllers/MassMessages.php — the compose-and-send screen.
     *
     * The `messaging` feature ships `massmessages`, `massmessagerecipients` and a model for
     * each; without this wrapper the screen has no route, and telling an application's users
     * something goes back to being a loop somebody writes inside a request.
     */
    /**
     * `/admin/Ai`: the wrapper that puts the framework's screen on an address in this project.
     */
    private function scaffoldLlmWiring(string $namespace): void
    {
        $this->mkdir('src/Admin/Controllers');

        $controller = <<<PHP
<?php

declare(strict_types=1);

namespace {$namespace}\\Admin\\Controllers;

use Pramnos\\Application\\Controllers\\AiController as FrameworkAiController;

/**
 * Language-model settings, prices and call log.
 *
 * Delegates to the framework controller. Add this application's own settings to the same
 * screen with `'llm' => ['admin_sections' => [...]]` in app/app.php rather than a screen beside it.
 */
class Ai extends FrameworkAiController
{
}
PHP;

        $this->writeFile('src/Admin/Controllers/Ai.php', $controller);

        // And the conversations themselves, for the people using the application.
        $this->mkdir('src/Controllers');

        $page = <<<PHP
<?php

declare(strict_types=1);

namespace {$namespace}\\Controllers;

use Pramnos\\Llm\\Chat\\Web\\ChatPageController;

/**
 * Conversations with a model — `/chat`.
 *
 * Delegates to the framework page. Override its hooks here — beforeAsk(), storePicture(),
 * extra() — and give the conversations an assistant with `'llm' => ['chat' => ['assistant' => …]]`.
 */
class Chat extends ChatPageController
{
}
PHP;

        $this->writeFile('src/Controllers/Chat.php', $page);
    }

    private function scaffoldMassMessagesWiring(string $namespace): void
    {
        $this->mkdir('src/Admin/Controllers');

        $controller = <<<PHP
<?php

declare(strict_types=1);

namespace {$namespace}\\Admin\\Controllers;

use Pramnos\\Messaging\\Controllers\\MassMessagesController as FrameworkMassMessagesController;

/**
 * Mass message administration.
 *
 * Delegates to the framework controller. \$requiredUserType is 90 there, because this
 * screen mails every account; lower it here only if this application's hierarchy puts that
 * decision somewhere else.
 */
class MassMessages extends FrameworkMassMessagesController
{
}
PHP;

        $this->writeFile('src/Admin/Controllers/MassMessages.php', $controller);

        /*
         * And the reader, because the sender without it is a dead end.
         *
         * Choosing "internal message" writes one row per recipient into `messages`, the
         * progress screen reports them delivered, and without this controller no recipient can
         * read a word of it. Public rather than in the admin area: it is the account's own
         * inbox.
         */
        $this->mkdir('src/Controllers');

        $inbox = <<<PHP
<?php

declare(strict_types=1);

namespace {$namespace}\\Controllers;

use Pramnos\\Messaging\\Controllers\\MessagesController as FrameworkMessagesController;

/**
 * The account's own messages — `/messages`.
 *
 * Delegates to the framework controller: a list, one message per page, and reading it marks
 * it read. Override an action here to change what a reader sees.
 */
class Messages extends FrameworkMessagesController
{
}
PHP;

        $this->writeFile('src/Controllers/Messages.php', $inbox);
    }
}
