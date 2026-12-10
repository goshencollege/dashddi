<?php

namespace App\Tests\Unit\Service;

use App\Service\ClearpassNeteventParser;
use PHPUnit\Framework\TestCase;

class ClearpassNeteventParserTest extends TestCase
{
    private ClearpassNeteventParser $parser;

    protected function setUp(): void
    {
        $this->parser = new ClearpassNeteventParser();
    }

    public function testDecodeGunzipsGzipBody(): void
    {
        $text = "1796910841,heartbeat,{\"timestamp\": 1796910841}\n";
        $this->assertSame($text, $this->parser->decode(gzencode($text)));
    }

    public function testDecodePassesPlainTextThrough(): void
    {
        $this->assertSame('1,heartbeat,{}', $this->parser->decode('1,heartbeat,{}'));
    }

    public function testDecodeRejectsCorruptGzip(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->parser->decode("\x1f\x8b" . 'not really gzip');
    }

    public function testParseSplitsLinesIntoTimestampTypeAndData(): void
    {
        $result = $this->parser->parse(
            "1796910755,auth,{\"mac\":\"9c934eb69fde\",\"session_id\":\"R1\"}\n" .
            "1796910856,ipmac,{\"mac\": \"faff46d7b0f3\", \"ip\": \"10.0.0.5\"}\n"
        );

        $this->assertSame(0, $result['malformed']);
        $this->assertSame([
            ['timestamp' => 1796910755, 'type' => 'auth',  'data' => ['mac' => '9c934eb69fde', 'session_id' => 'R1']],
            ['timestamp' => 1796910856, 'type' => 'ipmac', 'data' => ['mac' => 'faff46d7b0f3', 'ip' => '10.0.0.5']],
        ], $result['events']);
    }

    public function testParseKeepsCommasInsideJson(): void
    {
        $result = $this->parser->parse('1,auth,{"roles":["a","b"],"x":"1,2"}');
        $this->assertSame(['roles' => ['a', 'b'], 'x' => '1,2'], $result['events'][0]['data']);
    }

    public function testParseSkipsBlankLinesAndCrLf(): void
    {
        $result = $this->parser->parse("\r\n1,heartbeat,{}\r\n\r\n");
        $this->assertCount(1, $result['events']);
        $this->assertSame(0, $result['malformed']);
    }

    public function testParseCountsMalformedLines(): void
    {
        $result = $this->parser->parse(implode("\n", [
            'not an event',
            'abc,auth,{}',          // non-numeric timestamp
            '1,,{}',                // empty type
            '1,auth,{broken json',
            '1,auth,"a string"',    // JSON that isn't an object
            '1,heartbeat,{}',
        ]));

        $this->assertSame(5, $result['malformed']);
        $this->assertCount(1, $result['events']);
    }
}
