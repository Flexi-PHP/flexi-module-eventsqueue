<?php

declare(strict_types=1);

namespace Flexi\Modules\EventsQueue\Tests\Integration;

use Flexi\Contracts\Interfaces\AsyncEventQueueInterface;
use Flexi\Contracts\Interfaces\EventInterface;
use Flexi\Contracts\Interfaces\ObjectBuilderInterface;
use Flexi\Domain\Events\Event;
use Flexi\Infrastructure\Bus\EventBus;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;

final class EventBusAsyncQueueTest extends TestCase
{
    public function testSyncListenersRunBeforeAsyncListenersAreQueued(): void
    {
        $container = $this->createMock(ContainerInterface::class);
        $builder = $this->createMock(ObjectBuilderInterface::class);
        $queue = $this->createMock(AsyncEventQueueInterface::class);
        $event = new Event('account.registered', 'test', ['account_id' => 42]);

        $syncListener = new class implements \Flexi\Contracts\Interfaces\EventListenerInterface {
            public bool $handled = false;
            public function handle(EventInterface $event): void
            {
                $this->handled = true;
                $event->set('sync_done', true);
            }
        };
        $builder->expects($this->once())->method('build')->willReturn($syncListener);
        $queue->expects($this->once())->method('enqueue')->with(
            'App\\Listeners\\SendWelcomeEmail',
            'account.registered',
            $this->callback(static function (string $payload): bool {
                $decoded = json_decode($payload, true);
                return ($decoded['data']['sync_done'] ?? false) === true;
            })
        );

        $bus = new EventBus($container, $builder, $queue);
        $bus->register('account.registered', 'App\\Listeners\\UpdateResponse', null, 'sync');
        $bus->register('account.registered', 'App\\Listeners\\SendWelcomeEmail', null, 'async');
        $bus->dispatch($event);

        $this->assertTrue($syncListener->handled);
    }

    public function testAsyncListenerRequiresQueueService(): void
    {
        $bus = new EventBus(
            $this->createMock(ContainerInterface::class),
            $this->createMock(ObjectBuilderInterface::class),
            null
        );
        $bus->register('account.registered', 'App\\Listeners\\SendWelcomeEmail', null, 'async');

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Activate the EventsQueue module');
        $bus->dispatch(new Event('account.registered', 'test'));
    }

    public function testAsyncEventRejectsObjectPayloadBeforeQueueing(): void
    {
        $queue = $this->createMock(AsyncEventQueueInterface::class);
        $queue->expects($this->never())->method('enqueue');
        $bus = new EventBus(
            $this->createMock(ContainerInterface::class),
            $this->createMock(ObjectBuilderInterface::class),
            $queue
        );
        $bus->register('account.registered', 'App\\Listeners\\SendWelcomeEmail', null, 'async');

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('non-JSON value');
        $bus->dispatch(new Event('account.registered', 'test', ['response' => new \stdClass()]));
    }
}
