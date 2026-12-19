<?php

declare(strict_types=1);

namespace WebSocket;

use WebSocket\Contract\ClientInterface;
use WebSocket\Domain\Message;
use WebSocket\Domain\Request;
use WebSocket\Infrastructure\Connection;
use WebSocket\Infrastructure\Http\HandshakeParser;
use WebSocket\Infrastructure\Http\Registry\ClientError;
use WebSocket\Infrastructure\Http\Registry\Redirection;
use WebSocket\Protocol\Compression\DeflateContext;
use WebSocket\Protocol\Exception\ProtocolException;
use WebSocket\Protocol\FrameParser;
use WebSocket\Protocol\MessageBuilder;
use WebSocket\Protocol\Registry\CloseCode;
use WebSocket\Protocol\Registry\Opcode;
use WebSocket\Protocol\Struct\Frame;

/**
 * Represents client entity.
 */
class Client implements ClientInterface
{
    const string WEBSOCKET_GUID             = '258EAFA5-E914-47DA-95CA-C5AB0DC85B11';

    const int TIMEOUT_PING_RESPONSE         = 4000;
    const int TIMEOUT_CLOSE                 = 2000;
    const int TIMEOUT_HANDSHAKE             = 4000;

    /////////////////////////////////

    /** @var MessageBuilder $messageBuilder Message builder component. */
    private readonly MessageBuilder $messageBuilder;

    /** @var int $id Client stream ID. */
    public int $id {
        get => get_resource_id($this->connection->stream);
    }
    /** @var resource $stream Client stream. */
    public mixed $stream {
        get => $this->connection->stream;
    }

    /** @var float $connectedAt Connection timestamp. */
    private float $connectedAt;
    /** @var float $pingedAt Ping timestamp. */
    private float $pingedAt;
    /** @var float $closedAt Timestamp when the close frame was sent. */
    private float $closedAt;

    /** @var bool $isConnected Whether connection is established. */
    public bool $isConnected {
        get => $this->connection->isEstablished;
    }
    /** @var bool $isHandshakePerformed Whether handshake is performed. */
    private(set) bool $isHandshakePerformed = false;

    /** @var bool $isRequestReceived Whether request is received. */
    private(set) bool $isRequestReceived    = false;
    /** @var bool $isRequestAccepted Whether request is accepted by server. */
    private(set) bool $isRequestAccepted    = false;
    /** @var bool $isRequestDenied Whether request is denied by server. */
    private(set) bool $isRequestDenied      = false;

    /** @var DeflateContext|null $deflateContext Per-message deflate context handler. */
    private ?DeflateContext $deflateContext = null;
    /** @var int $compressionMinLength Minimum payload size (in bytes) required to trigger compression. */
    private int $compressionMinLength = 128;

    /** @var Frame $pingFrame Ping frame sent to client. */
    private Frame $pingFrame;
    /** @var Frame $closeFrame Close frame sent to client. */
    private Frame $closeFrame;

    /** @var bool $hasDataToWrite Client has data in write buffer. */
    public bool $hasDataToWrite {
        get => $this->connection->hasDataToWrite && !$this->connection->isWriteClosed;
    }

    /////////////////////////////////

    /**
     * @param HandshakeParser $handshakeParser Handshake request parser service.
     * @param FrameParser $frameParser Frame parser service.
     * @param Connection $connection Connection stream wrapper.
     * @param string $ipAddr Client IP address.
     * @param int $maxFrameBufferSize Maximum size of fragmentation buffer.
     * @param int $maxMessageLength Maximum allowed size of assembled message payload (in bytes).
     */
    public function __construct(
        private readonly HandshakeParser $handshakeParser,
        private readonly FrameParser $frameParser,
        private readonly Connection $connection,
        public readonly string $ipAddr,
        int $maxFrameBufferSize = 8,
        int $maxMessageLength = 8192
    ) {
        $this->messageBuilder = new MessageBuilder($maxFrameBufferSize, $maxMessageLength);
        $this->connectedAt = $this->getCurrentTime();
    }

    /**
     * Gets current timestamp.
     * @return float Returns current timestamp with microseconds.
     */
    protected function getCurrentTime(): float
    {
        return microtime(true);
    }

    /**
     * Disconnects client.
     * @param CloseCode|null $code Status code to be send before disconnecting or **NULL** to close connection immediately.
     * @param string|null $reason Human-readable explanation for closure.
     * @param bool $forceClose Whether to completely close connection after status code is sent.
     * @return void
     */
    public function disconnect(?CloseCode $code = null, ?string $reason = null, bool $forceClose = false): void
    {
        if (isset($this->closeFrame)) {
            if ($forceClose) {
                $this->connection->close();
            }
            return;
        }
        if (!$this->isHandshakePerformed || $code === null) {
            $this->connection->close();
            return;
        }

        $reason = $reason ?? $code->getDescription();

        if (!mb_check_encoding($reason, 'UTF-8')) {
            throw new \InvalidArgumentException("Close reason must be valid UTF-8 string.");
        }
        if (strlen($reason) > 123) {
            $reason = mb_strcut($reason, 0, 123, 'UTF-8');
        }

        $closePayload = pack('n', $code->value) . $reason;

        $this->closedAt = $this->getCurrentTime();
        $this->closeFrame = new Frame(true, Opcode::CLOSE, $closePayload);

        $this->connection->sendRaw(
            $this->closeFrame->encode()
        );
        $this->connection->finish($forceClose);
    }

    /**
     * Pulls data from client's stream to read buffer.
     * @return bool Returns **TRUE** on success or **FALSE** otherwise.
     */
    public function pull(): bool
    {
        return $this->connection->pull();
    }

    /**
     * Pushes data from write buffer to client's stream.
     * @return void
     */
    public function push(): void
    {
        $this->connection->push();
    }

    /**
     * Tries to receive request data from client.
     * @return Request|null Returns request entity or **NULL** on failure.
     */
    public function receiveRequest(): ?Request
    {
        if (!$this->isRequestReceived) {
            $buffer = $this->connection->readRaw();

            $posCRLF = strpos($buffer, "\r\n\r\n");
            $posLF = strpos($buffer, "\n\n");

            if ($posCRLF !== false && ($posLF === false || $posCRLF < $posLF)) {
                $pos = $posCRLF;
                $len = 4;
            } else {
                $pos = $posLF;
                $len = ($posLF !== false) ? 2 : 0;
            }

            if ($pos !== false) {
                $dataLength = $pos + $len;
                $requestData = substr($buffer, 0, $dataLength);

                if ($request = $this->handshakeParser->parse($requestData)) {
                    $this->connection->discardReadData($dataLength);
                    $this->isRequestReceived = true;
                    return $request;
                } else {
                    $this->error(ClientError::BAD_REQUEST);
                }
            }
        }

        return null;
    }

    /**
     * Confirms request acceptance.
     * @return void
     */
    public function acceptRequest(): void
    {
        if ($this->isRequestReceived) {
            $this->isRequestAccepted = true;
        }
    }

    /**
     * Confirms request denial.
     * @return void
     */
    private function denyRequest(): void
    {
        if ($this->isRequestReceived) {
            $this->closedAt = $this->getCurrentTime();
            $this->isRequestDenied = true;
        }
    }

    /**
     * Sends raw HTTP header to the client and optionally closes the connection.
     * @param string $header Raw HTTP header string to send.
     * @param bool $finish Whether to force close the connection after sending.
     * @return void
     */
    private function sendHeader(string $header, bool $finish): void
    {
        $this->connection->sendRaw($header);
        if ($finish) {
            $this->connection->finish(forceClose: true);
        }
    }

    /**
     * Tries to perform handshake with the client.
     * @param string $secKey Security key.
     * @param string|null $extensionsHeader Client Sec-WebSocket-Extensions header value.
     * @param bool $allowCompression Whether permessage-deflate extension is enabled on server.
     * @param int $compressionLevel Compression level (-1..9).
     * @param int $compressionMinLength Minimum payload size (in bytes) required to trigger compression.
     * @return void
     */
    public function performHandshake(
        string $secKey,
        ?string $extensionsHeader = null,
        bool $allowCompression = false,
        int $compressionLevel = -1,
        int $compressionMinLength = 128
    ): void {
        if (!$this->isHandshakePerformed && !$this->isRequestDenied) {
            $secAccept = base64_encode(
                pack('H*', sha1($secKey . self::WEBSOCKET_GUID))
            );

            $upgrade = "HTTP/1.1 101 Switching Protocols\r\n" .
                "Upgrade: websocket\r\n" .
                "Connection: Upgrade\r\n" .
                "Sec-WebSocket-Accept: $secAccept\r\n";

            if ($allowCompression && $extensionsHeader !== null) {
                $this->deflateContext = $this->negotiateCompression($extensionsHeader, $compressionLevel);
                if ($this->deflateContext !== null) {
                    $this->compressionMinLength = $compressionMinLength;
                    $upgrade .= "Sec-WebSocket-Extensions: {$this->deflateContext->getResponseHeader()}\r\n";
                }
            }

            $upgrade .= "\r\n";

            $this->sendHeader($upgrade, finish: false);
            $this->isHandshakePerformed = true;
        }
    }

    /**
     * Parses Sec-WebSocket-Extensions header and negotiates permessage-deflate parameters.
     * @param string $header Raw Sec-WebSocket-Extensions header value.
     * @param int $level Compression level (-1..9).
     * @return DeflateContext|null Returns configured deflate context instance or **NULL** if offer is unsupported.
     */
    private function negotiateCompression(string $header, int $level): ?DeflateContext
    {
        $offers = explode(',', $header);

        foreach ($offers as $offer) {
            $parts = array_map('trim', explode(';', trim($offer)));
            if (strtolower($parts[0]) !== 'permessage-deflate') {
                continue;
            }

            $serverNoContext = false;
            $clientNoContext = false;
            $serverMaxWindowBits = 15;
            $validOffer = true;

            for ($i = 1; $i < count($parts); $i++) {
                if ($parts[$i] === '') {
                    continue;
                }

                $param = explode('=', $parts[$i], 2);
                $name = strtolower(trim($param[0]));
                $value = isset($param[1]) ? trim($param[1], " \t\"") : null;

                switch ($name) {
                    case 'server_no_context_takeover':
                        if ($value !== null) {
                            $validOffer = false;
                        }
                        $serverNoContext = true;
                        break;

                    case 'client_no_context_takeover':
                        if ($value !== null) {
                            $validOffer = false;
                        }
                        $clientNoContext = true;
                        break;

                    case 'server_max_window_bits':
                        if ($value === null || !ctype_digit($value)) {
                            $validOffer = false;
                            break;
                        }
                        $bits = (int)$value;
                        if ($bits < 8 || $bits > 15) {
                            $validOffer = false;
                            break;
                        }
                        $serverMaxWindowBits = $bits;
                        break;

                    case 'client_max_window_bits':
                        if ($value !== null) {
                            if (!ctype_digit($value) || (int)$value < 8 || (int)$value > 15) {
                                $validOffer = false;
                            }
                        }
                        break;

                    default:
                        $validOffer = false;
                        break;
                }
            }

            if ($validOffer) {
                return new DeflateContext($serverNoContext, $clientNoContext, $serverMaxWindowBits, $level);
            }
        }

        return null;
    }

    /**
     * Sends redirection header to the client.
     * @return void
     */
    public function redirect(Redirection $code, string $location): void
    {
        if (preg_match('/[\r\n]/', $location)) {
            throw new \InvalidArgumentException("Location must not contain CR or LF characters.");
        }
        if (!$this->isHandshakePerformed && !$this->isRequestDenied) {
            $header = "HTTP/1.1 {$code->value} {$code->getStatus()}\r\n" .
                "Location: $location\r\n\r\n";

            $this->denyRequest();
            $this->sendHeader($header, finish: true);
        }
    }

    /**
     * Sends error header to the client.
     * @return void
     */
    public function error(ClientError $code): void
    {
        if (!$this->isHandshakePerformed && !$this->isRequestDenied) {
            $date = gmdate('D, d M Y H:i:s T');
            $header = "HTTP/1.1 {$code->value} {$code->getStatus()}\r\n" .
                "Date: $date\r\n\r\n";

            $this->denyRequest();
            $this->sendHeader($header, finish: true);
        }
    }

    /**
     * Checks the client's timeouts.
     * @param float|null $microtime Current timestamp with microseconds.
     * @return bool Returns **TRUE** if client is still connected or **FALSE** otherwise.
     */
    public function checkTimeouts(?float $microtime = null): bool
    {
        /** @var float $microtime */
        $microtime ??= microtime(true);

        if (isset($this->pingFrame)) {
            if (($microtime - $this->pingedAt) * 1000 > self::TIMEOUT_PING_RESPONSE) {
                $this->connection->close();
                return false;
            }
        }
        if (isset($this->closeFrame) || $this->isRequestDenied) {
            if (($microtime - $this->closedAt) * 1000 > self::TIMEOUT_CLOSE) {
                $this->connection->close();
                return false;
            }
        }
        if (!$this->isHandshakePerformed) {
            if (($microtime - $this->connectedAt) * 1000 > self::TIMEOUT_HANDSHAKE) {
                $this->connection->close();
                return false;
            }
        }

        return true;
    }

    /**
     * Handles incoming data.
     * @return Message|null Returns data message instance or **NULL** if buffer lacks data frames for complete message.
     */
    public function handleIncomingData(): ?Message
    {
        $allowCompression = $this->deflateContext !== null;

        try {
            while ($frame = $this->frameParser->parse($this->connection, $allowCompression)) {
                if ($frame->opcode->isControl()) {
                    if ($this->handleControlFrame($frame)) {
                        continue;
                    }
                    return null;
                }

                if ($message = $this->messageBuilder->pushFrame($frame, $this->deflateContext)) {
                    return $message;
                }
            }
        } catch (ProtocolException $e) {
            $closeCode = CloseCode::tryFrom($e->getCode()) ?? CloseCode::PROTOCOL_ERROR;
            $this->disconnect($closeCode, $e->getMessage(), forceClose: true);
        }

        return null;
    }

    /**
     * Handles control frames (CLOSE, PING, PONG).
     * @param Frame $frame Control frame.
     * @return bool Whether further frame processing should continue.
     */
    private function handleControlFrame(Frame $frame): bool
    {
        if ($frame->opcode === Opcode::CLOSE) {
            if (isset($this->closeFrame)) {
                $this->connection->close();
                return false;
            }

            $closeCode = CloseCode::NORMAL_CLOSURE;
            $closeReason = CloseCode::NORMAL_CLOSURE->getDescription();

            $payload = $frame->payload ?? '';
            $payloadLength = strlen($payload);

            if ($payloadLength === 1) {
                $this->disconnect(CloseCode::PROTOCOL_ERROR, forceClose: true);
                return false;
            }

            if ($payloadLength >= 2) {
                $unpacked = unpack('n', substr($payload, 0, 2));
                if (!$unpacked) {
                    $this->connection->close();
                    return false;
                }

                $closeCode = CloseCode::tryFrom((int)$unpacked[1]) ?? CloseCode::PROTOCOL_ERROR;
                $closeReason = substr($payload, 2);

                if (!mb_check_encoding($closeReason, 'UTF-8')) {
                    $this->disconnect(CloseCode::INVALID_FRAME_PAYLOAD_DATA, forceClose: true);
                    return false;
                }
            }

            $this->disconnect($closeCode, $closeReason, forceClose: true);
            return false;
        } elseif ($frame->opcode === Opcode::PING) {
            $pongFrame = new Frame(true, Opcode::PONG, $frame->payload);
            $this->connection->sendRaw(
                $pongFrame->encode()
            );
        } elseif ($frame->opcode === Opcode::PONG) {
            if (
                isset($this->pingFrame)
                && $this->pingFrame->payload === $frame->payload
            ) {
                unset($this->pingFrame);
            }
        }

        return true;
    }

    /**
     * Sends data message to the client.
     * @param string $payload Message content to be transmitted.
     * @param bool $isBinary Whether message content is binary.
     * @return void
     */
    public function send(string $payload, bool $isBinary = false): void
    {
        $message = new Message($payload, $isBinary);
        $this->sendMessage($message);
    }

    /**
     * Encodes and transmits Message object through underlying connection.
     * @param Message $message Message object.
     * @return void
     */
    private function sendMessage(Message $message): void
    {
        $opcode = $message->isBinary ? Opcode::BINARY : Opcode::TEXT;
        $payload = $message->payload;
        $isCompressed = false;

        if (
            $this->deflateContext !== null
            && $payload !== ''
            && strlen($payload) >= $this->compressionMinLength
        ) {
            $payload = $this->deflateContext->compress($payload);
            $isCompressed = true;
        }

        $frame = new Frame(true, $opcode, $payload, $isCompressed);

        $this->connection->sendRaw(
            $frame->encode()
        );
    }

    /**
     * Sends ping frame to the client.
     * @return void
     */
    public function ping(): void
    {
        $this->pingedAt = $this->getCurrentTime();

        $this->pingFrame = new Frame(true, Opcode::PING, random_bytes(16));
        $this->connection->sendRaw(
            $this->pingFrame->encode()
        );
    }

    /**
     * Extracts IP address from stream.
     * @param resource $stream Source stream.
     * @return string|null Returns IP address on success or **NULL** otherwise.
     */
    public static function extractIp(mixed $stream): ?string
    {
        $socketName = @stream_socket_get_name($stream, remote: true);

        if ($socketName) {
            $socketName = preg_replace('/\s+/', '', $socketName) ?? '';

            if (
                preg_match('/^\[([^\]]+)\](?::(\d+))?$/', $socketName, $matches) ||
                preg_match('/^([0-9.]+)(?::(\d+))?$/', $socketName, $matches)
            ) {
                return $matches[1];
            }
        }

        return null;
    }
}
