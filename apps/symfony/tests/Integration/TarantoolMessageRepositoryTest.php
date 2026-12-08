<?php

declare(strict_types=1);

namespace SocialNetwork\SymfonyApp\Tests\Integration;

use SocialNetwork\Core\Application\Port\MessageRepository;
use SocialNetwork\CoreContract\MessageFixture;
use SocialNetwork\CoreContract\MessageRepositoryContractTest;
use SocialNetwork\SymfonyApp\Infrastructure\Persistence\TarantoolMessageRepository;
use SocialNetwork\SymfonyApp\Infrastructure\Tarantool\TarantoolClientFactory;
use Tarantool\Client\Client;

/**
 * Идёт на реальный Tarantool (TARANTOOL_HOST) под пользователем приложения: только вызовы UDF. Откатить транзакцию, как
 * в тесте Citus, нельзя, поэтому перед каждым тестом и после него admin удаляет сообщения диалогов синтетических
 * участников MessageFixture (участников 1, 2 и 3); остальные данные space не трогаются.
 */
final class TarantoolMessageRepositoryTest extends MessageRepositoryContractTest
{
    private Client $admin;

    protected function setUp(): void
    {
        $this->admin = TarantoolClientFactory::create(
            (string) getenv('TARANTOOL_HOST'),
            (int) getenv('TARANTOOL_PORT'),
            'admin',
            (string) getenv('TARANTOOL_ADMIN_PASSWORD'),
            false,
        );
        $this->removeFixtureMessages();
    }

    protected function tearDown(): void
    {
        $this->removeFixtureMessages();
    }

    protected function createRepository(): MessageRepository
    {
        return new TarantoolMessageRepository(TarantoolClientFactory::create(
            (string) getenv('TARANTOOL_HOST'),
            (int) getenv('TARANTOOL_PORT'),
            (string) getenv('TARANTOOL_USER'),
            (string) getenv('TARANTOOL_PASSWORD'),
            false,
        ));
    }

    private function removeFixtureMessages(): void
    {
        $dialogs = [
            MessageFixture::dialogId(1, 2)->value,
            MessageFixture::dialogId(1, 3)->value,
            MessageFixture::dialogId(2, 3)->value,
        ];

        $this->admin->evaluate(<<<'LUA'
            local uuid = require('uuid')
            local space = box.space.dialog_messages
            for _, dialog in ipairs(...) do
                local keys = {}
                for _, tuple in space.index.primary:pairs({uuid.fromstr(dialog)}) do
                    keys[#keys + 1] = {tuple[1], tuple[2]}
                end
                for _, key in ipairs(keys) do
                    space:delete(key)
                end
            end
            LUA, $dialogs);
    }
}
