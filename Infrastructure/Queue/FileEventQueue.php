<?php

declare(strict_types=1);

namespace Flexi\Modules\EventsQueue\Infrastructure\Queue;

use Flexi\Contracts\Interfaces\AsyncEventQueueInterface;

/** Durable filesystem queue scoped to one Flexi installation. */
final class FileEventQueue implements AsyncEventQueueInterface
{
    private const MAX_ATTEMPTS = 5;
    private string $root;
    private int $leaseSeconds;

    public function __construct()
    {
        $configuredPath = getenv('FLEXI_EVENT_QUEUE_PATH');
        $applicationRoot = $this->getApplicationRoot();
        $path = $configuredPath !== false && $configuredPath !== ''
            ? $configuredPath
            : 'var' . DIRECTORY_SEPARATOR . 'events' . DIRECTORY_SEPARATOR . 'queue';
        $isAbsolute = isset($path[0]) && $path[0] === DIRECTORY_SEPARATOR;
        if (!$isAbsolute && preg_match('/^[A-Za-z]:[\\\\\\/]/', $path) !== 1) {
            $path = $applicationRoot . DIRECTORY_SEPARATOR . $path;
        }
        $this->root = $path;
        $lease = getenv('FLEXI_EVENT_QUEUE_LEASE_SECONDS');
        $this->leaseSeconds = $lease !== false && ctype_digit($lease) ? max(60, (int) $lease) : 3600;
    }

    public function enqueue(string $listener, string $eventName, string $serializedEvent): void
    {
        $this->ensureDirectories();
        $event = json_decode($serializedEvent, true, 512, JSON_THROW_ON_ERROR);
        if (!is_array($event)
            || ($event['event'] ?? null) !== $eventName
            || !is_string($event['fired_by'] ?? null)
            || $event['fired_by'] === ''
            || (isset($event['data']) && !is_array($event['data']))) {
            throw new \InvalidArgumentException('Async event payload must be valid serialized EventInterface JSON.');
        }

        $id = bin2hex(random_bytes(16));
        $job = [
            'id' => $id,
            'listener' => $listener,
            'event_name' => $eventName,
            'event' => $event,
            'attempts' => 0,
            'available_at' => time(),
            'created_at' => microtime(true),
        ];
        $this->writeAtomically($this->directory('pending') . DIRECTORY_SEPARATOR . $this->filename($job), $job);
    }

    /** Claim one available message with an atomic rename; concurrent workers cannot claim it twice. */
    public function reserve(): ?array
    {
        $this->ensureDirectories();
        $this->recoverExpiredReservations();
        $files = glob($this->directory('pending') . DIRECTORY_SEPARATOR . '*.json') ?: [];
        sort($files, SORT_STRING);

        foreach ($files as $file) {
            $job = $this->readJob($file);
            if ($job === null) {
                $this->moveToFailed($file);
                continue;
            }
            if (($job['available_at'] ?? 0) > time()) {
                continue;
            }

            $processingFile = $this->directory('processing') . DIRECTORY_SEPARATOR . basename($file);
            if (!@rename($file, $processingFile)) {
                continue;
            }
            $job['_processing_file'] = $processingFile;

            return $job;
        }

        return null;
    }

    public function acknowledge(array $job): void
    {
        $file = $job['_processing_file'] ?? null;
        if (is_string($file) && is_file($file) && !unlink($file)) {
            throw new \RuntimeException(sprintf('Unable to acknowledge event queue job "%s".', $job['id'] ?? 'unknown'));
        }
    }

    public function reject(array $job, \Throwable $error): void
    {
        $file = $job['_processing_file'] ?? null;
        if (!is_string($file) || !is_file($file)) {
            return;
        }

        $job['attempts'] = (int) ($job['attempts'] ?? 0) + 1;
        $job['last_error'] = substr($error->getMessage(), 0, 2000);
        unset($job['_processing_file']);

        if ($job['attempts'] >= self::MAX_ATTEMPTS) {
            $destination = $this->directory('failed') . DIRECTORY_SEPARATOR . basename($file);
            $this->writeAtomically($destination, $job);
            unlink($file);
            return;
        }

        $job['available_at'] = time() + min(300, 2 ** $job['attempts']);
        $destination = $this->directory('pending') . DIRECTORY_SEPARATOR . $this->filename($job);
        $this->writeAtomically($destination, $job);
        unlink($file);
    }

    private function recoverExpiredReservations(): void
    {
        foreach (glob($this->directory('processing') . DIRECTORY_SEPARATOR . '*.json') ?: [] as $file) {
            if (filemtime($file) !== false && filemtime($file) < time() - $this->leaseSeconds) {
                $job = $this->readJob($file);
                if ($job === null) {
                    $this->moveToFailed($file);
                    continue;
                }

                $job['attempts'] = (int) ($job['attempts'] ?? 0) + 1;
                $job['last_error'] = 'Worker reservation expired before acknowledgement.';
                if ($job['attempts'] >= self::MAX_ATTEMPTS) {
                    $destination = $this->directory('failed') . DIRECTORY_SEPARATOR . basename($file);
                } else {
                    $job['available_at'] = time() + min(300, 2 ** $job['attempts']);
                    $destination = $this->directory('pending') . DIRECTORY_SEPARATOR . $this->filename($job);
                }
                $this->writeAtomically($destination, $job);
                unlink($file);
            }
        }
    }

    private function readJob(string $file): ?array
    {
        $contents = file_get_contents($file);
        if ($contents === false) {
            return null;
        }
        try {
            $job = json_decode($contents, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException $exception) {
            return null;
        }

        return is_array($job) && isset($job['id'], $job['listener'], $job['event']) ? $job : null;
    }

    private function moveToFailed(string $file): void
    {
        $destination = $this->directory('failed') . DIRECTORY_SEPARATOR . basename($file) . '.invalid';
        @rename($file, $destination);
    }

    private function writeAtomically(string $destination, array $data): void
    {
        $temporary = $destination . '.' . bin2hex(random_bytes(6)) . '.tmp';
        $contents = json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        if (file_put_contents($temporary, $contents, LOCK_EX) === false) {
            throw new \RuntimeException(sprintf('Unable to write event queue file "%s".', $temporary));
        }
        @chmod($temporary, 0600);
        if (!rename($temporary, $destination)) {
            @unlink($temporary);
            throw new \RuntimeException(sprintf('Unable to publish event queue file "%s".', $destination));
        }
    }

    private function filename(array $job): string
    {
        return sprintf('%020d-%s.json', (int) round(($job['created_at'] ?? microtime(true)) * 1000000), $job['id']);
    }

    private function directory(string $name): string
    {
        return rtrim($this->root, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . $name;
    }

    private function ensureDirectories(): void
    {
        foreach ([$this->root, $this->directory('pending'), $this->directory('processing'), $this->directory('failed')] as $path) {
            if (!is_dir($path)) {
                if (!mkdir($path, 0700, true) && !is_dir($path)) {
                    throw new \RuntimeException(sprintf('Unable to create event queue directory "%s".', $path));
                }
            }
            $permissions = fileperms($path);
            if ($permissions === false || ($permissions & 0077) !== 0) {
                throw new \RuntimeException(sprintf(
                    'Event queue directory "%s" must have mode 0700; set its permissions before starting the application.',
                    $path
                ));
            }
        }
    }

    private function getApplicationRoot(): string
    {
        if (defined('COMPOSER_BASE_DIR')) {
            return (string) constant('COMPOSER_BASE_DIR');
        }

        $script = $_SERVER['SCRIPT_FILENAME'] ?? '';
        $directory = $script !== '' ? dirname($script) : getcwd();
        if (in_array(basename($directory), ['bin', 'public'], true)) {
            $directory = dirname($directory);
        }

        $candidate = realpath($directory) ?: $directory;
        while (true) {
            $composerFile = $candidate . DIRECTORY_SEPARATOR . 'composer.json';
            if (is_file($composerFile)) {
                $manifest = json_decode((string) file_get_contents($composerFile), true);
                if (($manifest['name'] ?? null) === 'flexi/core') {
                    return $candidate;
                }
            }
            $parent = dirname($candidate);
            if ($parent === $candidate) {
                break;
            }
            $candidate = $parent;
        }

        return realpath(getcwd()) ?: getcwd();
    }
}
