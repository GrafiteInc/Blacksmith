<?php

namespace Tests\Unit;

use Grafite\Blacksmith\Blueprint\BlueprintRepository;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

class BlueprintRepositoryTest extends TestCase
{
    public static function unsafeNames(): array
    {
        return array_map(fn ($name) => [$name], [
            'parent' => '../outside',
            'nested parent' => 'example.com/../../outside',
            'slash' => 'a/b',
            'absolute' => '/etc',
            'backslash' => 'a\\b',
            'dot' => '.',
            'dots' => '..',
            'empty' => '',
            'nul' => "example.com\0",
            'line break' => "example.com\n",
            'too long' => str_repeat('a', 254),
        ]);
    }

    #[DataProvider('unsafeNames')]
    public function test_unsafe_names_never_become_paths(string $name)
    {
        $blueprints = $this->blueprints();

        $calls = [
            fn () => $blueprints->hasSite($name),
            fn () => $blueprints->site($name),
            fn () => $blueprints->saveSite($name, []),
            fn () => $blueprints->env($name),
            fn () => $blueprints->saveEnv($name, 'A=1'),
            fn () => $blueprints->deployScript($name),
            fn () => $blueprints->saveDeployScript($name, 'ls'),
            fn () => $blueprints->profile($name),
            fn () => $blueprints->saveProfile($name, []),
            fn () => $blueprints->saveEnvOverride('example.com', $name, 'A=1'),
        ];

        foreach ($calls as $index => $call) {
            try {
                $call();
                $this->fail("Call {$index} accepted the name.");
            } catch (RuntimeException $exception) {
                $this->assertStringContainsString('Invalid ', $exception->getMessage());
            }
        }

        $this->assertSame([], $blueprints->sites());
        $this->assertSame([], $blueprints->profiles());
    }

    public function test_normal_names_are_kept()
    {
        $blueprints = $this->blueprints();

        $this->assertSame($this->root.'/sites/my-app.example.co.uk', $blueprints->sitePath('my-app.example.co.uk'));
        $this->assertSame($this->root.'/servers/Big App_2.json', $blueprints->profilePath('Big App_2'));
        $this->assertSame($this->root.'/sites/example.com/.env.web 1', $blueprints->envOverridePath('example.com', 'web 1'));
        $this->assertFalse(BlueprintRepository::isValidName('example .com'));
    }

    public function test_commands_refuse_an_unsafe_instance_name_before_making_a_server()
    {
        $this->seedBlueprint();
        $this->forge()->shouldNotReceive('createCustomServer', 'createServer');

        $this->artisan('blacksmith:instance', ['name' => '../prod', '--ip' => '203.0.113.1'])
            ->expectsOutputToContain('Invalid instance name')
            ->assertFailed();

        $this->artisan('blacksmith:make-server', ['instance' => '../prod', '--ip' => '203.0.113.1'])
            ->expectsOutputToContain('Invalid instance name')
            ->assertFailed();

        $this->assertSame(['prod'], array_keys($this->state()->instances()));
    }
}
