<?php

declare(strict_types=1);

namespace SocialNetwork\SymfonyApp\Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SocialNetwork\SymfonyApp\Presentation\WebSocket\HandshakeToken;

final class HandshakeTokenTest extends TestCase
{
    /**
     * @return iterable<string, array{string, string, string, bool}>
     */
    public static function headers(): iterable
    {
        yield 'authorization' => ['Bearer v1.abc.def', '', 'v1.abc.def', false];
        yield 'scheme is case insensitive' => ['bearer token', '', 'token', false];
        yield 'subprotocol' => ['', 'bearer, v1.abc.def', 'v1.abc.def', true];
        yield 'subprotocol without a space' => ['', 'bearer,token', 'token', true];
        yield 'both: authorization wins, the subprotocol is still answered' => ['Bearer first', 'bearer, second', 'first', true];
        yield 'nothing' => ['', '', '', false];
        yield 'another scheme' => ['Basic dXNlcjpwYXNz', '', '', false];
        yield 'token with spaces' => ['Bearer a b', '', '', false];
        yield 'bearer without a token' => ['', 'bearer', '', true];
        yield 'extra subprotocols' => ['', 'bearer, one, two', '', true];
        yield 'bearer is not the first' => ['', 'chat, bearer, token', '', false];
        yield 'another subprotocol' => ['', 'chat', '', false];
    }

    #[DataProvider('headers')]
    public function testReadsTheTokenFromTheHandshakeHeaders(string $authorization, string $subprotocols, string $token, bool $offers): void
    {
        $result = HandshakeToken::fromHeaders($authorization, $subprotocols);

        self::assertSame($token, $result->value);
        self::assertSame($offers, $result->offersSubprotocol);
    }
}
