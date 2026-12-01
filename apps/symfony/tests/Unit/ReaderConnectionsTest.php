<?php

declare(strict_types=1);

namespace SocialNetwork\SymfonyApp\Tests\Unit;

use Amp\DeferredFuture;
use Amp\Websocket\WebsocketClient;
use PHPUnit\Framework\TestCase;
use SocialNetwork\Core\Domain\User\UserId;
use SocialNetwork\CoreContract\FeedFixture;
use SocialNetwork\SymfonyApp\Presentation\WebSocket\JoinRejection;
use SocialNetwork\SymfonyApp\Presentation\WebSocket\ReaderConnections;
use SocialNetwork\SymfonyApp\Presentation\WebSocket\ReaderSlot;

use function Amp\async;
use function Amp\delay;

final class ReaderConnectionsTest extends TestCase
{
    private FakePostSubscriptions $subscriptions;
    private ReaderConnections $connections;
    /** @var list<array{int, string}> id соединения и отправленный ему текст */
    private array $sent = [];
    /** @var list<array{int, int}> id соединения и код закрытия */
    private array $closed = [];

    protected function setUp(): void
    {
        $this->subscriptions = new FakePostSubscriptions();
        $this->connections = new ReaderConnections($this->subscriptions, 2, 3);
        $this->sent = [];
        $this->closed = [];
    }

    public function testTheFirstConnectionSubscribesTheReaderAndTheLastOneUnsubscribes(): void
    {
        $first = $this->join(1);
        $second = $this->join(1);
        self::assertSame([$this->call('subscribe', 1)], $this->subscriptions->calls);

        $this->connections->leave($first);
        self::assertCount(1, $this->subscriptions->calls);

        $this->connections->leave($second);
        self::assertSame([$this->call('subscribe', 1), $this->call('unsubscribe', 1)], $this->subscriptions->calls);

        $this->join(1);
        self::assertSame($this->call('subscribe', 1), $this->subscriptions->calls[2]);
    }

    public function testLeavingTwiceFreesTheSlotOnce(): void
    {
        $first = $this->join(1);
        $this->join(1);

        $this->connections->leave($first);
        $this->connections->leave($first);

        self::assertCount(1, $this->subscriptions->calls);
        $this->join(1);
        self::assertSame(JoinRejection::ReaderLimitReached, $this->connections->join($this->reader(1)));
    }

    public function testAReaderHasALimitedNumberOfConnections(): void
    {
        $first = $this->join(1);
        $this->join(1);

        self::assertSame(JoinRejection::ReaderLimitReached, $this->connections->join($this->reader(1)));

        $this->connections->leave($first);
        $this->join(1);
    }

    public function testTheProcessHasALimitedNumberOfConnections(): void
    {
        $this->join(1);
        $second = $this->join(2);
        $this->join(3);

        self::assertSame(JoinRejection::ServerFull, $this->connections->join($this->reader(4)));

        $this->connections->leave($second);
        $this->join(4);
    }

    public function testHandshakesWaitingForTheSubscriptionAlreadyCountAndShareIt(): void
    {
        $this->subscriptions->gate = new DeferredFuture();
        $waiting = [
            async(fn () => $this->connections->join($this->reader(1))),
            async(fn () => $this->connections->join($this->reader(1))),
            async(fn () => $this->connections->join($this->reader(1))),
        ];
        delay(0);

        $this->subscriptions->gate->complete();
        [$first, $second, $third] = array_map(static fn ($future) => $future->await(), $waiting);

        self::assertInstanceOf(ReaderSlot::class, $first);
        self::assertInstanceOf(ReaderSlot::class, $second);
        self::assertSame(JoinRejection::ReaderLimitReached, $third);
        self::assertSame([$this->call('subscribe', 1)], $this->subscriptions->calls);
    }

    public function testNobodyJoinsWithoutAConnectionToTheEventSource(): void
    {
        $this->subscriptions->available = false;

        self::assertSame(JoinRejection::Unavailable, $this->connections->join($this->reader(1)));
        self::assertSame([], $this->subscriptions->calls);
    }

    public function testAFailedSubscriptionFreesTheSlotAndIsTriedAgain(): void
    {
        $this->subscriptions->failing = true;
        for ($attempt = 0; $attempt < 5; ++$attempt) {
            self::assertSame(JoinRejection::Unavailable, $this->connections->join($this->reader(1)));
        }

        $this->subscriptions->failing = false;
        $this->join(1);
        $this->join(2);
        $this->join(3);
    }

    public function testAMessageGoesToEveryConnectionOfTheReaderOnly(): void
    {
        self::assertTrue($this->connections->attach($this->join(1), $this->client(11)));
        self::assertTrue($this->connections->attach($this->join(1), $this->client(12)));
        self::assertTrue($this->connections->attach($this->join(2), $this->client(21)));

        $this->connections->deliver($this->reader(1)->value, 'message');
        $this->connections->deliver($this->reader(3)->value, 'for nobody');
        delay(0);

        self::assertSame([[11, 'message'], [12, 'message']], $this->sent);
    }

    public function testAHandshakeWithoutAnOpenConnectionReceivesNothing(): void
    {
        $this->join(1);

        $this->connections->deliver($this->reader(1)->value, 'message');
        delay(0);

        self::assertSame([], $this->sent);
    }

    public function testASlowConnectionDoesNotAccumulateMessagesWithoutLimit(): void
    {
        $release = new DeferredFuture();
        $this->connections->attach($this->join(1), $this->client(11, $release));

        for ($number = 0; $number < 100; ++$number) {
            $this->connections->deliver($this->reader(1)->value, 'message');
        }
        delay(0);
        self::assertCount(32, $this->sent);

        $release->complete();
        delay(0);
        $this->connections->deliver($this->reader(1)->value, 'next');
        delay(0);

        self::assertCount(33, $this->sent);
    }

    public function testLosingTheEventSourceClosesEveryConnectionAndRevokesTheSlots(): void
    {
        $open = $this->join(1);
        $this->connections->attach($open, $this->client(11));
        $handshaking = $this->join(2);

        $this->connections->closeAll(1012, 'lost');
        delay(0);

        self::assertSame([[11, 1012]], $this->closed);
        self::assertFalse($this->connections->attach($handshaking, $this->client(21)), 'The subscription is gone.');

        // Отозванные места свободны и не вызывают отписку; новое соединение подписывается заново.
        $this->connections->leave($open);
        $this->join(1);
        $this->join(1);
        $this->join(2);
        self::assertSame(
            [$this->call('subscribe', 1), $this->call('subscribe', 2), $this->call('subscribe', 1), $this->call('subscribe', 2)],
            $this->subscriptions->calls,
        );
    }

    public function testASubscriptionLostWhileWaitingForItIsRejected(): void
    {
        $this->subscriptions->gate = new DeferredFuture();
        $waiting = async(fn () => $this->connections->join($this->reader(1)));
        delay(0);

        $this->connections->closeAll(1012, 'lost');
        $this->subscriptions->gate->complete();

        self::assertSame(JoinRejection::Unavailable, $waiting->await());
    }

    private function reader(int $number): UserId
    {
        return FeedFixture::userId($number);
    }

    private function call(string $method, int $number): string
    {
        return $method . ' ' . $this->reader($number)->value;
    }

    private function join(int $number): ReaderSlot
    {
        $slot = $this->connections->join($this->reader($number));
        self::assertInstanceOf(ReaderSlot::class, $slot);

        return $slot;
    }

    /**
     * Соединение, записывающее отправки и закрытия. С $blockedUntil отправка не завершается до этого момента.
     */
    private function client(int $id, ?DeferredFuture $blockedUntil = null): WebsocketClient
    {
        $client = self::createStub(WebsocketClient::class);
        $client->method('getId')->willReturn($id);
        $client->method('sendText')->willReturnCallback(function (string $data) use ($id, $blockedUntil): void {
            $this->sent[] = [$id, $data];
            $blockedUntil?->getFuture()->await();
        });
        $client->method('close')->willReturnCallback(function (int $code) use ($id): void {
            $this->closed[] = [$id, $code];
        });

        return $client;
    }
}
