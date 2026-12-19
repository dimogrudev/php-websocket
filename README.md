# PHP WebSocket Server

A zero-dependency native implementation of WebSocket server in PHP.

Lightweight and minimalistic.

## Features

* Strict adherence to [RFC 6455](https://datatracker.ietf.org/doc/html/rfc6455)
* Automatic HTTP Upgrade handshake compliant with [RFC 9110](https://datatracker.ietf.org/doc/html/rfc9110) and [RFC 9112](https://datatracker.ietf.org/doc/html/rfc9112)
* Per-message deflate compression support ([RFC 7692](https://datatracker.ietf.org/doc/html/rfc7692))
* SSL/TLS encryption support
* Binary and textual data message support, both sending and receiving
* Transparent reassembly of incoming fragmented messages
* Built-in handling for Ping, Pong, and Close control frames
* Non-blocking UDP datagram networking
* User-defined non-blocking timers
* Non-blocking I/O

## Requirements

* PHP 8.4 or higher (64-bit)
* `ext-mbstring`

### Optional

* `ext-openssl` *(required for SSL/TLS encryption)*
* `ext-zlib` *(required for `permessage-deflate` compression)*

> [!IMPORTANT]
> If you plan to run websockets on a shared hosting, note that most providers block ports for any third-party usage. A VPS or dedicated server is highly recommended.

## Installation

This library may be installed via [Composer](https://getcomposer.org/):

```bash
composer require dimogrudev/php-websocket
```

## Usage

```php
use WebSocket\Server;
use WebSocket\Contract\ClientInterface;
use WebSocket\Contract\RequestInterface;
use WebSocket\Contract\MessageInterface;

require 'vendor/autoload.php';

// Create an instance of the server class
// 0.0.0.0 is set as host to make the server reachable at all IPv4 addresses
$server = new Server('0.0.0.0', 8443);

// Handle incoming messages and respond to clients
$server->onMessageReceive(function (ClientInterface $client, MessageInterface $message): void {
    if ($message->isBinary) {
        echo "{$client->ipAddr} (#{$client->id}) sends binary message ({$message->length} bytes)\n";

        // Echo the binary message back to the client
        $client->send($message->payload, isBinary: true);
    } else {
        echo "{$client->ipAddr} (#{$client->id}) sends `{$message->payload}`\n";

        // Reply with a text message
        $client->send("Server received your message: {$message->payload}");
    }
});

$server->start();
```

### Encryption

SSL/TLS encryption (`wss://`) may be enabled via `encryption()` by providing paths to your certificate and private key files before starting the server (requires `ext-openssl`):

```php
// Enable SSL/TLS encryption and provide certificate files
$server->encryption(true, 'path/to/cert.crt', 'path/to/cert.key');
```

> [!TIP]
> Modern browsers block non-secure WebSocket connections (`ws://`) on secure websites (`https://`).
> For production, always use a valid SSL/TLS certificate (e.g., **Let's Encrypt**) or run the server behind a secure reverse proxy (like **Nginx**, **Caddy**, or **Traefik**) to handle SSL/TLS termination.

### Compression

Per-message compression ([RFC 7692](https://datatracker.ietf.org/doc/html/rfc7692)) may be enabled via `compression()` before starting the server (requires `ext-zlib`):

```php
// Enable compression with default settings (level: -1, minimum payload threshold: 128 bytes)
$server->compression(true);
```

> [!NOTE]
> Compression is negotiated per client during the HTTP Upgrade handshake. Clients that do not support `permessage-deflate` will seamlessly continue communicating without compression.

### UDP Networking

Non-blocking UDP datagram listeners may be registered via `listenUdp()` to receive and respond to raw UDP packets alongside WebSocket connections within the same event loop:

```php
use WebSocket\Contract\DatagramInterface;
```

```php
// Register a UDP listener to execute a function when a packet is received
// It provides listener ID which may be used for later cancellation
$listenerId = $server->listenUdp('127.0.0.1', 8600, function (DatagramInterface $packet): void {
    $payloadLength = strlen($packet->payload);
    echo "UDP packet received from {$packet->peer} ({$payloadLength} bytes)\n";

    // Reply back to the peer
    $packet->respond("Response data");
});

// Unregister and close the UDP listener
$server->closeUdp($listenerId);
```

### Timers

One-shot and periodic non-blocking timers may be scheduled via `setTimer()` to execute callbacks at specified intervals (in milliseconds) without blocking the server's event loop:

```php
// Create a timer to run a function repeatedly with a 500 milliseconds interval
// It provides timer ID which may be used for later cancellation
$timerId = $server->setTimer(function (): void {
    // Your logic here
}, 500, true);

// Cancel the timer
$server->clearTimer($timerId);
```

### Callbacks Reference

| Method | Signature | Description |
|:---|:---|:---|
| `onServerStart` | `(): void` | Triggered when the server starts listening. |
| `onServerStop` | `(): void` | Triggered when the server stops. |
| `onHandshake` | `(ClientInterface, RequestInterface): bool` | Triggered when a handshake request is received. Return `true` to accept the connection. |
| `onClientConnect` | `(ClientInterface): void` | Triggered after the handshake is accepted and the connection is fully established. |
| `onClientDisconnect` | `(ClientInterface): void` | Triggered when the connection is closed. |
| `onMessageReceive` | `(ClientInterface, MessageInterface): void` | Triggered when a complete data message is received. |

### Connection Security

Unauthorized connections may be rejected by using the `onHandshake` callback:

```php
$server->onHandshake(function (ClientInterface $client, RequestInterface $request): bool {
    // Reject connection if it's not from your trusted domain
    if ($request->header('origin') !== 'https://example.com') {
        return false;
    }
    return true;
});
```

## License
The MIT License (MIT). For more information, please see [LICENSE](/LICENSE).
