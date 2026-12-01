<?php

declare(strict_types=1);

namespace SocialNetwork\SymfonyApp\Infrastructure\RabbitMq;

use Thesis\Amqp\Channel;

/**
 * Exchange новых постов: direct, routing key — id читателя. Объявляется одинаково отправителем и подписчиком,
 * кто бы из них ни запустился первым. У каждого приложения своё имя (RABBITMQ_EXCHANGE).
 */
final readonly class PostExchange
{
    public function __construct(public string $name)
    {
    }

    /**
     * Идемпотентно. Брокер отвечает на объявление, поэтому вызов заодно проверяет, что канал жив
     * и всё отправленное в него раньше брокер уже обработал.
     */
    public function declare(Channel $channel): void
    {
        $channel->exchangeDeclare($this->name, 'direct', durable: true);
    }
}
