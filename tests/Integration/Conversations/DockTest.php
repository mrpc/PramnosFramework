<?php

declare(strict_types=1);

namespace Pramnos\Tests\Integration\Conversations;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Pramnos\Application\Application;
use Pramnos\Application\Controllers\Conversations as Chat;
use Pramnos\Conversations\Client;
use Pramnos\Conversations\Dock;
use Pramnos\Http\Request;
use Pramnos\Http\Response;

/**
 * The dock's own choices (FW-606): kept on the account, not only in one browser, so they follow a
 * reader to any other computer the same way the account's other settings already do.
 */
#[CoversClass(Dock::class)]
#[CoversClass(Chat::class)]
class DockTest extends TestCase
{
    use ConversationsProbe {
        tearDown as private probeTearDown;
    }

    protected function tearDown(): void
    {
        $_GET = $_POST = [];
        Request::setRawInput(null);
        unset(Application::getInstance()->applicationInfo['features']);
        $this->probeTearDown();
    }

    /**
     * Nothing kept yet reads back as the dock exactly as it starts: showing, opening by itself,
     * for everybody — and a merge only ever changes the keys it names.
     */
    #[DataProvider('databases')]
    public function testUntouchedPrefsAreTheDefaults(string $type, string $host, int $port, string $user): void
    {
        // Arrange
        $this->boot($type, $host, $port, $user);
        $maria = $this->realUser('maria');

        // Act
        $start = Dock::prefs($maria);
        $kept  = Dock::setPrefs($maria, ['off' => true]);
        $again = Dock::prefs($maria);
        $kept2 = Dock::setPrefs($maria, ['vipOnly' => [7, 9]]);

        // Assert
        $this->assertSame(['off' => false, 'autoOpenOff' => false, 'vipOnly' => [], 'snoozeMinutes' => 5, 'closeMarksRead' => true], $start, 'nothing kept yet: the dock as it starts');
        $this->assertSame(['off' => true, 'autoOpenOff' => false, 'vipOnly' => [], 'snoozeMinutes' => 5, 'closeMarksRead' => true], $kept, 'off alone, merged over the defaults');
        $this->assertSame($kept, $again, 'read back exactly as it was set, on the account — not a different in-memory copy');
        $this->assertSame(['off' => true, 'autoOpenOff' => false, 'vipOnly' => [7, 9], 'snoozeMinutes' => 5, 'closeMarksRead' => true], $kept2, 'a later merge keeps what an earlier one set, changing only its own key');
    }

    /**
     * A manual close reads the conversation for real by default (FW-609) — `off` turns that back
     * into FW-608's snooze-only behaviour, independent of `snoozeMinutes` (the two are not
     * mutually exclusive: both can apply to the same close).
     */
    #[DataProvider('databases')]
    public function testCloseMarksReadDefaultsToOnAndCanBeTurnedOff(string $type, string $host, int $port, string $user): void
    {
        // Arrange
        $this->boot($type, $host, $port, $user);
        $maria = $this->realUser('maria');

        // Act
        $start = Dock::prefs($maria);
        $off   = Dock::setPrefs($maria, ['closeMarksRead' => false]);

        // Assert
        $this->assertTrue($start['closeMarksRead'], 'default: a close reads it for real');
        $this->assertFalse($off['closeMarksRead']);
    }

    /**
     * Closing a window by hand holds its own auto-open back for `snoozeMinutes` minutes (FW-608);
     * 0 is kept as given — no holding back at all, same as before this choice existed.
     */
    #[DataProvider('databases')]
    public function testSnoozeMinutesIsKeptLikeTheOtherChoices(string $type, string $host, int $port, string $user): void
    {
        // Arrange
        $this->boot($type, $host, $port, $user);
        $maria = $this->realUser('maria');

        // Act
        $longer = Dock::setPrefs($maria, ['snoozeMinutes' => 30]);
        $never  = Dock::setPrefs($maria, ['snoozeMinutes' => 0]);

        // Assert
        $this->assertSame(30, $longer['snoozeMinutes']);
        $this->assertSame(0, $never['snoozeMinutes'], 'zero is a real choice: never hold the window back');
    }

    /**
     * `Client::props()` carries the account's own dock prefs, so `DockApp.svelte` can start from
     * them instead of (or ahead of) this browser's own copy.
     */
    #[DataProvider('databases')]
    public function testClientPropsCarryTheKeptPrefs(string $type, string $host, int $port, string $user): void
    {
        // Arrange
        $this->boot($type, $host, $port, $user);
        $maria = $this->realUser('maria');
        Dock::setPrefs($maria, ['autoOpenOff' => true]);

        // Act
        $props = Client::props($maria, 'dock');

        // Assert
        $this->assertSame(['off' => false, 'autoOpenOff' => true, 'vipOnly' => [], 'snoozeMinutes' => 5, 'closeMarksRead' => true], $props['dockPrefs']);
    }

    /**
     * `Client::props()` is also asked with a lighter stand-in than a full `User` (the controller
     * tests' own fixture, and anywhere else `$me` is only an id/usertype/active triple) — it must
     * not fatal for lacking `getSetting()`, and reads back the defaults.
     */
    #[DataProvider('databases')]
    public function testClientPropsToleratesAStandInWithNoSettings(string $type, string $host, int $port, string $user): void
    {
        // Arrange
        $this->boot($type, $host, $port, $user);

        // Act
        $props = Client::props($this->user('maria'), 'dock');

        // Assert
        $this->assertSame(['off' => false, 'autoOpenOff' => false, 'vipOnly' => [], 'snoozeMinutes' => 5, 'closeMarksRead' => true], $props['dockPrefs']);
    }

    /**
     * The endpoint itself: read as they are without a patch, merge one in with any of `off`,
     * `autoOpenOff`, `vipOnly[]`, `snoozeMinutes`, `closeMarksRead` — and it is the account's own,
     * kept for the next device too. A negative minutes is clamped to 0, not stored as a
     * meaningless negative.
     */
    #[DataProvider('databases')]
    public function testTheEndpointReadsAndMergesOnTheAccount(string $type, string $host, int $port, string $user): void
    {
        // Arrange
        $this->boot($type, $host, $port, $user);
        Application::getInstance()->applicationInfo['conversations'] = ['usertype' => 30];
        Application::getInstance()->applicationInfo['features']      = ['conversations'];
        $maria = $this->realUser('maria');

        // Act
        $read     = $this->ask($maria, 'dockprefs', []);
        $set      = $this->ask($maria, 'dockprefs', ['off' => true, 'vipOnly' => ['7', '9'], 'snoozeMinutes' => '15', 'closeMarksRead' => false]);
        $again    = $this->ask($maria, 'dockprefs', []);
        $negative = $this->ask($maria, 'dockprefs', ['snoozeMinutes' => -5]);

        // Assert
        $this->assertSame(['prefs' => ['off' => false, 'autoOpenOff' => false, 'vipOnly' => [], 'snoozeMinutes' => 5, 'closeMarksRead' => true]], $read['body'], 'nothing kept: read as the defaults');
        $this->assertSame(['prefs' => ['off' => true, 'autoOpenOff' => false, 'vipOnly' => [7, 9], 'snoozeMinutes' => 15, 'closeMarksRead' => false]], $set['body'], 'vipOnly and snoozeMinutes coerced to ints, closeMarksRead turned off');
        $this->assertSame($set['body'], $again['body'], 'kept on the account, read back without re-sending it');
        $this->assertSame(0, $negative['body']['prefs']['snoozeMinutes'], 'a negative minutes is clamped to 0');
    }

    /** The controller as `$name` asks `dockprefs`, with this body. */
    private function ask(object $asking, string $action, array $body): array
    {
        $_GET  = [];
        $_POST = [];
        Request::setRawInput((string) json_encode($body));
        $chat = new class (Application::getInstance()) extends Chat {
            /** Who asks, set by the test. */
            public ?object $asking = null;

            /** The test's account, not a session. */
            protected function me(): ?object
            {
                return $this->asking;
            }
        };
        $chat->asking = $asking;
        $response = $chat->{$action}();
        $this->assertInstanceOf(Response::class, $response);

        return ['status' => $response->getStatusCode(), 'body' => json_decode((string) $response->getBody(), true)];
    }
}
