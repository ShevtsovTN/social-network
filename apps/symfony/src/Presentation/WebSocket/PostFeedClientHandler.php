<?php

declare(strict_types=1);

namespace SocialNetwork\SymfonyApp\Presentation\WebSocket;

use Amp\Http\Server\Request;
use Amp\Http\Server\Response;
use Amp\Websocket\Server\WebsocketClientHandler;
use Amp\Websocket\WebsocketClient;
use Amp\Websocket\WebsocketCloseCode;

/**
 * Жизнь открытого соединения. Канал только для чтения: от клиента ничего не ждут, кроме закрытия.
 */
final readonly class PostFeedClientHandler implements WebsocketClientHandler
{
    public function __construct(private ReaderConnections $connections)
    {
    }

    public function handleClient(WebsocketClient $client, Request $request, Response $response): void
    {
        $slot = $request->getAttribute(ReaderSlot::class);
        \assert($slot instanceof ReaderSlot);

        if (!$this->connections->attach($slot, $client)) {
            $client->close(WebsocketCloseCode::SERVICE_RESTARTING, 'event source was lost');

            return;
        }

        try {
            if ($client->receive() !== null) {
                $client->close(WebsocketCloseCode::POLICY_VIOLATION, 'the channel is read only');
            }
        } finally {
            $this->connections->leave($slot);
        }
    }
}
