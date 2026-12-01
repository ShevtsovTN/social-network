<?php

declare(strict_types=1);

namespace SocialNetwork\SymfonyApp\Tests\Unit;

use Amp\Http\Server\DefaultErrorHandler;
use Amp\Http\Server\Driver\Client;
use Amp\Http\Server\Request;
use Amp\Http\Server\Response;
use League\Uri\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SocialNetwork\Core\Application\Authenticate\AuthenticateHandler;
use SocialNetwork\CoreContract\FeedFixture;
use SocialNetwork\SymfonyApp\Infrastructure\Security\HmacTokenService;
use SocialNetwork\SymfonyApp\Presentation\WebSocket\PostFeedAcceptor;
use SocialNetwork\SymfonyApp\Presentation\WebSocket\ReaderConnections;
use SocialNetwork\SymfonyApp\Presentation\WebSocket\ReaderSlot;

/**
 * Рукопожатие по docs/asyncapi.json: кого пускают, с каким статусом отказывают и когда освобождается место.
 */
final class PostFeedAcceptorTest extends TestCase
{
    private HmacTokenService $tokens;
    private FakePostSubscriptions $subscriptions;
    private PostFeedAcceptor $acceptor;
    /** @var list<\Closure> обработчики закрытия TCP-соединений */
    private array $onClose = [];

    protected function setUp(): void
    {
        $this->tokens = new HmacTokenService('test-secret');
        $this->subscriptions = new FakePostSubscriptions();
        $this->onClose = [];
        $this->acceptor = new PostFeedAcceptor(
            new AuthenticateHandler($this->tokens),
            new ReaderConnections($this->subscriptions, 1, 2),
            new DefaultErrorHandler(),
        );
    }

    public function testATokenInTheAuthorizationHeaderOpensTheChannel(): void
    {
        $request = $this->request(['authorization' => 'Bearer ' . $this->token(1)]);

        $response = $this->acceptor->handleHandshake($request);

        self::assertSame(101, $response->getStatus());
        self::assertNull($response->getHeader('sec-websocket-protocol'));
        $slot = $request->getAttribute(ReaderSlot::class);
        self::assertInstanceOf(ReaderSlot::class, $slot);
        self::assertSame(FeedFixture::userId(1)->value, $slot->reader->value);
    }

    public function testABrowserSendsTheTokenAsASubprotocolAndGetsBearerBack(): void
    {
        $response = $this->acceptor->handleHandshake(
            $this->request(['sec-websocket-protocol' => 'bearer, ' . $this->token(1)]),
        );

        self::assertSame(101, $response->getStatus());
        self::assertSame('bearer', $response->getHeader('sec-websocket-protocol'));
    }

    /**
     * @return iterable<string, array{array<string, string>}>
     */
    public static function requestsWithoutAValidToken(): iterable
    {
        yield 'no token' => [[]];
        yield 'forged token' => [['authorization' => 'Bearer v1.a0000000-0000-4000-8000-000000000001.forged']];
        yield 'another scheme' => [['authorization' => 'Basic dXNlcjpwYXNz']];
        yield 'subprotocol without token' => [['sec-websocket-protocol' => 'bearer']];
        yield 'too many subprotocols' => [['sec-websocket-protocol' => 'bearer, one, two']];
    }

    /**
     * @param array<string, string> $headers
     */
    #[DataProvider('requestsWithoutAValidToken')]
    public function testWithoutAValidTokenTheAnswerIs401(array $headers): void
    {
        self::assertSame(401, $this->acceptor->handleHandshake($this->request($headers))->getStatus());
        self::assertSame([], $this->subscriptions->calls);
    }

    public function testATokenInTheUrlIsNotAccepted(): void
    {
        $request = $this->request([], '/post/feed/posted?token=' . $this->token(1));

        self::assertSame(401, $this->acceptor->handleHandshake($request)->getStatus());
    }

    public function testAnotherPathIsNotFound(): void
    {
        $request = $this->request(['authorization' => 'Bearer ' . $this->token(1)], '/post/feed');

        self::assertSame(404, $this->acceptor->handleHandshake($request)->getStatus());
    }

    public function testARequestThatIsNotAnUpgradeTakesNoSlot(): void
    {
        $plain = $this->request(['authorization' => 'Bearer ' . $this->token(1)], upgrade: false);

        self::assertSame(426, $this->acceptor->handleHandshake($plain)->getStatus());
        self::assertSame([], $this->subscriptions->calls);
    }

    public function testRejectionsOfTheContract(): void
    {
        self::assertSame(101, $this->handshake(1)->getStatus());
        self::assertSame(429, $this->handshake(1)->getStatus(), 'The reader is at the limit.');
        self::assertSame(101, $this->handshake(2)->getStatus());
        self::assertSame(503, $this->handshake(3)->getStatus(), 'The process is full.');

        $this->subscriptions->available = false;
        self::assertSame(503, $this->handshake(4)->getStatus(), 'There is no event source.');
    }

    public function testClosingTheConnectionFreesTheSlot(): void
    {
        $this->handshake(1);

        ($this->onClose[0])();

        self::assertSame(101, $this->handshake(1)->getStatus());
        self::assertStringStartsWith('unsubscribe ', $this->subscriptions->calls[1]);
    }

    private function handshake(int $readerNumber): Response
    {
        return $this->acceptor->handleHandshake($this->request(['authorization' => 'Bearer ' . $this->token($readerNumber)]));
    }

    private function token(int $readerNumber): string
    {
        return $this->tokens->issue(FeedFixture::userId($readerNumber));
    }

    /**
     * @param array<string, string> $headers
     */
    private function request(array $headers, string $path = '/post/feed/posted', bool $upgrade = true): Request
    {
        if ($upgrade) {
            $headers += [
                'upgrade' => 'websocket',
                'connection' => 'Upgrade',
                'sec-websocket-key' => base64_encode(str_repeat('k', 16)),
                'sec-websocket-version' => '13',
            ];
        }

        $client = self::createStub(Client::class);
        $client->method('onClose')->willReturnCallback(function (\Closure $onClose): void {
            $this->onClose[] = $onClose;
        });

        return new Request($client, 'GET', Http::new('http://localhost' . $path), $headers);
    }
}
