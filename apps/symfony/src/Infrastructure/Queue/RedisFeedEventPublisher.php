<?php

declare(strict_types=1);

namespace SocialNetwork\SymfonyApp\Infrastructure\Queue;

use Redis;
use SocialNetwork\Core\Application\Feed\Event\FeedEvent;
use SocialNetwork\Core\Application\Feed\Event\PostFanOutContinued;
use SocialNetwork\Core\Application\Port\FeedEventPublisher;
use SocialNetwork\Core\Application\Port\FeedFanOutQueue;
use SocialNetwork\SymfonyApp\Infrastructure\Redis\RedisConnection;
use SocialNetwork\SymfonyApp\Infrastructure\Redis\RedisKeyspace;
use Throwable;

/**
 * Пишет события в Redis Stream. publish() best-effort по контракту порта: любой сбой логируется и не пробрасывается,
 * потому что запись в PostgreSQL уже зафиксирована, а ленты лечатся пересборкой. enqueue() (продолжение раздачи
 * поста) сбой пробрасывает: воркер не должен подтвердить событие, продолжение которого потерялось.
 * Длина стрима ограничена приблизительно (MAXLEN ~): стрим не вытесняется политикой памяти Redis, так как у него нет TTL.
 */
final readonly class RedisFeedEventPublisher implements FeedEventPublisher, FeedFanOutQueue
{
    private const int MAX_STREAM_LENGTH = 100_000;

    public function __construct(
        private RedisConnection $connection,
        private RedisKeyspace $keyspace,
        private FeedEventSerializer $serializer,
    ) {
    }

    public function publish(FeedEvent $event): void
    {
        try {
            $this->append($event);
        } catch (Throwable $exception) {
            error_log(sprintf('[symfony] feed event %s was not published: %s', $event::class, $exception->getMessage()));
        }
    }

    public function enqueue(PostFanOutContinued $task): void
    {
        $this->append($task);
    }

    private function append(FeedEvent $event): void
    {
        $this->connection->execute(fn (Redis $redis): mixed => $redis->xAdd(
            $this->keyspace->eventStream(),
            '*',
            $this->serializer->toFields($event),
            self::MAX_STREAM_LENGTH,
            true,
        ));
    }
}
