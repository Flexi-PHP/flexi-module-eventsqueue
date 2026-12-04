<?php

declare(strict_types=1);

namespace Flexi\Modules\EventsQueue\Tests\Integration;

use Flexi\Contracts\Interfaces\CacheInterface;
use Flexi\Infrastructure\DependencyInjection\ListenersDefinitionParser;
use PHPUnit\Framework\TestCase;

final class AsyncListenerConfigurationTest extends TestCase
{
    public function testParserAcceptsAnAsyncOnlyListenerDefinition(): void
    {
        $file = sys_get_temp_dir() . '/flexi_async_listeners_' . bin2hex(random_bytes(6)) . '.json';
        file_put_contents($file, json_encode([[
            'event' => 'account.registered',
            'async_listeners' => ['App\\Listeners\\SendEmail'],
        ]], JSON_THROW_ON_ERROR));

        $cache = $this->createMock(CacheInterface::class);
        $cache->method('get')->willReturn([]);
        $cache->method('has')->willReturn(false);
        $cache->method('set')->willReturn(true);

        try {
            $parser = new ListenersDefinitionParser($cache);
            $this->assertSame([[
                'event' => 'account.registered',
                'handler' => 'App\\Listeners\\SendEmail',
                'priority' => 0,
                'delivery' => 'async',
            ]], $parser->parse($file));
        } finally {
            unlink($file);
        }
    }
}
