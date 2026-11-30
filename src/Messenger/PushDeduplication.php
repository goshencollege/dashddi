<?php

namespace App\Messenger;

use Symfony\Component\Messenger\Stamp\DeduplicateStamp;

/**
 * Deduplication for config pushes (DNS, DHCP) that read the current database
 * state when they run.
 *
 * Symfony's DeduplicateStamp holds its lock until the message has been
 * HANDLED by default, so a change saved while a push is running had its own
 * push dropped - and the running push had already read the database before
 * the change, so the change wasn't published until some later one came along
 * (seen as ACME DNS-01 challenge TXT records created right after a previous
 * push started never appearing). With onlyDeduplicateInQueue the lock is
 * released as soon as a worker picks the message up: duplicates still
 * collapse while queued, but a change during a push queues the next one.
 *
 * Two workers consume the priority queue, so that next push could start
 * while the first is still running; the handlers serialize them with
 * runLockKey() so an older push can never finish after a newer one.
 */
final class PushDeduplication
{
    public static function stamp(string $key): DeduplicateStamp
    {
        return new DeduplicateStamp($key, onlyDeduplicateInQueue: true);
    }

    /** Lock held by a handler for the whole push (generate + deploy). */
    public static function runLockKey(string $key): string
    {
        return $key . '_run';
    }

    /** Longer than any push: a DHCP push-all pauses 15s between servers. */
    public const RUN_LOCK_TTL = 900.0;
}
