<?php

declare(strict_types=1);

namespace SocialNetwork\Core\Tests\Unit\Fake;

use SocialNetwork\Core\Application\Port\PostNotifier;
use SocialNetwork\Core\Domain\Post\Post;
use SocialNetwork\Core\Domain\User\UserId;
use SocialNetwork\CoreContract\DeliveredPostNotification;
use SocialNetwork\CoreContract\PostNotificationChannel;

/**
 * Уведомления в памяти: отправитель и канал в одном объекте. Кроме доставленного подключённым читателям
 * запоминает каждый вызов notify(), чтобы тесты use case видели всех адресатов.
 */
final class InMemoryPostNotificationChannel implements PostNotificationChannel, PostNotifier
{
    /** @var array<string, true> id подключённых читателей */
    private array $connected = [];
    /** @var list<DeliveredPostNotification> */
    private array $delivered = [];
    /** @var list<array{post: Post, readers: list<UserId>}> */
    private array $calls = [];

    public function notifier(): PostNotifier
    {
        return $this;
    }

    public function subscribe(UserId $reader): void
    {
        $this->connected[$reader->value] = true;
    }

    public function takeDelivered(): array
    {
        $delivered = $this->delivered;
        $this->delivered = [];

        return $delivered;
    }

    public function notify(Post $post, array $readers): void
    {
        $this->calls[] = ['post' => $post, 'readers' => $readers];

        foreach ($readers as $reader) {
            if (isset($this->connected[$reader->value])) {
                $this->delivered[] = new DeliveredPostNotification(
                    $reader->value,
                    $post->id->value,
                    $post->authorId->value,
                    $post->text->value,
                );
            }
        }
    }

    /**
     * @return list<array{post: Post, readers: list<UserId>}>
     */
    public function calls(): array
    {
        return $this->calls;
    }

    /**
     * Все адресаты всех вызовов, отсортированные по id.
     *
     * @return list<string>
     */
    public function addressedReaderIds(): array
    {
        $ids = [];
        foreach ($this->calls as $call) {
            foreach ($call['readers'] as $reader) {
                $ids[] = $reader->value;
            }
        }
        sort($ids);

        return $ids;
    }
}
