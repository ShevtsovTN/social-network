<?php

declare(strict_types=1);

namespace SocialNetwork\SymfonyApp\Infrastructure\RabbitMq;

use Amp\Socket\DnsSocketConnector;
use Amp\TimeoutCancellation;
use Closure;
use Thesis\Amqp\Channel;
use Thesis\Amqp\Client;
use Throwable;

use function Amp\async;
use function Amp\Socket\socketConnector;

/**
 * Одно соединение с RabbitMQ с одним каналом и обходы особенностей thesis/amqp 1.0.2 (прототип этапа 1):
 * - стандартный коннектор amphp повторяет неудачное подключение с паузами 2 и 4 с: брошенная по таймауту такая попытка
 *   роняет процесс при завершении. Поэтому для всего процесса ставится коннектор без повторов (других исходящих
 *   соединений через amphp у приложения нет), а повторяют попытки сами адаптеры;
 * - оборванное соединение не завершает ожидающие запросы, поэтому каждая операция ограничивается по времени (within);
 * - на мёртвом соединении disconnect() и деструктор клиента (он вызывает disconnect()) бросают исключения
 *   или не возвращаются, а на не подключившемся клиенте оба пробуют подключиться заново, поэтому освобождение
 *   (discard) идёт с таймаутом и ошибок не пробрасывает.
 * Остаётся известное ограничение: пока брокер завис (соединение принимает, но не отвечает), остановка WebSocket-сервера
 * заканчивается принудительным завершением (docker ждёт 10 с) или кодом 255. Клиенты к этому моменту уже закрыты.
 */
final class RabbitMqConnection
{
    /**
     * Освобождение клиента, который так и не подключился, — это две новые попытки подключения (disconnect и деструктор),
     * поэтому таймаут больше двух таймаутов подключения. На зависшем брокере освобождение не завершается вовсе.
     */
    private const float DISCARD_TIMEOUT_SECONDS = 1.5;

    private ?Client $client = null;
    private ?Channel $channel = null;

    public function __construct(private readonly RabbitMqSettings $settings)
    {
    }

    public function channel(): ?Channel
    {
        return $this->channel;
    }

    /**
     * Новое соединение. Прежнее вызывающий сначала освобождает через discard().
     */
    public function open(): Channel
    {
        // Настройка amphp на весь процесс: передать коннектор клиенту AMQP библиотека не позволяет.
        socketConnector(new DnsSocketConnector());
        $this->client = new Client($this->settings->toConfig());

        return $this->channel = $this->client->channel();
    }

    /**
     * Выполняет операцию с брокером не дольше $seconds.
     *
     * @param Closure(): void $operation
     *
     * @throws Throwable ошибка операции или Amp\CancelledException по таймауту
     */
    public function within(float $seconds, Closure $operation): void
    {
        $future = async($operation);
        // Брошенная по таймауту операция может завершиться ошибкой позже: она не должна попасть в цикл событий.
        $future->ignore();
        $future->await(new TimeoutCancellation($seconds));
    }

    public function discard(): void
    {
        $client = $this->client;
        $this->client = null;
        $this->channel = null;

        if ($client === null) {
            return;
        }

        try {
            $this->within(self::DISCARD_TIMEOUT_SECONDS, static function () use (&$client): void {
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
            // соединения уже нет, сообщать не о чем: причину записывает вызывающий
        }
    }
}
