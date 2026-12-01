<?php

declare(strict_types=1);

namespace SocialNetwork\SymfonyApp\Presentation\WebSocket;

use Amp\Http\HttpStatus;
use Amp\Http\Server\ErrorHandler;
use Amp\Http\Server\Request;
use Amp\Http\Server\Response;
use Amp\Websocket\Server\Rfc6455Acceptor;
use Amp\Websocket\Server\WebsocketAcceptor;
use SocialNetwork\Core\Application\Authenticate\Authenticate;
use SocialNetwork\Core\Application\Authenticate\AuthenticateQuery;
use SocialNetwork\Core\Application\Authenticate\Unauthenticated;

/**
 * Рукопожатие канала /post/feed/posted (docs/asyncapi.json): путь, токен, затем место и подписка читателя.
 * Отказы: 404, 401, ошибки самого WebSocket-запроса, 429 и 503. Место освобождается, когда закрывается
 * TCP-соединение, поэтому прерванное на середине рукопожатие его не удерживает.
 */
final readonly class PostFeedAcceptor implements WebsocketAcceptor
{
    private const string PATH = '/post/feed/posted';

    private Rfc6455Acceptor $upgrade;

    public function __construct(
        private Authenticate $authenticate,
        private ReaderConnections $connections,
        private ErrorHandler $errorHandler,
    ) {
        $this->upgrade = new Rfc6455Acceptor($errorHandler);
    }

    public function handleHandshake(Request $request): Response
    {
        // Канал AsyncAPI: путь URL подключения.
        if ($request->getUri()->getPath() !== self::PATH) {
            return $this->reject(HttpStatus::NOT_FOUND, $request);
        }

        $token = HandshakeToken::fromHeaders(
            $request->getHeader('authorization') ?? '',
            implode(',', $request->getHeaderArray('sec-websocket-protocol')),
        );

        try {
            $reader = $this->authenticate->handle(new AuthenticateQuery($token->value));
        } catch (Unauthenticated) {
            return $this->reject(HttpStatus::UNAUTHORIZED, $request);
        }

        $response = $this->upgrade->handleHandshake($request);

        if ($response->getStatus() !== HttpStatus::SWITCHING_PROTOCOLS) {
            return $response;
        }

        $slot = $this->connections->join($reader);

        if ($slot instanceof JoinRejection) {
            return $this->reject(
                $slot === JoinRejection::ReaderLimitReached ? HttpStatus::TOO_MANY_REQUESTS : HttpStatus::SERVICE_UNAVAILABLE,
                $request,
            );
        }

        $connections = $this->connections;
        $request->getClient()->onClose(static fn () => $connections->leave($slot));
        $request->setAttribute(ReaderSlot::class, $slot);

        if ($token->offersSubprotocol) {
            $response->setHeader('sec-websocket-protocol', HandshakeToken::SUBPROTOCOL);
        }

        return $response;
    }

    private function reject(int $status, Request $request): Response
    {
        return $this->errorHandler->handleError($status, request: $request);
    }
}
