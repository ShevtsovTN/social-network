<?php

declare(strict_types=1);

namespace SocialNetwork\SymfonyApp\Tests\Integration;

use SocialNetwork\SymfonyApp\Infrastructure\RabbitMq\RabbitMqSettings;

/**
 * Общая часть integration-тестов RabbitMQ-адаптеров: настоящий брокер из compose, у каждого канала свой exchange,
 * после теста он удаляется. Exchange приложения не затрагивается.
 */
trait UsesRabbitMq
{
    /** @var list<RabbitMqPostNotificationChannel> */
    private array $openChannels = [];

    protected function rabbitMqSettings(): RabbitMqSettings
    {
        return new RabbitMqSettings(
            (string) getenv('RABBITMQ_HOST'),
            (int) getenv('RABBITMQ_PORT'),
            (string) getenv('RABBITMQ_USER'),
            (string) getenv('RABBITMQ_PASSWORD'),
        );
    }

    protected function notificationChannel(): RabbitMqPostNotificationChannel
    {
        return $this->openChannels[] = new RabbitMqPostNotificationChannel($this->rabbitMqSettings());
    }

    protected function tearDown(): void
    {
        $this->closeNotificationChannels();
    }

    /**
     * Тест со своим tearDown вызывает метод сам.
     */
    protected function closeNotificationChannels(): void
    {
        foreach ($this->openChannels as $channel) {
            $channel->close();
        }

        $this->openChannels = [];
    }
}
