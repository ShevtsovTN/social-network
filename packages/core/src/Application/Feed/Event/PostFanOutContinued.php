<?php

declare(strict_types=1);

namespace SocialNetwork\Core\Application\Feed\Event;

use SocialNetwork\Core\Domain\Post\PostId;
use SocialNetwork\Core\Domain\User\UserId;

/**
 * Задача раздать пост следующей порции подписчиков автора: тем, чей id идёт после $afterFollowerId. Её ставит
 * в очередь сам воркер, обработав предыдущую порцию, поэтому пост автора с огромным числом подписчиков
 * не задерживает остальные события («эффект Леди Гаги»).
 */
final readonly class PostFanOutContinued implements FeedEvent
{
    public function __construct(
        public PostId $postId,
        public UserId $authorId,
        public UserId $afterFollowerId,
    ) {
    }
}
