<?php

declare(strict_types=1);

namespace WebSocket\Test\Integration;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use WebSocket\Client;
use WebSocket\Contract\ClientInterface;
use WebSocket\Contract\DatagramInterface;
use WebSocket\Contract\MessageInterface;
use WebSocket\Contract\RequestInterface;
use WebSocket\Infrastructure\Connection;
use WebSocket\Infrastructure\Http\HandshakeParser;
use WebSocket\Infrastructure\Http\Registry\ClientError;
use WebSocket\Infrastructure\Http\Registry\Redirection;
use WebSocket\Protocol\FrameParser;
use WebSocket\Protocol\Registry\CloseCode;
use WebSocket\Protocol\Registry\Opcode;
use WebSocket\Server;

class ServerTest extends TestCase
{
    public const float BASE_TIME = 1000.0;

    private static mixed $serverStream;
    private static mixed $clientStream;

    /** @var Server&object{mockedTime: float} $server */
    private Server $server;

    public static function setUpBeforeClass(): void
    {
        self::$serverStream = stream_socket_server("tcp://127.0.0.1:0", $errno, $errstr);
        self::assertIsResource(self::$serverStream, "Failed to create server socket: {$errstr}.");
    }

    public static function tearDownAfterClass(): void
    {
        if (is_resource(self::$serverStream)) {
            fclose(self::$serverStream);
        }
    }

    protected function setUp(): void
    {
        $this->server = new class('127.0.0.1', 0) extends Server {
            public float $mockedTime = ServerTest::BASE_TIME;

            protected function getCurrentTime(): float
            {
                return $this->mockedTime;
            }

            protected function createClient(Connection $connection, string $ipAddr): Client
            {
                return new class(
                    $this->handshakeParser,
                    $this->frameParser,
                    $connection,
                    $ipAddr,
                    $this
                ) extends Client {
                    /**
                     * @param HandshakeParser $handshakeParser
                     * @param FrameParser $frameParser
                     * @param Connection $connection
                     * @param string $ipAddr
                     * @param Server&object{mockedTime: float} $serverRef
                     */
                    public function __construct(
                        HandshakeParser $handshakeParser,
                        FrameParser $frameParser,
                        Connection $connection,
                        string $ipAddr,
                        private readonly Server $serverRef
                    ) {
                        parent::__construct($handshakeParser, $frameParser, $connection, $ipAddr);
                    }

                    protected function getCurrentTime(): float
                    {
                        return $this->serverRef->mockedTime;
                    }
                };
            }
        };

        $socketName = $this->server->getSocketName(self::$serverStream);
        $this->assertIsString($socketName);

        self::$clientStream = stream_socket_client("tcp://{$socketName}", $errno, $errstr, 1);
        $this->assertIsResource(self::$clientStream, "Failed to create client socket: {$errstr}.");
    }

    protected function tearDown(): void
    {
        if (is_resource(self::$clientStream)) {
            fclose(self::$clientStream);
        }
        unset($this->server);
    }

    /////////////////////////////////

    /** @param resource $stream */
    private function readFromStream(mixed $stream, int $bytes = 8192, int $streamSelectTimeout = 10000): string
    {
        $read = [$stream];
        $write = null;
        $except = null;

        if (@stream_select($read, $write, $except, 0, $streamSelectTimeout) > 0) {
            return fread($stream, $bytes) ?: '';
        }
        return '';
    }

    private function readFromClientStream(int $bytes = 8192): string
    {
        return $this->readFromStream(self::$clientStream, $bytes);
    }

    private function readFromUdpStream(mixed $stream, int $bytes, int $maxAttempts = 50, int $attemptTimeout = 10000): string
    {
        $attempts = 0;

        while ($attempts++ <= $maxAttempts) {
            if (($data = $this->readFromStream($stream, $bytes, $attemptTimeout)) !== '') {
                return $data;
            }
        }

        $this->fail('Timed out waiting for UDP packet to arrive in the socket buffer.');
    }

    private function writeToClientStream(string $data, int $timeout = 2000): void
    {
        $length = strlen($data);
        $written = 0;
        $startTime = microtime(true);

        while ($written < $length) {
            if ((microtime(true) - $startTime) * 1000 >= $timeout) {
                $this->fail('Timed out writing data to client stream.');
            }

            $read = null;
            $write = [self::$clientStream];
            $except = null;

            $changedStreams = @stream_select($read, $write, $except, 0, 10000);

            if ($changedStreams === false) {
                $this->fail('Stream select failed during write operation.');
            }
            if ($changedStreams === 0) {
                usleep(100);
                continue;
            }

            $bytesToWrite = substr($data, $written);
            $result = fwrite(self::$clientStream, $bytesToWrite);

            if ($result === false) {
                $this->fail('Failed to write data to client stream (connection lost).');
            }

            $written += $result;
        }
    }

    private static function buildTestFrame(bool $isFinal, Opcode $opcode, string $payload, bool $isMasked = true): string
    {
        $dataLength = strlen($payload);

        $header = pack('C', ($isFinal ? 0b10000000 : 0b00000000) | $opcode->value);
        $maskBit = $isMasked ? 0b10000000 : 0b00000000;

        if ($dataLength > 65535) {
            $header .= pack('C', $maskBit | 127) . pack('J', $dataLength);
        } elseif ($dataLength > 125) {
            $header .= pack('C', $maskBit | 126) . pack('n', $dataLength);
        } else {
            $header .= pack('C', $maskBit | $dataLength);
        }

        if (!$isMasked) {
            return $header . $payload;
        }

        $mask = random_bytes(4);

        if ($dataLength === 0) {
            return $header . $mask;
        }

        $maskedPayload = '';
        for ($i = 0; $i < strlen($payload); $i++) {
            $maskedPayload .= $payload[$i] ^ $mask[$i % 4];
        }

        return $header . $mask . $maskedPayload;
    }

    /////////////////////////////////

    private function startServer(): void
    {
        $this->server->setup(self::$serverStream);
    }

    private function awaitState(\Closure $condition, int $timeout = 2000, string $message = 'Timed out waiting for the expected state.'): void
    {
        $startTime = microtime(true);

        while ((microtime(true) - $startTime) * 1000 < $timeout) {
            $this->server->tick();
            if ($condition()) {
                return;
            }

            usleep(100);
        }

        $this->fail($message);
    }

    private function doHandshake(?string $httpRequest = null): string
    {
        if ($httpRequest === null) {
            $key = base64_encode(
                random_bytes(16)
            );
            $httpRequest = "GET / HTTP/1.1\r\n"
                . "Host: localhost\r\n"
                . "Upgrade: websocket\r\n"
                . "Connection: Upgrade\r\n"
                . "Sec-WebSocket-Key: {$key}\r\n"
                . "Sec-WebSocket-Version: 13\r\n\r\n";
        }
        $this->writeToClientStream($httpRequest);

        $serverResponse = '';
        $this->awaitState(
            function () use (&$serverResponse) {
                $serverResponse .= $this->readFromClientStream();
                return str_contains($serverResponse, "\r\n\r\n");
            },
            message: sprintf(
                "Timed out waiting for a valid HTTP handshake response. "
                    . "Received so far:\n\"%s\"",
                $serverResponse
            )
        );

        return $serverResponse;
    }

    private function checkConnectionState(bool $shouldBeConnected): void
    {
        $isConnected = !feof(self::$clientStream);

        $expectedStateStr = $shouldBeConnected ? 'OPEN' : 'CLOSED';
        $actualStateStr = $isConnected ? 'OPEN' : 'CLOSED';

        $this->assertEquals(
            $shouldBeConnected,
            $isConnected,
            "The client stream connection state is incorrect. "
                . "Expected: {$expectedStateStr}, but it is {$actualStateStr}."
        );
    }

    private function receiveFrameFromServer(int $expectedLength): string
    {
        $serverFrame = '';

        $this->awaitState(
            function () use ($expectedLength, &$serverFrame) {
                $serverFrame .= $this->readFromClientStream();
                return strlen($serverFrame) >= $expectedLength;
            },
            message: sprintf(
                "Timed out waiting for a complete WebSocket frame. Expected %d bytes, received %d bytes.\n"
                    . "Hex dump of received data: %s",
                $expectedLength,
                strlen($serverFrame),
                bin2hex($serverFrame)
            )
        );

        return $serverFrame;
    }

    /////////////////////////////////

    public function testValidHandshakeRequestProcessing(): void
    {
        $key = base64_encode(
            random_bytes(16)
        );
        $httpRequest = "GET / HTTP/1.1\r\n"
            . "Host: localhost\r\n"
            . "Upgrade: websocket\r\n"
            . "Connection: Upgrade\r\n"
            . "Sec-WebSocket-Key: {$key}\r\n"
            . "Sec-WebSocket-Version: 13\r\n\r\n";

        $isHandshakeCallbackTriggered = false;
        $isConnectionCallbackTriggered = false;

        $this->server->onHandshake(function (ClientInterface $client, RequestInterface $request) use (&$isHandshakeCallbackTriggered): bool {
            $isHandshakeCallbackTriggered = true;
            return true;
        });
        $this->server->onClientConnect(function (ClientInterface $client) use (&$isConnectionCallbackTriggered): void {
            $isConnectionCallbackTriggered = true;
        });

        $this->startServer();
        $serverResponse = $this->doHandshake($httpRequest);

        $this->checkConnectionState(true);
        $this->assertTrue($isHandshakeCallbackTriggered);
        $this->assertTrue($isConnectionCallbackTriggered);

        $expectedAccept = base64_encode(
            pack('H*', sha1($key . '258EAFA5-E914-47DA-95CA-C5AB0DC85B11'))
        );

        $this->assertSame(1, $this->server->online);
        $this->assertStringStartsWith("HTTP/1.1 101 Switching Protocols", $serverResponse);
        $this->assertStringContainsString("Sec-WebSocket-Accept: {$expectedAccept}", $serverResponse);
    }

    public function testInvalidHandshakeRequestProcessing(): void
    {
        $key = base64_encode(
            random_bytes(16)
        );
        // Missing Upgrade header
        $httpRequest = "GET / HTTP/1.1\r\n"
            . "Host: localhost\r\n"
            . "Connection: Upgrade\r\n"
            . "Sec-WebSocket-Key: {$key}\r\n"
            . "Sec-WebSocket-Version: 13\r\n\r\n";

        $isConnectionCallbackTriggered = false;

        $this->server->onClientConnect(function (ClientInterface $client) use (&$isConnectionCallbackTriggered): void {
            $isConnectionCallbackTriggered = true;
        });

        $this->startServer();
        $serverResponse = $this->doHandshake($httpRequest);

        $this->checkConnectionState(false);
        $this->assertFalse($isConnectionCallbackTriggered);

        $this->assertSame(0, $this->server->online);
        $this->assertStringStartsWith("HTTP/1.1 400 Bad Request", $serverResponse);
    }

    public function testHandshakeWithErrorResponse(): void
    {
        $isConnectionCallbackTriggered = false;

        $this->server->onHandshake(function (ClientInterface $client, RequestInterface $request): bool {
            $client->error(ClientError::FORBIDDEN);
            return false;
        });
        $this->server->onClientConnect(function (ClientInterface $client) use (&$isConnectionCallbackTriggered): void {
            $isConnectionCallbackTriggered = true;
        });

        $this->startServer();
        $serverResponse = $this->doHandshake();

        $this->checkConnectionState(false);
        $this->assertFalse($isConnectionCallbackTriggered);

        $this->assertSame(0, $this->server->online);
        $this->assertStringStartsWith("HTTP/1.1 403 Forbidden", $serverResponse);
    }

    public function testHandshakeWithRedirectResponse(): void
    {
        $redirectionLink = 'https://example.com';
        $isConnectionCallbackTriggered = false;

        $this->server->onHandshake(function (ClientInterface $client, RequestInterface $request) use ($redirectionLink): bool {
            $client->redirect(Redirection::MOVED_PERMANENTLY, $redirectionLink);
            return false;
        });
        $this->server->onClientConnect(function (ClientInterface $client) use (&$isConnectionCallbackTriggered): void {
            $isConnectionCallbackTriggered = true;
        });

        $this->startServer();
        $serverResponse = $this->doHandshake();

        $this->checkConnectionState(false);
        $this->assertFalse($isConnectionCallbackTriggered);

        $this->assertSame(0, $this->server->online);
        $this->assertStringStartsWith("HTTP/1.1 301 Moved Permanently", $serverResponse);
        $this->assertStringContainsString("Location: {$redirectionLink}", $serverResponse);
    }

    public static function messageProvider(): array
    {
        $randomBytes = random_bytes(6);

        return [
            'valid text message'        => [
                [self::buildTestFrame(isFinal: true, opcode: Opcode::TEXT, payload: 'hello')],
                true,
                false,
                'hello'
            ],
            'valid binary message'      => [
                [self::buildTestFrame(isFinal: true, opcode: Opcode::BINARY, payload: $randomBytes)],
                true,
                true,
                $randomBytes
            ],
            'valid fragmented message'  => [
                [
                    self::buildTestFrame(isFinal: false, opcode: Opcode::TEXT, payload: 'hello,'),
                    self::buildTestFrame(isFinal: false, opcode: Opcode::CONTINUATION, payload: ' how'),
                    self::buildTestFrame(isFinal: false, opcode: Opcode::CONTINUATION, payload: ' are'),
                    self::buildTestFrame(isFinal: true, opcode: Opcode::CONTINUATION, payload: ' you?'),
                ],
                true,
                false,
                'hello, how are you?'
            ],
            'invalid message'           => [
                [
                    self::buildTestFrame(isFinal: false, opcode: Opcode::TEXT, payload: 'invalid'),
                    self::buildTestFrame(isFinal: false, opcode: Opcode::TEXT, payload: ' message'),
                ],
                false,
                null,
                null
            ],
        ];
    }

    /**
     * @param string[] $clientFrames
     */
    #[DataProvider('messageProvider')]
    public function testMessageProcessing(
        array $clientFrames,
        bool $shouldPass,
        ?bool $isBinaryExpected,
        ?string $expectedPayload
    ): void {
        $serverReplyPayload = 'Hello! Nice to see you!';

        $isMessageReceived = false;
        $isMessageBinary = null;
        $messagePayload = null;

        $this->server->onMessageReceive(function (ClientInterface $client, MessageInterface $message) use (
            $serverReplyPayload,
            &$isMessageReceived,
            &$isMessageBinary,
            &$messagePayload,
        ): void {
            $isMessageReceived = true;
            $isMessageBinary = $message->isBinary;
            $messagePayload = $message->payload;

            $client->send($serverReplyPayload, isBinary: false);
        });

        $this->startServer();
        $this->doHandshake();

        foreach ($clientFrames as $clientFrame) {
            $this->writeToClientStream($clientFrame);
        }

        if ($shouldPass) {
            $this->awaitState(function () use (&$isMessageReceived) {
                return $isMessageReceived;
            });

            $this->assertSame($isBinaryExpected, $isMessageBinary);
            $this->assertEquals($expectedPayload, $messagePayload);

            $serverResponse = $this->receiveFrameFromServer(2 + strlen($serverReplyPayload));

            $expectedTextFrame = $this->buildTestFrame(isFinal: true, opcode: Opcode::TEXT, payload: $serverReplyPayload, isMasked: false);
            $this->assertSame($expectedTextFrame, $serverResponse, 'Server response frame mismatch.');
        } else {
            $serverResponse = '';
            $this->awaitState(
                function () use (&$serverResponse) {
                    $serverResponse .= $this->readFromClientStream();
                    return feof(self::$clientStream);
                },
                message: 'Server did not close connection.'
            );

            $expectedCloseByte = pack('C', 0b10000000 | Opcode::CLOSE->value);
            $this->assertStringStartsWith(
                $expectedCloseByte,
                $serverResponse,
                'Close frame is not presented in the server response.'
            );
        }
    }

    public function testPingFrameProcessing(): void
    {
        $this->startServer();
        $this->doHandshake();

        $pingPayload = random_bytes(16);
        $clientPingFrame = $this->buildTestFrame(isFinal: true, opcode: Opcode::PING, payload: $pingPayload, isMasked: true);

        $this->writeToClientStream($clientPingFrame);

        $serverResponseFrame = $this->receiveFrameFromServer(2 + strlen($pingPayload));
        $expectedPongFrame = $this->buildTestFrame(isFinal: true, opcode: Opcode::PONG, payload: $pingPayload, isMasked: false);

        $this->assertEquals($expectedPongFrame, $serverResponseFrame);
    }

    public function testPongFrameProcessing(): void
    {
        $this->startServer();
        $this->doHandshake();

        $this->assertSame(1, $this->server->online);
        $this->server->mockedTime += Server::INTERVAL_PING / 1000.0 + 0.1;

        $serverPingPayloadLength = 16;
        $serverPingFrame = $this->receiveFrameFromServer(2 + $serverPingPayloadLength);

        $pingPayload = substr($serverPingFrame, 2);

        $expectedPingFrame = $this->buildTestFrame(isFinal: true, opcode: Opcode::PING, payload: $pingPayload, isMasked: false);
        $this->assertEquals($expectedPingFrame, $serverPingFrame);

        $clientPongFrame = $this->buildTestFrame(isFinal: true, opcode: Opcode::PONG, payload: $pingPayload, isMasked: true);
        $this->writeToClientStream($clientPongFrame);

        $this->server->mockedTime += Client::TIMEOUT_PING_RESPONSE / 1000.0 + 0.1;
        $this->server->tick();

        $this->checkConnectionState(true);
    }

    public function testCloseFrameProcessing(): void
    {
        $isDisconnectionCallbackTriggered = false;

        $this->server->onClientDisconnect(function (ClientInterface $client) use (&$isDisconnectionCallbackTriggered): void {
            $isDisconnectionCallbackTriggered = true;
        });

        $this->startServer();
        $this->doHandshake();

        $closePayload = pack('n', CloseCode::NORMAL_CLOSURE->value) . "Goodbye";

        $clientCloseFrame = $this->buildTestFrame(isFinal: true, opcode: Opcode::CLOSE, payload: $closePayload, isMasked: true);
        $this->writeToClientStream($clientCloseFrame);

        $serverResponseFrame = $this->receiveFrameFromServer(2 + strlen($closePayload));
        $this->checkConnectionState(false);
        $this->assertTrue($isDisconnectionCallbackTriggered);

        $expectedCloseFrame = $this->buildTestFrame(isFinal: true, opcode: Opcode::CLOSE, payload: $closePayload, isMasked: false);
        $this->assertEquals($expectedCloseFrame, $serverResponseFrame);
    }

    public function testCloseFrameWithEmptyPayload(): void
    {
        $this->startServer();
        $this->doHandshake();

        $clientCloseFrame = $this->buildTestFrame(isFinal: true, opcode: Opcode::CLOSE, payload: '', isMasked: true);
        $this->writeToClientStream($clientCloseFrame);

        $reason = CloseCode::NORMAL_CLOSURE->getDescription();
        $serverResponseFrame = $this->receiveFrameFromServer(2 + strlen($reason));

        $expectedCloseFrame = $this->buildTestFrame(
            isFinal: true,
            opcode: Opcode::CLOSE,
            payload: pack('n', CloseCode::NORMAL_CLOSURE->value) . $reason,
            isMasked: false
        );
        $this->assertSame($expectedCloseFrame, $serverResponseFrame);
    }

    public function testCloseFrameWithSingleBytePayload(): void
    {
        $this->startServer();
        $this->doHandshake();

        $clientCloseFrame = $this->buildTestFrame(isFinal: true, opcode: Opcode::CLOSE, payload: "\x03", isMasked: true);
        $this->writeToClientStream($clientCloseFrame);

        $reason = CloseCode::PROTOCOL_ERROR->getDescription();
        $serverResponseFrame = $this->receiveFrameFromServer(2 + strlen($reason));

        $expectedCloseFrame = $this->buildTestFrame(
            isFinal: true,
            opcode: Opcode::CLOSE,
            payload: pack('n', CloseCode::PROTOCOL_ERROR->value) . $reason,
            isMasked: false
        );
        $this->assertSame($expectedCloseFrame, $serverResponseFrame);
    }

    public function testTickBeforeSetupDoesNotThrow(): void
    {
        $this->server->tick();

        $this->assertNull($this->server->getSocketName());
    }

    public function testGetSocketNameReturnsNullForNonSocketStream(): void
    {
        $stream = fopen('php://memory', 'r+');
        $this->assertIsResource($stream);

        $this->assertNull($this->server->getSocketName($stream));
        fclose($stream);
    }

    public function testUnexpectedClientDisconnection(): void
    {
        $isDisconnectionCallbackTriggered = false;

        $this->server->onClientDisconnect(function (ClientInterface $client) use (&$isDisconnectionCallbackTriggered): void {
            $isDisconnectionCallbackTriggered = true;
        });

        $this->startServer();
        $this->doHandshake();

        $this->assertSame(1, $this->server->online);
        fclose(self::$clientStream);

        $this->awaitState(fn() => $this->server->online === 0);
        $this->assertTrue($isDisconnectionCallbackTriggered);
    }

    public function testCustomTimerExecution(): void
    {
        $timerDelay = 400;
        $timerExecutedCount = 0;

        $this->server->setTimer(function () use (&$timerExecutedCount): void {
            $timerExecutedCount++;
        }, $timerDelay, isPeriodic: true);

        $this->startServer();

        for ($i = 0; $i < 3; $i++) {
            $this->server->tick();
            $this->assertSame($i, $timerExecutedCount);

            $this->server->mockedTime += $timerDelay / 1000.0 + 0.1;
        }
    }

    public function testUdpListenerReceivesAndResponds(): void
    {
        $replyMessage = 'Packet processed!';

        $receivedPeer = '';
        $receivedPayload = '';

        $listenerId = $this->server->listenUdp('127.0.0.1', 0, function (DatagramInterface $datagram) use (&$receivedPeer, &$receivedPayload, $replyMessage): void {
            $receivedPeer = $datagram->peer;
            $receivedPayload = $datagram->payload;

            $datagram->respond($replyMessage);
        });

        $this->startServer();

        $udpSocketName = $this->server->getUdpSocketName($listenerId);
        $this->assertIsString($udpSocketName);

        $udpClientStream = stream_socket_client("udp://{$udpSocketName}", $errno, $errstr);
        $this->assertIsResource($udpClientStream, "Failed to create UDP client socket: {$errstr}.");

        stream_set_blocking($udpClientStream, false);

        $testData = 'Hello, world!';
        fwrite($udpClientStream, $testData);

        $this->awaitState(function () use (&$receivedPayload) {
            return $receivedPayload !== '';
        }, message: 'Server failed to receive UDP packet.');

        $this->assertSame($testData, $receivedPayload, 'Captured packet payload does not match the sent message.');
        $this->assertStringStartsWith('127.0.0.1', $receivedPeer, 'Sender peer IP should match the local host.');

        $clientResponse = $this->readFromUdpStream($udpClientStream, 1024);
        fclose($udpClientStream);

        $this->assertSame($replyMessage, $clientResponse, 'Client did not receive the expected response from the packet context.');

        $this->server->closeUdp($listenerId);
    }

    /////////////////////////////////

    #[RequiresPhpExtension('openssl')]
    public function testEncryptionThrowsWhenCertificatePathsAreMissing(): void
    {
        $this->expectException(\Exception::class);
        $this->expectExceptionMessage('You must provide SSL/TLS certificate files to enable encryption');

        $this->server->encryption(true);
    }

    public function testEncryptionThrowsWhenOpenSslExtensionIsMissing(): void
    {
        if (extension_loaded('openssl')) {
            $this->markTestSkipped('The openssl extension is loaded.');
        }

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage("The 'openssl' PHP extension is required to enable SSL/TLS encryption");

        $this->server->encryption(true, 'path/to/cert.crt', 'path/to/cert.key');
    }

    public function testEncryptionThrowsWhenServerIsAlreadyInitialized(): void
    {
        $this->startServer();

        $this->expectException(\Exception::class);
        $this->expectExceptionMessage('Websocket server is already initialized');

        $this->server->encryption(false);
    }

    /////////////////////////////////

    #[RequiresPhpExtension('zlib')]
    public function testCompressedMessageEndToEnd(): void
    {
        $this->server->compression(true, level: 6, minLength: 32);

        $receivedPayload = null;
        $serverReply = str_repeat('Compressed server reply! ', 10);

        $this->server->onMessageReceive(function (ClientInterface $client, MessageInterface $message) use (&$receivedPayload, $serverReply): void {
            $receivedPayload = $message->payload;
            $client->send($serverReply);
        });

        $this->startServer();

        $key = base64_encode(random_bytes(16));
        $httpRequest = "GET / HTTP/1.1\r\n"
            . "Host: localhost\r\n"
            . "Upgrade: websocket\r\n"
            . "Connection: Upgrade\r\n"
            . "Sec-WebSocket-Key: {$key}\r\n"
            . "Sec-WebSocket-Version: 13\r\n"
            . "Sec-WebSocket-Extensions: permessage-deflate\r\n\r\n";

        $serverResponse = $this->doHandshake($httpRequest);
        $this->assertStringContainsString("Sec-WebSocket-Extensions: permessage-deflate\r\n", $serverResponse);

        // Simulate client compressing a message and splitting into 2 fragments
        $clientText = str_repeat('Hello compressed WebSocket server! ', 15);
        $deflate = deflate_init(ZLIB_ENCODING_RAW);
        $compressed = substr(deflate_add($deflate, $clientText, ZLIB_SYNC_FLUSH), 0, -4);

        $half = (int)(strlen($compressed) / 2);
        $part1 = substr($compressed, 0, $half);
        $part2 = substr($compressed, $half);

        // First frame: FIN=0, RSV1=1, TEXT
        $frame1 = self::buildTestFrame(isFinal: false, opcode: Opcode::TEXT, payload: $part1, isMasked: true);
        $frame1[0] = pack('C', ord($frame1[0]) | 0b01000000);

        // Second frame: FIN=1, RSV1=0, CONTINUATION
        $frame2 = self::buildTestFrame(isFinal: true, opcode: Opcode::CONTINUATION, payload: $part2, isMasked: true);

        $this->writeToClientStream($frame1 . $frame2);

        $this->awaitState(function () use (&$receivedPayload) {
            return $receivedPayload !== null;
        });
        $this->assertSame($clientText, $receivedPayload);

        // Read compressed response from server
        $rawReply = '';
        $this->awaitState(function () use (&$rawReply) {
            $rawReply .= $this->readFromClientStream();
            return strlen($rawReply) > 2;
        });

        // Verify RSV1 bit is set on server reply frame
        $this->assertSame(0b01000000, ord($rawReply[0]) & 0b01000000);

        $compressedReply = substr($rawReply, 2);
        $inflate = inflate_init(ZLIB_ENCODING_RAW);
        $decompressedReply = inflate_add($inflate, $compressedReply . "\x00\x00\xff\xff", ZLIB_SYNC_FLUSH);

        $this->assertSame($serverReply, $decompressedReply);
    }

    #[RequiresPhpExtension('zlib')]
    public function testCompressionConfigurationValidation(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Compression level must be between -1 and 9');

        $this->server->compression(true, level: 15);
    }

    public function testCompressionThrowsWhenZlibExtensionIsMissing(): void
    {
        if (extension_loaded('zlib')) {
            $this->markTestSkipped('The zlib extension is loaded.');
        }

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage("The 'zlib' PHP extension is required to enable WebSocket compression");

        $this->server->compression(true);
    }
}
