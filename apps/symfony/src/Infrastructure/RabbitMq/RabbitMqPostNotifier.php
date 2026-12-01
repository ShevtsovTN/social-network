<?php

declare(strict_types=1);

namespace SocialNetwork\SymfonyApp\Infrastructure\RabbitMq;

use Amp\TimeoutCancellation;
use Closure;
use SocialNetwork\Core\Application\Port\PostNotifier;
use SocialNetwork\Core\Domain\Post\Post;
use SocialNetwork\Core\Domain\User\UserId;
use Thesis\Amqp\Channel;
use Thesis\Amqp\Client;
use Thesis\Amqp\Message;
use Thesis\Amqp\PublishMessage;
use Throwable;

use function Amp\async;

/**
 * Публикует новый пост в exchange: по сообщению на читателя, routing key — его id. Если у читателя нет соединения
 * с WebSocket-сервером, привязки нет, и брокер отбрасывает сообщение. Подтверждения публикации не используются.
 *
 * Best-effort по контракту порта: сбой логируется и не пробрасывается, ленты обновляются и без RabbitMQ.
 * - Подключение ленивое. Каждая операция ограничена по времени: зависший брокер не должен останавливать воркер.
 * - После отправки порции объявляется exchange (запрос с ответом): так обнаруживается оборванное соединение.
 * - Если сбоит уже открытое соединение (брокер перезапускали), сразу пробуется новое. Если не удаётся и оно,
 *   уведомления пропускаются без попыток подключения $retryDelaySeconds: каждая попытка тормозит разбор очереди ленты.
 */
final class RabbitMqPostNotifier implements PostNotifier
{
    /** Освобождение соединения на зависшем брокере само не завершается, ждать его долго незачем. */
    private const float DISCARD_TIMEOUT_SECONDS = 0.5;

    private ?Client $client = null;
    private ?Channel $channel = null;
    /** Момент по монотонным часам (hrtime), до которого новые попытки не делаются. */
    private int $pausedUntil = 0;

    public function __construct(
        private readonly RabbitMqSettings $settings,
        private readonly PostExchange $exchange,
        private readonly PostNotificationSerializer $serializer,
        private readonly float $operationTimeoutSeconds,
        private readonly float $retryDelaySeconds,
    ) {
    }

    public function notify(Post $post, array $readers): void
    {
        if ($readers === [] || hrtime(true) < $this->pausedUntil) {
            return;
        }

        $attempts = $this->channel === null ? 1 : 2;
        $failure = '';

        for ($attempt = 1; $attempt <= $attempts; ++$attempt) {
            try {
                $this->withTimeout($this->operationTimeoutSeconds, fn () => $this->publish($post, $readers));

                return;
            } catch (Throwable $exception) {
                $failure = sprintf('%s: %s', $exception::class, $exception->getMessage());
                // Трасса исключения держит клиента: без этого он освободился бы позже, вне discard().
                unset($exception);
                $this->discard();
            }
        }

        $this->pausedUntil = hrtime(true) + (int) ($this->retryDelaySeconds * 1e9);
        error_log(sprintf('[symfony] post %s was not announced: %s', $post->id->value, $failure));
    }

    /**
     * @param list<UserId> $readers
     */
    private function publish(Post $post, array $readers): void
    {
        $channel = $this->channel ?? $this->connect();
        $message = new Message($this->serializer->toBody($post), contentType: 'application/json');

        $channel->publishBatch(array_map(
            fn (UserId $reader): PublishMessage => new PublishMessage($message, $this->exchange->name, $reader->value),
            $readers,
        ));

        $this->exchange->declare($channel);
    }

    private function connect(): Channel
    {
        $this->client = new Client($this->settings->toConfig());
        $channel = $this->client->channel();
        $this->exchange->declare($channel);

        return $this->channel = $channel;
    }

    /**
     * Выбрасывает соединение. На мёртвом соединении disconnect() и деструктор клиента (он вызывает disconnect())
     * бросают исключения или не возвращаются, поэтому всё происходит с таймаутом и ошибки здесь гасятся.
     */
    private function discard(): void
    {
        $client = $this->client;
        $this->client = null;
        $this->channel = null;

        if ($client === null) {
            return;
        }

        try {
            $this->withTimeout(self::DISCARD_TIMEOUT_SECONDS, static function () use (&$client): void {
                try {
                    $client?->disconnect();
                } catch (Throwable) {
                    // ожидаемо для мёртвого соединения
                }

                $client = null;
                // Клиент с неудавшимся подключением держится циклом ссылок. Сборка здесь же запускает его деструктор,
                // пока исключение из него ещё есть кому поймать: иначе оно уронило бы процесс позже, в случайный момент.
                gc_collect_cycles();
            });
        } catch (Throwable) {
            // соединения уже нет, сообщать не о чем: причину записал вызывающий
        }
    }

    /**
     * @param Closure(): void $operation
     */
    private function withTimeout(float $seconds, Closure $operation): void
    {
        $future = async($operation);
        // Брошенная по таймауту операция может завершиться ошибкой позже: она не должна попасть в цикл событий.
        $future->ignore();
        $future->await(new TimeoutCancellation($seconds));
    }
}
