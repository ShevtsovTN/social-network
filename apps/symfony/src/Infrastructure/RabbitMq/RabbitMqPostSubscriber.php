<?php

declare(strict_types=1);

namespace SocialNetwork\SymfonyApp\Infrastructure\RabbitMq;

use Amp\Cancellation;
use Amp\CancelledException;
use Amp\Future;
use Closure;
use Psr\Log\LoggerInterface;
use RuntimeException;
use SocialNetwork\Core\Domain\User\UserId;
use SocialNetwork\SymfonyApp\Presentation\WebSocket\PostSubscriptions;
use Thesis\Amqp\Channel;
use Thesis\Amqp\DeliveryMessage;
use Throwable;

use function Amp\async;
use function Amp\delay;

/**
 * Принимающая сторона уведомлений для WebSocket-сервера. У процесса своя exclusive auto-delete очередь ограниченной
 * длины (старые сообщения вытесняются), подключение читателя — привязка очереди по его id.
 *
 * thesis/amqp 1.0.2 не сообщает потребителю об обрыве связи: без проверки сервер молча перестал бы получать события.
 * Поэтому listen() раз в секунду делает запрос с ответом; при сбое соединение выбрасывается, вызывается $onLost
 * и открывается новое с новой очередью. Запросы к каналу идут по одному: ответы библиотека различает только по типу.
 */
final class RabbitMqPostSubscriber implements PostSubscriptions
{
    private const float PROBE_INTERVAL_SECONDS = 1.0;
    private const int QUEUE_MAX_LENGTH = 10_000;

    private readonly RabbitMqConnection $connection;
    /** Имя очереди, пока связь есть. */
    private ?string $queue = null;
    /** Последняя поставленная операция с каналом: следующая начинается после неё. */
    private ?Future $lastOperation = null;

    public function __construct(
        RabbitMqSettings $settings,
        private readonly PostExchange $exchange,
        private readonly LoggerInterface $logger,
        private readonly float $operationTimeoutSeconds,
    ) {
        $this->connection = new RabbitMqConnection($settings);
    }

    public function listen(Closure $onNotification, Closure $onLost, Cancellation $stop): void
    {
        $reported = false;

        while (!$stop->isRequested()) {
            $failure = null;

            try {
                if ($this->queue === null) {
                    $this->connect($onNotification);
                    $this->logger->notice('Receiving post notifications from RabbitMQ.');
                    $reported = false;
                } else {
                    $this->serially(static function (Channel $channel, string $queue): void {
                        $channel->queueDeclare($queue, passive: true);
                    });
                }
            } catch (Throwable $exception) {
                $failure = sprintf('%s: %s', $exception::class, $exception->getMessage());
                unset($exception);
            }

            if ($failure !== null) {
                $wasAvailable = $this->isAvailable();
                $this->drop();

                // Пока брокер недоступен, причина пишется один раз, а не каждую секунду.
                if ($wasAvailable || !$reported) {
                    $this->logger->warning('Post notifications are unavailable: ' . $failure);
                    $reported = true;
                }

                if ($wasAvailable) {
                    $onLost();
                }
            }

            try {
                delay(self::PROBE_INTERVAL_SECONDS, cancellation: $stop);
            } catch (CancelledException) {
                // остановка: цикл завершится по условию
            }
        }

        $this->drop();
    }

    public function isAvailable(): bool
    {
        return $this->queue !== null;
    }

    public function subscribe(UserId $reader): void
    {
        $this->serially(function (Channel $channel, string $queue) use ($reader): void {
            $channel->queueBind($queue, $this->exchange->name, $reader->value);
        });
    }

    public function unsubscribe(UserId $reader): void
    {
        if ($this->queue === null) {
            return;
        }

        try {
            $this->serially(function (Channel $channel, string $queue) use ($reader): void {
                $channel->queueUnbind($queue, $this->exchange->name, $reader->value);
            });
        } catch (Throwable $exception) {
            // Лишняя привязка безвредна, а оборванное соединение обнаружит проверка в listen().
            $this->logger->warning(sprintf('Unsubscribing failed: %s: %s', $exception::class, $exception->getMessage()));
        }
    }

    /**
     * @param Closure(string, string): void $onNotification
     */
    private function connect(Closure $onNotification): void
    {
        $declared = null;

        $this->connection->within($this->operationTimeoutSeconds, function () use ($onNotification, &$declared): void {
            $channel = $this->connection->open();
            $this->exchange->declare($channel);
            $queue = $channel->queueDeclare(
                exclusive: true,
                autoDelete: true,
                arguments: ['x-max-length' => self::QUEUE_MAX_LENGTH],
            ) ?? throw new RuntimeException('RabbitMQ did not name the queue.');
            $channel->consume(
                callback: static function (DeliveryMessage $delivery) use ($onNotification): void {
                    $onNotification($delivery->routingKey, $delivery->message->body);
                },
                queue: $queue->name,
                noAck: true,
            );
            $declared = $queue->name;
        });

        $this->queue = $declared;
    }

    /**
     * Ставит операцию в очередь (до первого переключения на другой код) и ждёт её выполнения.
     *
     * @param Closure(Channel, string): void $operation
     *
     * @throws Throwable связи нет, брокер отказал или не ответил вовремя
     */
    private function serially(Closure $operation): void
    {
        $previous = $this->lastOperation;
        $this->lastOperation = $current = async(function () use ($previous, $operation): void {
            try {
                $previous?->await();
            } catch (Throwable) {
                // об ошибке предыдущей операции знает тот, кто её ставил
            }

            $channel = $this->connection->channel();
            $queue = $this->queue;

            if ($channel === null || $queue === null) {
                throw new RuntimeException('There is no connection to RabbitMQ.');
            }

            $this->connection->within($this->operationTimeoutSeconds, static fn () => $operation($channel, $queue));
        });

        $current->await();
    }

    private function drop(): void
    {
        $this->queue = null;
        $this->lastOperation = null;
        $this->connection->discard();
    }
}
