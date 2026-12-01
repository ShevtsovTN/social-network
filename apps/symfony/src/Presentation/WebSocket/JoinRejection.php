<?php

declare(strict_types=1);

namespace SocialNetwork\SymfonyApp\Presentation\WebSocket;

/**
 * Почему читателю не дали место.
 */
enum JoinRejection
{
    /** У читателя уже открыто наибольшее число соединений с этим процессом. */
    case ReaderLimitReached;
    /** Процесс держит наибольшее число соединений. */
    case ServerFull;
    /** Нет связи с источником событий или подписаться не удалось. */
    case Unavailable;
}
