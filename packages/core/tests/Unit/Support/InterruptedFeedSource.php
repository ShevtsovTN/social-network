<?php

declare(strict_types=1);

namespace SocialNetwork\Core\Tests\Unit\Support;

use SocialNetwork\Core\Application\Port\FeedSource;
use SocialNetwork\Core\Domain\User\UserId;

/**
 * FeedSource, после latestByAuthor() которого вклинивается чужое действие.
 */
final readonly class InterruptedFeedSource implements FeedSource
{
    public function __construct(private FeedSource $source, public Interruption $afterAuthorPosts = new Interruption())
    {
    }

    public function latestFromFriends(UserId $reader, int $limit): array
    {
        return $this->source->latestFromFriends($reader, $limit);
    }

    public function latestByAuthor(UserId $author, int $limit): array
    {
        $entries = $this->source->latestByAuthor($author, $limit);
        $this->afterAuthorPosts->afterRead();

        return $entries;
    }
}
