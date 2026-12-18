<?php

declare(strict_types=1);

namespace WebSocket\Domain\Registry;

/**
 * Represents event registry.
 */
enum Event: int
{
    case SERVER_START       = 0;
    case SERVER_STOP        = 1;
    case CLIENT_CONNECT     = 2;
    case CLIENT_DISCONNECT  = 3;
    case MESSAGE_RECEIVE    = 4;
    case HANDSHAKE          = 5;
}
