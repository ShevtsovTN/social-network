<?php

declare(strict_types=1);

namespace SocialNetwork\SymfonyApp\Infrastructure\RabbitMq;

use SocialNetwork\Core\Domain\Post\Post;

/**
 * Тело уведомления — готовое сообщение Post из docs/asyncapi.json: WebSocket-сервер передаёт его клиенту как есть.
 */
final readonly class PostNotificationSerializer
{
    public function toBody(Post $post): string
    {
        // Имя author_user_id взято из AsyncAPI-спецификации OTUS, хотя остальные поля в camelCase.
        return json_encode([
            'postId' => $post->id->value,
            'postText' => $post->text->value,
            'author_user_id' => $post->authorId->value,
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }
}
