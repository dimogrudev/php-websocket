<?php

declare(strict_types=1);

namespace WebSocket;

use WebSocket\Contract\ClientInterface;
use WebSocket\Contract\DatagramInterface;
use WebSocket\Contract\MessageInterface;
use WebSocket\Contract\RequestInterface;
use WebSocket\Domain\Registry\Event;
use WebSocket\Infrastructure\Connection;
use WebSocket\Infrastructure\Http\HandshakeParser;
use WebSocket\Infrastructure\Http\Registry\ClientError;
use WebSocket\Infrastructure\Network\UDPListener;
use WebSocket\Infrastructure\Timer;
use WebSocket\Protocol\FrameParser;
use WebSocket\Protocol\Registry\CloseCode;

/**
 * Represents main server class.
 */
class Server
{
    const int INTERVAL_CHECK_TIMEOUTS   = 2000;
    const int INTERVAL_PING             = 20000;

    /////////////////////////////////

    /** @var HandshakeParser $handshakeParser Handshake request parser service. */
    protected readonly HandshakeParser $handshakeParser;
    /** @var FrameParser $frameParser Frame parser service. */
    protected readonly FrameParser $frameParser;

    /** @var resource $stream Server stream. */
    private mixed $stream;
    /** @var resource|null $sslContext Server stream context. */
    private mixed $sslContext           = null;

    /** @var bool $isRunning Whether server is running. */
    private(set) bool $isRunning        = false;
    /** @var bool $isShuttingDown Whether server is in process of shutting down. */
    private(set) bool $isShuttingDown   = false;
    /** @var float $startedAt Start timestamp. */
    private float $startedAt;

    /** @var int $uptime Server uptime. */
    public int $uptime {
        get {
            if (isset($this->startedAt)) {
                return (int)floor($this->getCurrentTime() - $this->startedAt);
            }
            return 0;
        }
    }

    /** @var bool $isCompressionEnabled Whether permessage-deflate compression is enabled. */
    private bool $isCompressionEnabled = false;
    /** @var int $compressionLevel Compression level (-1..9). */
    private int $compressionLevel = -1;
    /** @var int $compressionMinLength Minimum payload size (in bytes) required to trigger compression. */
    private int $compressionMinLength = 128;

    /** @var array<int, Client> $clients All current clients. */
    private array $clients              = [];
    /** @var int $online Number of clients online. */
    private(set) int $online            = 0;

    /** @var array<int, \Closure> $callbacks Server callbacks. */
    private array $callbacks            = [];
    /** @var Timer[] $timers Server timers. */
    private array $timers               = [];

    /** @var UDPListener[] $udpListeners UDP listeners. */
    private array $udpListeners         = [];
    /** @var array<int, UDPListener> $udpStreamMap Map of stream resource IDs to their respective UDP listeners. */
    private array $udpStreamMap         = [];

    /////////////////////////////////

    /**
     * @param string $host Websocket server host.
     * @param int $port Websocket server port.
     * @param int $maxFrameBufferSize Maximum size of fragmentation buffer.
     * @param int $maxChunksPerFrame Maximum amount of data chunks per frame.
     * @param int $maxChunkLength Maximum size (in bytes) of each chunk.
     * @param int $eventLoopTimeout Event loop timeout (in milliseconds).
     */
    public function __construct(
        private readonly string $host,
        private readonly int $port,
        private readonly int $maxFrameBufferSize = 8,
        private readonly int $maxChunksPerFrame = 8,
        private readonly int $maxChunkLength = 1024,
        private readonly int $eventLoopTimeout = 50
    ) {
        $this->handshakeParser = new HandshakeParser;
        $this->frameParser = new FrameParser($maxChunksPerFrame * $maxChunkLength);

        $this->setInternalTimers();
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
     * Creates client instance.
     * @param Connection $connection Connection stream wrapper.
     * @param string $ipAddr Client IP address.
     * @return Client Returns configured client instance.
     */
    protected function createClient(Connection $connection, string $ipAddr): Client
    {
        $maxMessageLength = $this->maxFrameBufferSize * ($this->maxChunksPerFrame * $this->maxChunkLength);

        return new Client(
            $this->handshakeParser,
            $this->frameParser,
            $connection,
            $ipAddr,
            $this->maxFrameBufferSize,
            $maxMessageLength
        );
    }

    /**
     * Toggles SSL/TLS encryption.
     * @param bool $isEnabled **TRUE** to enable, **FALSE** to disable.
     * @param string|null $crtPath Path to **.crt** certificate file.
     * @param string|null $keyPath Path to **.key** certificate file.
     * @return void
     * @throws \Exception If server is already initialized or certificate files are missing.
     * @throws \RuntimeException If 'openssl' extension is not available.
     */
    public function encryption(bool $isEnabled, ?string $crtPath = null, ?string $keyPath = null): void
    {
        if (isset($this->stream)) {
            throw new \Exception("Websocket server is already initialized");
        }
        if ($isEnabled) {
            if (!extension_loaded('openssl')) {
                throw new \RuntimeException("The 'openssl' PHP extension is required to enable SSL/TLS encryption");
            }
            if ($crtPath === null || $keyPath === null) {
                throw new \Exception("You must provide SSL/TLS certificate files to enable encryption");
            }

            $this->sslContext = stream_context_create(['ssl' => [
                'local_cert'            => $crtPath,
                'local_pk'              => $keyPath,
                'disable_compression'   => true,
                'verify_peer'           => false,
            ]]);
        } else {
            $this->sslContext = null;
        }
    }

    /**
     * Toggles permessage-deflate compression (RFC 7692).
     * @param bool $isEnabled **TRUE** to enable, **FALSE** to disable.
     * @param int $level Compression level (-1 for default, 0 for no compression, 1..9 for fastest..best).
     * @param int $minLength Minimum payload size (in bytes) to trigger compression (0 to compress all non-empty messages).
     * @return void
     * @throws \Exception If server is already initialized.
     * @throws \RuntimeException If 'zlib' extension is not available.
     * @throws \InvalidArgumentException If compression level or minimum length is out of valid range.
     */
    public function compression(bool $isEnabled, int $level = -1, int $minLength = 128): void
    {
        if (isset($this->stream)) {
            throw new \Exception("Websocket server is already initialized");
        }
        if ($isEnabled) {
            if (!function_exists('deflate_init') || !function_exists('inflate_init')) {
                throw new \RuntimeException("The 'zlib' PHP extension is required to enable WebSocket compression");
            }
            if ($level < -1 || $level > 9) {
                throw new \InvalidArgumentException("Compression level must be between -1 and 9");
            }
            if ($minLength < 0) {
                throw new \InvalidArgumentException("Minimum compression length must be greater than or equal to 0");
            }

            $this->isCompressionEnabled = true;
            $this->compressionLevel = $level;
            $this->compressionMinLength = $minLength;
        } else {
            $this->isCompressionEnabled = false;
        }
    }

    /**
     * Starts server.
     * @return void
     */
    public function start(): void
    {
        if (!isset($this->stream)) {
            $serverStream = $this->createServerStream();
            $this->setup($serverStream);
        }

        $this->isRunning = true;
        $this->startedAt = $this->getCurrentTime();

        while ($this->isRunning) {
            $this->tick();
        }

        $this->shutdown();
    }

    /**
     * Initializes server using provided stream resource.
     * @param resource $stream Stream resource.
     * @return void
     */
    public function setup(mixed $stream): void
    {
        if (isset($this->stream)) {
            throw new \Exception("Websocket server is already initialized");
        }
        if (!is_resource($stream)) {
            throw new \InvalidArgumentException("Invalid stream resource provided");
        }
        if (!@stream_set_blocking($stream, false)) {
            @fclose($stream);
            throw new \Exception("Failed to set non-blocking mode on server socket");
        }

        $this->stream = $stream;

        $this->startAllUdpListeners();
        $this->triggerCallback(Event::SERVER_START);
    }

    /**
     * Stops server.
     * @return void
     */
    public function stop(): void
    {
        $this->isRunning = false;
    }

    /**
     * Resets server internal state and parameters to their default values.
     * @return void
     */
    public function reset(): void
    {
        unset($this->stream);

        $this->clients = [];
        $this->online = 0;

        $this->stopAllUdpListeners();
        $this->triggerCallback(Event::SERVER_STOP);
    }

    /**
     * Executes single iteration of server's event loop.
     * @return void
     */
    public function tick(): void
    {
        $loopTimeoutMicro = $this->eventLoopTimeout * 1000;

        $read = $this->getReadableStreams();
        $write = $this->getWritableStreams();
        $except = null;

        if ($read || $write) {
            $result = @stream_select($read, $write, $except, 0, $loopTimeoutMicro);
        } else {
            usleep($loopTimeoutMicro);
            $result = 0;
        }

        if ($result > 0) {
            foreach ($read as $changingStream) {
                if ($changingStream === $this->stream) {
                    $this->acceptIncomingStream();
                } elseif (!$this->handleUdpStream($changingStream)) {
                    $streamId = get_resource_id($changingStream);

                    if (isset($this->clients[$streamId])) {
                        $client = $this->clients[$streamId];

                        if ($client->pull()) {
                            $this->processClient($client);
                        }
                        if (!$client->isConnected) {
                            $this->removeClient($client);
                        }
                    }
                }
            }

            foreach ($write as $changingStream) {
                $streamId = get_resource_id($changingStream);

                if (isset($this->clients[$streamId])) {
                    $client = $this->clients[$streamId];
                    $client->push();

                    if (!$client->isConnected) {
                        $this->removeClient($client);
                    }
                }
            }
        }

        $this->checkTimers();
    }

    /**
     * Gets actual socket name (IP and port) for the server or a specific stream.
     * @param resource|null $stream Explicit stream resource to check (optional).
     * @return string|null Returns socket name string or **NULL** on failure.
     */
    public function getSocketName(mixed $stream = null): ?string
    {
        $targetStream = $stream ?? $this->stream ?? null;

        if (isset($targetStream) && is_resource($targetStream)) {
            $socketName = @stream_socket_get_name($targetStream, remote: false);
            return $socketName === false ? null : $socketName;
        }
        return null;
    }

    /////////////////////////////////

    /**
     * Creates server socket stream.
     * @return resource Returns stream resource.
     */
    private function createServerStream(): mixed
    {
        if ($this->sslContext !== null) {
            $stream = @stream_socket_server("tls://{$this->host}:{$this->port}", $errno, $errstr, context: $this->sslContext);
        } else {
            $stream = @stream_socket_server("tcp://{$this->host}:{$this->port}", $errno, $errstr);
        }

        if (!is_resource($stream)) {
            throw new \Exception("Socket initialization error: (#$errno) {$errstr}");
        }
        return $stream;
    }

    /**
     * Shuts down server.
     * @return void
     */
    private function shutdown(): void
    {
        $this->isShuttingDown = true;

        $this->closeConnections();
        $this->reset();

        $this->isShuttingDown = false;
        unset($this->startedAt);
    }

    /**
     * Closes all active client connections and shuts down server socket stream.
     * @return void
     */
    private function closeConnections(): void
    {
        $disconnected = [];

        foreach ($this->clients as $client) {
            $client->disconnect(CloseCode::GOING_AWAY, forceClose: true);

            if (!$client->isConnected) {
                $disconnected[] = $client;
            }
        }

        foreach ($disconnected as $client) {
            $this->removeClient($client);
        }

        while ($this->clients) {
            $this->tick();
        }

        $this->closeStream($this->stream);
    }

    /**
     * Shuts down socket stream.
     * @param resource $stream Stream resource.
     * @return void
     */
    private function closeStream(mixed $stream): void
    {
        @stream_socket_shutdown($stream, STREAM_SHUT_RDWR);
        @fclose($stream);
    }

    /**
     * Accepts incoming stream.
     * @return bool Returns **TRUE** on success or **FALSE** otherwise.
     */
    private function acceptIncomingStream(): bool
    {
        $incomingStream = @stream_socket_accept($this->stream, 0);

        if (is_resource($incomingStream)) {
            if (!@stream_set_blocking($incomingStream, false)) {
                $this->closeStream($incomingStream);
                return false;
            }

            $streamId = get_resource_id($incomingStream);
            $ipAddr = Client::extractIp($incomingStream);

            if ($ipAddr === null) {
                $this->closeStream($incomingStream);
                return false;
            }

            $connection = new Connection(
                $incomingStream,
                $this->sslContext !== null,
                $this->maxChunksPerFrame,
                $this->maxChunkLength
            );

            $this->clients[$streamId] = $this->createClient($connection, $ipAddr);
            return true;
        }

        return false;
    }

    /**
     * Processes client's state and incoming data.
     * @param Client $client Client instance.
     * @return void
     */
    private function processClient(Client $client): void
    {
        if (!$client->isHandshakePerformed) {
            if ($request = $client->receiveRequest()) {
                if ($this->triggerCallback(Event::HANDSHAKE, [$client, $request])) {
                    if ($client->isRequestDenied) {
                        return;
                    }

                    $secKey = $request->header('sec-websocket-key');
                    if ($secKey === null) {
                        $client->error(ClientError::BAD_REQUEST);
                        return;
                    }

                    $this->online++;
                    $client->acceptRequest();

                    $client->performHandshake(
                        $secKey,
                        $request->header('sec-websocket-extensions'),
                        $this->isCompressionEnabled,
                        $this->compressionLevel,
                        $this->compressionMinLength
                    );
                    $this->triggerCallback(Event::CLIENT_CONNECT, [$client]);
                } else {
                    $client->error(ClientError::FORBIDDEN);
                }
            }
        } else {
            while ($message = $client->handleIncomingData()) {
                $this->triggerCallback(Event::MESSAGE_RECEIVE, [$client, $message]);
            }
        }
    }

    /**
     * Removes disconnected client.
     * @param Client $client Client instance.
     * @return void
     */
    private function removeClient(Client $client): void
    {
        if ($client->isRequestAccepted) {
            $this->online--;
            $this->triggerCallback(Event::CLIENT_DISCONNECT, [$client]);
        }

        unset($this->clients[$client->id]);
    }

    /**
     * Gets all active streams, including server stream.
     * @return array<int, resource> Returns active streams.
     */
    private function getReadableStreams(): array
    {
        $streams = [];

        if (!$this->isShuttingDown && isset($this->stream)) {
            $streams[] = $this->stream;
        }

        foreach ($this->clients as $client) {
            if ($client->isConnected) {
                $streams[] = $client->stream;
            }
        }
        foreach ($this->udpListeners as $listener) {
            if (isset($listener->stream)) {
                $streams[] = $listener->stream;
            }
        }

        return $streams;
    }

    /**
     * Gets all streams that have pending data in their write buffers.
     * @return array<int, resource> Returns streams ready for a write operation.
     */
    private function getWritableStreams(): array
    {
        $streams = [];

        foreach ($this->clients as $client) {
            if ($client->isConnected && $client->hasDataToWrite) {
                $streams[] = $client->stream;
            }
        }

        return $streams;
    }

    /**
     * Gets all clients connected to server.
     * @return array<int, Client> Returns connected clients.
     */
    public function getClients(): array
    {
        $clients = [];

        foreach ($this->clients as $client) {
            if ($client->isConnected && $client->isHandshakePerformed) {
                $clients[] = $client;
            }
        }

        return $clients;
    }

    ///////////// TIMERS ////////////

    /**
     * Creates server timer.
     * @param (\Closure(): void) $function Callback function.
     * @param int $delay Timer delay (in milliseconds).
     * @param bool $isPeriodic Whether timer repeats.
     * @return int Returns timer ID.
     */
    public function setTimer(\Closure $function, int $delay, bool $isPeriodic = false): int
    {
        $microtime = $this->getCurrentTime();

        $this->timers[] = new Timer($function, $delay, $isPeriodic, $microtime);
        return array_key_last($this->timers);
    }

    /**
     * Cancels server timer.
     * @param int $timerId Timer ID.
     * @return void
     */
    public function clearTimer(int $timerId): void
    {
        if (isset($this->timers[$timerId])) {
            unset($this->timers[$timerId]);
        }
    }

    /**
     * Checks server timers.
     * @return void
     */
    private function checkTimers(): void
    {
        $microtime = $this->getCurrentTime();

        foreach ($this->timers as $timerId => $timer) {
            if ($timer->tick($microtime)) {
                if (!$timer->isEnabled) {
                    unset($this->timers[$timerId]);
                }
            }
        }
    }

    /**
     * Create internal timers.
     * @return void
     */
    private function setInternalTimers(): void
    {
        $this->setTimer(function (): void {
            $microtime = $this->getCurrentTime();

            foreach ($this->clients as $client) {
                if (!$client->isConnected || !$client->checkTimeouts($microtime)) {
                    $this->removeClient($client);
                }
            }
        }, self::INTERVAL_CHECK_TIMEOUTS, true);

        $this->setTimer(function (): void {
            foreach ($this->clients as $client) {
                if ($client->isConnected && $client->isHandshakePerformed) {
                    $client->ping();
                }
            }
        }, self::INTERVAL_PING, true);
    }

    /////////// UDP SOCKET //////////

    /**
     * Registers UDP listener.
     * @param string $host Host to listen on.
     * @param int $port Port to listen on.
     * @param (\Closure(DatagramInterface): void) $function Callback executed when valid packet is received.
     * @param int $maxPacketLength Maximum buffer length (in bytes) for receiving single UDP datagram.
     * @return int Returns UDP listener ID.
     */
    public function listenUdp(string $host, int $port, \Closure $function, int $maxPacketLength = 1024): int
    {
        $listener = new UDPListener($host, $port, $function, $maxPacketLength);

        if (isset($this->stream)) {
            $listener->start();

            if (isset($listener->stream)) {
                $streamId = get_resource_id($listener->stream);
                $this->udpStreamMap[$streamId] = $listener;
            }
        }

        $this->udpListeners[] = $listener;
        return array_key_last($this->udpListeners);
    }

    /**
     * Unregisters UDP listener.
     * @param int $listenerId UDP listener ID.
     * @return void
     */
    public function closeUdp(int $listenerId): void
    {
        if (isset($this->udpListeners[$listenerId])) {
            $listener = $this->udpListeners[$listenerId];

            if (isset($listener->stream)) {
                $streamId = get_resource_id($listener->stream);
                unset($this->udpStreamMap[$streamId]);
            }
            $listener->stop();

            unset($this->udpListeners[$listenerId]);
        }
    }

    /**
     * Gets local socket name for specific registered UDP listener.
     * @param int $listenerId UDP listener ID.
     * @return string|null Returns socket name string if UDP listener is initialized or **NULL** otherwise.
     */
    public function getUdpSocketName(int $listenerId): ?string
    {
        if (isset($this->udpListeners[$listenerId])) {
            return $this->udpListeners[$listenerId]->getSocketName();
        }
        return null;
    }

    /**
     * Checks if stream belongs to any registered UDP listener and handles it.
     * @param resource $stream Stream resource to check.
     * @return bool Returns **TRUE** if UDP listener handled the stream or **FALSE** otherwise.
     */
    private function handleUdpStream(mixed $stream): bool
    {
        $streamId = get_resource_id($stream);

        if (isset($this->udpStreamMap[$streamId])) {
            $listener = $this->udpStreamMap[$streamId];
            return $listener->handleIfActive($stream);
        }
        return false;
    }

    /**
     * Starts all registered UDP listeners.
     * @return void
     */
    private function startAllUdpListeners(): void
    {
        $this->udpStreamMap = [];

        foreach ($this->udpListeners as $listener) {
            $listener->start();

            if (isset($listener->stream)) {
                $streamId = get_resource_id($listener->stream);
                $this->udpStreamMap[$streamId] = $listener;
            }
        }
    }

    /**
     * Stops all registered UDP listeners.
     * @return void
     */
    private function stopAllUdpListeners(): void
    {
        foreach ($this->udpListeners as $listener) {
            $listener->stop();
        }

        $this->udpStreamMap = [];
    }

    /////////// CALLBACKS ///////////

    /**
     * Registers server callback.
     * @param Event $event Callback event.
     * @param \Closure|null $function Callback function or **NULL** to delete callback.
     * @return void
     */
    private function on(Event $event, ?\Closure $function): void
    {
        if ($function) {
            $this->callbacks[$event->value] = $function;
        } elseif (isset($this->callbacks[$event->value])) {
            unset($this->callbacks[$event->value]);
        }
    }

    /**
     * Triggers server callback.
     * @param Event $event Callback event.
     * @param array $args Callback arguments.
     * @return string|float|int|bool Returns callback result.
     */
    private function triggerCallback(Event $event, array $args = []): string|float|int|bool
    {
        if (isset($this->callbacks[$event->value])) {
            $result = $this->callbacks[$event->value](...$args);
            return $result ?? true;
        }
        return true;
    }

    /**
     * Registers server callback triggered on server start.
     * @param (\Closure(): void)|null $function Callback function.
     * @return void
     */
    public function onServerStart(?\Closure $function): void
    {
        $this->on(Event::SERVER_START, $function);
    }

    /**
     * Registers server callback triggered on server stop.
     * @param (\Closure(): void)|null $function Callback function.
     * @return void
     */
    public function onServerStop(?\Closure $function): void
    {
        $this->on(Event::SERVER_STOP, $function);
    }

    /**
     * Registers server callback triggered on handshake request.
     * @param (\Closure(ClientInterface, RequestInterface): bool)|null $function Callback function.
     * @return void
     */
    public function onHandshake(?\Closure $function): void
    {
        $this->on(Event::HANDSHAKE, $function);
    }

    /**
     * Registers server callback triggered on client connect.
     * @param (\Closure(ClientInterface): void)|null $function Callback function.
     * @return void
     */
    public function onClientConnect(?\Closure $function): void
    {
        $this->on(Event::CLIENT_CONNECT, $function);
    }

    /**
     * Registers server callback triggered on client disconnect.
     * @param (\Closure(ClientInterface): void)|null $function Callback function.
     * @return void
     */
    public function onClientDisconnect(?\Closure $function): void
    {
        $this->on(Event::CLIENT_DISCONNECT, $function);
    }

    /**
     * Registers server callback triggered on message receive.
     * @param (\Closure(ClientInterface, MessageInterface): void)|null $function Callback function.
     * @return void
     */
    public function onMessageReceive(?\Closure $function): void
    {
        $this->on(Event::MESSAGE_RECEIVE, $function);
    }
}
