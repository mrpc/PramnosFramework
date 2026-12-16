<?php

declare(strict_types=1);

namespace Pramnos\Llm\Chat;

use Pramnos\Notification\NotificationInterface;

/**
 * A scheduled question was answered — or could not be.
 *
 * In the person's notifications, as a push where they have a browser subscribed, and — the report
 * itself — by email to a reader whose subscription asks for it
 * ({@see channels()}, `'llm' => ['chat' => ['notify_via' => …]]`). An application replaces it with `'llm' => ['chat' => ['routine_notification' => …]]`, a class
 * constructed the same way: title, whether it worked, why not — or, for one that worked, the
 * numbers left out of it as its tools did not bear them out (FW-631, FW-632), empty otherwise —
 * and the link to the answer.
 */
class RoutineReady implements NotificationInterface
{
    use TellsItsApp;

    public function __construct(
        private readonly string $title,
        private readonly bool $ok,
        private readonly string $why,
        private readonly string $link,
        private readonly string $content = '',
        private readonly bool $email = false,
        private readonly string $day = '',
        private readonly int $routineId = 0
    ) {
    }

    /**
     * The report's own unsubscribe list, `askreport-{id}`: the email's unsubscribe link stops this
     * report's email and nothing else — the same switch as "Stop the email" on the Scheduled page
     * ({@see \Pramnos\Email\Unsubscribe}). None for a notification that is not a report's.
     */
    public function unsubscribeList(): string
    {
        return $this->routineId > 0 ? \Pramnos\Email\Unsubscribe::REPORT_PREFIX . $this->routineId : '';
    }

    /** @return list<string> */
    public function via(mixed $notifiable): array
    {
        // By email too when the reader's subscription asks for it and there is a report to send.
        return [...self::channels($notifiable, $this->pushApp($notifiable), $this->space, $this->tellsKind), ...($this->email && $this->ok && $this->content !== '' ? ['mail'] : [])];
    }

    /**
     * The report itself, by email: its title as the subject, its words drawn from Markdown —
     * escaped first — and the link to ask about it.
     *
     * @return array{subject: string, body: string}
     */
    public function toMail(mixed $notifiable): array
    {
        $link = htmlspecialchars($this->link, ENT_QUOTES, 'UTF-8');

        return [
            // The day it ran, so a mailbox of daily reports with one title tells them apart.
            'subject' => $this->title . ($this->day !== '' ? ' — ' . $this->day : ''),
            // A mail client draws no chart: each becomes a table of its numbers.
            'body'    => Markdown::forEmail($this->content)
                . ($this->link !== '' ? '<p><a href="' . $link . '">' . htmlspecialchars(self::t('Open it, and ask about it'), ENT_QUOTES, 'UTF-8') . '</a></p>' : ''),
        ];
    }

    /**
     * The bell, and a push where the person has a browser subscribed and push is switched on
     * (`PushChannel::sends()`) — of those, the ones
     * `'llm' => ['chat' => ['notify_via' => ['database']]]` names: that one is the bell only.
     * With `$app`, the subscribed devices are that app's ({@see TellsItsApp}).
     *
     * @return list<string>
     */
    public static function channels(mixed $notifiable, string $app = '', string $space = '', string $kind = ''): array
    {
        return self::heard(self::reach($notifiable, $app, $space), $notifiable, $space, $kind);
    }

    /**
     * A push the application's assistant holds back: where it has `notifies(Scope $scope, string
     * $kind, int $at): bool` and answers false for this kind now — "no push for the youngest", say —
     * the push is not sent and what it was about waits in the app. Without a kind, as it was.
     *
     * @param list<string> $channels
     * @return list<string>
     */
    private static function heard(array $channels, mixed $notifiable, string $space, string $kind): array
    {
        $userId = (int) ($notifiable->userid ?? 0);
        if ($kind === '' || $userId < 1 || !in_array('push', $channels, true)) {
            return $channels;
        }
        $scope     = new Scope($userId, null, $space !== '' ? $space : Scope::CHAT);
        $assistant = Chat::assistant($scope->stored());
        try {
            $heard = !method_exists($assistant, 'notifies') || (bool) $assistant->notifies($scope, $kind, time());
        } catch (\Throwable $why) {
            \Pramnos\Logs\Logger::log('llm notifies: ' . $why->getMessage(), 'llm');
            $heard = true;
        }

        return $heard ? $channels : array_values(array_diff($channels, ['push']));
    }

    /** @return list<string> Whom a notification of a space reaches, before the application's word. */
    private static function reach(mixed $notifiable, string $app, string $space): array
    {
        $chat = \Pramnos\Llm\Llm::config('chat', []);
        // Where the application says the companion tells through its own app alone
        // (`'chat' => ['notify' => ['channel' => 'app']]`): its (`chat`, `chat:<persona>`) never
        // reach the site's bell or devices — but for what `companion_notify_via` lets — and with no
        // app, nothing goes. Otherwise, the site's ordinary notification, as for any other.
        if ((People::companion($space) || ($app !== '' && (new Scope(0, null, $app))->space === Scope::CHAT)) && (((array) ($chat['notify'] ?? []))['channel'] ?? null) === 'app') {
            $allowed = is_array($chat['companion_notify_via'] ?? null) ? $chat['companion_notify_via'] : ['push'];
            $push    = $app !== '' && in_array('push', $allowed, true) && \Pramnos\Notification\Channels\PushChannel::sends()
                && \Pramnos\Push\Subscriptions::exist((int) ($notifiable->userid ?? 0), $app);

            return array_values(array_filter([in_array('database', $allowed, true) ? 'database' : '', $push ? 'push' : '']));
        }
        $allowed = is_array($chat['notify_via'] ?? null) ? $chat['notify_via'] : ['database', 'push'];
        $push    = in_array('push', $allowed, true) && \Pramnos\Notification\Channels\PushChannel::sends()
            && \Pramnos\Push\Subscriptions::exist((int) ($notifiable->userid ?? 0), $app === '' ? null : $app);

        return array_values(array_filter(['database', $push ? 'push' : ''], static fn (string $via): bool => $via !== '' && in_array($via, $allowed, true)));
    }

    /** @return array{message: string, url: string} */
    public function toDatabase(mixed $notifiable): array
    {
        return [
            'message' => match (true) {
                !$this->ok          => self::t('%s could not be made: %s', $this->title, $this->why),
                // Made, with numbers its tools did not return: `why` lists them.
                $this->why !== ''   => self::t('%s is ready. Left out, as its tools did not return them: %s.', $this->title, $this->why),
                default             => self::t('%s is ready.', $this->title),
            },
            'url'     => $this->link,
        ];
    }

    /** @return array{title: string, body: string, url: string, tag: string} */
    public function toPush(mixed $notifiable): array
    {
        return [
            'title' => mb_substr($this->title, 0, 90),
            'body'  => match (true) {
                !$this->ok        => mb_substr(self::t('It could not be made: %s', $this->why), 0, 180),
                $this->why !== '' => mb_substr(self::t('Ready. Left out, as its tools did not return them: %s.', $this->why), 0, 180),
                default           => self::t('Your scheduled report is ready.'),
            },
            'url'   => $this->pushLink($notifiable, $this->link),
            // One per routine: this morning's replaces yesterday's.
            'tag'   => 'routine-' . substr(md5($this->title), 0, 8),
        ];
    }

    /** Words in the person's language, where the application translates them. */
    private static function t(string $words, string ...$args): string
    {
        return function_exists('t') ? t($words, ...$args) : vsprintf($words, $args);
    }
}
