<?php

declare(strict_types=1);

namespace SocialNetwork\Core\Application\Port;

use SocialNetwork\Core\Application\Feed\Event\PostFanOutContinued;

/**
 * Куда воркер ставит продолжение раздачи поста. Это та же очередь, из которой читает FeedEventConsumer:
 * задача встаёт в конец, после уже накопившихся событий.
 */
interface FeedFanOutQueue
{
    /**
     * В отличие от FeedEventPublisher не теряет задачу молча: потерянное продолжение оставило бы остальных
     * подписчиков без поста. При неудаче бросает исключение инфраструктуры, и текущее событие, оставшись
     * неподтверждённым, будет обработано ещё раз.
     */
    public function enqueue(PostFanOutContinued $task): void;
}
