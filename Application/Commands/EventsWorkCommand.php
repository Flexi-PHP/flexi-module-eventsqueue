<?php

declare(strict_types=1);

namespace Flexi\Modules\EventsQueue\Application\Commands;

use Flexi\Contracts\Interfaces\CliDTOInterface;

final class EventsWorkCommand implements CliDTOInterface
{
    private bool $once;
    private int $sleep;
    private int $maxJobs;

    public function __construct(bool $once = false, int $sleep = 1, int $max_jobs = 0)
    {
        $this->once = $once;
        $this->sleep = max(1, $sleep);
        $this->maxJobs = max(0, $max_jobs);
    }

    public static function fromArray(array $data): self
    {
        return new self(
            in_array($data['once'] ?? false, [true, 1, '1', 'true'], true),
            (int) ($data['sleep'] ?? 1),
            (int) ($data['max_jobs'] ?? 0)
        );
    }

    public static function validate(array $data): bool
    {
        return true;
    }

    public function toArray(): array
    {
        return ['once' => $this->once, 'sleep' => $this->sleep, 'max_jobs' => $this->maxJobs];
    }

    public function __toString(): string
    {
        return self::class;
    }

    public function get(string $name)
    {
        return $this->toArray()[$name] ?? null;
    }

    public function once(): bool
    {
        return $this->once;
    }

    public function sleepSeconds(): int
    {
        return $this->sleep;
    }

    public function maxJobs(): int
    {
        return $this->maxJobs;
    }

    public function usage(): string
    {
        return 'Usage: events:work once=true|false sleep=1 max_jobs=0 (0 means unlimited)';
    }
}
