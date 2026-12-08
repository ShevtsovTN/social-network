<?php

declare(strict_types=1);

namespace SocialNetwork\SymfonyApp\Infrastructure\Tarantool;

use Tarantool\Client\Handler\Handler;
use Tarantool\Client\Middleware\Middleware;
use Tarantool\Client\Request\Request;
use Tarantool\Client\Response;

/**
 * Закрывает соединение после любого сбоя запроса, включая сбой аутентификации.
 *
 * Без этого постоянное соединение (php-fpm) ломается навсегда. Клиент читает приветствие сервера и по нему решает,
 * что соединение уже аутентифицировано, поэтому открытое, но не прошедшее аутентификацию соединение (например, Tarantool
 * ещё поднимается после перезапуска и отвечает «Instance bootstrap hasn't finished yet» на вход) считается готовым,
 * и все следующие запросы воркера идут от гостя и получают отказ в доступе. Закрытое соединение следующий запрос открывает
 * заново и проходит вход. Ошибки UDF (повторный id) тоже закрывают соединение: они редки, а цена — одно переподключение.
 */
final class CloseConnectionOnFailure implements Middleware
{
    public function process(Request $request, Handler $handler): Response
    {
        try {
            return $handler->handle($request);
        } catch (\Throwable $failure) {
            $handler->getConnection()->close();

            throw $failure;
        }
    }
}
