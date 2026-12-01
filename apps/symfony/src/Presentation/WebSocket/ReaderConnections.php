<?php

declare(strict_types=1);

namespace SocialNetwork\SymfonyApp\Presentation\WebSocket;

use Amp\Future;
use Amp\Websocket\WebsocketClient;
use SocialNetwork\Core\Domain\User\UserId;
use Throwable;

use function Amp\async;

/**
 * Соединения читателей этого процесса: лимиты, подписка читателя с первым соединением и отписка после последнего,
 * рассылка уведомления во все его соединения.
 */
final class ReaderConnections
{
    /** Сколько отправок одному соединению может ждать сокета: медленный клиент не должен копить память. */
    private const int MAX_PENDING_SENDS = 32;

    /** @var array<string, array<int, WebsocketClient|null>> id читателя => номер места => соединение (null: идёт рукопожатие) */
    private array $readers = [];
    /** @var array<string, Future<void>> id читателя => подписка, общая для всех его мест */
    private array $subscribing = [];
    /** @var array<int, int> id соединения => число незавершённых отправок */
    private array $pending = [];
    private int $total = 0;
    private int $lastNumber = 0;

    public function __construct(
        private readonly PostSubscriptions $subscriptions,
        private readonly int $connectionsPerReader,
        private readonly int $connectionsTotal,
    ) {
    }

    /**
     * Занимает место и подписывает читателя. Полученное место обязательно освободить через leave().
     */
    public function join(UserId $reader): ReaderSlot|JoinRejection
    {
        $id = $reader->value;

        if (!$this->subscriptions->isAvailable()) {
            return JoinRejection::Unavailable;
        }

        if (count($this->readers[$id] ?? []) >= $this->connectionsPerReader) {
            return JoinRejection::ReaderLimitReached;
        }

        if ($this->total >= $this->connectionsTotal) {
            return JoinRejection::ServerFull;
        }

        // Место занимается до ожидания подписки: одновременные рукопожатия не должны обойти лимит.
        $slot = new ReaderSlot($reader, ++$this->lastNumber);
        $this->readers[$id][$slot->number] = null;
        ++$this->total;

        $subscribing = $this->subscribing[$id] ??= async(fn () => $this->subscriptions->subscribe($reader));

        try {
            $subscribing->await();
        } catch (Throwable) {
            $this->leave($slot);

            return JoinRejection::Unavailable;
        }

        // Пока подписывались, связь могли потерять (closeAll), и подписка пропала вместе с ней.
        return $this->holds($slot) ? $slot : JoinRejection::Unavailable;
    }

    /**
     * Связывает место с открытым соединением. false, если место уже отозвано: соединение надо закрыть.
     */
    public function attach(ReaderSlot $slot, WebsocketClient $client): bool
    {
        if (!$this->holds($slot)) {
            return false;
        }

        $this->readers[$slot->reader->value][$slot->number] = $client;

        return true;
    }

    /**
     * Освобождает место. Повторный вызов ничего не делает.
     */
    public function leave(ReaderSlot $slot): void
    {
        if (!$this->holds($slot)) {
            return;
        }

        $id = $slot->reader->value;
        unset($this->readers[$id][$slot->number]);
        --$this->total;

        if ($this->readers[$id] !== []) {
            return;
        }

        unset($this->readers[$id], $this->subscribing[$id]);
        $this->subscriptions->unsubscribe($slot->reader);
    }

    /**
     * Отправляет сообщение во все открытые соединения читателя, не дожидаясь отправки. Не бросает исключений.
     */
    public function deliver(string $readerId, string $body): void
    {
        foreach ($this->readers[$readerId] ?? [] as $client) {
            if ($client === null) {
                continue;
            }

            $clientId = $client->getId();

            // Доставка без гарантий: переполненному соединению сообщение не отправляется.
            if (($this->pending[$clientId] ?? 0) >= self::MAX_PENDING_SENDS) {
                continue;
            }

            $this->pending[$clientId] = ($this->pending[$clientId] ?? 0) + 1;

            async(function () use ($client, $clientId, $body): void {
                try {
                    $client->sendText($body);
                } finally {
                    if (--$this->pending[$clientId] === 0) {
                        unset($this->pending[$clientId]);
                    }
                }
            })->ignore();
        }
    }

    /**
     * Отзывает все места и закрывает соединения: используется, когда подписки пропали.
     */
    public function closeAll(int $code, string $reason): void
    {
        $readers = $this->readers;
        $this->readers = [];
        $this->subscribing = [];
        $this->total = 0;

        foreach ($readers as $slots) {
            foreach ($slots as $client) {
                if ($client !== null) {
                    async(static fn () => $client->close($code, $reason))->ignore();
                }
            }
        }
    }

    private function holds(ReaderSlot $slot): bool
    {
        return array_key_exists($slot->number, $this->readers[$slot->reader->value] ?? []);
    }
}
