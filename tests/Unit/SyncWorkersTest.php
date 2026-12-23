<?php

namespace Tests\Unit;

use Grafite\Blacksmith\Actions\SyncWorkers;
use Laravel\Forge\Resources\BackgroundProcess;
use Laravel\Forge\Resources\Site;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

class SyncWorkersTest extends TestCase
{
    public function test_a_worker_becomes_a_queue_work_command()
    {
        $this->assertSame(
            'php artisan queue:work database --queue=default --sleep=10 --timeout=60',
            SyncWorkers::toCommand([]),
        );

        $this->assertSame(
            'php8.4 artisan queue:work redis --queue=emails,default --sleep=3 --timeout=90 --tries=3 --force',
            SyncWorkers::toCommand(['connection' => 'redis', 'queue' => 'emails,default', 'sleep' => 3, 'timeout' => 90, 'tries' => 3, 'force' => true, 'php_version' => 'php84']),
        );
    }

    public function test_a_command_reads_back_into_the_same_worker()
    {
        $worker = SyncWorkers::normalize(['connection' => 'sqs', 'queue' => 'high', 'sleep' => 1, 'timeout' => 300, 'tries' => 5, 'processes' => 4, 'force' => true, 'php_version' => 'php83']);

        $process = new BackgroundProcess(['id' => 1, 'command' => SyncWorkers::toCommand($worker), 'processes' => 4]);

        $this->assertSame($worker, SyncWorkers::fromProcess($process));
        $this->assertTrue(SyncWorkers::isWorker($process));
        $this->assertFalse(SyncWorkers::isWorker(new BackgroundProcess(['command' => 'php artisan horizon'])));
    }

    public function test_the_payload_targets_the_site()
    {
        $site = new Site(['id' => 200, 'name' => 'example.com', 'user' => 'forge']);

        $this->assertSame([
            'name' => 'example.com redis:default',
            'site_id' => 200,
            'command' => 'php artisan queue:work redis --queue=default --sleep=10 --timeout=60',
            'user' => 'forge',
            'directory' => '/home/forge/example.com',
            'processes' => 2,
            'stopwaitsecs' => 10,
        ], SyncWorkers::payload($site, ['connection' => 'redis', 'processes' => 2, 'daemon' => true]));
    }

    public static function unsafeValues(): array
    {
        return array_map(fn ($value) => [$value], [
            'space' => 'a b',
            'single quote' => "a'b",
            'double quote' => 'a"b',
            'semicolon' => 'a;id',
            'substitution' => '$(id)',
            'backticks' => '`id`',
            'pipe' => 'a|id',
            'line break' => "a\nid",
            'trailing line break' => "a\n",
            'backslash' => 'a\\b',
            'empty' => '',
            'too long' => str_repeat('a', 1025),
        ]);
    }

    #[DataProvider('unsafeValues')]
    public function test_unsafe_values_are_rejected_and_quoted(string $value)
    {
        $site = new Site(['id' => 200, 'name' => 'example.com', 'user' => 'forge']);

        foreach (['connection', 'queue'] as $field) {
            try {
                SyncWorkers::payload($site, [$field => $value]);
                $this->fail("The {$field} was accepted.");
            } catch (RuntimeException $exception) {
                $this->assertStringContainsString("Invalid worker {$field}", $exception->getMessage());
            }
        }

        // The command is safe without the validation too: the shell sees each value as one argument.
        $command = SyncWorkers::toCommand(['connection' => $value, 'queue' => $value]);
        $arguments = shell_exec('printf "%s\\0" '.substr($command, strlen('php artisan queue:work ')));

        $this->assertSame([$value, '--queue='.$value, '--sleep=10', '--timeout=60', ''], explode("\0", $arguments));

        $worker = SyncWorkers::fromProcess(new BackgroundProcess(['command' => $command]));

        $this->assertSame($value, $worker['connection']);
        $this->assertSame($value, $worker['queue']);
    }

    public function test_a_connection_cannot_be_an_option()
    {
        $this->expectException(RuntimeException::class);

        SyncWorkers::validate(['connection' => '--once']);
    }

    public function test_sqs_urls_and_redis_hash_tags_are_valid_queues()
    {
        foreach (['https://sqs.us-east-1.amazonaws.com/123/jobs.fifo', '{high},{default}', 'tenant:1,mail_out'] as $queue) {
            $worker = SyncWorkers::validate(['queue' => $queue]);

            $this->assertSame($queue, SyncWorkers::fromProcess(new BackgroundProcess(['command' => SyncWorkers::toCommand($worker)]))['queue']);
        }

        // Written before values were quoted, it's still the same worker.
        $existing = SyncWorkers::fromProcess(new BackgroundProcess(['command' => 'php artisan queue:work redis --queue={default} --sleep=10 --timeout=60']));
        $this->assertSame(SyncWorkers::toCommand(['connection' => 'redis', 'queue' => '{default}']), SyncWorkers::toCommand($existing));
    }
}
