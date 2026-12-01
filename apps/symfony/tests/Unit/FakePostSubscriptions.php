<?php

declare(strict_types=1);

namespace SocialNetwork\SymfonyApp\Tests\Unit;

use Amp\Cancellation;
use Amp\DeferredFuture;
use Closure;
use SocialNetwork\Core\Domain\User\UserId;
use SocialNetwork\SymfonyApp\Presentation\WebSocket\PostSubscriptions;

/**
 * Подписки в памяти: записывает вызовы, умеет «не иметь связи», отказывать и задерживать подписку.
 */
final class FakePostSubscriptions implements PostSubscriptions
{
    /** @var list<string> «subscribe <id>» и «unsubscribe <id>» в порядке вызовов */
    public array $calls = [];
    public bool $available = true;
    public bool $failing = false;
    /** Пока задано, subscribe() ждёт завершения этого future. */
    public ?DeferredFuture $gate = null;

    public function listen(Closure $onNotification, Closure $onLost, Cancellation $stop): void
    {
        throw new \LogicException('Not used by these tests.');
    }

    public function isAvailable(): bool
    {
        return $this->available;
    }

    public function subscribe(UserId $reader): void
    {
        $this->calls[] = 'subscribe ' . $reader->value;
        $this->gate?->getFuture()->await();

        if ($this->failing) {
            throw new \RuntimeException('Subscription refused.');
        }
    }

    public function unsubscribe(UserId $reader): void
    {
        $this->calls[] = 'unsubscribe ' . $reader->value;
    }
}
