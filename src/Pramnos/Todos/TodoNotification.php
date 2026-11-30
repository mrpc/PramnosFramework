<?php

declare(strict_types=1);

namespace Pramnos\Todos;

use Pramnos\Notification\NotificationInterface;

/**
 * A to-do told to a person ({@see Todos}): given to them, its reminder, or due today — in the
 * bell, and as a push where they have one, an item's push replacing its last. About `todo:ID`, so
 * closing or deleting the item settles it, and in the `todos` group, so seeing the list settles them all.
 *
 * `$kind` (FW-596) is one of {@see ASSIGNED}, {@see REMINDER}, {@see DUE}, {@see CLOSED},
 * {@see COMMENTED} — which of the five {@see Todos::tell()} sent this one, so an application that
 * wants its own switch for each, rather than the one `TodoNotification::class` bundles them all
 * under, declares `TodoNotification::class . ':' . $kind` as its own `notifications.types` entry
 * ({@see \Pramnos\Notification\Preferences::allows()}); one that does not stays on the bare class
 * name, exactly as before.
 */
final class TodoNotification implements NotificationInterface
{
    /** Given to somebody. */
    public const ASSIGNED = 'assigned';

    /** Its reminder came due. */
    public const REMINDER = 'reminder';

    /** It is due today, or overdue. */
    public const DUE = 'due';

    /** Somebody else closed it. */
    public const CLOSED = 'closed';

    /** Somebody else left a note on it. */
    public const COMMENTED = 'commented';

    public function __construct(public readonly int $todoId, public readonly string $message, public readonly string $url = '', public readonly string $kind = '')
    {
    }

    /** Its kind — {@see Preferences::allows()} asks this before falling back to the bare class name. */
    public function kind(): string
    {
        return $this->kind;
    }

    /** @return list<string> */
    public function via(mixed $notifiable): array
    {
        $push = \Pramnos\Notification\Channels\PushChannel::sends() && \Pramnos\Push\Subscriptions::exist((int) ($notifiable->userid ?? 0));

        return $push ? ['database', 'push'] : ['database'];
    }

    /** @return array{message: string, url: string, group: string, about: list<string>} */
    public function toDatabase(mixed $notifiable): array
    {
        return ['message' => $this->message, 'url' => $this->url, 'group' => Todos::GROUP, 'about' => ['todo:' . $this->todoId]];
    }

    /** @return array{title: string, body: string, url: string, tag: string} */
    public function toPush(mixed $notifiable): array
    {
        return ['title' => t('To-do'), 'body' => $this->message, 'url' => $this->url, 'tag' => 'todo-' . $this->todoId];
    }
}
