<?php

declare(strict_types=1);

namespace SocialNetwork\Core\Tests\Unit\Support;

/**
 * Действие «другого воркера», которое выполняется в середине обработки события: сразу после очередного чтения из БД,
 * когда данные уже прочитаны, а в кэш ещё не записаны. Выполняется один раз.
 */
final class Interruption
{
    private ?\Closure $action = null;
    private int $readsToSkip = 0;

    public function schedule(\Closure $action, int $readsToSkip = 0): void
    {
        $this->action = $action;
        $this->readsToSkip = $readsToSkip;
    }

    public function afterRead(): void
    {
        if ($this->action === null || $this->readsToSkip-- > 0) {
            return;
        }

        $action = $this->action;
        $this->action = null;
        $action();
    }

    public function happened(): bool
    {
        return $this->action === null;
    }
}
