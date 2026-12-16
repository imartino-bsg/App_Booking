<?php

declare(strict_types=1);

namespace Tests\Unit\Support;

use App\Support\AfterResponse;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class AfterResponseTest extends TestCase
{
    public function test_tasks_wait_until_run_and_then_run_once_in_order(): void
    {
        $queue = new AfterResponse();
        $done = [];
        $queue->defer(function () use (&$done): void {
            $done[] = 'a';
        });
        $queue->defer(function () use (&$done): void {
            $done[] = 'b';
        });

        $this->assertSame([], $done);
        $this->assertSame(2, $queue->pending());
        $this->assertSame(2, $queue->run());
        $this->assertSame(['a', 'b'], $done);
        $this->assertSame(0, $queue->pending());
        $this->assertSame(0, $queue->run());
        $this->assertSame(['a', 'b'], $done);
    }

    public function test_a_failing_task_is_logged_and_does_not_stop_the_others(): void
    {
        $log = sys_get_temp_dir() . '/after_' . bin2hex(random_bytes(5)) . '.log';
        $old = ini_set('error_log', $log);
        $queue = new AfterResponse();
        $done = false;
        $queue->defer(static function (): void {
            throw new RuntimeException('SMTP giù');
        });
        $queue->defer(function () use (&$done): void {
            $done = true;
        });
        try {
            $queue->run();
            $written = (string) @file_get_contents($log);
        } finally {
            ini_set('error_log', (string) $old);
            @unlink($log);
        }

        $this->assertTrue($done);
        $this->assertStringContainsString('SMTP giù', $written);
    }

    public function test_tasks_added_while_running_are_run_too(): void
    {
        $queue = new AfterResponse();
        $done = [];
        $queue->defer(function () use ($queue, &$done): void {
            $done[] = 'primo';
            $queue->defer(function () use (&$done): void {
                $done[] = 'secondo';
            });
        });

        $this->assertSame(2, $queue->run());
        $this->assertSame(['primo', 'secondo'], $done);
    }
}
