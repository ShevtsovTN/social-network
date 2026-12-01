<?php

declare(strict_types=1);

namespace SocialNetwork\CoreContract;

use SocialNetwork\Core\Application\Port\PostNotifier;
use SocialNetwork\Core\Domain\User\UserId;

/**
 * Уведомления о постах с обеих сторон: отправитель и принимающая сторона, к которой подключаются читатели.
 * Каждый тест получает свой канал без подключённых читателей и без старых уведомлений.
 */
interface PostNotificationChannel
{
    public function notifier(): PostNotifier;

    /**
     * Подключает читателя. После возврата уведомления, отправленные ему, доходят до канала.
     */
    public function subscribe(UserId $reader): void;

    /**
     * Всё, что дошло до подключённых читателей с прошлого вызова. Реализация дожидается окончания доставки.
     *
     * @return list<DeliveredPostNotification>
     */
    public function takeDelivered(): array;
}
