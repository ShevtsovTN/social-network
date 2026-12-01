<?php

declare(strict_types=1);

namespace SocialNetwork\SymfonyApp\Presentation\Console;

use SocialNetwork\SymfonyApp\Presentation\WebSocket\PostFeedServer;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\ConsoleOutputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * WebSocket-сервер обновления ленты (docs/asyncapi.json): отдельный долгоживущий процесс того же приложения. Вся работа
 * в PostFeedServer, здесь только запуск. При непредвиденной ошибке выходит с кодом 1, перезапуск делает docker compose.
 * Запускать от www-data (как и остальные команды), иначе кэш контейнера Symfony получит неверного владельца.
 */
#[AsCommand(name: 'websocket:serve', description: 'WebSocket-сервер: новые посты друзей в реальном времени')]
final class WebSocketServerCommand extends Command
{
    public function __construct(private readonly PostFeedServer $server)
    {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        try {
            $this->server->run();
        } catch (\Throwable $exception) {
            $errors = $output instanceof ConsoleOutputInterface ? $output->getErrorOutput() : $output;
            $errors->writeln(sprintf('[symfony] websocket server stopped: %s: %s', $exception::class, $exception->getMessage()));

            return Command::FAILURE;
        }

        return Command::SUCCESS;
    }
}
