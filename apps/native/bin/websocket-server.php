<?php

declare(strict_types=1);

/**
 * WebSocket-сервер обновления ленты (docs/asyncapi.json): отдельный долгоживущий процесс того же приложения. Вся работа
 * в PostFeedServer, здесь только запуск. При непредвиденной ошибке выходит с кодом 1, перезапуск делает docker compose.
 */

use SocialNetwork\NativeApp\Presentation\WebSocket\PostFeedServer;

require __DIR__ . '/../vendor/autoload.php';

if (PHP_SAPI !== 'cli') {
    exit(1);
}

try {
    $container = require __DIR__ . '/../config/container.php';
    $container[PostFeedServer::class]()->run();
} catch (Throwable $exception) {
    fwrite(STDERR, sprintf("[native] websocket server stopped: %s: %s\n", $exception::class, $exception->getMessage()));
    exit(1);
}
