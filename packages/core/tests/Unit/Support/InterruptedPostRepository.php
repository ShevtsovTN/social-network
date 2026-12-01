<?php

declare(strict_types=1);

namespace SocialNetwork\Core\Tests\Unit\Support;

use SocialNetwork\Core\Application\Port\PostRepository;
use SocialNetwork\Core\Domain\Post\Post;
use SocialNetwork\Core\Domain\Post\PostId;

/**
 * PostRepository, после findById() которого вклинивается чужое действие.
 */
final readonly class InterruptedPostRepository implements PostRepository
{
    public function __construct(private PostRepository $posts, public Interruption $afterFind = new Interruption())
    {
    }

    public function add(Post $post): void
    {
        $this->posts->add($post);
    }

    public function findById(PostId $id): ?Post
    {
        $found = $this->posts->findById($id);
        $this->afterFind->afterRead();

        return $found;
    }

    public function findByIds(array $ids): array
    {
        return $this->posts->findByIds($ids);
    }

    public function update(Post $post): void
    {
        $this->posts->update($post);
    }

    public function delete(PostId $id): void
    {
        $this->posts->delete($id);
    }
}
