<?php

declare(strict_types=1);

namespace SocialNetwork\CoreContract;

/**
 * Уведомление о посте в том виде, в каком оно дошло до читателя. Значения строковые: реализация канала достаёт их
 * из своего формата сообщения, формат проверяют тесты приложения.
 */
final readonly class DeliveredPostNotification
{
    public function __construct(
        public string $readerId,
        public string $postId,
        public string $authorId,
        public string $text,
    ) {
    }
}
