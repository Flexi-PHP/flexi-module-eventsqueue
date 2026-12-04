<?php

declare(strict_types=1);

namespace Flexi\Modules\EventsQueue\Application\UseCase;

use Flexi\Contracts\Classes\PlainTextMessage;
use Flexi\Contracts\Classes\QueuedEvent;
use Flexi\Contracts\Interfaces\DTOInterface;
use Flexi\Contracts\Interfaces\EventListenerInterface;
use Flexi\Contracts\Interfaces\HandlerInterface;
use Flexi\Contracts\Interfaces\MessageInterface;
use Flexi\Contracts\Interfaces\ObjectBuilderInterface;
use Flexi\Modules\EventsQueue\Application\Commands\EventsWorkCommand;
use Flexi\Modules\EventsQueue\Infrastructure\Queue\FileEventQueue;
use Psr\Container\ContainerInterface;

final class EventsWork implements HandlerInterface
{
    private FileEventQueue $queue;
    private ContainerInterface $container;
    private ObjectBuilderInterface $objectBuilder;
    private bool $running = true;

    public function __construct(FileEventQueue $queue, ContainerInterface $container, ObjectBuilderInterface $objectBuilder)
    {
        $this->queue = $queue;
        $this->container = $container;
        $this->objectBuilder = $objectBuilder;
    }

    public function handle(DTOInterface $dto): MessageInterface
    {
        if (!$dto instanceof EventsWorkCommand) {
            throw new \InvalidArgumentException('EventsWork requires EventsWorkCommand.');
        }

        $this->installSignalHandlers();
        $processed = 0;

        do {
            $job = $this->queue->reserve();
            if ($job !== null) {
                try {
                    $this->process($job);
                    $this->queue->acknowledge($job);
                    ++$processed;
                    if ($dto->once()) {
                        break;
                    }
                } catch (\Throwable $error) {
                    $this->queue->reject($job, $error);
                    error_log(sprintf('Flexi async event listener "%s" failed: %s', $job['listener'], $error->getMessage()));
                    if ($dto->once()) {
                        break;
                    }
                }

                continue;
            }

            if ($dto->once() || !$this->running) {
                break;
            }
            sleep($dto->sleepSeconds());
        } while ($this->running && ($dto->maxJobs() === 0 || $processed < $dto->maxJobs()));

        return new PlainTextMessage(sprintf('Processed %d asynchronous event job(s).', $processed));
    }

    private function process(array $job): void
    {
        $listenerId = $job['listener'];
        $listener = $this->container->has($listenerId)
            ? $this->container->get($listenerId)
            : $this->objectBuilder->build($this->container, $listenerId);
        if (!$listener instanceof EventListenerInterface) {
            throw new \RuntimeException(sprintf('Queued listener "%s" must implement %s.', $listenerId, EventListenerInterface::class));
        }
        if (!is_array($job['event']) || !QueuedEvent::validate($job['event'])) {
            throw new \RuntimeException(sprintf('Queued event job "%s" has an invalid event payload.', $job['id']));
        }

        $listener->handle(QueuedEvent::fromArray($job['event']));
    }

    private function installSignalHandlers(): void
    {
        if (function_exists('pcntl_async_signals') && function_exists('pcntl_signal')) {
            pcntl_async_signals(true);
            pcntl_signal(SIGTERM, function (): void { $this->running = false; });
            pcntl_signal(SIGINT, function (): void { $this->running = false; });
        }
    }
}
