<?php

namespace Grafite\Blacksmith\Blueprint;

use Grafite\Blacksmith\Support\Defaults;
use Grafite\Blacksmith\Support\EnvFile;
use RuntimeException;

/**
 * The portable description of servers and sites. Nothing in here
 * references a Forge ID, that lives in the StateRepository.
 *
 * .blacksmith/servers/{profile}.json
 * .blacksmith/sites/{domain}/site.json
 * .blacksmith/sites/{domain}/.env
 * .blacksmith/sites/{domain}/.env.{instance}
 * .blacksmith/sites/{domain}/deploy.sh
 */
class BlueprintRepository
{
    public function __construct(protected string $root) {}

    public function root(): string
    {
        return $this->root;
    }

    /**
     * Whether a site, profile or instance name is safe to use as a single file or directory name.
     */
    public static function isValidName(string $value, bool $spaces = false): bool
    {
        $pattern = $spaces ? '/\A[A-Za-z0-9_][A-Za-z0-9 ._-]*\z/' : '/\A[A-Za-z0-9_][A-Za-z0-9._-]*\z/';

        return strlen($value) <= 253 && ! str_contains($value, '..') && preg_match($pattern, $value) === 1;
    }

    /**
     * Profile and instance names are chosen by the user and may have spaces, site names are hostnames.
     */
    public static function assertName(string $value, string $label): string
    {
        $spaces = $label !== 'site';

        if (! static::isValidName($value, $spaces)) {
            throw new RuntimeException("Invalid {$label} name ".json_encode($value, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE).', use letters, numbers, '.($spaces ? 'spaces, ' : '').'dots, dashes and underscores.');
        }

        return $value;
    }

    public function ensureRoot(): void
    {
        foreach ([$this->root, $this->root.'/servers', $this->root.'/sites'] as $directory) {
            if (! is_dir($directory)) {
                mkdir($directory, 0755, true);
            }
        }
    }

    /*
    |--------------------------------------------------------------------------
    | Server profiles
    |--------------------------------------------------------------------------
    */

    public function profiles(): array
    {
        return collect(glob($this->root.'/servers/*.json'))
            ->map(fn ($file) => basename($file, '.json'))
            ->values()
            ->toArray();
    }

    public function hasProfile(string $name): bool
    {
        return file_exists($this->profilePath($name));
    }

    public function profile(string $name): array
    {
        if (! $this->hasProfile($name)) {
            throw new RuntimeException("Server profile [{$name}] not found in {$this->profilePath($name)}.");
        }

        return array_replace(static::defaultProfile(), $this->readJson($this->profilePath($name)));
    }

    public function saveProfile(string $name, array $profile): void
    {
        $this->ensureRoot();
        $this->writeJson($this->profilePath($name), $profile);
    }

    public function profilePath(string $name): string
    {
        return $this->root.'/servers/'.static::assertName($name, 'profile').'.json';
    }

    public static function defaultProfile(string $type = 'app'): array
    {
        return array_merge(['type' => $type], Defaults::section('server'), ['provider' => []]);
    }

    /*
    |--------------------------------------------------------------------------
    | Sites
    |--------------------------------------------------------------------------
    */

    public function sites(): array
    {
        return collect(glob($this->root.'/sites/*/site.json'))
            ->map(fn ($file) => basename(dirname($file)))
            ->values()
            ->toArray();
    }

    public function hasSite(string $domain): bool
    {
        return file_exists($this->sitePath($domain).'/site.json');
    }

    public function site(string $domain): array
    {
        if (! $this->hasSite($domain)) {
            throw new RuntimeException("Site blueprint [{$domain}] not found in {$this->sitePath($domain)}.");
        }

        return array_replace(static::defaultSite($domain), $this->readJson($this->sitePath($domain).'/site.json'));
    }

    public function saveSite(string $domain, array $site): void
    {
        $this->ensureSiteDirectory($domain);
        $this->writeJson($this->sitePath($domain).'/site.json', $site);
    }

    /**
     * Whether the site deploys into releases with a current symlink. A blueprint
     * without "zero_downtime" follows its deploy script, which can only work one way.
     */
    public function zeroDowntime(string $domain): bool
    {
        $setting = $this->site($domain)['zero_downtime'] ?? null;

        return is_null($setting) ? static::usesReleases($this->deployScript($domain)) : (bool) $setting;
    }

    /**
     * Whether a deploy script is written for Forge's zero-downtime deployments.
     */
    public static function usesReleases(string $script): bool
    {
        return str_contains($script, '$CREATE_RELEASE') || str_contains($script, '$ACTIVATE_RELEASE');
    }

    public function sitePath(string $domain): string
    {
        return $this->root.'/sites/'.static::assertName($domain, 'site');
    }

    public static function defaultSite(string $domain): array
    {
        $site = Defaults::section('site');

        return [
            'domain' => $domain,
            'aliases' => [],
            'directory' => $site['directory'] ?? '/public',
            'project_type' => $site['project_type'] ?? 'laravel',
            'php_version' => $site['php_version'] ?? null,
            'repository' => null,
            'lets_encrypt' => (bool) ($site['lets_encrypt'] ?? true),
            'ssl_domains' => [$domain],
            'quick_deploy' => (bool) ($site['quick_deploy'] ?? false),
            // null follows deploy.sh, see zeroDowntime()
            'zero_downtime' => isset($site['zero_downtime']) ? (bool) $site['zero_downtime'] : null,
            'scheduler' => (bool) ($site['scheduler'] ?? false),
            'workers' => [],
            'redirects' => [],
            'security' => [],
        ];
    }

    /*
    |--------------------------------------------------------------------------
    | Environment and deployment files
    |--------------------------------------------------------------------------
    */

    /**
     * The site's shared .env with the instance's .env.{instance} overrides applied.
     */
    public function env(string $domain, ?string $instance = null): string
    {
        $env = $this->readFile($this->sitePath($domain).'/.env');

        if ($instance && file_exists($this->envOverridePath($domain, $instance))) {
            $env = EnvFile::merge($env, $this->readFile($this->envOverridePath($domain, $instance)));
        }

        return $env;
    }

    public function baseEnv(string $domain): string
    {
        return $this->readFile($this->sitePath($domain).'/.env');
    }

    public function saveEnv(string $domain, string $contents): void
    {
        $this->ensureSiteDirectory($domain);
        file_put_contents($this->sitePath($domain).'/.env', $contents);
    }

    public function saveEnvOverride(string $domain, string $instance, string $contents): void
    {
        $this->ensureSiteDirectory($domain);
        file_put_contents($this->envOverridePath($domain, $instance), $contents);
    }

    public function envOverridePath(string $domain, string $instance): string
    {
        return $this->sitePath($domain).'/.env.'.static::assertName($instance, 'instance');
    }

    public function deployScript(string $domain): string
    {
        return $this->readFile($this->sitePath($domain).'/deploy.sh');
    }

    public function saveDeployScript(string $domain, string $contents): void
    {
        $this->ensureSiteDirectory($domain);
        file_put_contents($this->sitePath($domain).'/deploy.sh', $contents);
    }

    /*
    |--------------------------------------------------------------------------
    | Helpers
    |--------------------------------------------------------------------------
    */

    protected function ensureSiteDirectory(string $domain): void
    {
        $this->ensureRoot();

        if (! is_dir($this->sitePath($domain))) {
            mkdir($this->sitePath($domain), 0755, true);
        }
    }

    protected function readFile(string $path): string
    {
        return file_exists($path) ? (string) file_get_contents($path) : '';
    }

    protected function readJson(string $path): array
    {
        $data = json_decode($this->readFile($path), true);

        if (! is_array($data)) {
            throw new RuntimeException("Unable to parse {$path}: ".json_last_error_msg());
        }

        return $data;
    }

    protected function writeJson(string $path, array $data): void
    {
        file_put_contents($path, json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES).PHP_EOL);
    }
}
