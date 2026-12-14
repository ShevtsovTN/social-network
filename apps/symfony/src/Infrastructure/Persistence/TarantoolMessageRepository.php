<?php

declare(strict_types=1);

namespace SocialNetwork\SymfonyApp\Infrastructure\Persistence;

use DateTimeImmutable;
use SocialNetwork\Core\Application\Port\MessageRepository;
use SocialNetwork\Core\Domain\Dialog\DialogId;
use SocialNetwork\Core\Domain\Dialog\DialogPageRequest;
use SocialNetwork\Core\Domain\Dialog\Message;
use SocialNetwork\Core\Domain\Dialog\MessageId;
use SocialNetwork\Core\Domain\Dialog\MessageText;
use SocialNetwork\Core\Domain\User\UserId;
use Tarantool\Client\Client;

/**
 * Сообщения в Tarantool (ДЗ «Применение In-Memory СУБД»). Приложение только вызывает UDF dialogs.send и dialogs.list:
 * прямых запросов в space нет, у пользователя приложения права только на эти функции. Проверки данных, вставка и
 * страница диалога с курсором выполняются на стороне Tarantool (social-network-docker/tarantool/dialogs.lua).
 */
final readonly class TarantoolMessageRepository implements MessageRepository
{
    private const int MICROSECONDS_IN_SECOND = 1_000_000;

    public function __construct(private Client $client)
    {
    }

    public function add(Message $message): void
    {
        $this->client->call(
            'dialogs.send',
            $message->dialogId->value,
            $message->id->value,
            $message->senderId->value,
            $message->recipientId->value,
            $message->text->value,
            self::toMicroseconds($message->sentAt),
        );
    }

    public function findPage(DialogId $dialogId, DialogPageRequest $page): array
    {
        // Функция возвращает одно значение: страницу от старых сообщений к новым, [id, sender_id, recipient_id, text, created_at].
        [$rows] = $this->client->call('dialogs.list', $dialogId->value, $page->limit, $page->before?->value);

        return array_map(self::messageFromRow(...), $rows);
    }

    private static function toMicroseconds(DateTimeImmutable $moment): int
    {
        return (int) $moment->format('Uu');
    }

    /**
     * @param array{0: string, 1: string, 2: string, 3: string, 4: int} $row
     */
    private static function messageFromRow(array $row): Message
    {
        $sentAt = DateTimeImmutable::createFromFormat(
            'U.u',
            sprintf('%d.%06d', intdiv($row[4], self::MICROSECONDS_IN_SECOND), $row[4] % self::MICROSECONDS_IN_SECOND),
        );
        \assert($sentAt instanceof DateTimeImmutable);

        return Message::reconstitute(
            MessageId::fromString($row[0]),
            UserId::fromString($row[1]),
            UserId::fromString($row[2]),
            MessageText::fromString($row[3]),
            $sentAt,
        );
    }
}
