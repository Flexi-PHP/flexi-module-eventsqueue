<?php

declare(strict_types=1);

namespace Flexi\Modules\EventsQueue\Tests\Integration;

use Flexi\Contracts\Interfaces\EventInterface;
use Flexi\Contracts\Interfaces\EventListenerInterface;
use Flexi\Contracts\Interfaces\ObjectBuilderInterface;
use Flexi\Modules\EventsQueue\Application\Commands\EventsWorkCommand;
use Flexi\Modules\EventsQueue\Application\UseCase\EventsWork;
use Flexi\Modules\EventsQueue\Infrastructure\Queue\FileEventQueue;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;

final class EventsQueueWorkerTest extends TestCase
{
    private string $queuePath;
    private $previousQueuePath;

    protected function setUp(): void
    {
        $this->previousQueuePath = getenv('FLEXI_EVENT_QUEUE_PATH');
        $this->queuePath = sys_get_temp_dir() . '/flexi_events_' . bin2hex(random_bytes(6));
        putenv('FLEXI_EVENT_QUEUE_PATH=' . $this->queuePath);
    }

    protected function tearDown(): void
    {
        $this->removeDirectory($this->queuePath);
        if ($this->previousQueuePath === false) {
            putenv('FLEXI_EVENT_QUEUE_PATH');
        } else {
            putenv('FLEXI_EVENT_QUEUE_PATH=' . $this->previousQueuePath);
        }
    }

    public function testWorkerConsumesAndAcknowledgesQueuedListenerInvocation(): void
    {
        $queue = new FileEventQueue();
        $queue->enqueue('test.listener', 'account.registered', json_encode([
            'event' => 'account.registered',
            'fired_by' => 'test',
            'data' => ['account_id' => 42],
            'occurred_on' => '2026-12-04T10:00:00+00:00',
        ], JSON_THROW_ON_ERROR));
        $this->assertSame(0, fileperms($this->queuePath) & 0077);
        $this->assertSame(0, fileperms($this->queuePath . '/pending') & 0077);

        $listener = new class implements EventListenerInterface {
            public array $received = [];
            public function handle(EventInterface $event): void
            {
                $this->received = $event->toArray();
            }
        };
        $container = $this->createMock(ContainerInterface::class);
        $container->expects($this->once())->method('has')->with('test.listener')->willReturn(true);
        $container->expects($this->once())->method('get')->with('test.listener')->willReturn($listener);

        $worker = new EventsWork($queue, $container, $this->createMock(ObjectBuilderInterface::class));
        $message = $worker->handle(new EventsWorkCommand(true));

        $this->assertSame('Processed 1 asynchronous event job(s).', (string) $message);
        $this->assertSame('account.registered', $listener->received['event']);
        $this->assertSame(42, $listener->received['data']['account_id']);
        $this->assertNull($queue->reserve());
    }

    private function removeDirectory(string $path): void
    {
        if (!is_dir($path)) {
            return;
        }
        foreach (new \FilesystemIterator($path) as $entry) {
            if ($entry->isDir()) {
                $this->removeDirectory($entry->getPathname());
            } else {
                unlink($entry->getPathname());
            }
        }
        rmdir($path);
    }
}
