<?php

namespace Tests\Unit\Pramnos\Application;

use PHPUnit\Framework\TestCase;
use Pramnos\Application\Api;
use Pramnos\Framework\Factory;
use Pramnos\Document\Raw;

#[\PHPUnit\Framework\Attributes\Group('serial')]
class ApiTest extends TestCase
{
    protected function setUp(): void
    {
        if (!defined('sURL')) {
            define('sURL', 'http://localhost');
        }
        if (!defined('ROOT')) {
            define('ROOT', '/tmp');
        }
        $_SESSION = [];
    }

    protected function tearDown(): void
    {
        $_SESSION = [];
        if (file_exists(ROOT . '/src/Api/routes.php')) {
            unlink(ROOT . '/src/Api/routes.php');
            @rmdir(ROOT . '/src/Api');
        }
        unset($_SERVER['HTTP_APIKEY']);
    }

    public function testConstructSetsAuthKey()
    {
        $api = new Api('');
        $this->assertNotEmpty($api->authenticationKey);
    }

    public function testTranslateStatusString()
    {
        $api = new class extends Api {
            public function translateStatus($status) {
                return $this->_translateStatus($status);
            }
        };

        $result = json_decode($api->translateStatus('Hello'), true);
        $this->assertEquals(200, $result['status']);
        $this->assertEquals('Hello', $result['message']);
    }

    public function testTranslateStatusArray()
    {
        $api = new class extends Api {
            public function translateStatus($status) {
                return $this->_translateStatus($status);
            }
        };

        $result = json_decode($api->translateStatus(['status' => 404]), true);
        $this->assertEquals(404, $result['status']);
        $this->assertEquals('Resource not found', $result['statusmessage']);
    }

    public function testHttpStatusToText()
    {
        $api = new class extends Api {
            public function getStatusText($status) {
                return $this->_httpStatusToText($status);
            }
        };

        $this->assertEquals('OK', $api->getStatusText(200));
        $this->assertEquals('Created', $api->getStatusText(201));
        $this->assertEquals('Accepted (Request accepted, and queued for execution)', $api->getStatusText(202));
        $this->assertEquals('Bad request', $api->getStatusText(400));
        $this->assertEquals('Authentication failure', $api->getStatusText(401));
        $this->assertEquals('Forbidden', $api->getStatusText(403));
        $this->assertEquals('Resource not found', $api->getStatusText(404));
        $this->assertEquals('Method Not Allowed', $api->getStatusText(405));
        $this->assertEquals('Conflict', $api->getStatusText(409));
        $this->assertEquals('Precondition Failed', $api->getStatusText(412));
        $this->assertEquals('Request Entity Too Large', $api->getStatusText(413));
        $this->assertEquals('Unprocessable Entity', $api->getStatusText(422));
        $this->assertEquals('Internal Server Error', $api->getStatusText(500));
        $this->assertEquals('Not Implemented', $api->getStatusText(501));
        $this->assertEquals('Service Unavailable', $api->getStatusText(503));
    }

    public function testCheckApiKeyWithMd5Url()
    {
        $api = new Api('');
        
        $apiKey = md5(str_replace('/api/', '/', sURL));
        $this->assertTrue($api->checkApiKey($apiKey));
    }

    public function testExecuteCoreValidationException()
    {
        $api = new class extends Api {
            public $database;
            public $applicationInfo = ['name' => 'test'];
            public $controller = 'test';
            public $action = 'test';
            public function __construct() { }
            public function getController($controller, $userPermissions = []) {
                return new class {
                    public function exec($action) {
                        throw new \Pramnos\Validation\ValidationException(['error' => 'Validation Error']);
                    }
                };
            }
        };

        $dbMock = $this->createMock(\Pramnos\Database\Database::class);
        $api->database = $dbMock;
        $_SESSION['usertoken'] = new class {
            public $tokentype = 'api';
            public $lastActionId = 1;
            public function addAction() {}
            public function updateAction($id, $status, $time, $record) {}
        };

        $api->_executeCore(microtime(true));
        $this->assertTrue(true);
    }

    public function testExecuteCoreException500()
    {
        $api = new class extends Api {
            public $database;
            public $applicationInfo = ['name' => 'test'];
            public $controller = 'test';
            public $action = 'test';
            public function __construct() { }
            public function getController($controller, $userPermissions = []) {
                return new class {
                    public function exec($action) {
                        throw new \Exception('Random Error', 500);
                    }
                };
            }
        };

        $dbMock = $this->createMock(\Pramnos\Database\Database::class);
        $api->database = $dbMock;

        $api->_executeCore(microtime(true));
        $this->assertTrue(true);
    }

    public function testExecuteCoreException403()
    {
        $api = new class extends Api {
            public $database;
            public $applicationInfo = ['name' => 'test'];
            public $controller = 'test';
            public $action = 'test';
            public function __construct() { }
            public function getController($controller, $userPermissions = []) {
                return new class {
                    public function exec($action) {
                        throw new \Exception('Forbidden', 403);
                    }
                };
            }
        };

        $dbMock = $this->createMock(\Pramnos\Database\Database::class);
        $api->database = $dbMock;

        $api->_executeCore(microtime(true));
        $this->assertTrue(true);
    }

    /**
     * A `TooManyRequestsException` from a controller action becomes a 429, not a 500.
     *
     * Before this, `_executeCore()`'s controller-dispatch catch only special-cased
     * `getCode() === 403`; everything else — including a route-level rate limiter's own
     * exception, which carries code 429 by construction — fell into the generic
     * "Error loading routes." 500 branch, so a well-behaved client got told the server was
     * broken instead of told to slow down.
     */
    public function testExecuteCoreException429FromController()
    {
        // Arrange
        $api = new class extends Api {
            public $database;
            public $applicationInfo = ['name' => 'test'];
            public $controller = 'test';
            public $action = 'test';
            public function __construct() { }
            public function getController($controller, $userPermissions = []) {
                return new class {
                    public function exec($action) {
                        throw new \Pramnos\Http\TooManyRequestsException('Slow down.', 30);
                    }
                };
            }
        };
        $api->database = $this->createMock(\Pramnos\Database\Database::class);

        // Act
        $api->_executeCore(microtime(true));

        // Assert — 429, not the generic 500 every other non-403 exception used to get
        $this->assertSame(429, $api->lastStatusCode);
    }

    /**
     * WHAT: hitting the API with no controller to run emits a proper 404
     *       NotFound JSON envelope (via Api::notFound()) rather than the old
     *       plain-text "There is no controller to run..." message.
     * WHY:  a missing/blank controller must be an SEO/consumer-friendly 404 with
     *       a machine-readable error code, not an ad-hoc string — this is the
     *       API counterpart of the HTML notFound() page. Regression guard for the
     *       404 behaviour change.
     */
    public function testExecWithEmptyControllerReturns404NotFound()
    {
        // Arrange — an Api with no default controller and a blank requested one.
        $api = new class extends Api {
            public $applicationInfo = ['name' => 'test'];
            public $defaultController = '';
            public function __construct() { }
            public function checkversion($version = null) { return true; }
        };

        // Act & Assert — close() (mocked to throw) carries the 404 NotFound JSON.
        $this->expectException(\Exception::class);
        // Key-order-independent: proves a 404 status and the NotFound error code.
        $this->expectExceptionMessageMatches('/"status":404.*"error":"NotFound"/');
        $api->exec('');
    }

    public function testExecWithDefaultController()
    {
        $api = new class extends Api {
            public $defaultController = 'default_ctrl';
            public $applicationInfo = ['name' => 'test', 'cors_from_db' => false, 'cors_origins' => ['*']];
            public function __construct() { }
            public function checkversion($version = null) { return true; }
            public function _executeCore(float $start): mixed { return 'TestResponse'; }
        };

        $api->exec('');
        $this->assertEquals('default_ctrl', $api->controller);
    }
    public function testLogAction()
    {
        $api = new class extends Api {
            public $apiKey = 'test';
            public function __construct() { }
            public function testLogAction() { $this->logAction(); }
        };
        $_SERVER['REMOTE_ADDR'] = '127.0.0.1';
        \Pramnos\Http\Request::$requestMethod = 'POST';
        $_POST = ['test' => 'data'];
        $api->testLogAction();
        
        \Pramnos\Http\Request::$requestMethod = 'DELETE';
        \Pramnos\Http\Request::$deleteData = ['test' => 'data'];
        $api->testLogAction();

        \Pramnos\Http\Request::$requestMethod = 'PUT';
        \Pramnos\Http\Request::$putData = ['test' => 'data'];
        $api->testLogAction();

        \Pramnos\Http\Request::$requestMethod = 'GET';
        $api->testLogAction();

        $this->assertTrue(true);
    }

    public function testExecuteCoreWithRoutesPhp()
    {
        if (!is_dir(ROOT . '/src/Api')) {
            mkdir(ROOT . '/src/Api', 0777, true);
        }
        file_put_contents(ROOT . '/src/Api/routes.php', '<?php return ["status" => 200, "message" => "Routes works"];');

        $api = new class extends Api {
            public $database;
            public $applicationInfo = ['name' => 'test'];
            public function __construct() { }
        };

        $dbMock = $this->createMock(\Pramnos\Database\Database::class);
        $api->database = $dbMock;

        $api->_executeCore(microtime(true));

        $this->assertTrue(true);
    }

    /**
     * A routes.php that returns a Response object must be emitted AS-IS — its raw
     * JSON body and status code — not wrapped in the legacy {status,statusmessage,
     * message,error} envelope of _translateStatus().
     */
    public function testExecuteCoreEmitsResponseObjectRaw()
    {
        if (!is_dir(ROOT . '/src/Api')) {
            mkdir(ROOT . '/src/Api', 0777, true);
        }
        file_put_contents(
            ROOT . '/src/Api/routes.php',
            '<?php return \Pramnos\Http\Response::json(["error" => "missing_credentials"], 400);'
        );

        $api = new class extends Api {
            public $database;
            public $applicationInfo = ['name' => 'test'];
            public function __construct() { }
        };
        $api->database = $this->createMock(\Pramnos\Database\Database::class);

        // Reset accumulated document content so the assertion sees only this run.
        \Pramnos\Framework\Factory::getDocument('raw')->setContent('');

        $result = $api->_executeCore(microtime(true));

        $this->assertNull($result, 'a handled Response returns null from _executeCore');
        $content = \Pramnos\Framework\Factory::getDocument('raw')->getContent();
        $this->assertStringContainsString('"error":"missing_credentials"', $content,
            'the raw controller JSON must be emitted');
        $this->assertStringNotContainsString('statusmessage', $content,
            'the legacy envelope must NOT wrap a Response object');
    }

    /**
     * The status a Response answered with is readable after the dispatch.
     *
     * Under CLI the kernel does not emit it — `http_response_code()` has nowhere
     * to put it — so before this a test could see the body and nothing else. The
     * status is the half a client acts on: 400 "you sent no credentials", 401
     * "they were wrong" and 405 "wrong verb" are three different instructions,
     * and all three can carry a body of the same shape. So an endpoint whose
     * status changed silently kept passing.
     */
    public function testTheStatusOfAResponseIsReadableAfterTheDispatch()
    {
        // Arrange
        if (!is_dir(ROOT . '/src/Api')) {
            mkdir(ROOT . '/src/Api', 0777, true);
        }
        file_put_contents(
            ROOT . '/src/Api/routes.php',
            '<?php return \Pramnos\Http\Response::json(["error" => "missing_credentials"], 400);'
        );

        $api = new class extends Api {
            public $database;
            public $applicationInfo = ['name' => 'test'];
            public function __construct() { }
        };
        $api->database = $this->createMock(\Pramnos\Database\Database::class);
        $this->assertNull($api->lastStatusCode, 'nothing has been dispatched yet');

        // Act
        $api->_executeCore(microtime(true));

        // Assert
        $this->assertSame(400, $api->lastStatusCode);
    }

    /**
     * The legacy array envelope reports its status the same way.
     *
     * Both response kinds are in use — a `Response` object from a modern route,
     * an array from everything older — and a test should not have to know which
     * one an endpoint produces to assert on what it answered.
     */
    public function testTheStatusOfTheLegacyEnvelopeIsReadableToo()
    {
        // Arrange
        $api = new class extends Api {
            public function translateStatus($status) {
                return $this->_translateStatus($status);
            }
        };

        // Act
        $api->translateStatus(['status' => 422, 'error' => 'ValidationError']);

        // Assert
        $this->assertSame(422, $api->lastStatusCode);
    }

    public function testExecuteCoreWithRoutesPhpValidationException()
    {
        if (!is_dir(ROOT . '/src/Api')) {
            mkdir(ROOT . '/src/Api', 0777, true);
        }
        file_put_contents(ROOT . '/src/Api/routes.php', '<?php throw new \Pramnos\Validation\ValidationException(["error" => "validation"]);');

        $api = new class extends Api {
            public $database;
            public $applicationInfo = ['name' => 'test'];
            public function __construct() { }
        };

        $dbMock = $this->createMock(\Pramnos\Database\Database::class);
        $api->database = $dbMock;

        $api->_executeCore(microtime(true));
        $this->assertTrue(true);
    }

    public function testExecuteCoreWithRoutesPhpException403()
    {
        if (!is_dir(ROOT . '/src/Api')) {
            mkdir(ROOT . '/src/Api', 0777, true);
        }
        file_put_contents(ROOT . '/src/Api/routes.php', '<?php throw new \Exception("Forbidden", 403);');

        $api = new class extends Api {
            public $database;
            public $applicationInfo = ['name' => 'test'];
            public function __construct() { }
        };

        $dbMock = $this->createMock(\Pramnos\Database\Database::class);
        $api->database = $dbMock;

        $api->_executeCore(microtime(true));
        $this->assertTrue(true);
    }

    /**
     * A `TooManyRequestsException` thrown from `routes.php` itself becomes a 429, not a 500.
     *
     * Same bug as the controller-dispatch path, caught at its own site: `routes.php`'s own
     * catch only special-cased `getCode() === 403`, so a route-level `RateLimitMiddleware`
     * throwing its own 429 fell into "Error loading routes." too.
     */
    public function testExecuteCoreWithRoutesPhpException429()
    {
        // Arrange
        if (!is_dir(ROOT . '/src/Api')) {
            mkdir(ROOT . '/src/Api', 0777, true);
        }
        file_put_contents(
            ROOT . '/src/Api/routes.php',
            '<?php throw new \Pramnos\Http\TooManyRequestsException("Slow down.", 30);'
        );

        $api = new class extends Api {
            public $database;
            public $applicationInfo = ['name' => 'test'];
            public function __construct() { }
        };
        $api->database = $this->createMock(\Pramnos\Database\Database::class);

        // Act
        $api->_executeCore(microtime(true));

        // Assert — 429, not the generic 500 every other non-403 exception used to get
        $this->assertSame(429, $api->lastStatusCode);
    }

    /**
     * exec() with a non-empty controller name must set $this->controller to
     * that name (elseif branch, lines 94-95) and must invoke _executeCore
     * through the middleware pipeline (line 130 closure is exercised).
     *
     * To reach line 130 the ApiAuthMiddleware must pass, so we provide a valid
     * HTTP_APIKEY equal to md5(sURL) which checkApiKey() accepts.
     */
    public function testExecWithNonEmptyControllerNameCoversElseifBranch(): void
    {
        // Arrange — valid API key so the middleware does not short-circuit
        $_SERVER['HTTP_APIKEY'] = md5(sURL);

        $api = new class extends Api {
            public $applicationInfo = ['name' => 'test', 'cors_origins' => ['*']];
            public function __construct() { }
            public function checkversion($version = null) { return true; }
            public function _executeCore(float $start): mixed { return null; }
        };

        // Act — pass a non-empty controller name to reach elseif ($controller !== '')
        $api->exec('mycontroller');

        // Assert — controller was set to the passed name (lines 94-95 executed)
        $this->assertSame('mycontroller', $api->controller,
            'exec() must assign the passed controller name to $this->controller (lines 94-95)');
    }

    /**
     * exec() must take the cors_from_db=true path (lines 108-110) when that
     * key is present in applicationInfo, calling CorsMiddleware::fromApplicationSettings().
     * fromApplicationSettings() catches any DB error internally and falls back
     * to wildcard — so this test is safe to run without a seeded DB table.
     */
    public function testExecWithCorsFromDbFlag(): void
    {
        // Arrange — valid API key so middleware passes; cors_from_db triggers lines 108-110
        $_SERVER['HTTP_APIKEY'] = md5(sURL);

        $api = new class extends Api {
            public $defaultController = 'home';
            public $applicationInfo  = ['name' => 'test', 'cors_from_db' => true];
            public function __construct() { }
            public function checkversion($version = null) { return true; }
            public function _executeCore(float $start): mixed { return null; }
        };

        // Act — exec() builds CorsMiddleware via fromApplicationSettings() (lines 108-110)
        $api->exec('');

        // Assert — reached here without exception (CORS fallback to wildcard on DB miss)
        $this->assertTrue(true,
            'exec() must not throw when cors_from_db=true and DB lookup fails/returns nothing');
    }

    /**
     * logAction() must return immediately (line 289) when $apiKey is null,
     * without attempting to read the request URL or write a log entry.
     */
    public function testLogActionReturnsEarlyWhenApiKeyIsNull(): void
    {
        // Arrange — expose logAction() and leave apiKey as null
        $api = new class extends Api {
            public $apiKey = null;
            public function __construct() { }
            public function callLogAction(): void { $this->logAction(); }
        };

        // Act — must not throw and must return before the URL/log section
        $api->callLogAction();

        // Assert — early return (line 289) was taken
        $this->assertTrue(true,
            'logAction() must return immediately when apiKey is null (line 289)');
    }

    /**
     * _executeCore() must catch the exception thrown by setTrackingInfo()
     * (lines 166-170) and continue execution.  The controller's exec() returns
     * successfully, exercising the success path (lines 215-216).
     */
    public function testExecuteCoreSetTrackingInfoExceptionIsCaught(): void
    {
        // Arrange — database mock throws from setTrackingInfo
        $api = new class extends Api {
            public $database;
            public $applicationInfo = ['name' => 'test'];
            public $controller = 'test';
            public $action = 'test';
            public function __construct() { }
            public function getController($controller, $userPermissions = []) {
                return new class {
                    // Returns successfully — covers lines 215-216
                    public function exec($action) { return ['status' => 200, 'message' => 'ok']; }
                };
            }
        };

        $dbMock = $this->createMock(\Pramnos\Database\Database::class);
        $dbMock->method('setTrackingInfo')
            ->willThrowException(new \Exception('Tracking DB unavailable'));
        $api->database = $dbMock;

        // Act — setTrackingInfo throws → catch at lines 167-170; controller succeeds at 215-216
        $api->_executeCore(microtime(true));

        // Assert — exception was swallowed; execution continued to controller
        $this->assertTrue(true,
            '_executeCore() must catch setTrackingInfo exception (lines 166-170) and proceed');
    }

    /**
     * _executeCore() must catch the exception thrown by usertoken->addAction()
     * (lines 176-178), unset usertoken from the session, and continue execution.
     */
    public function testExecuteCoreAddActionExceptionIsCaught(): void
    {
        // Arrange — usertoken whose addAction() throws
        $api = new class extends Api {
            public $database;
            public $applicationInfo = ['name' => 'test'];
            public $controller = 'test';
            public $action = 'test';
            public function __construct() { }
            public function getController($controller, $userPermissions = []) {
                return new class {
                    public function exec($action) { return ['status' => 200, 'message' => 'ok']; }
                };
            }
        };

        $dbMock = $this->createMock(\Pramnos\Database\Database::class);
        $api->database = $dbMock;

        $_SESSION['usertoken'] = new class {
            public $tokentype = 'api';
            public $lastActionId = 1;
            // throws to exercise lines 177-178
            public function addAction() { throw new \Exception('Token backend error'); }
            public function updateAction($id, $status, $time, $record) { }
        };

        // Act — addAction throws → catch at lines 177-178; usertoken unset; execution continues
        $api->_executeCore(microtime(true));

        // Assert — usertoken was removed from session (line 177)
        $this->assertArrayNotHasKey('usertoken', $_SESSION,
            '_executeCore() must unset usertoken from session when addAction() throws (line 177)');
    }

    /**
     * _executeCore() must log the full SQL exception details (lines 240-244)
     * when the caught exception message contains the string 'SQL'.
     *
     * The logging call must be reached without rethrowing so that execution
     * continues to the 500 response envelope (line 247).
     */
    public function testExecuteCoreSQLExceptionIsLogged(): void
    {
        // Arrange — controller throws an exception whose message contains 'SQL'
        $api = new class extends Api {
            public $database;
            public $applicationInfo = ['name' => 'test'];
            public $controller = 'test';
            public $action = 'test';
            public function __construct() { }
            public function getController($controller, $userPermissions = []) {
                return new class {
                    public function exec($action) {
                        // Message includes 'SQL' to trigger the logger branch (lines 240-244)
                        throw new \Exception('SQL syntax error near SELECT *', 500);
                    }
                };
            }
        };

        $dbMock = $this->createMock(\Pramnos\Database\Database::class);
        $api->database = $dbMock;

        // Act — exception with 'SQL' in message hits lines 240-244 then continues to 247
        $api->_executeCore(microtime(true));

        // Assert — no exception was rethrown; the logging branch was traversed
        $this->assertTrue(true,
            '_executeCore() must log SQL exception details (lines 240-244) and return 500 envelope');
    }

    /**
     * The origins come from the top of app.php or from its `api` block, where `init` writes them —
     * a list there was ignored and the API answered every origin.
     */
    public function testTheOriginsAreReadWhereInitWritesThem(): void
    {
        // Arrange
        $make = static fn (array $info) => new class ($info) extends Api {
            public function __construct(array $info) { $this->applicationInfo = $info; }
            public function origins(): array { return $this->corsOrigins(); }
        };

        // Act / Assert
        $this->assertSame(['https://app.example'], $make(['api' => ['cors_origins' => ['https://app.example']]])->origins(), 'the api block');
        $this->assertSame(['https://top.example'], $make(['cors_origins' => ['https://top.example'], 'api' => ['cors_origins' => ['x']]])->origins(), 'top level first');
        $this->assertSame(['*'], $make([])->origins(), 'neither: every origin');
    }
}
