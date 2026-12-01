<?php

declare(strict_types=1);

namespace SocialNetwork\SymfonyApp\Tests\Integration;

use SocialNetwork\CoreContract\PostNotificationChannel;
use SocialNetwork\CoreContract\PostNotifierContractTest;

/**
 * Идёт на настоящий RabbitMQ.
 */
final class RabbitMqPostNotifierTest extends PostNotifierContractTest
{
    use UsesRabbitMq;

    protected function createChannel(): PostNotificationChannel
    {
        return $this->notificationChannel();
    }
}
