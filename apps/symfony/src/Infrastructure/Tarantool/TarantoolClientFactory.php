<?php

declare(strict_types=1);

namespace SocialNetwork\SymfonyApp\Infrastructure\Tarantool;

use Tarantool\Client\Client;

final class TarantoolClientFactory
{
    // Те же пределы ожидания, что у PdoConnectionFactory: подключение 2 с, ответ 3 с.
    private const float CONNECT_TIMEOUT_SECONDS = 2.0;
    private const float SOCKET_TIMEOUT_SECONDS = 3.0;

    private function __construct()
    {
    }

    /**
     * Клиент подключается при первом запросе, а не при создании. Постоянное соединение (php-fpm, как PDO::ATTR_PERSISTENT)
     * аутентифицируется один раз на соединение; после сбоя клиент закрывает его, и следующий запрос открывает новое.
     * Повторов запроса нет (max_retries не задан): сбой хранилища виден приложению сразу, как у PDO.
     * После любого сбоя соединение закрывается (CloseConnectionOnFailure), иначе постоянное соединение, не прошедшее вход,
     * остаётся в воркере php-fpm и отвечает отказом в доступе до его перезапуска.
     */
    public static function create(string $host, int $port, string $user, #[\SensitiveParameter] string $password, bool $persistent): Client
    {
        $client = Client::fromOptions([
            'uri' => sprintf('tcp://%s:%d', $host, $port),
            'username' => $user,
            'password' => $password,
            'persistent' => $persistent,
            'connect_timeout' => self::CONNECT_TIMEOUT_SECONDS,
            'socket_timeout' => self::SOCKET_TIMEOUT_SECONDS,
        ]);

        // Первым в цепочке, снаружи аутентификации: закрывать соединение нужно и при её сбое.
        return $client->withPrependedMiddleware(new CloseConnectionOnFailure());
    }
}
