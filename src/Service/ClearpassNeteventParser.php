<?php

namespace App\Service;

/**
 * Decodes the body of a ClearPass netevents POST.
 *
 * ClearPass sends a gzip-compressed batch (no Content-Type) in which each line is
 * `<unix timestamp>,<event type>,<JSON object>`, e.g.
 *
 *     1796910755,auth,{"mac":"9c934eb69fde","session_id":"R0019f893-17-6b1aaea3",...}
 */
class ClearpassNeteventParser
{
    /**
     * Returns the plain-text batch, gunzipping it if it starts with the gzip magic bytes.
     *
     * @throws \InvalidArgumentException if the body looks gzipped but can't be decompressed
     */
    public function decode(string $body): string
    {
        if (!str_starts_with($body, "\x1f\x8b")) {
            return $body;
        }

        $text = @gzdecode($body);
        if ($text === false) {
            throw new \InvalidArgumentException('Body has a gzip header but could not be decompressed.');
        }

        return $text;
    }

    /**
     * Splits a decoded batch into events. Blank and malformed lines are skipped and counted.
     *
     * @return array{events: list<array{timestamp: int, type: string, data: array}>, malformed: int}
     */
    public function parse(string $text): array
    {
        $events    = [];
        $malformed = 0;

        foreach (preg_split('/\r?\n/', $text) as $line) {
            if (trim($line) === '') {
                continue;
            }

            $parts = explode(',', $line, 3);
            if (count($parts) !== 3 || !ctype_digit($parts[0]) || $parts[1] === '') {
                $malformed++;
                continue;
            }

            $data = json_decode($parts[2], true);
            if (!is_array($data)) {
                $malformed++;
                continue;
            }

            $events[] = ['timestamp' => (int) $parts[0], 'type' => $parts[1], 'data' => $data];
        }

        return ['events' => $events, 'malformed' => $malformed];
    }
}
