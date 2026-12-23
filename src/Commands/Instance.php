<?php

namespace Grafite\Blacksmith\Commands;

use Grafite\Blacksmith\Actions\BuildInstance;
use Grafite\Blacksmith\Actions\PointDns;
use Grafite\Blacksmith\Blueprint\BlueprintRepository;
use RuntimeException;

class Instance extends BlacksmithCommand
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'blacksmith:instance
        {name : The name of the new instance}
        {--site=* : The site blueprints to put on it, all of them when omitted}
        {--profile=app : The server profile in .blacksmith/servers}
        {--ip= : Use an existing server at this IP instead of creating one}
        {--private-ip= : The private IP of the existing server}
        {--no-deploy : Skip the first deployment}
        {--dns : Point the sites\' DNS at the new server before requesting certificates}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Create a new server with copies of your sites on it and deploy them.';

    /**
     * Execute the console command.
     *
     * @return int
     */
    public function handle(BuildInstance $build)
    {
        $name = $this->argument('name');
        $sites = $this->option('site') ?: $this->blueprints()->sites();

        try {
            BlueprintRepository::assertName($name, 'instance');

            if ($this->option('dns') && ! PointDns::enabled()) {
                throw new RuntimeException('--dns needs a DNS provider, set BLACKSMITH_DNS_PROVIDER=cloudflare and BLACKSMITH_CLOUDFLARE_TOKEN.');
            }

            if (empty($sites)) {
                throw new RuntimeException('There are no site blueprints, run blacksmith:localize first.');
            }

            foreach ($sites as $domain) {
                $this->blueprints()->site($domain);
            }

            $this->ensureProfile($this->option('profile'));

            $build->reportUsing($this->reporter())->handle(
                $name,
                $this->option('profile'),
                $sites,
                $this->plan(),
                $this->option('ip'),
                $this->option('private-ip'),
                null,
                ! $this->option('no-deploy'),
                [],
                (bool) $this->option('dns'),
            );
        } catch (RuntimeException $exception) {
            return $this->failWith($exception);
        } finally {
            $this->printAccessReport();
        }

        $instance = $this->state()->instance($name);

        $this->info("Instance {$name} is live at {$instance['ip_address']} with: ".implode(', ', $sites));
        if (! $this->option('dns')) {
            $this->line('Point DNS at it when you are ready (or run blacksmith:dns '.$name.'), the env can be customized per instance in .blacksmith/sites/{domain}/.env.'.$name);
        }

        return self::SUCCESS;
    }
}
