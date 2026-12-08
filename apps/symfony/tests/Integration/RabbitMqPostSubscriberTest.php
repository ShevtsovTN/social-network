<?php

declare(strict_types=1);

namespace SocialNetwork\SymfonyApp\Tests\Integration;

use Amp\DeferredCancellation;
use Amp\Future;
use PHPUnit\Framework\TestCase;
use SocialNetwork\CoreContract\FeedFixture;
use SocialNetwork\SymfonyApp\Infrastructure\RabbitMq\PostExchange;
use SocialNetwork\SymfonyApp\Infrastructure\RabbitMq\PostNotificationSerializer;
use SocialNetwork\SymfonyApp\Infrastructure\RabbitMq\RabbitMqPostNotifier;
use SocialNetwork\SymfonyApp\Infrastructure\RabbitMq\RabbitMqPostSubscriber;
use SocialNetwork\SymfonyApp\Infrastructure\RabbitMq\RabbitMqSettings;
use SocialNetwork\SymfonyApp\Infrastructure\StderrLogger;
use Throwable;

use function Amp\async;
use function Amp\delay;

/**
 * Принимающая сторона на настоящем RabbitMQ: подписка, отписка, доставка от RabbitMqPostNotifier.
 * Обрыв связи проверяется на запущенном стеке (брокер останавливают).
 */
final class RabbitMqPostSubscriberTest extends TestCase
{
    use UsesRabbitMq;

    private PostExchange $exchange;
    private DeferredCancellation $stop;
    /** @var list<array{string, string}> id читателя и тело */
    private array $received = [];
    private int $lost = 0;
    private ?Future $listening = null;
    private ?string $errorLog = null;
    private string $previousErrorLog = '';

    protected function tearDown(): void
    {
        if ($this->listening !== null) {
            $this->stop->cancel();
            $this->listening->await();
            $this->listening = null;
        }

        if ($this->errorLog !== null) {
            ini_set('error_log', $this->previousErrorLog);
            unlink($this->errorLog);
            $this->errorLog = null;
        }
    }

    public function testASubscribedReaderReceivesItsPostsOnly(): void
    {
        $subscriber = $this->listen($this->rabbitMqSettings());
        $subscriber->subscribe(FeedFixture::userId(1));

        $this->publish(1, 2);

        self::assertCount(1, $this->received);
        self::assertSame(FeedFixture::userId(1)->value, $this->received[0][0]);
        self::assertSame((new PostNotificationSerializer())->toBody(FeedFixture::post(1, 9)), $this->received[0][1]);
        self::assertSame(0, $this->lost);
    }

    public function testAnUnsubscribedReaderReceivesNothing(): void
    {
        $subscriber = $this->listen($this->rabbitMqSettings());
        $subscriber->subscribe(FeedFixture::userId(1));
        $subscriber->subscribe(FeedFixture::userId(2));

        $subscriber->unsubscribe(FeedFixture::userId(1));
        $this->publish(1, 2);

        self::assertSame([FeedFixture::userId(2)->value], array_column($this->received, 0));
    }

    public function testSubscriptionsMadeAtTheSameTimeAllWork(): void
    {
        $subscriber = $this->listen($this->rabbitMqSettings());
        $numbers = range(1, 200);

        Future\await(array_map(
            static fn (int $number): Future => async(static fn () => $subscriber->subscribe(FeedFixture::userId($number))),
            $numbers,
        ));
        $this->publish(...$numbers);

        self::assertCount(200, $this->received);
    }

    public function testUnsubscribingAndSubscribingAgainKeepsTheOrderOfCalls(): void
    {
        $subscriber = $this->listen($this->rabbitMqSettings());
        $reader = FeedFixture::userId(1);
        $subscriber->subscribe($reader);

        $unsubscribing = async(static fn () => $subscriber->unsubscribe($reader));
        $subscribing = async(static fn () => $subscriber->subscribe($reader));
        Future\await([$unsubscribing, $subscribing]);
        $this->publish(1);

        self::assertCount(1, $this->received);
    }

    public function testWithoutTheBrokerNothingCanBeSubscribed(): void
    {
        $this->errorLog = (string) tempnam(sys_get_temp_dir(), 'log');
        $this->previousErrorLog = (string) ini_set('error_log', $this->errorLog);
        $subscriber = $this->listen(new RabbitMqSettings((string) getenv('RABBITMQ_HOST'), 1, 'nobody', 'nothing'), 2.5);

        self::assertFalse($subscriber->isAvailable());
        // Причина пишется один раз, а не при каждой попытке.
        self::assertSame(1, substr_count((string) file_get_contents($this->errorLog), 'notifications are unavailable'));
        self::assertSame(0, $this->lost, 'There was nothing to lose.');

        $subscriber->unsubscribe(FeedFixture::userId(1));
        $this->expectException(Throwable::class);
        $subscriber->subscribe(FeedFixture::userId(1));
    }

    /**
     * Запускает listen() и ждёт связи, но не дольше $seconds.
     */
    private function listen(RabbitMqSettings $settings, float $seconds = 5.0): RabbitMqPostSubscriber
    {
        // Брокер удаляет exchange сам, когда пропадает его последняя привязка вместе с очередью подписчика.
        $this->exchange = new PostExchange('test.feed.posted.subscriber');
        $subscriber = new RabbitMqPostSubscriber($settings, $this->exchange, new StderrLogger('[test]'), 1.0);
        $this->stop = new DeferredCancellation();
        $this->received = [];
        $this->listening = async(fn () => $subscriber->listen(
            function (string $reader, string $body): void {
                $this->received[] = [$reader, $body];
            },
            function (): void {
                ++$this->lost;
            },
            $this->stop->getCancellation(),
        ));

        for ($waited = 0.0; $waited < $seconds && !$subscriber->isAvailable(); $waited += 0.05) {
            delay(0.05);
        }

        return $subscriber;
    }

    private function publish(int ...$readers): void
    {
        $notifier = new RabbitMqPostNotifier($this->rabbitMqSettings(), $this->exchange, new PostNotificationSerializer(), 2.0, 0.0);
        $notifier->notify(FeedFixture::post(1, 9), array_map(FeedFixture::userId(...), array_values($readers)));
        delay(0.2);
    }
}
