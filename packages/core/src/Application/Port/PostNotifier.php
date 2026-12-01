<?php

declare(strict_types=1);

namespace SocialNetwork\Core\Application\Port;

use SocialNetwork\Core\Domain\Post\Post;
use SocialNetwork\Core\Domain\User\UserId;

/**
 * Сообщает о новом посте читателям, которые сейчас на связи (обновление ленты в реальном времени).
 * Это не источник данных: пропущенное читатель берёт из своей ленты.
 */
interface PostNotifier
{
    /**
     * Отправляет $post каждому из $readers, кто сейчас на связи; для остальных ничего не накапливается.
     * Best-effort: никогда не бросает исключений, уведомление может потеряться, порядок доставки не гарантирован.
     * Повторный вызов отправляет пост ещё раз. Пустой список ничего не делает.
     *
     * @param list<UserId> $readers без повторов
     */
    public function notify(Post $post, array $readers): void;
}
