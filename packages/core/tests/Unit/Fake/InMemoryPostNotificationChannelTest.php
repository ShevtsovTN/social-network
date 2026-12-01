<?php

declare(strict_types=1);

namespace SocialNetwork\Core\Tests\Unit\Fake;

use SocialNetwork\CoreContract\PostNotificationChannel;
use SocialNetwork\CoreContract\PostNotifierContractTest;

final class InMemoryPostNotificationChannelTest extends PostNotifierContractTest
{
    protected function createChannel(): PostNotificationChannel
    {
        return new InMemoryPostNotificationChannel();
    }
}
