<?php

namespace App\Message;

/**
 * One netevents batch from ClearPass, queued so the HTTP request can return immediately.
 * The decoded batch text is base64-encoded so the Doctrine transport stores it safely.
 */
final class ProcessClearpassNeteventsMessage
{
    public function __construct(
        public readonly int     $clearpassServerId,
        public readonly string  $payloadBase64,
        public readonly ?string $filename = null,
    ) {}
}
