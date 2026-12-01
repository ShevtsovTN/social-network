<?php

declare(strict_types=1);

namespace SocialNetwork\SymfonyApp\Infrastructure\RabbitMq;

use SocialNetwork\Core\Application\Port\PostNotifier;
use SocialNetwork\Core\Domain\Post\Post;
use SocialNetwork\Core\Domain\User\UserId;
use Thesis\Amqp\Channel;
use Thesis\Amqp\Message;
use Thesis\Amqp\PublishMessage;
use Throwable;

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
    private readonly RabbitMqConnection $connection;
    /** Момент по монотонным часам (hrtime), до которого новые попытки не делаются. */
    private int $pausedUntil = 0;

    public function __construct(
        RabbitMqSettings $settings,
        private readonly PostExchange $exchange,
        private readonly PostNotificationSerializer $serializer,
        private readonly float $operationTimeoutSeconds,
        private readonly float $retryDelaySeconds,
    ) {
        $this->connection = new RabbitMqConnection($settings);
    }

    public function notify(Post $post, array $readers): void
    {
        if ($readers === [] || hrtime(true) < $this->pausedUntil) {
            return;
        }

        $attempts = $this->connection->channel() === null ? 1 : 2;
        $failure = '';

        for ($attempt = 1; $attempt <= $attempts; ++$attempt) {
            try {
                $this->connection->within($this->operationTimeoutSeconds, fn () => $this->publish($post, $readers));

                return;
            } catch (Throwable $exception) {
                $failure = sprintf('%s: %s', $exception::class, $exception->getMessage());
                // Трасса исключения держит клиента: без этого он освободился бы позже, вне discard().
                unset($exception);
                $this->connection->discard();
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
        $channel = $this->connection->channel() ?? $this->connect();
        $message = new Message($this->serializer->toBody($post), contentType: 'application/json');

        $channel->publishBatch(array_map(
            fn (UserId $reader): PublishMessage => new PublishMessage($message, $this->exchange->name, $reader->value),
            $readers,
        ));

        $this->exchange->declare($channel);
    }

    private function connect(): Channel
    {
        $channel = $this->connection->open();
        $this->exchange->declare($channel);

        return $channel;
    }
}
