<?php

declare(strict_types=1);

namespace WebSocket\Protocol\Compression;

use WebSocket\Protocol\Exception\ProtocolException;
use WebSocket\Protocol\Registry\CloseCode;

/**
 * Handles permessage-deflate compression and decompression contexts (RFC 7692).
 */
class DeflateContext
{
    private const string TAIL = "\x00\x00\xff\xff";

    /** @var \DeflateContext|null $deflate Persistent deflate context instance. */
    private ?\DeflateContext $deflate = null;
    /** @var \InflateContext|null $inflate Persistent inflate context instance. */
    private ?\InflateContext $inflate = null;

    /**
     * @param bool $serverNoContextTakeover Whether server resets deflate context per message.
     * @param bool $clientNoContextTakeover Whether client resets inflate context per message.
     * @param int $serverMaxWindowBits Server LZ77 sliding window size (8..15).
     * @param int $level Compression level (-1..9).
     */
    public function __construct(
        public readonly bool $serverNoContextTakeover = false,
        public readonly bool $clientNoContextTakeover = false,
        public readonly int $serverMaxWindowBits = 15,
        private readonly int $level = -1
    ) {
        if (!$this->serverNoContextTakeover) {
            $this->deflate = $this->createDeflateContext();
        }
        if (!$this->clientNoContextTakeover) {
            $this->inflate = $this->createInflateContext();
        }
    }

    /**
     * Compresses outgoing message payload.
     *
     * @param string $payload Raw message payload.
     * @return string Returns compressed payload without trailing flush bytes.
     * @throws \RuntimeException If compression fails.
     */
    public function compress(string $payload): string
    {
        $context = $this->serverNoContextTakeover
            ? $this->createDeflateContext()
            : $this->deflate;

        $compressed = @deflate_add($context, $payload, ZLIB_SYNC_FLUSH);
        if ($compressed === false) {
            throw new \RuntimeException("Failed to compress WebSocket message");
        }

        if (str_ends_with($compressed, self::TAIL)) {
            $compressed = substr($compressed, 0, -4);
        }

        return $compressed;
    }

    /**
     * Decompresses incoming message payload.
     *
     * @param string $payload Compressed message payload.
     * @param int $maxLength Maximum allowed size of decompressed payload (in bytes).
     * @return string Returns decompressed message payload.
     * @throws ProtocolException If decompression fails or decompressed payload exceeds maximum limit.
     */
    public function decompress(string $payload, int $maxLength): string
    {
        $context = $this->clientNoContextTakeover
            ? $this->createInflateContext()
            : $this->inflate;

        $decompressed = @inflate_add($context, $payload . self::TAIL, ZLIB_SYNC_FLUSH);

        if ($decompressed === false) {
            throw new ProtocolException("Failed to decompress message payload", CloseCode::INVALID_FRAME_PAYLOAD_DATA->value);
        }

        if (strlen($decompressed) > $maxLength) {
            throw new ProtocolException("Decompressed message exceeds maximum allowed limit", CloseCode::MESSAGE_TOO_BIG->value);
        }

        return $decompressed;
    }

    /**
     * Builds Sec-WebSocket-Extensions response header value.
     *
     * @return string Returns negotiated extension header string.
     */
    public function getResponseHeader(): string
    {
        $params = ['permessage-deflate'];

        if ($this->serverNoContextTakeover) {
            $params[] = 'server_no_context_takeover';
        }
        if ($this->clientNoContextTakeover) {
            $params[] = 'client_no_context_takeover';
        }
        if ($this->serverMaxWindowBits < 15) {
            $params[] = 'server_max_window_bits=' . $this->serverMaxWindowBits;
        }

        return implode('; ', $params);
    }

    /**
     * Initializes raw deflate context.
     *
     * @return \DeflateContext Returns initialized deflate context instance.
     * @throws \RuntimeException If deflate context initialization fails.
     */
    private function createDeflateContext(): \DeflateContext
    {
        $context = deflate_init(ZLIB_ENCODING_RAW, [
            'level' => $this->level,
            'window' => $this->serverMaxWindowBits,
        ]);

        if ($context === false) {
            throw new \RuntimeException("Failed to initialize deflate context");
        }

        return $context;
    }

    /**
     * Initializes raw inflate context.
     *
     * @return \InflateContext Returns initialized inflate context instance.
     * @throws \RuntimeException If inflate context initialization fails.
     */
    private function createInflateContext(): \InflateContext
    {
        $context = inflate_init(ZLIB_ENCODING_RAW, ['window' => 15]);

        if ($context === false) {
            throw new \RuntimeException("Failed to initialize inflate context");
        }

        return $context;
    }
}
