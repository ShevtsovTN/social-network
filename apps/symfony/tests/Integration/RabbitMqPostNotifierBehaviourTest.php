<?php

declare(strict_types=1);

namespace SocialNetwork\SymfonyApp\Tests\Integration;

use PHPUnit\Framework\TestCase;
use SocialNetwork\CoreContract\FeedFixture;
use SocialNetwork\SymfonyApp\Infrastructure\RabbitMq\PostExchange;
use SocialNetwork\SymfonyApp\Infrastructure\RabbitMq\PostNotificationSerializer;
use SocialNetwork\SymfonyApp\Infrastructure\RabbitMq\RabbitMqPostNotifier;
use SocialNetwork\SymfonyApp\Infrastructure\RabbitMq\RabbitMqSettings;

use function Amp\delay;

/**
 * То, чего нет в контракте порта: формат сообщения и поведение при сбоях RabbitMQ.
 */
final class RabbitMqPostNotifierBehaviourTest extends TestCase
{
    use UsesRabbitMq;

    private const float TIMEOUT = 1.0;

    private ?string $errorLog = null;
    private string $previousErrorLog = '';

    protected function tearDown(): void
    {
        if ($this->errorLog !== null) {
            ini_set('error_log', $this->previousErrorLog);
            unlink($this->errorLog);
            $this->errorLog = null;
        }

        $this->closeNotificationChannels();
    }

    public function testTheBodyIsTheMessageFromTheAsyncApiContract(): void
    {
        $channel = $this->notificationChannel();
        $channel->subscribe(FeedFixture::userId(1));

        $channel->notifier()->notify(FeedFixture::post(7, 9, text: "Привет / \"мир\"\n"), [FeedFixture::userId(1)]);

        $messages = $channel->takeMessages();
        self::assertCount(1, $messages);
        self::assertSame('application/json', $messages[0]->message->contentType);
        self::assertSame(
            '{"postId":"b0000000-0000-4000-8000-000000000007","postText":"Привет / \"мир\"",'
            . '"author_user_id":"a0000000-0000-4000-8000-000000000009"}',
            $messages[0]->message->body,
        );
    }

    public function testAnUnreachableBrokerIsLoggedAndNotThrown(): void
    {
        $this->captureLog();
        $notifier = $this->notifier(new RabbitMqSettings((string) getenv('RABBITMQ_HOST'), 1, 'nobody', 'nothing'), 0.0);

        for ($attempt = 0; $attempt < 3; ++$attempt) {
            $started = hrtime(true);
            $notifier->notify(FeedFixture::post(1, 9), [FeedFixture::userId(1)]);
            self::assertLessThan(self::TIMEOUT * 3, (hrtime(true) - $started) / 1e9);
        }

        // Брошенные соединения не должны всплыть ошибкой позже: ни при сборке мусора, ни в цикле событий.
        gc_collect_cycles();
        delay(self::TIMEOUT);

        self::assertSame(3, substr_count($this->log(), 'was not announced'));
    }

    public function testAfterAFailureNoNewAttemptsAreMadeForAWhile(): void
    {
        $this->captureLog();
        $notifier = $this->notifier(new RabbitMqSettings((string) getenv('RABBITMQ_HOST'), 1, 'nobody', 'nothing'), 60.0);
        $notifier->notify(FeedFixture::post(1, 9), [FeedFixture::userId(1)]);

        $started = hrtime(true);
        for ($call = 0; $call < 100; ++$call) {
            $notifier->notify(FeedFixture::post(1, 9), [FeedFixture::userId(1)]);
        }

        self::assertLessThan(0.1, (hrtime(true) - $started) / 1e9);
        self::assertSame(1, substr_count($this->log(), 'was not announced'));
    }

    public function testARejectedPasswordIsNotThrownAndNotWrittenToTheLog(): void
    {
        $this->captureLog();
        $notifier = $this->notifier(new RabbitMqSettings(
            (string) getenv('RABBITMQ_HOST'),
            (int) getenv('RABBITMQ_PORT'),
            (string) getenv('RABBITMQ_USER'),
            'secret-wrong-password',
        ), 0.0);

        $notifier->notify(FeedFixture::post(1, 9), [FeedFixture::userId(1)]);
        gc_collect_cycles();
        delay(self::TIMEOUT);

        self::assertStringContainsString('was not announced', $this->log());
        self::assertStringNotContainsString('secret-wrong-password', $this->log());
    }

    public function testABrokenChannelIsReplacedByTheNextNotification(): void
    {
        $this->captureLog();
        $channel = $this->notificationChannel();
        $reader = FeedFixture::userId(1);
        $channel->subscribe($reader);
        $channel->notifier()->notify(FeedFixture::post(1, 9), [$reader]);
        self::assertCount(1, $channel->takeDelivered());

        // Exchange пропал: брокер закрывает канал отправителя, тот переподключается и объявляет exchange заново.
        $channel->deleteExchange();
        $channel->notifier()->notify(FeedFixture::post(2, 9), [$reader]);
        $channel->restore($reader);
        $channel->takeDelivered();

        $channel->notifier()->notify(FeedFixture::post(3, 9), [$reader]);

        $delivered = $channel->takeDelivered();
        self::assertCount(1, $delivered);
        self::assertSame(FeedFixture::postId(3)->value, $delivered[0]->postId);
        self::assertSame('', $this->log());
    }

    private function notifier(RabbitMqSettings $settings, float $retryDelaySeconds): RabbitMqPostNotifier
    {
        return new RabbitMqPostNotifier(
            $settings,
            new PostExchange('test.feed.posted.unused'),
            new PostNotificationSerializer(),
            self::TIMEOUT,
            $retryDelaySeconds,
        );
    }

    /**
     * Перенаправляет error_log в файл. Вызывается из самого теста: после setUp PHPUnit подставляет свой перехват.
     */
    private function captureLog(): void
    {
        $this->errorLog = (string) tempnam(sys_get_temp_dir(), 'log');
        $this->previousErrorLog = (string) ini_set('error_log', $this->errorLog);
    }

    private function log(): string
    {
        return (string) file_get_contents((string) $this->errorLog);
    }
}
