<?php

declare(strict_types=1);

namespace SocialNetwork\SymfonyApp\Presentation\WebSocket;

/**
 * Токен из заголовков рукопожатия (docs/asyncapi.json): «Authorization: Bearer <token>», а из браузера, где этот
 * заголовок задать нельзя, — «Sec-WebSocket-Protocol: bearer, <token>». Если есть оба, берётся Authorization.
 */
final readonly class HandshakeToken
{
    public const string SUBPROTOCOL = 'bearer';

    private function __construct(
        /** Пустая строка, если токена нет. */
        #[\SensitiveParameter]
        public string $value,
        /** Клиент предложил подпротокол «bearer»: сервер должен его выбрать, иначе браузер разорвёт соединение. */
        public bool $offersSubprotocol,
    ) {
    }

    /**
     * @param string $authorization значение заголовка Authorization или пустая строка
     * @param string $subprotocols значения Sec-WebSocket-Protocol через запятую или пустая строка
     */
    public static function fromHeaders(
        #[\SensitiveParameter]
        string $authorization,
        #[\SensitiveParameter]
        string $subprotocols,
    ): self {
        $offered = array_map(trim(...), explode(',', $subprotocols));
        $offersSubprotocol = $offered[0] === self::SUBPROTOCOL;

        if (preg_match('/^Bearer ([^\s]+)$/iD', $authorization, $matches) === 1) {
            return new self($matches[1], $offersSubprotocol);
        }

        $token = $offersSubprotocol && count($offered) === 2 ? $offered[1] : '';

        return new self($token, $offersSubprotocol);
    }
}
