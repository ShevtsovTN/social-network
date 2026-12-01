<?php

declare(strict_types=1);

namespace SocialNetwork\SymfonyApp\Presentation\WebSocket;

use Amp\Cancellation;
use Closure;
use SocialNetwork\Core\Domain\User\UserId;
use Throwable;

/**
 * Откуда WebSocket-сервер получает уведомления о новых постах. Реализация — в Infrastructure.
 */
interface PostSubscriptions
{
    /**
     * Держит связь с источником событий, пока не отменён $stop; сбои переживает сама.
     *
     * @param Closure(string, string): void $onNotification id читателя и готовое тело сообщения; не должен бросать
     * @param Closure(): void $onLost связь потеряна: все подписки пропали, уведомления за это время тоже
     */
    public function listen(Closure $onNotification, Closure $onLost, Cancellation $stop): void;

    /**
     * Есть ли сейчас связь, то есть можно ли подписывать читателей.
     */
    public function isAvailable(): bool;

    /**
     * После возврата уведомления для читателя доходят до $onNotification. Повторный вызов ничего не меняет.
     *
     * @throws Throwable подписать не удалось
     */
    public function subscribe(UserId $reader): void;

    /**
     * Перестаёт получать уведомления читателя. Не бросает исключений. Вызовы subscribe() и unsubscribe()
     * действуют в том порядке, в котором сделаны, даже если предыдущий ещё не вернулся.
     */
    public function unsubscribe(UserId $reader): void;
}
