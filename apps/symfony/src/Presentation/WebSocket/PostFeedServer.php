<?php

declare(strict_types=1);

namespace SocialNetwork\SymfonyApp\Presentation\WebSocket;

use Amp\DeferredCancellation;
use Amp\Future;
use Amp\Http\Server\DefaultErrorHandler;
use Amp\Http\Server\Driver\SocketClientFactory;
use Amp\Http\Server\SocketHttpServer;
use Amp\Socket\BindContext;
use Amp\Socket\ResourceServerSocketFactory;
use Amp\Websocket\Server\Websocket;
use Amp\Websocket\Server\WebsocketAcceptor;
use Amp\Websocket\WebsocketCloseCode;
use Psr\Log\LoggerInterface;

use function Amp\async;
use function Amp\trapSignal;

/**
 * WebSocket-сервер канала /post/feed/posted: принимает соединения за nginx и раздаёт им уведомления из PostSubscriptions.
 * Ограничений по адресу клиента нет: все соединения приходят с адреса nginx.
 */
final readonly class PostFeedServer
{
    /** Очередь ещё не принятых соединений: после перезапуска клиенты подключаются все сразу. */
    private const int BACKLOG = 4096;

    public function __construct(
        private WebsocketAcceptor $acceptor,
        private ReaderConnections $connections,
        private PostSubscriptions $subscriptions,
        private LoggerInterface $logger,
        private string $address,
    ) {
    }

    /**
     * Работает до SIGTERM, SIGQUIT (так образ php-fpm останавливает контейнер) или SIGINT, затем закрывает
     * соединения с кодом 1001.
     */
    public function run(): void
    {
        $server = new SocketHttpServer($this->logger, new ResourceServerSocketFactory(), new SocketClientFactory($this->logger));
        $server->expose($this->address, (new BindContext())->withBacklog(self::BACKLOG));
        $server->start(
            new Websocket($server, $this->logger, $this->acceptor, new PostFeedClientHandler($this->connections)),
            new DefaultErrorHandler(),
        );

        $stop = new DeferredCancellation();
        $listening = async(fn () => $this->subscriptions->listen(
            $this->connections->deliver(...),
            fn () => $this->connections->closeAll(WebsocketCloseCode::SERVICE_RESTARTING, 'event source was lost'),
            $stop->getCancellation(),
        ));
        $signal = async(static fn () => trapSignal([\SIGTERM, \SIGQUIT, \SIGINT], cancellation: $stop->getCancellation()));
        $signal->ignore();

        // listen() сам не возвращается: если он завершился раньше сигнала, это ошибка, и она всплывёт здесь.
        Future\awaitFirst([$listening, $signal]);

        $server->stop();
        $stop->cancel();
        $listening->await();
    }
}
