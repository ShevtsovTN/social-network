<?php

declare(strict_types=1);

namespace SocialNetwork\SymfonyApp\Infrastructure;

use Psr\Log\AbstractLogger;
use Psr\Log\LogLevel;

/**
 * Лог долгоживущих процессов (WebSocket-сервер) в stderr, по строке на сообщение. Отладочные записи не пишутся,
 * контекст тоже: в нём библиотека передаёт объекты запросов, а в них есть токен.
 */
final class StderrLogger extends AbstractLogger
{
    public function __construct(private readonly string $prefix)
    {
    }

    public function log($level, string|\Stringable $message, array $context = []): void
    {
        if ($level === LogLevel::DEBUG) {
            return;
        }

        $exception = $context['exception'] ?? null;
        $cause = $exception instanceof \Throwable
            ? sprintf(' (%s: %s)', $exception::class, $exception->getMessage())
            : '';

        error_log(sprintf('%s %s: %s%s', $this->prefix, is_string($level) ? $level : 'log', $message, $cause));
    }
}
