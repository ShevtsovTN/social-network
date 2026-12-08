<?php

declare(strict_types=1);

namespace SocialNetwork\CoreContract;

use PHPUnit\Framework\TestCase;
use SocialNetwork\Core\Domain\Post\PostText;

/**
 * Контракт порта PostNotifier.
 */
abstract class PostNotifierContractTest extends TestCase
{
    abstract protected function createChannel(): PostNotificationChannel;

    public function testAConnectedReaderGetsThePost(): void
    {
        $channel = $this->createChannel();
        $channel->subscribe(FeedFixture::userId(1));
        $post = FeedFixture::post(7, 9, text: "Первая строка\nвторая: \"кавычки\", \\обратная черта, </тег> и 🎉");

        $channel->notifier()->notify($post, [FeedFixture::userId(1)]);

        self::assertEquals(
            [new DeliveredPostNotification(
                FeedFixture::userId(1)->value,
                $post->id->value,
                $post->authorId->value,
                $post->text->value,
            )],
            $channel->takeDelivered(),
        );
    }

    public function testTheLongestTextArrivesWhole(): void
    {
        $channel = $this->createChannel();
        $channel->subscribe(FeedFixture::userId(1));
        $text = str_repeat('🎉', PostText::MAX_LENGTH);

        $channel->notifier()->notify(FeedFixture::post(1, 9, text: $text), [FeedFixture::userId(1)]);

        $delivered = $channel->takeDelivered();
        self::assertCount(1, $delivered);
        self::assertSame($text, $delivered[0]->text);
    }

    public function testOnlyAddressedReadersGetThePost(): void
    {
        $channel = $this->createChannel();
        foreach ([1, 2, 3] as $number) {
            $channel->subscribe(FeedFixture::userId($number));
        }

        // Читатель 4 не на связи: он не мешает остальным.
        $channel->notifier()->notify(
            FeedFixture::post(1, 9),
            [FeedFixture::userId(1), FeedFixture::userId(4), FeedFixture::userId(3)],
        );

        self::assertSame($this->readerValues(1, 3), $this->readersOf($channel->takeDelivered()));
    }

    public function testNothingIsKeptForReadersWhoConnectLater(): void
    {
        $channel = $this->createChannel();

        $channel->notifier()->notify(FeedFixture::post(1, 9), [FeedFixture::userId(1)]);
        $channel->subscribe(FeedFixture::userId(1));

        self::assertSame([], $channel->takeDelivered());
    }

    public function testAnEmptyListOfReadersDeliversNothing(): void
    {
        $channel = $this->createChannel();
        $channel->subscribe(FeedFixture::userId(1));

        $channel->notifier()->notify(FeedFixture::post(1, 9), []);

        self::assertSame([], $channel->takeDelivered());
    }

    public function testEveryReaderOfABigBatchGetsItsOwnCopy(): void
    {
        $channel = $this->createChannel();
        $numbers = range(1, 500);
        $readers = array_map(FeedFixture::userId(...), $numbers);
        foreach ($readers as $reader) {
            $channel->subscribe($reader);
        }

        $channel->notifier()->notify(FeedFixture::post(1, 999), $readers);

        self::assertSame($this->readerValues(...$numbers), $this->readersOf($channel->takeDelivered()));
    }

    public function testEveryCallDeliversAgain(): void
    {
        $channel = $this->createChannel();
        $channel->subscribe(FeedFixture::userId(1));
        $post = FeedFixture::post(1, 9);

        $channel->notifier()->notify($post, [FeedFixture::userId(1)]);
        $channel->notifier()->notify($post, [FeedFixture::userId(1)]);

        self::assertCount(2, $channel->takeDelivered());
        self::assertSame([], $channel->takeDelivered());
    }

    /**
     * @return list<string>
     */
    private function readerValues(int ...$numbers): array
    {
        $values = array_map(static fn (int $number): string => FeedFixture::userId($number)->value, array_values($numbers));
        sort($values);

        return $values;
    }

    /**
     * @param list<DeliveredPostNotification> $delivered
     *
     * @return list<string> отсортированные id: порядок доставки не гарантирован
     */
    private function readersOf(array $delivered): array
    {
        $readers = array_map(static fn (DeliveredPostNotification $notification): string => $notification->readerId, $delivered);
        sort($readers);

        return $readers;
    }
}
