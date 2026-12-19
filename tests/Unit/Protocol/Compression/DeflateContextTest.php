<?php

declare(strict_types=1);

namespace WebSocket\Test\Unit\Protocol\Compression;

use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use WebSocket\Protocol\Compression\DeflateContext;
use WebSocket\Protocol\Exception\ProtocolException;
use WebSocket\Protocol\Registry\CloseCode;

#[RequiresPhpExtension('zlib')]
class DeflateContextTest extends TestCase
{
    public function testCompressAndDecompressRoundTrip(): void
    {
        $serverContext = new DeflateContext();
        $clientContext = new DeflateContext();

        $original = str_repeat('Hello, permessage-deflate world! ', 20);
        $compressed = $serverContext->compress($original);

        $this->assertNotSame($original, $compressed);
        $this->assertFalse(str_ends_with($compressed, "\x00\x00\xff\xff"));

        $decompressed = $clientContext->decompress($compressed, maxLength: 8192);
        $this->assertSame($original, $decompressed);
    }

    public function testPersistentContextAcrossMultipleMessages(): void
    {
        $serverContext = new DeflateContext(serverNoContextTakeover: false, clientNoContextTakeover: false);
        $clientContext = new DeflateContext(serverNoContextTakeover: false, clientNoContextTakeover: false);

        for ($i = 1; $i <= 5; $i++) {
            $message = "Message #{$i}: repeating dictionary data for LZ77 sliding window.";
            $compressed = $serverContext->compress($message);
            $decompressed = $clientContext->decompress($compressed, maxLength: 8192);

            $this->assertSame($message, $decompressed);
        }
    }

    public function testNoContextTakeoverResetsDictionaryPerMessage(): void
    {
        $serverContext = new DeflateContext(serverNoContextTakeover: true, clientNoContextTakeover: true);
        $clientContext = new DeflateContext(serverNoContextTakeover: true, clientNoContextTakeover: true);

        $message = str_repeat('Stateless compression test payload. ', 10);

        $firstCompressed = $serverContext->compress($message);
        $secondCompressed = $serverContext->compress($message);

        $this->assertSame($firstCompressed, $secondCompressed);
        $this->assertSame($message, $clientContext->decompress($secondCompressed, maxLength: 8192));
    }

    public function testDecompressThrowsOnCorruptedPayload(): void
    {
        $context = new DeflateContext();

        $this->expectException(ProtocolException::class);
        $this->expectExceptionMessage('Failed to decompress message payload');
        $this->expectExceptionCode(CloseCode::INVALID_FRAME_PAYLOAD_DATA->value);

        $context->decompress("\xff\xff\xff\xff\x00\x11\x22", maxLength: 8192);
    }

    public function testDecompressThrowsWhenExceedingMaxLength(): void
    {
        $serverContext = new DeflateContext();
        $clientContext = new DeflateContext();

        $bombPayload = str_repeat('A', 10240);
        $compressed = $serverContext->compress($bombPayload);

        $this->expectException(ProtocolException::class);
        $this->expectExceptionMessage('Decompressed message exceeds maximum allowed limit');
        $this->expectExceptionCode(CloseCode::MESSAGE_TOO_BIG->value);

        $clientContext->decompress($compressed, maxLength: 1024);
    }

    public function testGetResponseHeaderFormatting(): void
    {
        $defaultContext = new DeflateContext();
        $this->assertSame('permessage-deflate', $defaultContext->getResponseHeader());

        $customContext = new DeflateContext(
            serverNoContextTakeover: true,
            clientNoContextTakeover: true,
            serverMaxWindowBits: 10
        );
        $this->assertSame(
            'permessage-deflate; server_no_context_takeover; client_no_context_takeover; server_max_window_bits=10',
            $customContext->getResponseHeader()
        );
    }
}
