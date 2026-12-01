<?php

declare(strict_types=1);

namespace Pramnos\Conversations;

use Pramnos\Queue\AbstractTask;
use Pramnos\Queue\QueueItem;

/**
 * A file's thumbnail made in the worker, off the upload request (FW-600) — {@see Files}.
 * Registered for `conversation_thumbnail` by default.
 */
class ThumbnailTask extends AbstractTask
{
    public string $name = Files::THUMBNAIL_TASK;

    /** Make the file's thumbnail and set it on the row. */
    public function execute(QueueItem $queueItem): mixed
    {
        Files::makeThumbnail((int) (((array) json_decode((string) $queueItem->payload, true))['file'] ?? 0));

        return true;
    }

    /** What the queue's screen says it is. */
    public function getDescription(QueueItem $queueItem): string
    {
        return 'Make the thumbnail of file ' . (int) (((array) json_decode((string) $queueItem->payload, true))['file'] ?? 0);
    }
}
