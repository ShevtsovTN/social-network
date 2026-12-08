<?php

declare(strict_types=1);

namespace SocialNetwork\Core\Application\ApplyFeedEvent;

use SocialNetwork\Core\Application\Feed\Event\FeedEvent;
use SocialNetwork\Core\Application\Feed\Event\FriendAdded;
use SocialNetwork\Core\Application\Feed\Event\FriendRemoved;
use SocialNetwork\Core\Application\Feed\Event\PostDeleted;
use SocialNetwork\Core\Application\Feed\Event\PostEdited;
use SocialNetwork\Core\Application\Feed\Event\PostFanOutContinued;
use SocialNetwork\Core\Application\Feed\Event\PostPublished;
use SocialNetwork\Core\Application\Port\FeedCache;
use SocialNetwork\Core\Application\Port\FeedFanOutQueue;
use SocialNetwork\Core\Application\Port\FeedSource;
use SocialNetwork\Core\Application\Port\FriendshipRepository;
use SocialNetwork\Core\Application\Port\PostCache;
use SocialNetwork\Core\Application\Port\PostNotifier;
use SocialNetwork\Core\Application\Port\PostRepository;
use SocialNetwork\Core\Domain\Feed\FeedEntry;
use SocialNetwork\Core\Domain\Feed\FeedLimits;
use SocialNetwork\Core\Domain\Post\Post;
use SocialNetwork\Core\Domain\Post\PostId;
use SocialNetwork\Core\Domain\User\UserId;

/**
 * Работает воркер. Данные берёт с primary (PostRepository, FriendshipRepository и FeedSource этого handler'а
 * подключает composition root к primary): реплика может отставать, и свежий пост или правка не должны теряться.
 *
 * Раздача поста идёт порциями: одно событие — одна порция подписчиков, следующая ставится в очередь
 * (FeedFanOutQueue), поэтому пост автора с огромным числом подписчиков не задерживает остальные события.
 *
 * Воркеров может быть несколько, и общего порядка событий нет: пока один пишет в кэш, другой может обрабатывать
 * удаление, правку или разрыв дружбы. Поэтому каждая запись в кэш перепроверяется: после неё данные читаются
 * из БД заново, и устаревшее исправляется. Изменение, зафиксированное после перепроверки, обработает его
 * собственное событие уже после этой записи.
 */
final readonly class ApplyFeedEventHandler implements ApplyFeedEvent
{
    /** Сколько подписчиков обрабатывается за один обмен с кэшем и за одну задачу раздачи. */
    private const int FOLLOWERS_BATCH_SIZE = 500;
    /** Сколько раз подряд переписывается тело поста, который правят во время записи, прежде чем убрать его из кэша. */
    private const int BODY_WRITE_ATTEMPTS = 5;

    public function __construct(
        private PostRepository $posts,
        private FriendshipRepository $friendships,
        private FeedSource $feedSource,
        private FeedCache $feedCache,
        private PostCache $postCache,
        private PostNotifier $notifier,
        private FeedFanOutQueue $fanOutQueue,
    ) {
    }

    public function handle(FeedEvent $event): void
    {
        match (true) {
            $event instanceof PostPublished => $this->fanOut($event->postId, $event->authorId, null),
            $event instanceof PostFanOutContinued => $this->fanOut($event->postId, $event->authorId, $event->afterFollowerId),
            $event instanceof PostEdited => $this->cacheCurrentBody($event->postId),
            $event instanceof PostDeleted => $this->removePost($event),
            $event instanceof FriendAdded => $this->backfill($event),
            $event instanceof FriendRemoved => $this->feedCache->forget($event->userId),
            default => throw new \LogicException(sprintf('Unknown feed event %s.', $event::class)),
        };
    }

    /**
     * Раздаёт пост одной порции подписчиков автора, начиная после $after, и ставит в очередь следующую.
     */
    private function fanOut(PostId $postId, UserId $authorId, ?UserId $after): void
    {
        $post = $this->posts->findById($postId);

        if ($post === null) {
            // Пост уже удалён: раздавать нечего, событие удаления уберёт то, что успели раздать.
            return;
        }

        // Тело кладём в кэш сразу: читатели берут его из кэша, а не с реплики, которая может отставать.
        $this->postCache->putMany([$post]);

        $followers = $this->friendships->followerIdsOf($authorId, self::FOLLOWERS_BATCH_SIZE, $after);

        if ($followers !== []) {
            $this->feedCache->mergeIfPresent($followers, [new FeedEntry($post->id, $post->createdAt)]);
        }

        // Перепроверка записанного: пост могли удалить или изменить, пока шла запись.
        $current = $this->posts->findById($postId);

        if ($current !== null && $current->text->value !== $post->text->value) {
            $current = $this->cacheCurrentBody($postId);
        }

        if ($current === null) {
            $this->feedCache->removePost($followers, $postId);
            $this->postCache->forget($postId);

            return;
        }

        if ($followers === []) {
            return;
        }

        // Сначала лента, потом уведомление. Уведомляются все подписчики, а не только те, чья лента есть в кэше.
        $this->notifier->notify($current, $this->resetFeedsOfThoseWhoLeft($authorId, $followers));

        if (count($followers) === self::FOLLOWERS_BATCH_SIZE) {
            $this->fanOutQueue->enqueue(new PostFanOutContinued($postId, $authorId, $followers[array_key_last($followers)]));
        }
    }

    /**
     * Кладёт в кэш тело поста, каким оно сейчас в БД, и убеждается, что за время записи оно не изменилось.
     *
     * @return Post|null пост, каким он прочитан последний раз; null, если его удалили
     */
    private function cacheCurrentBody(PostId $postId): ?Post
    {
        $post = $this->posts->findById($postId);

        for ($attempt = 0; $post !== null && $attempt < self::BODY_WRITE_ATTEMPTS; ++$attempt) {
            $this->postCache->putMany([$post]);
            $latest = $this->posts->findById($postId);

            if ($latest !== null && $latest->text->value === $post->text->value) {
                return $latest;
            }

            $post = $latest;
        }

        // Пост удалён или меняется быстрее, чем пишется: лучше промах кэша, чем устаревший текст.
        $this->postCache->forget($postId);

        return $post;
    }

    private function removePost(PostDeleted $event): void
    {
        $this->postCache->forget($event->postId);

        $this->forEachFollowersBatch($event->authorId, function (array $followers) use ($event): void {
            $this->feedCache->removePost($followers, $event->postId);
        });
    }

    private function backfill(FriendAdded $event): void
    {
        $entries = $this->feedSource->latestByAuthor($event->friendId, FeedLimits::CAPACITY);

        if ($entries === []) {
            return;
        }

        $this->feedCache->mergeIfPresent([$event->userId], $entries);

        // Перепроверка записанного: дружбу могли разорвать, а посты удалить, пока шла запись.
        if ($this->resetFeedsOfThoseWhoLeft($event->friendId, [$event->userId]) === []) {
            return;
        }

        $remaining = [];
        foreach ($this->feedSource->latestByAuthor($event->friendId, FeedLimits::CAPACITY) as $entry) {
            $remaining[$entry->postId->value] = true;
        }

        foreach ($entries as $entry) {
            if (!isset($remaining[$entry->postId->value])) {
                $this->feedCache->removePost([$event->userId], $entry->postId);
            }
        }
    }

    /**
     * Сбрасывает ленты тех из $readers, кто уже не подписан на автора: в них могли попасть его посты.
     *
     * @param list<UserId> $readers
     *
     * @return list<UserId> оставшиеся подписчики, в том же порядке
     */
    private function resetFeedsOfThoseWhoLeft(UserId $authorId, array $readers): array
    {
        $following = [];
        foreach ($this->friendships->followersAmong($authorId, $readers) as $reader) {
            $following[$reader->value] = true;
        }

        $remaining = [];
        foreach ($readers as $reader) {
            if (isset($following[$reader->value])) {
                $remaining[] = $reader;
            } else {
                $this->feedCache->forget($reader);
            }
        }

        return $remaining;
    }

    /**
     * @param callable(list<UserId>): void $action
     */
    private function forEachFollowersBatch(UserId $authorId, callable $action): void
    {
        $after = null;

        do {
            $followers = $this->friendships->followerIdsOf($authorId, self::FOLLOWERS_BATCH_SIZE, $after);

            if ($followers === []) {
                return;
            }

            $action($followers);
            $after = $followers[array_key_last($followers)];
        } while (count($followers) === self::FOLLOWERS_BATCH_SIZE);
    }
}
