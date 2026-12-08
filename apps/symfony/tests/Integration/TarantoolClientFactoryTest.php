<?php

declare(strict_types=1);

namespace SocialNetwork\SymfonyApp\Tests\Integration;

use PHPUnit\Framework\TestCase;
use SocialNetwork\SymfonyApp\Infrastructure\Tarantool\TarantoolClientFactory;
use Tarantool\Client\Exception\RequestFailed;

/**
 * Постоянное соединение должно переживать неудачный вход. Воркер php-fpm держит такое соединение между запросами; клиент
 * считает уже открытое соединение аутентифицированным. Без закрытия после сбоя за неудачным входом (в жизни — перезапуск
 * Tarantool, который при старте отвечает отказом на вход) все следующие запросы воркера шли бы от гостя.
 */
final class TarantoolClientFactoryTest extends TestCase
{
    private const string DIALOG = 'd0000000-0000-4000-8000-0000000000ff';

    public function testPersistentConnectionRecoversAfterFailedLogin(): void
    {
        $wrongPassword = TarantoolClientFactory::create($this->host(), $this->port(), $this->user(), 'not-the-password', true);

        try {
            $wrongPassword->call('dialogs.list', self::DIALOG, 1);
            self::fail('Вход с неверным паролем должен завершиться ошибкой.');
        } catch (RequestFailed) {
            // ожидаемо
        }

        // Та же пара «адрес, постоянное соединение»: новый клиент с верным паролем обязан войти заново.
        $correct = TarantoolClientFactory::create($this->host(), $this->port(), $this->user(), $this->password(), true);

        self::assertSame([[]], $correct->call('dialogs.list', self::DIALOG, 1));
    }

    public function testApplicationUserCannotReachTheSpaceDirectly(): void
    {
        $client = TarantoolClientFactory::create($this->host(), $this->port(), $this->user(), $this->password(), false);

        $this->expectException(RequestFailed::class);

        $client->evaluate('return box.space.dialog_messages:count()');
    }

    private function host(): string
    {
        return (string) getenv('TARANTOOL_HOST');
    }

    private function port(): int
    {
        return (int) getenv('TARANTOOL_PORT');
    }

    private function user(): string
    {
        return (string) getenv('TARANTOOL_USER');
    }

    private function password(): string
    {
        return (string) getenv('TARANTOOL_PASSWORD');
    }
}
