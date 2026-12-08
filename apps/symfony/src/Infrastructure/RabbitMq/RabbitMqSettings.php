<?php

declare(strict_types=1);

namespace SocialNetwork\SymfonyApp\Infrastructure\RabbitMq;

use Thesis\Amqp\Config;

/**
 * Параметры подключения к RabbitMQ для библиотеки thesis/amqp.
 *
 * Heartbeat выключен намеренно (ДЗ «Онлайн-обновление ленты», прототип этапа 1): таймер heartbeat оборванного
 * соединения роняет процесс исключением из цикла событий, а блокирующий воркер не успевает отвечать брокеру
 * и теряет соединение. Живость соединения проверяют сами адаптеры запросом с ответом.
 */
final readonly class RabbitMqSettings
{
    /** Только установка TCP-соединения. Меньше таймаута освобождения в RabbitMqConnection, см. там. */
    private const float CONNECTION_TIMEOUT_SECONDS = 0.5;

    public function __construct(
        private string $host,
        private int $port,
        private string $user,
        #[\SensitiveParameter]
        private string $password,
    ) {
    }

    public function toConfig(): Config
    {
        return new Config(
            urls: [sprintf('%s:%d', $this->host, $this->port)],
            user: $this->user,
            password: $this->password,
            heartbeat: 0,
            connectionTimeout: self::CONNECTION_TIMEOUT_SECONDS,
        );
    }
}
