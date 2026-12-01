<?php

declare(strict_types=1);

namespace SocialNetwork\SymfonyApp\Presentation\WebSocket;

use SocialNetwork\Core\Domain\User\UserId;

/**
 * Место одного соединения читателя: занимается при рукопожатии и освобождается, когда соединение закрыто.
 */
final readonly class ReaderSlot
{
    public function __construct(
        public UserId $reader,
        public int $number,
    ) {
    }
}
