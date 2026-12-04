<?php

namespace Pramnos\Application;
/**
 * Restful API Application
 * @copyright   (c) 2005 - 2026 Yannis - Pastis Glaros
 * @author      Yannis - Pastis Glaros <mrpc@pramnoshosting.gr>
 * @license    MIT
 */
class Api extends Application
{
    /*
     * Each App has to have:
     *  - An App ID: (example: Android0001)
     *  - A Display Name: (Example Android Application)
     *  - An App Secret: 8a67fb96c7qwdq221r423c9ce62d79481
     *  - A Namespace: (AndroidApp)
     *  - A Contact Email: mrpc@pramnoshosting.gr
     */

    public $accept = 'json';
    private $_appName = 'edgeapi';
    /**
     * Authentication Key
     * @var string
     */
    public $authenticationKey='';
    /**
     * Current API key
     * @var Api\Apikey
     */
    public $apiKey = null;
    /**
     * Current controller name
     * @var string
     */
    public $controller = '';

    /**
     * The HTTP status the last dispatched request answered with.
     *
     * Under CLI the status is deliberately not emitted — `http_response_code()`
     * has nowhere to put it — so a test had no way to observe it at all, and the
     * status is half of what an API endpoint promises: 400 "you sent no
     * credentials", 401 "they were wrong" and 405 "wrong verb" are three
     * different instructions to a client, and all three can carry a body of the
     * same shape. A test asserting only on the body cannot tell them apart, and
     * an endpoint whose status silently changed would keep passing.
     *
     * Set for every dispatch, whatever the SAPI. Null before the first one.
     *
     * @var int|null
     */
    public ?int $lastStatusCode = null;

    /**
     * Registered as `api`, so building the API beside the site does not replace it.
     */
    protected static function defaultInstanceName(): string
    {
        return 'api';
    }

    /**
     * Application class constructor
     * @param string $appName Application Name used for namespaces
     */
    public function __construct($appName = '')
    {
        parent::__construct($appName);
        if (!defined('APIVERSION')) {
            if (isset($this->applicationInfo['api_version'])) {
                define('APIVERSION', $this->applicationInfo['api_version']);
            } else {
                define('APIVERSION', 'edge');
            }
        }
        $this->authenticationKey = self::deriveAuthenticationKey(APIVERSION);

    }

    /**
     * The JWT signing key for this site's API, derived rather than configured.
     *
     * Extracted from the constructor so that code outside an API request can reach the
     * same value. It has to be the *same* value: a token signed with one key and verified
     * with another fails as an authentication error, arbitrarily far from the mistake.
     *
     * That is not hypothetical. `SessionExchange` — which hands a session-authenticated
     * browser a token for the API — read `$app->authenticationKey` from whatever
     * application was current. In an MVC request that is an `Application`, which has never
     * declared the property, so the exchange silently issued nothing in precisely the
     * setup it exists for: a session-authenticated site with a token-authenticated panel.
     * Its own docblock said "no signing key is configured", which read as a deployment
     * problem rather than as a lookup that could not succeed.
     *
     * **The lookup was fixed; the input was not.** `sURL` is not one string: it is
     * `dirname(SCRIPT_NAME)`, so the API front controller (`www/api/index.php`) sees
     * `https://host/api/` and every other request sees `https://host/`. One derivation,
     * two inputs, two keys — and every token minted outside an API request was refused
     * with `403 InvalidAccessToken`, which names neither the key nor the mistake. Worse
     * than the refusal is how it presents: a SPA asks the exchange for a token, is
     * refused, concludes the token is dead and asks for another — a redirect loop at
     * browser speed, on the page somebody opens when something is already wrong.
     *
     * So the input is {@see baseUrl()}, which is the API's own base in **every** context.
     * Inside an API request that is `sURL` and the key is byte-for-byte what it has always
     * been — existing tokens keep verifying. Outside one it is the URL the API *would*
     * see, which is what the two callers here (`SessionExchange`, `mcp:token`) needed and
     * never had.
     *
     * @param  string|null $version The API version; defaults to `APIVERSION` when defined,
     *                              then to the application's `api_version`, then `edge` —
     *                              the same order the constructor establishes it in.
     * @return string
     */
    public static function deriveAuthenticationKey(?string $version = null): string
    {
        $version ??= static::version();
        $baseUrl = static::baseUrl();

        return $baseUrl === '' ? md5($version) : md5($baseUrl . $version);
    }

    /**
     * Addresses that need no API key, as glob patterns.
     *
     * An endpoint whose whole job is to be reached by a caller that **has no credential
     * yet** — a pairing handshake, an inbound webhook from a third party, a device-code
     * poll — could not exist: every route needed an `apiKey` before routing happened, and
     * the only exempt caller was the application's own signed-in page.
     *
     * Declared rather than detected, in `app/config/app.php`:
     *
     * ```php
     * 'public_api_paths' => ['/1.0/wordpress/pair', '/1.0/hooks/*'],
     * ```
     *
     * …or by overriding this method when the list is computed rather than written.
     *
     * **These addresses are open to the internet.** The framework stops asking for a key
     * and asks nothing else, so whatever the endpoint needs — a signature, a one-time
     * code, a rate limit — is the endpoint's own job. List the exact routes, not a prefix
     * that will grow.
     *
     * @return list<string>
     */
    protected function publicApiPaths(): array
    {
        $configured = $this->applicationInfo['public_api_paths'] ?? [];

        return array_values(array_map('strval', (array) $configured));
    }

    /**
     * Add the application's own middleware to the API pipeline.
     *
     * Called after CORS and the JSON content type and **before authentication**, which is
     * the position that matters: middleware added here runs first, so it can answer a
     * request itself, or take a header before the framework's middleware reads it.
     *
     * That second one is the reason this exists as well as {@see publicApiPaths()}.
     * `ApiAuthMiddleware` reads `Authorization: Bearer` as an access-token JWT and answers
     * `InvalidAccessToken` before the endpoint runs — so an application could not define
     * an authentication scheme of its own on the header every HTTP client already knows
     * how to send. Piping your own middleware here is how that header becomes yours.
     *
     * ```php
     * protected function configureApiPipeline(\Pramnos\Http\MiddlewarePipeline $pipeline): void
     * {
     *     $pipeline->pipe(new \App\Http\PluginTokenMiddleware());
     * }
     * ```
     *
     * Does nothing by default. To run *after* authentication, do the work in the
     * controller — the pipeline's remaining position is the dispatch itself.
     */
    protected function configureApiPipeline(\Pramnos\Http\MiddlewarePipeline $pipeline): void
    {
    }

    /**
     * This API's version, resolved the way the constructor establishes it.
     *
     * `APIVERSION` when the API is running, then the application's `api_version`, then
     * `edge`. Extracted because more than the key derivation needs it — a URL inside the
     * version prefix is the other one — and two resolutions that drift are two answers to
     * "which API is this".
     */
    public static function version(): string
    {
        if (defined('APIVERSION')) {
            return (string) APIVERSION;
        }

        $app = Application::currentInstance();

        return (string) (
            (is_object($app) ? ($app->applicationInfo['api_version'] ?? null) : null) ?? 'edge'
        );
    }

    /**
     * Where this site's API answers, as the API itself computes it.
     *
     * The API's `sURL` is `dirname(SCRIPT_NAME)` of its own front controller, so it
     * carries the directory that front controller sits in — `www/api/index.php`, which
     * `init` has always written and which {@see directory()} can be told about when a
     * project moved it. Everything else in the site sees `sURL` without that segment.
     *
     * Two contexts, one answer:
     *
     *   - **Inside an API request** `sURL` is already the API's base. Returned unchanged,
     *     which is why this cannot alter a key any existing token was signed with.
     *   - **Anywhere else** — an MVC route, the console — the directory is appended, so
     *     the caller derives what the API will verify with rather than what its own front
     *     controller happens to be called.
     *
     * The test is `instanceof static`, not a guess at the URL: the API registers itself as
     * the current application in `Application::__construct()`, before this is first
     * reached, and nothing else in the framework constructs one.
     *
     * @return string Absolute; empty when there is no `sURL` to build on (CLI without a
     *                configured site URL).
     */
    public static function baseUrl(): string
    {
        if (!defined('sURL')) {
            return '';
        }

        $site = (string) sURL;
        if ($site === '') {
            return '';
        }

        // Returned untouched, not normalised. `getUrl()` always ends `sURL` with a slash,
        // but an installation that defines its own without one would have every existing
        // token invalidated by a tidy-up here — the key is `md5()` of this string, so one
        // character is a different key and a fleet of clients signed out at once.
        if (Application::currentInstance() instanceof static) {
            return $site;
        }

        // Idempotent, so an installation whose `sURL` is configured *as* the API's base —
        // a console that sets it explicitly, rather than letting `getUrl()` derive it —
        // does not get the directory twice. Appending blindly would take the one case
        // where the old derivation happened to be right and break it.
        $directory = static::directory();
        $site      = rtrim($site, '/');
        if ($directory === '' || str_ends_with($site, '/' . $directory)) {
            return $site . '/';
        }

        return $site . '/' . $directory . '/';
    }

    /**
     * The directory the API front controller is served from, relative to the site root.
     *
     * `api`, which is where `init` writes `www/api/index.php` and has since the scaffolder
     * existed. A project that mounted it elsewhere says so in `app.php`:
     *
     * ```php
     * 'api' => [
     *     'prefix'    => '/api/1.0',
     *     'directory' => 'api',   // where www/<directory>/index.php lives
     * ],
     * ```
     *
     * Deliberately **not** derived from `prefix`: the prefix is the route namespace and
     * the directory is a place on disk, and a project is free to make them differ. Guessing
     * one from the other would replace a visible failure with a silent one.
     *
     * @return string With no surrounding slashes.
     */
    protected static function directory(): string
    {
        $app = Application::currentInstance();
        $configured = is_object($app)
            ? (string) ($app->applicationInfo['api']['directory'] ?? '')
            : '';

        return $configured !== '' ? trim($configured, '/') : 'api';
    }

    /**
     * The origins a browser may call this API from: `cors_origins` at the top of `app.php`, or
     * in its `api` block — where `init` writes it; a list there was ignored, and the API answered
     * every origin. `['*']` when neither says.
     *
     * @return list<string>
     */
    protected function corsOrigins(): array
    {
        return array_values((array) ($this->applicationInfo['cors_origins']
            ?? $this->applicationInfo['api']['cors_origins']
            ?? ['*']));
    }

    /**
     * Execute the API application for an HTTP request.
     *
     * The method runs a three-layer middleware pipeline before dispatching to
     * controllers:
     *   1. CorsMiddleware   — CORS headers + OPTIONS preflight (short-circuits)
     *   2. JsonResponseMiddleware — sets application/json Content-Type
     *   3. ApiAuthMiddleware — API key + Bearer token validation, session setup
     *
     * On authentication failure the pipeline short-circuits and returns a JSON
     * error envelope without reaching the controller.  All existing behaviour
     * (routes.php, controller dispatch, validation/exception handling, token
     * action tracking) is preserved — only the auth/CORS preamble is delegated
     * to middleware.
     *
     * BC note: existing code that calls `new Api(...)` and `->exec()` continues
     * to work without modification.
     *
     * @param string $coontrollerName Controller name (kept misspelled for BC).
     */
    public function exec($coontrollerName = '')
    {
        // Gated at the call site, not inside upgrade(): that method is also the
        // explicit path, and a gate inside it turns "do not run by yourself" into
        // "do not run at all". See Application::autoMigrationsEnabled().
        if ($this->autoMigrationsEnabled() && $this->checkversion() !== true) {
            $this->upgrade();
        }

        $controller = strtolower($coontrollerName);
        if ($controller === '' && $this->controller === '') {
            if ($this->defaultController !== '') {
                $this->controller = $this->defaultController;
            } else {
                $this->notFound();
            }
        } elseif ($controller !== '') {
            $this->controller = $controller;
        }

        $doc = &\Pramnos\Framework\Factory::getDocument('raw');

        // Build the middleware pipeline: CORS → JSON content-type → API auth
        //
        // CORS resolution priority:
        //  1. cors_from_db: true in applicationInfo → read from application_settings table (PF-43)
        //  2. cors_origins array in applicationInfo → use as-is
        //  3. Default: wildcard ['*']
        // The API path had no timers at all, which is why a SPA's Time tab showed
        // a single segment: everything it does happens here, and none of it was
        // measured. The MVC path has had `routing` and `controller` for a while.
        \Pramnos\Debug\DebugBar::startTimer('middleware');

        $pipeline = new \Pramnos\Http\MiddlewarePipeline();
        if (!empty($this->applicationInfo['cors_from_db'] ?? $this->applicationInfo['api']['cors_from_db'] ?? false)) {
            $cors = \Pramnos\Http\Middleware\CorsMiddleware::fromApplicationSettings(
                $this->applicationInfo['name'] ?? ''
            );
        } else {
            $cors = new \Pramnos\Http\Middleware\CorsMiddleware($this->corsOrigins());
        }
        $pipeline->pipe($cors);
        $pipeline->pipe(new \Pramnos\Http\Middleware\JsonResponseMiddleware());

        // The application's own middleware, before authentication — which is the
        // position that lets it claim a header or answer a route itself.
        $this->configureApiPipeline($pipeline);

        $pipeline->pipe(new \Pramnos\Http\Middleware\ApiAuthMiddleware(
            apiKeyChecker: [$this, 'checkApiKey'],
            authKey:       $this->authenticationKey,
            appNamespace:  $this->applicationInfo['namespace'] ?? null,
            // The MCP endpoint is always open to a caller without a key: a remote connector
            // has none to send, and the controller refuses an unauthenticated call itself,
            // with the 401 that tells the client where to get a token.
            publicPaths:   [...$this->publicApiPaths(), '/' . static::version() . '/mcp'],
        ));
        // The calling application's limits, now that its key has named it.
        $pipeline->pipe(new \Pramnos\Http\Middleware\ApplicationPolicyMiddleware(fn () => $this->apiKey));

        $request   = \Pramnos\Framework\Factory::getRequest();
        $startTime = microtime(true);
        $self      = $this;

        $response = $pipeline->run(
            $request,
            function (\Pramnos\Http\Request $req) use ($self, $doc, $startTime): mixed {
                // The middleware stack is everything before this point — CORS,
                // content type, authentication — and everything after it on the
                // way out. Stopping here attributes the work in the middle to
                // the action rather than to the pipeline.
                \Pramnos\Debug\DebugBar::stopTimer('middleware');
                \Pramnos\Debug\DebugBar::startTimer('action');

                try {
                    return $self->_executeCore($startTime);
                } finally {
                    \Pramnos\Debug\DebugBar::stopTimer('action');
                }
            }
        );

        // A pipeline that short-circuited — an OPTIONS preflight, or auth that
        // refused — never reached the callback, so the timer it would have
        // stopped is still running. Left open it would read as an action that
        // took the whole request.
        \Pramnos\Debug\DebugBar::stopTimer('middleware');

        // Pipeline short-circuited (CORS OPTIONS or auth failure) — write & return.
        if ($response !== null && $response !== '') {
            // OPTIONS preflight returns '' — nothing to write
            if ($response !== '') {
                $doc->addContent($response);
            }
        }
    }

    /**
     * Core request dispatch: routes.php + controller execution + token tracking.
     *
     * Called by exec() after the auth middleware has already validated the
     * request.  Separated so that it can be tested independently of the
     * middleware pipeline.
     *
     * @param float $startTime microtime(true) captured at exec() entry
     */
    public function _executeCore(float $startTime): mixed
    {
        $doc = &\Pramnos\Framework\Factory::getDocument('raw');

        // Who this request is, from whatever authenticated it — a token for an
        // API call, a cookie for a page. Reading $_SESSION here would let a
        // browser's website login answer for an API call that presented no
        // credential of its own, in any application serving both from one
        // origin.
        $currentUser = \Pramnos\User\User::getCurrentUser();
        $currentUser = is_object($currentUser) ? $currentUser : null;

        $userdata = [];
        $userdata['username'] = $currentUser?->username ?? 'guest';
        $userdata['userid']   = $currentUser?->userid ?? null;

        try {
            $this->database->setTrackingInfo(
                $userdata['userid'],
                $this->applicationInfo['name'],
                $userdata
            );
        } catch (\Exception $ex) {
            \Pramnos\Logs\Logger::logError(
                'Error setting tracking info: ' . $ex->getMessage(),
                $ex
            );
        }

        if (isset($_SESSION['usertoken']) && is_object($_SESSION['usertoken'])
            && \Pramnos\Application\VisitLogPolicy::shouldLog(
                \Pramnos\Application\VisitLogPolicy::CONTEXT_API
            )) {
            try {
                $_SESSION['usertoken']->addAction();
            } catch (\Exception $ex) {
                unset($_SESSION['usertoken']);
                \Pramnos\Logs\Logger::log($ex->getMessage());
            }
        }

        // Routes.php dispatch path
        if (file_exists(ROOT . '/src/Api/routes.php')) {
            try {
                $response = include(ROOT . '/src/Api/routes.php');
            } catch (\Pramnos\Validation\ValidationException $ex) {
                return $this->_translateStatus([
                    'status'  => 422,
                    'message' => $ex->getMessage(),
                    'error'   => 'ValidationError',
                    'errors'  => $ex->errors(),
                ]);
            } catch (\Pramnos\Http\TooManyRequestsException $ex) {
                $this->_sendRetryAfter($ex);
                return $this->_translateStatus([
                    'status'  => 429,
                    'message' => $ex->getMessage(),
                    'error'   => 'TooManyRequests',
                ]);
            } catch (\Exception $ex) {
                return $this->_translateStatus(
                    $ex->getCode() === 403
                        ? ['status' => 403, 'message' => $ex->getMessage(), 'error' => 'InvalidPermissions']
                        : ['status' => 500, 'message' => 'Error loading routes.', 'error' => 'RoutesLoadError', 'details' => $ex->getMessage()]
                );
            }

            // Modern controllers/routes return a Response object — emit it as-is
            // (its own status code, headers and JSON body), bypassing the legacy
            // array/string envelope of _translateStatus(). Array/string returns
            // keep the classic envelope for backward compatibility.
            if ($response instanceof \Pramnos\Http\Response) {
                $this->lastStatusCode = $response->getStatusCode();
                // Skip real header emission under CLI (PHPUnit) — matches the
                // guard used by _translateStatus() and avoids the harmless
                // "http_response_code() has no effect" warning during tests.
                if (PHP_SAPI !== 'cli' && !headers_sent()) {
                    http_response_code($response->getStatusCode());
                    foreach ($response->getHeaders() as $name => $values) {
                        foreach ((array) $values as $value) {
                            header($name . ': ' . $value, false);
                        }
                    }
                    $this->_sendServerTiming();
                }
                $this->_recordTokenAction($startTime, ['status' => $response->getStatusCode()]);
                $doc->addContent($this->_attachDebugPayload($response->getBody()));
                return null;
            }

            if ($response) {
                $content = $this->_translateStatus($response);
                $this->_recordTokenAction($startTime, $response);
                $doc->addContent($content);
                return null;
            }
        }

        // Controller dispatch path
        try {
            $moduleObject = $this->getController($this->controller);
        } catch (\Pramnos\Application\ControllerNotFoundException $exception) {
            /**
             * No route matched, and there is no controller of that name either.
             *
             * This call sat outside the try below — which catches everything the
             * *action* raises — so a request to a path nothing declares escaped as
             * an uncaught PHP exception. An API client got a stack trace where it
             * expected JSON, which is the one response shape it cannot handle: not
             * a 404 it can act on, not an error object it can read, just a parse
             * failure attributed to whatever it was doing.
             *
             * A missing endpoint is a 404, said in the same shape as every other
             * answer this application gives.
             *
             * **Typed, and it was `\Exception`.** `getController()` does more than look
             * up a class name — it instantiates one — so the broad catch also covered a
             * constructor that throws: a missing dependency, a failed database
             * connection, a bad configuration read at construction time. All of those
             * became `{"status":404,"error":"EndpointNotFound"}`.
             *
             * That is worse than the fatal it replaced, and worse in the way that
             * matters: a 500 gets looked at, and a 404 on a path the client mistyped
             * gets ignored. An endpoint that had broken *itself* reported as an endpoint
             * that does not exist, indefinitely, and this path did not log.
             *
             * Anything else now propagates to the handler below, which already
             * distinguishes a `ValidationException`, a 403 by code and a SQL error, and
             * logs the last one.
             */
            \Pramnos\Logs\Logger::log(
                'API 404: no endpoint named ' . $exception->getController(),
                'apinotfound'
            );

            $this->_recordTokenAction($startTime, ['status' => 404]);
            $doc->addContent($this->_translateStatus([
                'status'  => 404,
                'message' => 'No such endpoint.',
                'error'   => 'EndpointNotFound',
            ]));

            return null;
        }
        $this->activeController = $moduleObject;

        try {
            $response = $moduleObject->exec($this->action);
            $this->_recordTokenAction($startTime, $response);
            $doc->addContent($this->_translateStatus($response));
        } catch (\Pramnos\Validation\ValidationException $exception) {
            $errorResponse = [
                'status'  => 422,
                'message' => $exception->getMessage(),
                'error'   => 'ValidationError',
                'errors'  => $exception->errors(),
            ];
            $this->_recordTokenAction($startTime, $errorResponse);
            $doc->addContent($this->_translateStatus($errorResponse));
        } catch (\Pramnos\Http\TooManyRequestsException $exception) {
            $this->_sendRetryAfter($exception);
            $errorResponse = [
                'status'  => 429,
                'message' => $exception->getMessage(),
                'error'   => 'TooManyRequests',
            ];
            $this->_recordTokenAction($startTime, $errorResponse);
            $doc->addContent($this->_translateStatus($errorResponse));
        } catch (\Exception $exception) {
            if ($exception->getCode() === 403) {
                $lang          = \Pramnos\Framework\Factory::getLanguage();
                $errorResponse = [
                    'status'  => 403,
                    'message' => $lang->_('You are not logged in or your session has expired.'),
                    'error'   => 'PermissionDenied',
                    'details' => $exception->getMessage(),
                ];
                $this->_recordTokenAction($startTime, $errorResponse);
                $doc->addContent($this->_translateStatus($errorResponse));
            } else {
                $message = $exception->getMessage();
                if (str_contains($message, 'SQL')) {
                    \Pramnos\Logs\Logger::log(
                        $message . "\nLine:\n" . $exception->getFile()
                        . ' -> ' . $exception->getLine()
                        . "\nTrace:\n" . \Pramnos\Logs\Trace::of($exception)
                    );
                }
                $this->_recordTokenAction($startTime, null);
                $doc->addContent($this->_translateStatus(['status' => 500]));
            }
        }

        return null;
    }

    /**
     * `Retry-After`, when a rate limiter said how long: the one piece of information a
     * well-behaved client needs to back off correctly, and the one most likely to go missing
     * when a bare `header()` call is left to the caller instead (see
     * {@see \Pramnos\Http\ExceptionHandler::render()}, which carries it the same way for the
     * exception-handler pipeline — this is the routes.php/controller dispatch path's own
     * equivalent, both reached here so neither has to remember it separately).
     */
    private function _sendRetryAfter(\Pramnos\Http\TooManyRequestsException $ex): void
    {
        if ($ex->getRetryAfter() > 0 && PHP_SAPI !== 'cli' && !headers_sent()) {
            header('Retry-After: ' . $ex->getRetryAfter());
        }
    }

    /**
     * Record token action execution time and status code.
     *
     * @param float      $startTime microtime(true) at request start
     * @param mixed      $response  Controller/routes response (used to extract status code)
     */
    private function _recordTokenAction(float $startTime, mixed $response): void
    {
        if (!isset($_SESSION['usertoken']) || !is_object($_SESSION['usertoken'])) {
            return;
        }

        $status = 200;
        $record = [];
        if (is_array($response) && isset($response['status'])) {
            $status = (int) $response['status'];
            if ($status >= 300) {
                $record = $response;
            }
        }

        $_SESSION['usertoken']->updateAction(
            $_SESSION['usertoken']->lastActionId,
            $status,
            microtime(true) - $startTime,
            $record
        );
    }

    /**
     * Log not authenticated actions
     */
    protected function logAction()
    {
        if ($this->apiKey === null) {
            return;
        }

        $request = \Pramnos\Framework\Factory::getRequest();
        $url = $request->getURL(false);
        \Pramnos\Framework\Factory::getRequest();
        switch (\Pramnos\Http\Request::$requestMethod) {
            case "POST":
                $inputData = json_encode($_POST);
                break;
            case "DELETE":
                $inputData = json_encode(\Pramnos\Http\Request::$deleteData);
                break;
            case "PUT":
                $inputData = json_encode(\Pramnos\Http\Request::$putData);
                break;
            default:
                $inputData = \Pramnos\Http\Request::rawBody();
                break;
        }
        $log = "URL: " . $url . "\nInput Data: "
            . $inputData . "\nIP: "
            . \Pramnos\Http\Request::clientIp('unknown') . "\n\n";
        \Pramnos\Logs\Logger::log($log, 'notAuthenticatedActions');
    }

    /**
     * Ελέγχει αν ένα API Key είναι έγκυρο
     * Trick: Θεωρούμε έγκυρο το md5 του url, ως κλειδί για το web
     * @param string $apiKey
     * @return boolean
     */
    public function checkApiKey($apiKey)
    {
        //localhost: 2814a61c720077ae1c0410c97d87bc06
        if ($apiKey == md5(str_replace('/api/', '/', sURL))) {
            return true;
        }
        $applicationObject = new \Pramnos\Application\Api\Apikey($apiKey);
        if ($applicationObject->appid != 0) {
            $this->apiKey = $applicationObject;
            if ($applicationObject->status == 1) {
                return true;
            }
        }
        return false;
    }

    /**
     * Emit a JSON HTTP 404 response and terminate.
     *
     * API override of {@see Application::notFound()}: instead of an HTML page it
     * returns the standard JSON error envelope with a 404 status, so API
     * consumers receive a machine-readable "not found" rather than the old
     * "There is no controller to run..." plain-text string. _translateStatus()
     * sets the 404 HTTP status code itself.
     *
     * @param string $message Optional error message; defaults to "Resource not found".
     */
    public function notFound($message = '')
    {
        if (!headers_sent() && PHP_SAPI !== 'cli') {
            header('Content-Type: application/json; charset=utf-8');
        }
        $this->close(
            $this->_translateStatus([
                'status'  => 404,
                'message' => $message !== '' ? $message : 'Resource not found',
                'error'   => 'NotFound',
            ])
        );
    }

    /**
     * Translates return of a controller and adds all the required information
     * @param array $status
     */
    protected function _translateStatus($status)
    {
        $defaultArray = array(
            'status' => 200,
            'statusmessage' => 'OK',
            'message' => '',
            'error' => false
        );
        if (is_string($status)) {
            $return = $defaultArray;
            $return['message'] = $status;
        } elseif (is_array($status)) {
            $return = array_merge($defaultArray, $status);
        } else {
            $return = $defaultArray;
        }
        $this->lastStatusCode = (int) $return['status'];
        if ($return['status'] != 200) {
            if ($return['statusmessage'] == 'OK') {
                $return['statusmessage'] = $this->_httpStatusToText(
                    $return['status']
                );
            }
            if (function_exists('http_response_code') && PHP_SAPI !== 'cli' && !headers_sent()) {
                http_response_code((int)$return['status']);
            }
        }

        // In development the toolbar's data rides along with the response it
        // describes: a JSON body has no </body> for the HTML toolbar to be
        // injected into, and a SPA's page never goes through that pipeline at
        // all. Never attached in production — see ApiDebugPayload::isEnabled().
        if (\Pramnos\Debug\ApiDebugPayload::isEnabled()) {
            $return['_debug'] = \Pramnos\Debug\ApiDebugPayload::build();
            $this->_sendServerTiming();
        }

        return json_encode($return);
    }

    /**
     * Merge the debug payload into an already-encoded JSON body.
     *
     * Anything that is not a JSON object is returned untouched: a plain string
     * response, an array at the top level, or a body that failed to decode has
     * nowhere to put a `_debug` key, and mangling it would be worse than having
     * no debug data.
     *
     * @param  string $body The response body as the controller produced it
     * @return string
     */
    protected function _attachDebugPayload($body)
    {
        // Reading this method is how an application concludes it cannot feed the toolbar
        // without reimplementing it — a consumer did, twice. It cannot use *this*, because it
        // is protected and their controllers never reach this class. It does not need to:
        // ApiDebugPayload::attachTo() is public, and \Pramnos\Debug\ApiDebugMiddleware puts
        // it in the pipeline in one line, for any routing style. See the Application Styles
        // guide, "Feeding the debug toolbar from a non-Api application".
        // Delegated rather than reimplemented. The rule about which bodies can
        // carry the key — not a top-level array, not a non-object, not one that
        // already has a `_debug` — belongs in one place, because an application
        // routing with #[Route] attributes reaches it through
        // {@see \Pramnos\Debug\ApiDebugMiddleware} instead of through this class,
        // and two copies of that rule would eventually disagree.
        return \Pramnos\Debug\ApiDebugPayload::attachTo((string) $body);
    }

    /**
     * Emit the Server-Timing header for this request.
     *
     * Browsers show it in the network panel with no front-end code at all, and
     * it is the only channel that also works for responses with no body.
     */
    protected function _sendServerTiming()
    {
        // Public equivalent: ApiDebugPayload::sendHeaders(), which this calls. See
        // _attachDebugPayload() above for why that note is here rather than only in a guide.
        // Both headers, once per response — the output-buffer callback offers
        // again for every response, and ApiDebugPayload keeps them from being
        // sent twice.
        \Pramnos\Debug\ApiDebugPayload::sendHeaders();
    }

    /**
     * Translates a http status code to the usual message
     * @param   int $status
     * @return  string
     */
    protected function _httpStatusToText($status)
    {
        switch ($status) {
            default:
                return 'OK';
            case "201":
                return 'Created';
            case "202":
                return 'Accepted (Request accepted, and queued for execution)';
            case "400":
                return 'Bad request';
            case "401":
                return 'Authentication failure';
            case "403":
                return 'Forbidden';
            case "404":
                return 'Resource not found';
            case "405":
                return 'Method Not Allowed';
            case "409":
                return 'Conflict';
            case "412":
                return 'Precondition Failed';
            case "413":
                return 'Request Entity Too Large';
            case "422":
                return 'Unprocessable Entity';
            case "500":
                return 'Internal Server Error';
            case "501":
                return 'Not Implemented';
            case "503":
                return 'Service Unavailable';
        }
    }

}
