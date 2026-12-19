<?php

declare(strict_types=1);

namespace WebSocket\Test\Unit\Protocol;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use WebSocket\Domain\Message;
use WebSocket\Protocol\Compression\DeflateContext;
use WebSocket\Protocol\Exception\ProtocolException;
use WebSocket\Protocol\MessageBuilder;
use WebSocket\Protocol\Registry\CloseCode;
use WebSocket\Protocol\Registry\Opcode;
use WebSocket\Protocol\Struct\Frame;

class MessageBuilderTest extends TestCase
{
    public static function successfulMessagesProvider(): array
    {
        return [
            'single final text frame'   => [
                [new Frame(isFinal: true, opcode: Opcode::TEXT, payload: 'Hello')],
                'Hello',
                false,
            ],
            'fragmented text message'   => [
                [
                    new Frame(isFinal: false, opcode: Opcode::TEXT, payload: 'Start'),
                    new Frame(isFinal: false, opcode: Opcode::CONTINUATION, payload: ' Middle '),
                    new Frame(isFinal: true, opcode: Opcode::CONTINUATION, payload: 'End')
                ],
                'Start Middle End',
                false,
            ],
            'binary frame'              => [
                [new Frame(isFinal: true, opcode: Opcode::BINARY, payload: "\xC3\x28")],
                "\xC3\x28",
                true,
            ],
        ];
    }

    /**
     * @param Frame[] $frames
     */
    #[DataProvider('successfulMessagesProvider')]
    public function testSuccessfulMessageAssembly(array $frames, string $expectedPayload, bool $isPayloadBinary): void
    {
        $builder = new MessageBuilder(maxFrameBufferSize: 3);
        $message = null;

        foreach ($frames as $frame) {
            $message = $builder->pushFrame($frame);
        }

        $this->assertInstanceOf(Message::class, $message);
        $this->assertSame($expectedPayload, $message->payload);
        $this->assertSame($isPayloadBinary, $message->isBinary);
    }

    public static function protocolExceptionsProvider(): array
    {
        return [
            'unexpected continuation'   => [
                [new Frame(isFinal: true, opcode: Opcode::CONTINUATION, payload: 'Hello')],
                'Unexpected or too many continuation frames',
                CloseCode::PROTOCOL_ERROR->value,
            ],
            'buffer overflow'           => [
                [
                    new Frame(isFinal: false, opcode: Opcode::BINARY, payload: '1'),
                    new Frame(isFinal: false, opcode: Opcode::CONTINUATION, payload: '2'),
                    new Frame(isFinal: false, opcode: Opcode::CONTINUATION, payload: '3'),
                    new Frame(isFinal: false, opcode: Opcode::CONTINUATION, payload: '4')
                ],
                'Unexpected or too many continuation frames',
                CloseCode::PROTOCOL_ERROR->value,
            ],
            'unexpected new text frame' => [
                [
                    new Frame(isFinal: false, opcode: Opcode::TEXT, payload: 'Part 1'),
                    new Frame(isFinal: true, opcode: Opcode::TEXT, payload: 'Part 2')
                ],
                'New data frame received before previous finished',
                CloseCode::PROTOCOL_ERROR->value,
            ],
            'invalid UTF-8'             => [
                [new Frame(isFinal: true, opcode: Opcode::TEXT, payload: "\xC3\x28")],
                'Text payload is not valid UTF-8',
                CloseCode::INVALID_FRAME_PAYLOAD_DATA->value,
            ],
        ];
    }

    /**
     * @param Frame[] $frames
     */
    #[DataProvider('protocolExceptionsProvider')]
    public function testProtocolValidationExceptions(array $frames, string $expectedMessage, int $expectedCode): void
    {
        $builder = new MessageBuilder(maxFrameBufferSize: 3);

        $this->expectException(ProtocolException::class);
        $this->expectExceptionMessage($expectedMessage);
        $this->expectExceptionCode($expectedCode);

        foreach ($frames as $frame) {
            $builder->pushFrame($frame);
        }
    }

    public function testClearResetsInternalBuffer(): void
    {
        $builder = new MessageBuilder(maxFrameBufferSize: 3);
        $builder->pushFrame(
            new Frame(isFinal: false, opcode: Opcode::TEXT, payload: 'Old data')
        );

        $builder->clear();

        $message = $builder->pushFrame(
            new Frame(isFinal: true, opcode: Opcode::TEXT, payload: 'New data')
        );
        $this->assertSame('New data', $message->payload);
    }

    #[RequiresPhpExtension('zlib')]
    public function testCompressedFragmentedMessageAssembly(): void
    {
        $compressor = new DeflateContext();
        $decompressor = new DeflateContext();

        $original = str_repeat('Compressed fragmented payload! ', 10);
        $compressed = $compressor->compress($original);

        $half = (int)(strlen($compressed) / 2);
        $part1 = substr($compressed, 0, $half);
        $part2 = substr($compressed, $half);

        $builder = new MessageBuilder(maxFrameBufferSize: 3, maxMessageLength: 8192);

        $this->assertNull(
            $builder->pushFrame(
                new Frame(isFinal: false, opcode: Opcode::TEXT, payload: $part1, isCompressed: true),
                $decompressor
            )
        );

        $message = $builder->pushFrame(
            new Frame(isFinal: true, opcode: Opcode::CONTINUATION, payload: $part2, isCompressed: false),
            $decompressor
        );

        $this->assertInstanceOf(Message::class, $message);
        $this->assertSame($original, $message->payload);
        $this->assertFalse($message->isBinary);
    }

    public function testCompressedFrameWithoutContextThrowsException(): void
    {
        $builder = new MessageBuilder(maxFrameBufferSize: 3);

        $this->expectException(ProtocolException::class);
        $this->expectExceptionMessage('Received compressed frame without negotiated compression');
        $this->expectExceptionCode(CloseCode::PROTOCOL_ERROR->value);

        $builder->pushFrame(
            new Frame(isFinal: true, opcode: Opcode::TEXT, payload: 'data', isCompressed: true)
        );
    }

    #[RequiresPhpExtension('zlib')]
    public function testDecompressedInvalidUtf8ThrowsException(): void
    {
        $compressor = new DeflateContext();
        $decompressor = new DeflateContext();

        $compressedInvalidUtf8 = $compressor->compress("\xC3\x28");
        $builder = new MessageBuilder(maxFrameBufferSize: 3);

        $this->expectException(ProtocolException::class);
        $this->expectExceptionMessage('Text payload is not valid UTF-8');
        $this->expectExceptionCode(CloseCode::INVALID_FRAME_PAYLOAD_DATA->value);

        $builder->pushFrame(
            new Frame(isFinal: true, opcode: Opcode::TEXT, payload: $compressedInvalidUtf8, isCompressed: true),
            $decompressor
        );
    }
}
