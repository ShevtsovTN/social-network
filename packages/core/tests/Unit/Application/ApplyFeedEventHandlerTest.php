<?php

declare(strict_types=1);

namespace SocialNetwork\Core\Tests\Unit\Application;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SocialNetwork\Core\Application\ApplyFeedEvent\ApplyFeedEventHandler;
use SocialNetwork\Core\Application\Feed\Event\FeedEvent;
use SocialNetwork\Core\Application\Feed\Event\FriendAdded;
use SocialNetwork\Core\Application\Feed\Event\FriendRemoved;
use SocialNetwork\Core\Application\Feed\Event\PostDeleted;
use SocialNetwork\Core\Application\Feed\Event\PostEdited;
use SocialNetwork\Core\Application\Feed\Event\PostFanOutContinued;
use SocialNetwork\Core\Application\Feed\Event\PostPublished;
use SocialNetwork\Core\Application\Port\FeedFanOutQueue;
use SocialNetwork\Core\Application\Port\PostNotifier;
use SocialNetwork\Core\Domain\Friend\Friendship;
use SocialNetwork\Core\Domain\Post\Post;
use SocialNetwork\Core\Domain\Post\PostId;
use SocialNetwork\Core\Domain\Post\PostText;
use SocialNetwork\Core\Tests\Unit\Fake\InMemoryFeedCache;
use SocialNetwork\Core\Tests\Unit\Fake\InMemoryFeedEventChannel;
use SocialNetwork\Core\Tests\Unit\Fake\InMemoryFeedStorage;
use SocialNetwork\Core\Tests\Unit\Fake\InMemoryPostCache;
use SocialNetwork\Core\Tests\Unit\Fake\InMemoryPostNotificationChannel;
use SocialNetwork\CoreContract\FeedFixture;

final class ApplyFeedEventHandlerTest extends TestCase
{
    private const int AUTHOR = 1;
    private const int FOLLOWER = 2;
    private const int OTHER_FOLLOWER = 3;

    private InMemoryFeedStorage $storage;
    private InMemoryFeedCache $feedCache;
    private InMemoryPostCache $postCache;
    private InMemoryPostNotificationChannel $notifications;
    private InMemoryFeedEventChannel $queue;
    private ApplyFeedEventHandler $handler;

    protected function setUp(): void
    {
        $this->storage = new InMemoryFeedStorage();
        $this->feedCache = new InMemoryFeedCache();
        $this->postCache = new InMemoryPostCache();
        $this->notifications = new InMemoryPostNotificationChannel();
        $this->queue = new InMemoryFeedEventChannel();
        $this->handler = new ApplyFeedEventHandler(
            $this->storage->posts(),
            $this->storage->friendships(),
            $this->storage->feedSource(),
            $this->feedCache,
            $this->postCache,
            $this->notifications,
            $this->queue,
        );
    }

    public function testNewPostGoesIntoExistingFeedsOfFollowersOnly(): void
    {
        $this->follow(self::FOLLOWER, self::AUTHOR);
        $this->follow(self::OTHER_FOLLOWER, self::AUTHOR);
        $this->feedCache->materialize(FeedFixture::userId(self::FOLLOWER), [FeedFixture::entry(10, 10)]);
        $this->storage->posts()->add(FeedFixture::post(1, self::AUTHOR, 20));

        $this->handler->handle(new PostPublished(FeedFixture::postId(1), FeedFixture::userId(self::AUTHOR)));

        self::assertSame($this->postIds(1, 10), $this->feed(self::FOLLOWER));
        self::assertFalse($this->feedCache->has(FeedFixture::userId(self::OTHER_FOLLOWER)));
    }

    public function testNewPostDoesNotGoIntoFeedsOfNonFollowersOrTheAuthor(): void
    {
        $this->feedCache->materialize(FeedFixture::userId(self::FOLLOWER), []);
        $this->feedCache->materialize(FeedFixture::userId(self::AUTHOR), []);
        $this->storage->posts()->add(FeedFixture::post(1, self::AUTHOR, 20));

        $this->handler->handle(new PostPublished(FeedFixture::postId(1), FeedFixture::userId(self::AUTHOR)));

        self::assertSame([], $this->feed(self::FOLLOWER));
        self::assertSame([], $this->feed(self::AUTHOR));
    }

    public function testNewPostBodyIsCachedForReaders(): void
    {
        $post = FeedFixture::post(1, self::AUTHOR, 20, 0, 'Свежий пост');
        $this->storage->posts()->add($post);

        $this->handler->handle(new PostPublished($post->id, $post->authorId));

        self::assertEquals([$post->id->value => $post], $this->postCache->findMany([$post->id]));
    }

    public function testNewPostReachesEveryFollowerAcrossSeveralBatches(): void
    {
        $followers = 1203;
        for ($number = 1; $number <= $followers; ++$number) {
            $this->follow(100 + $number, self::AUTHOR);
        }
        // Лента есть только у каждого второго подписчика.
        for ($number = 2; $number <= $followers; $number += 2) {
            $this->feedCache->materialize(FeedFixture::userId(100 + $number), []);
        }
        $this->storage->posts()->add(FeedFixture::post(1, self::AUTHOR, 20));

        $this->handler->handle(new PostPublished(FeedFixture::postId(1), FeedFixture::userId(self::AUTHOR)));
        $this->processQueuedTasks();

        for ($number = 1; $number <= $followers; ++$number) {
            $reader = FeedFixture::userId(100 + $number);
            if ($number % 2 === 0) {
                self::assertSame($this->postIds(1), $this->feed(100 + $number), "Follower {$number} must get the post.");
            } else {
                self::assertFalse($this->feedCache->has($reader), "Follower {$number} has no feed and must not get one.");
            }
        }
    }

    public function testPublishingAPostThatIsAlreadyGoneDoesNothing(): void
    {
        $this->follow(self::FOLLOWER, self::AUTHOR);
        $this->feedCache->materialize(FeedFixture::userId(self::FOLLOWER), []);

        $this->handler->handle(new PostPublished(FeedFixture::postId(1), FeedFixture::userId(self::AUTHOR)));

        self::assertSame([], $this->feed(self::FOLLOWER));
        self::assertFalse($this->postCache->has(FeedFixture::postId(1)));
    }

    public function testApplyingTheSameEventTwiceChangesNothing(): void
    {
        $this->follow(self::FOLLOWER, self::AUTHOR);
        $this->feedCache->materialize(FeedFixture::userId(self::FOLLOWER), []);
        $this->storage->posts()->add(FeedFixture::post(1, self::AUTHOR, 20));
        $event = new PostPublished(FeedFixture::postId(1), FeedFixture::userId(self::AUTHOR));

        $this->handler->handle($event);
        $this->handler->handle($event);

        self::assertSame($this->postIds(1), $this->feed(self::FOLLOWER));
    }

    public function testNewPostIsAnnouncedToEveryFollowerWithOrWithoutAFeed(): void
    {
        $this->follow(self::FOLLOWER, self::AUTHOR);
        $this->follow(self::OTHER_FOLLOWER, self::AUTHOR);
        $this->feedCache->materialize(FeedFixture::userId(self::FOLLOWER), []);
        $post = FeedFixture::post(1, self::AUTHOR, 20, 0, 'Свежий пост');
        $this->storage->posts()->add($post);

        $this->handler->handle(new PostPublished($post->id, $post->authorId));

        self::assertSame($this->userIds(self::FOLLOWER, self::OTHER_FOLLOWER), $this->notifications->addressedReaderIds());
        self::assertEquals($post, $this->notifications->calls()[0]['post']);
    }

    public function testNewPostIsNotAnnouncedToTheAuthorOrNonFollowers(): void
    {
        // Автор сам кого-то читает, но его самого не читает никто.
        $this->follow(self::AUTHOR, self::FOLLOWER);
        $this->storage->posts()->add(FeedFixture::post(1, self::AUTHOR, 20));

        $this->handler->handle(new PostPublished(FeedFixture::postId(1), FeedFixture::userId(self::AUTHOR)));

        self::assertSame([], $this->notifications->calls());
    }

    public function testFollowersAreAnnouncedInBatches(): void
    {
        $followers = 1203;
        for ($number = 1; $number <= $followers; ++$number) {
            $this->follow(100 + $number, self::AUTHOR);
        }
        $this->storage->posts()->add(FeedFixture::post(1, self::AUTHOR, 20));

        $this->handler->handle(new PostPublished(FeedFixture::postId(1), FeedFixture::userId(self::AUTHOR)));
        $this->processQueuedTasks();

        self::assertSame(
            [500, 500, 203],
            array_map(static fn (array $call): int => count($call['readers']), $this->notifications->calls()),
        );
        self::assertSame($this->userIds(...range(101, 100 + $followers)), $this->notifications->addressedReaderIds());
    }

    public function testOneEventServesOneBatchAndQueuesTheNext(): void
    {
        $this->followMany(1203);
        $this->storage->posts()->add(FeedFixture::post(1, self::AUTHOR, 20));

        $this->handler->handle(new PostPublished(FeedFixture::postId(1), FeedFixture::userId(self::AUTHOR)));

        self::assertCount(500, $this->notifications->addressedReaderIds());
        self::assertEquals([$this->task(600)], $this->queue->pending());
    }

    public function testATaskContinuesAfterItsCursorAndQueuesTheNextOne(): void
    {
        $this->followMany(1203);
        $this->storage->posts()->add(FeedFixture::post(1, self::AUTHOR, 20));

        $this->handler->handle($this->task(600));

        self::assertSame($this->userIds(...range(601, 1100)), $this->notifications->addressedReaderIds());
        self::assertEquals([$this->task(1100)], $this->queue->pending());
    }

    public function testExactlyOneBatchEndsWithAnEmptyTask(): void
    {
        $this->followMany(500);
        $this->storage->posts()->add(FeedFixture::post(1, self::AUTHOR, 20));

        $this->handler->handle(new PostPublished(FeedFixture::postId(1), FeedFixture::userId(self::AUTHOR)));
        $this->processQueuedTasks();

        self::assertCount(1, $this->notifications->calls());
        self::assertSame([], $this->queue->pending());
    }

    public function testLessThanABatchQueuesNothing(): void
    {
        $this->followMany(499);
        $this->storage->posts()->add(FeedFixture::post(1, self::AUTHOR, 20));

        $this->handler->handle(new PostPublished(FeedFixture::postId(1), FeedFixture::userId(self::AUTHOR)));

        self::assertSame([], $this->queue->pending());
    }

    public function testFanOutStopsWhenThePostIsDeletedBetweenBatches(): void
    {
        $this->followMany(1203);
        $this->storage->posts()->add(FeedFixture::post(1, self::AUTHOR, 20));
        $this->handler->handle(new PostPublished(FeedFixture::postId(1), FeedFixture::userId(self::AUTHOR)));

        $this->storage->posts()->delete(FeedFixture::postId(1));
        $this->processQueuedTasks();

        self::assertCount(1, $this->notifications->calls());
        self::assertSame([], $this->queue->pending());
    }

    public function testLaterBatchesCarryTheEditedText(): void
    {
        $this->followMany(501);
        $post = FeedFixture::post(1, self::AUTHOR, 20, 0, 'Старый текст');
        $this->storage->posts()->add($post);
        $this->handler->handle(new PostPublished($post->id, $post->authorId));

        $this->storage->posts()->update($post->edit(PostText::fromString('Новый текст')));
        $this->processQueuedTasks();

        self::assertSame('Новый текст', $this->notifications->calls()[1]['post']->text->value);
        self::assertSame('Новый текст', $this->postCache->findMany([$post->id])[$post->id->value]->text->value);
    }

    public function testATaskThatCannotBeQueuedFailsTheEvent(): void
    {
        $this->followMany(500);
        $this->storage->posts()->add(FeedFixture::post(1, self::AUTHOR, 20));
        $handler = new ApplyFeedEventHandler(
            $this->storage->posts(),
            $this->storage->friendships(),
            $this->storage->feedSource(),
            $this->feedCache,
            $this->postCache,
            $this->notifications,
            new class () implements FeedFanOutQueue {
                public function enqueue(PostFanOutContinued $task): void
                {
                    throw new \RuntimeException('The queue is unavailable.');
                }
            },
        );

        $this->expectExceptionMessage('The queue is unavailable.');

        $handler->handle(new PostPublished(FeedFixture::postId(1), FeedFixture::userId(self::AUTHOR)));
    }

    public function testFeedAlreadyHasThePostWhenTheReaderIsNotified(): void
    {
        $this->follow(self::FOLLOWER, self::AUTHOR);
        $this->feedCache->materialize(FeedFixture::userId(self::FOLLOWER), []);
        $this->storage->posts()->add(FeedFixture::post(1, self::AUTHOR, 20));
        $notifier = new class ($this->feedCache) implements PostNotifier {
            /** @var list<list<PostId>|null> лента первого адресата в момент уведомления */
            public array $feedsSeen = [];

            public function __construct(private readonly InMemoryFeedCache $feedCache)
            {
            }

            public function notify(Post $post, array $readers): void
            {
                $this->feedsSeen[] = $this->feedCache->read($readers[0], 0, 10);
            }
        };
        $handler = new ApplyFeedEventHandler(
            $this->storage->posts(),
            $this->storage->friendships(),
            $this->storage->feedSource(),
            $this->feedCache,
            $this->postCache,
            $notifier,
            $this->queue,
        );

        $handler->handle(new PostPublished(FeedFixture::postId(1), FeedFixture::userId(self::AUTHOR)));

        self::assertEquals([[FeedFixture::postId(1)]], $notifier->feedsSeen);
    }

    public function testRedeliveredEventAnnouncesThePostAgain(): void
    {
        $this->follow(self::FOLLOWER, self::AUTHOR);
        $this->storage->posts()->add(FeedFixture::post(1, self::AUTHOR, 20));
        $event = new PostPublished(FeedFixture::postId(1), FeedFixture::userId(self::AUTHOR));

        $this->handler->handle($event);
        $this->handler->handle($event);

        self::assertCount(2, $this->notifications->calls());
    }

    public function testAPostThatIsAlreadyGoneIsNotAnnounced(): void
    {
        $this->follow(self::FOLLOWER, self::AUTHOR);

        $this->handler->handle(new PostPublished(FeedFixture::postId(1), FeedFixture::userId(self::AUTHOR)));

        self::assertSame([], $this->notifications->calls());
    }

    /**
     * @return iterable<string, array{FeedEvent}>
     */
    public static function eventsWithoutAnnouncement(): iterable
    {
        $author = FeedFixture::userId(self::AUTHOR);
        $follower = FeedFixture::userId(self::FOLLOWER);

        yield 'post edited' => [new PostEdited(FeedFixture::postId(1))];
        yield 'post deleted' => [new PostDeleted(FeedFixture::postId(1), $author)];
        yield 'friend added' => [new FriendAdded($follower, $author)];
        yield 'friend removed' => [new FriendRemoved($follower, $author)];
    }

    #[DataProvider('eventsWithoutAnnouncement')]
    public function testOnlyANewPostIsAnnounced(FeedEvent $event): void
    {
        $this->follow(self::FOLLOWER, self::AUTHOR);
        $this->feedCache->materialize(FeedFixture::userId(self::FOLLOWER), []);
        $this->storage->posts()->add(FeedFixture::post(1, self::AUTHOR, 20));

        $this->handler->handle($event);

        self::assertSame([], $this->notifications->calls());
    }

    public function testEditedPostBodyIsRefreshedFromTheDatabase(): void
    {
        $post = FeedFixture::post(1, self::AUTHOR, 20, 0, 'Старый текст');
        $this->storage->posts()->add($post);
        $this->postCache->putMany([$post]);
        $this->storage->posts()->update($post->edit(PostText::fromString('Новый текст')));

        $this->handler->handle(new PostEdited(FeedFixture::postId(1)));

        self::assertSame('Новый текст', $this->postCache->findMany([FeedFixture::postId(1)])[FeedFixture::postId(1)->value]->text->value);
    }

    public function testEditedPostThatIsAlreadyGoneIsDroppedFromTheCache(): void
    {
        $this->postCache->putMany([FeedFixture::post(1, self::AUTHOR, 20)]);

        $this->handler->handle(new PostEdited(FeedFixture::postId(1)));

        self::assertFalse($this->postCache->has(FeedFixture::postId(1)));
    }

    public function testDeletedPostLeavesFeedsOfFollowersAndTheBodyCache(): void
    {
        $this->follow(self::FOLLOWER, self::AUTHOR);
        $this->follow(self::OTHER_FOLLOWER, self::AUTHOR);
        $this->feedCache->materialize(FeedFixture::userId(self::FOLLOWER), [FeedFixture::entry(1, 10), FeedFixture::entry(2, 20)]);
        $this->postCache->putMany([FeedFixture::post(1, self::AUTHOR, 10)]);

        $this->handler->handle(new PostDeleted(FeedFixture::postId(1), FeedFixture::userId(self::AUTHOR)));

        self::assertSame($this->postIds(2), $this->feed(self::FOLLOWER));
        self::assertFalse($this->postCache->has(FeedFixture::postId(1)));
        self::assertFalse($this->feedCache->has(FeedFixture::userId(self::OTHER_FOLLOWER)));
    }

    public function testNewFriendsExistingPostsAreBackfilledIntoAnExistingFeed(): void
    {
        $this->follow(self::FOLLOWER, self::AUTHOR);
        $this->feedCache->materialize(FeedFixture::userId(self::FOLLOWER), [FeedFixture::entry(10, 100)]);
        $this->storage->posts()->add(FeedFixture::post(1, self::AUTHOR, 10));
        $this->storage->posts()->add(FeedFixture::post(2, self::AUTHOR, 20));
        $this->storage->posts()->add(FeedFixture::post(3, self::OTHER_FOLLOWER, 30));

        $this->handler->handle(new FriendAdded(FeedFixture::userId(self::FOLLOWER), FeedFixture::userId(self::AUTHOR)));

        self::assertSame($this->postIds(10, 2, 1), $this->feed(self::FOLLOWER));
    }

    public function testBackfillDoesNotCreateAFeed(): void
    {
        $this->storage->posts()->add(FeedFixture::post(1, self::AUTHOR, 10));

        $this->handler->handle(new FriendAdded(FeedFixture::userId(self::FOLLOWER), FeedFixture::userId(self::AUTHOR)));

        self::assertFalse($this->feedCache->has(FeedFixture::userId(self::FOLLOWER)));
    }

    public function testBackfillOfAFriendWithoutPostsChangesNothing(): void
    {
        $this->feedCache->materialize(FeedFixture::userId(self::FOLLOWER), [FeedFixture::entry(10, 100)]);

        $this->handler->handle(new FriendAdded(FeedFixture::userId(self::FOLLOWER), FeedFixture::userId(self::AUTHOR)));

        self::assertSame($this->postIds(10), $this->feed(self::FOLLOWER));
    }

    public function testBackfillForAFriendshipThatIsAlreadyGoneResetsTheFeed(): void
    {
        $this->feedCache->materialize(FeedFixture::userId(self::FOLLOWER), [FeedFixture::entry(10, 100)]);
        $this->storage->posts()->add(FeedFixture::post(1, self::AUTHOR, 10));

        $this->handler->handle(new FriendAdded(FeedFixture::userId(self::FOLLOWER), FeedFixture::userId(self::AUTHOR)));

        self::assertFalse($this->feedCache->has(FeedFixture::userId(self::FOLLOWER)));
    }

    public function testRemovedFriendResetsTheFeed(): void
    {
        $this->feedCache->materialize(FeedFixture::userId(self::FOLLOWER), [FeedFixture::entry(1, 10)]);
        $this->feedCache->materialize(FeedFixture::userId(self::OTHER_FOLLOWER), [FeedFixture::entry(1, 10)]);

        $this->handler->handle(new FriendRemoved(FeedFixture::userId(self::FOLLOWER), FeedFixture::userId(self::AUTHOR)));

        self::assertFalse($this->feedCache->has(FeedFixture::userId(self::FOLLOWER)));
        self::assertTrue($this->feedCache->has(FeedFixture::userId(self::OTHER_FOLLOWER)));
    }

    public function testUnknownEventIsAProgrammingError(): void
    {
        $this->expectException(\LogicException::class);

        $this->handler->handle(new class implements FeedEvent {
        });
    }

    /**
     * Подписчики автора с номерами 101, 102, ... 100 + $count: их id идут в этом же порядке.
     */
    private function followMany(int $count): void
    {
        for ($number = 1; $number <= $count; ++$number) {
            $this->follow(100 + $number, self::AUTHOR);
        }
    }

    private function task(int $afterFollowerNumber): PostFanOutContinued
    {
        return new PostFanOutContinued(
            FeedFixture::postId(1),
            FeedFixture::userId(self::AUTHOR),
            FeedFixture::userId($afterFollowerNumber),
        );
    }

    /**
     * Обрабатывает поставленные в очередь задачи раздачи, пока они не кончатся.
     */
    private function processQueuedTasks(): void
    {
        while (($received = $this->queue->next(0)) !== null) {
            $this->handler->handle($received->event);
            $this->queue->acknowledge($received);
        }
    }

    private function follow(int $followerNumber, int $authorNumber): void
    {
        $this->storage->friendships()->add(Friendship::between(FeedFixture::userId($followerNumber), FeedFixture::userId($authorNumber)));
    }

    /**
     * @return list<string> отсортированные id пользователей
     */
    private function userIds(int ...$numbers): array
    {
        $ids = array_map(static fn (int $number): string => FeedFixture::userId($number)->value, array_values($numbers));
        sort($ids);

        return $ids;
    }

    /**
     * @return list<string>
     */
    private function postIds(int ...$numbers): array
    {
        return array_map(static fn (int $number): string => FeedFixture::postId($number)->value, $numbers);
    }

    /**
     * @return list<string>
     */
    private function feed(int $readerNumber): array
    {
        $ids = $this->feedCache->read(FeedFixture::userId($readerNumber), 0, 5000);
        self::assertNotNull($ids, 'Feed must exist.');

        return FeedFixture::values($ids);
    }
}
