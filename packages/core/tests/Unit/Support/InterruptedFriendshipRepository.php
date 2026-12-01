<?php

declare(strict_types=1);

namespace SocialNetwork\Core\Tests\Unit\Support;

use SocialNetwork\Core\Application\Port\FriendshipRepository;
use SocialNetwork\Core\Domain\Friend\Friendship;
use SocialNetwork\Core\Domain\User\UserId;

/**
 * FriendshipRepository, после followerIdsOf() которого вклинивается чужое действие.
 */
final readonly class InterruptedFriendshipRepository implements FriendshipRepository
{
    public function __construct(private FriendshipRepository $friendships, public Interruption $afterFollowers = new Interruption())
    {
    }

    public function add(Friendship $friendship): void
    {
        $this->friendships->add($friendship);
    }

    public function remove(UserId $userId, UserId $friendId): void
    {
        $this->friendships->remove($userId, $friendId);
    }

    public function followerIdsOf(UserId $authorId, int $limit, ?UserId $after = null): array
    {
        $followers = $this->friendships->followerIdsOf($authorId, $limit, $after);
        $this->afterFollowers->afterRead();

        return $followers;
    }

    public function followersAmong(UserId $authorId, array $users): array
    {
        return $this->friendships->followersAmong($authorId, $users);
    }
}
