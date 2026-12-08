<?php

declare(strict_types=1);

namespace SocialNetwork\SymfonyApp\Tests\Integration;

use SocialNetwork\Core\Application\Port\PostNotifier;
use SocialNetwork\Core\Domain\User\UserId;
use SocialNetwork\CoreContract\DeliveredPostNotification;
use SocialNetwork\CoreContract\PostNotificationChannel;
use SocialNetwork\SymfonyApp\Infrastructure\RabbitMq\PostExchange;
use SocialNetwork\SymfonyApp\Infrastructure\RabbitMq\PostNotificationSerializer;
use SocialNetwork\SymfonyApp\Infrastructure\RabbitMq\RabbitMqPostNotifier;
use SocialNetwork\SymfonyApp\Infrastructure\RabbitMq\RabbitMqSettings;
use Thesis\Amqp\Channel;
use Thesis\Amqp\Client;
use Thesis\Amqp\DeliveryMessage;

use function Amp\delay;

/**
 * Уведомления через настоящий RabbitMQ: свой exchange и своя очередь на канал, подключение читателя — привязка
 * очереди по его id. Так же поступает WebSocket-сервер.
 */
final class RabbitMqPostNotificationChannel implements PostNotificationChannel
{
    private readonly PostExchange $exchange;
    private readonly RabbitMqPostNotifier $notifier;
    private readonly Client $client;
    private readonly Channel $channel;
    private readonly string $queue;

    public function __construct(private readonly RabbitMqSettings $settings)
    {
        $this->exchange = new PostExchange('test.feed.posted.' . bin2hex(random_bytes(6)));
        $this->notifier = new RabbitMqPostNotifier($settings, $this->exchange, new PostNotificationSerializer(), 2.0, 0.0);
        $this->client = new Client($this->settings->toConfig());
        $this->channel = $this->client->channel();
        $this->exchange->declare($this->channel);
        $queue = $this->channel->queueDeclare(exclusive: true, autoDelete: true);
        \assert($queue !== null);
        $this->queue = $queue->name;
    }

    public function notifier(): PostNotifier
    {
        return $this->notifier;
    }

    public function subscribe(UserId $reader): void
    {
        $this->channel->queueBind($this->queue, $this->exchange->name, $reader->value);
    }

    /**
     * Сообщения очереди в том виде, в каком их получил бы WebSocket-сервер.
     *
     * @return list<DeliveryMessage>
     */
    public function takeMessages(): array
    {
        $messages = [];

        // Очередь могла ещё не принять последние сообщения: после опустошения ждём и проверяем ещё раз.
        for ($pass = 0; $pass < 2; ++$pass) {
            while (($message = $this->channel->get($this->queue, noAck: true)) !== null) {
                $messages[] = $message;
                $pass = 0;
            }

            delay(0.05);
        }

        return $messages;
    }

    public function takeDelivered(): array
    {
        return array_map(static function (DeliveryMessage $delivery): DeliveredPostNotification {
            /** @var array{postId: string, postText: string, author_user_id: string} $body */
            $body = json_decode($delivery->message->body, true, flags: JSON_THROW_ON_ERROR);

            return new DeliveredPostNotification($delivery->routingKey, $body['postId'], $body['author_user_id'], $body['postText']);
        }, $this->takeMessages());
    }

    /**
     * Удаляет exchange, как будто его потеряли на брокере: следующая публикация в него закроет канал отправителя.
     */
    public function deleteExchange(): void
    {
        $this->channel->exchangeDelete($this->exchange->name);
    }

    /**
     * Заново объявляет exchange и привязывает читателя после deleteExchange().
     */
    public function restore(UserId $reader): void
    {
        $this->exchange->declare($this->channel);
        $this->subscribe($reader);
    }

    public function close(): void
    {
        $this->channel->exchangeDelete($this->exchange->name);
        $this->client->disconnect();
    }
}
