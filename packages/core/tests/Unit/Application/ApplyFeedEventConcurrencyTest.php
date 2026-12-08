<?php

declare(strict_types=1);

namespace SocialNetwork\Core\Tests\Unit\Application;

use PHPUnit\Framework\TestCase;
use SocialNetwork\Core\Application\ApplyFeedEvent\ApplyFeedEventHandler;
use SocialNetwork\Core\Application\Feed\Event\FriendAdded;
use SocialNetwork\Core\Application\Feed\Event\FriendRemoved;
use SocialNetwork\Core\Application\Feed\Event\PostDeleted;
use SocialNetwork\Core\Application\Feed\Event\PostEdited;
use SocialNetwork\Core\Application\Feed\Event\PostPublished;
use SocialNetwork\Core\Application\GetFeed\GetFeedHandler;
use SocialNetwork\Core\Application\GetFeed\GetFeedQuery;
use SocialNetwork\Core\Domain\Friend\Friendship;
use SocialNetwork\Core\Domain\Post\Post;
use SocialNetwork\Core\Domain\Post\PostText;
use SocialNetwork\Core\Tests\Unit\Fake\InMemoryFeedCache;
use SocialNetwork\Core\Tests\Unit\Fake\InMemoryFeedEventChannel;
use SocialNetwork\Core\Tests\Unit\Fake\InMemoryFeedStorage;
use SocialNetwork\Core\Tests\Unit\Fake\InMemoryPostCache;
use SocialNetwork\Core\Tests\Unit\Fake\InMemoryPostNotificationChannel;
use SocialNetwork\Core\Tests\Unit\Support\InterruptedFeedSource;
use SocialNetwork\Core\Tests\Unit\Support\InterruptedFriendshipRepository;
use SocialNetwork\Core\Tests\Unit\Support\InterruptedPostRepository;
use SocialNetwork\CoreContract\FeedFixture;

/**
 * Несколько воркеров: пока один обрабатывает событие, другой целиком обрабатывает следующее. Чужое действие
 * вклинивается после чтения из БД, до записи в кэш. Лента и кэш должны остаться такими же, как при обработке по очереди.
 */
final class ApplyFeedEventConcurrencyTest extends TestCase
{
    private const int AUTHOR = 1;
    private const int READER = 2;

    private InMemoryFeedStorage $storage;
    private InterruptedPostRepository $posts;
    private InterruptedFriendshipRepository $friendships;
    private InterruptedFeedSource $feedSource;
    private InMemoryFeedCache $feedCache;
    private InMemoryPostCache $postCache;
    private InMemoryPostNotificationChannel $notifications;
    private ApplyFeedEventHandler $worker;
    private Post $post;

    protected function setUp(): void
    {
        $this->storage = new InMemoryFeedStorage();
        $this->posts = new InterruptedPostRepository($this->storage->posts());
        $this->friendships = new InterruptedFriendshipRepository($this->storage->friendships());
        $this->feedSource = new InterruptedFeedSource($this->storage->feedSource());
        $this->feedCache = new InMemoryFeedCache();
        $this->postCache = new InMemoryPostCache();
        $this->notifications = new InMemoryPostNotificationChannel();
        $this->worker = new ApplyFeedEventHandler(
            $this->posts,
            $this->friendships,
            $this->feedSource,
            $this->feedCache,
            $this->postCache,
            $this->notifications,
            new InMemoryFeedEventChannel(),
        );
        $this->post = FeedFixture::post(1, self::AUTHOR, 10, 0, 'Первая версия');
        $this->storage->posts()->add($this->post);
    }

    public function testAPostDeletedWhileItIsBeingPublishedStaysDeleted(): void
    {
        $this->readerFollowsWithAFeed();
        $this->posts->afterFind->schedule($this->deletion(...));

        $this->worker->handle(new PostPublished($this->post->id, $this->post->authorId));

        self::assertTrue($this->posts->afterFind->happened());
        $this->assertFeedAndCacheHoldNothing();
        self::assertSame([], $this->notifications->calls(), 'A deleted post is not announced.');
    }

    public function testAPostEditedWhileItIsBeingPublishedShowsTheNewText(): void
    {
        $this->readerFollowsWithAFeed();
        $this->posts->afterFind->schedule(fn () => $this->edit('Вторая версия'));

        $this->worker->handle(new PostPublished($this->post->id, $this->post->authorId));

        self::assertSame(['Вторая версия'], $this->readFeed());
        self::assertSame('Вторая версия', $this->notifications->calls()[0]['post']->text->value);
    }

    public function testTheLaterOfTwoOverlappingEditsWins(): void
    {
        $this->readerFollowsWithAFeed([FeedFixture::entry(1, 10)]);
        $this->edit('Вторая версия', handled: false);
        $this->posts->afterFind->schedule(fn () => $this->edit('Третья версия'));

        $this->worker->handle(new PostEdited($this->post->id));

        self::assertSame(['Третья версия'], $this->readFeed());
    }

    public function testAnEditDuringTheRewriteOfAnEarlierEditWinsToo(): void
    {
        $this->readerFollowsWithAFeed([FeedFixture::entry(1, 10)]);
        $this->edit('Вторая версия', handled: false);
        // Первое чтение и проверка после записи прошли гладко для второй версии, третья появляется между ними.
        $this->posts->afterFind->schedule(function (): void {
            $this->edit('Третья версия', handled: false);
            $this->posts->afterFind->schedule(fn () => $this->edit('Четвёртая версия'));
        });

        $this->worker->handle(new PostEdited($this->post->id));

        self::assertSame(['Четвёртая версия'], $this->readFeed());
    }

    public function testAPostDeletedWhileItsEditIsBeingAppliedLeavesTheCache(): void
    {
        $this->readerFollowsWithAFeed([FeedFixture::entry(1, 10)]);
        $this->posts->afterFind->schedule($this->deletion(...));

        $this->worker->handle(new PostEdited($this->post->id));

        $this->assertFeedAndCacheHoldNothing();
    }

    public function testAFriendRemovedWhileTheirPostsAreBackfilledLeavesNothing(): void
    {
        $this->readerFollowsWithAFeed();
        $this->feedSource->afterAuthorPosts->schedule($this->unfriendAndOpenTheFeed(...));

        $this->worker->handle(new FriendAdded(FeedFixture::userId(self::READER), FeedFixture::userId(self::AUTHOR)));

        self::assertSame([], $this->readFeed());
    }

    public function testAPostDeletedDuringABackfillDoesNotStayInTheFeed(): void
    {
        $this->storage->posts()->add(FeedFixture::post(2, self::AUTHOR, 20, 0, 'Остаётся'));
        $this->readerFollowsWithAFeed();
        $this->feedSource->afterAuthorPosts->schedule($this->deletion(...));

        $this->worker->handle(new FriendAdded(FeedFixture::userId(self::READER), FeedFixture::userId(self::AUTHOR)));

        self::assertSame([FeedFixture::postId(2)->value], $this->cachedFeed());
    }

    public function testAFriendRemovedWhileThePostIsFannedOutDoesNotGetIt(): void
    {
        $this->readerFollowsWithAFeed();
        $this->friendships->afterFollowers->schedule($this->unfriendAndOpenTheFeed(...));

        $this->worker->handle(new PostPublished($this->post->id, $this->post->authorId));

        self::assertSame([], $this->readFeed());
        self::assertSame([], $this->notifications->addressedReaderIds());
    }

    /**
     * @param list<\SocialNetwork\Core\Domain\Feed\FeedEntry> $entries
     */
    private function readerFollowsWithAFeed(array $entries = []): void
    {
        $this->storage->friendships()->add(Friendship::between(FeedFixture::userId(self::READER), FeedFixture::userId(self::AUTHOR)));
        $this->feedCache->materialize(FeedFixture::userId(self::READER), $entries);
    }

    /** Другой воркер: пост удалён, и событие об этом уже обработано. */
    private function deletion(): void
    {
        $this->storage->posts()->delete($this->post->id);
        $this->worker->handle(new PostDeleted($this->post->id, $this->post->authorId));
    }

    private function edit(string $text, bool $handled = true): void
    {
        $this->storage->posts()->update($this->post->edit(PostText::fromString($text)));

        if ($handled) {
            $this->worker->handle(new PostEdited($this->post->id));
        }
    }

    /** Другой воркер: дружба разорвана, событие обработано, и читатель успел открыть ленту заново. */
    private function unfriendAndOpenTheFeed(): void
    {
        $reader = FeedFixture::userId(self::READER);
        $this->storage->friendships()->remove($reader, FeedFixture::userId(self::AUTHOR));
        $this->worker->handle(new FriendRemoved($reader, FeedFixture::userId(self::AUTHOR)));
        $this->readFeed();
    }

    /**
     * Лента, как её увидит читатель.
     *
     * @return list<string> тексты постов
     */
    private function readFeed(): array
    {
        $feed = new GetFeedHandler($this->feedCache, $this->storage->feedSource(), $this->postCache, $this->storage->posts());

        return array_map(
            static fn (Post $post): string => $post->text->value,
            $feed->handle(new GetFeedQuery(FeedFixture::userId(self::READER), '0', '10')),
        );
    }

    /**
     * @return list<string> id постов в кэше ленты читателя
     */
    private function cachedFeed(): array
    {
        return FeedFixture::values($this->feedCache->read(FeedFixture::userId(self::READER), 0, 10) ?? []);
    }

    private function assertFeedAndCacheHoldNothing(): void
    {
        self::assertSame([], $this->cachedFeed(), 'No entry of a deleted post may stay in the feed.');
        self::assertFalse($this->postCache->has($this->post->id), 'The body of a deleted post may not stay cached.');
    }
}
