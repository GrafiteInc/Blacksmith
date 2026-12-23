<?php

namespace Tests\Feature;

use Grafite\Blacksmith\Blueprint\BlueprintRepository;
use Tests\TestCase;
use ZipArchive;

class BackupTest extends TestCase
{
    public function test_backup_zips_the_blacksmith_directory()
    {
        $this->seedBlueprint();

        config([
            'blacksmith.project' => 'acme',
            'blacksmith.backup_storage' => ['driver' => 'local', 'root' => $this->root.'-backups'],
        ]);

        $this->artisan('blacksmith:backup')->assertSuccessful();

        $backups = glob($this->root.'-backups/blacksmith_backups/*-acme-backup.zip');
        $this->assertCount(1, $backups);

        $zip = new ZipArchive;
        $zip->open($backups[0]);

        $this->assertNotFalse($zip->locateName('state.json'));
        $this->assertNotFalse($zip->locateName('sites/example.com/.env'));
        $this->assertNotFalse($zip->locateName('servers/app.json'));

        $zip->close();
        array_map('unlink', $backups);
        rmdir($this->root.'-backups/blacksmith_backups');
        rmdir($this->root.'-backups');
    }

    public function test_backup_requires_a_project_name()
    {
        $this->artisan('blacksmith:backup')
            ->expectsOutput('Please set the project name in the blacksmith config file.')
            ->assertFailed();
    }

    public function test_backup_refuses_symlinks()
    {
        $this->seedBlueprint();

        $outside = $this->root.'-outside';
        mkdir($outside);
        file_put_contents($outside.'/secret', 'secret');

        config([
            'blacksmith.project' => 'acme',
            'blacksmith.backup_storage' => ['driver' => 'local', 'root' => $this->root.'-backups'],
        ]);

        try {
            foreach ([$outside.'/secret', $outside, $outside.'/missing'] as $target) {
                symlink($target, $this->root.'/sites/example.com/link');

                $this->artisan('blacksmith:backup')
                    ->expectsOutputToContain('Nothing was backed up')
                    ->expectsOutputToContain('sites/example.com/link')
                    ->assertFailed();

                unlink($this->root.'/sites/example.com/link');
            }

            $this->assertDirectoryDoesNotExist($this->root.'-backups');
        } finally {
            unlink($outside.'/secret');
            rmdir($outside);
        }
    }

    public function test_the_blacksmith_directory_can_be_a_symlink()
    {
        $this->seedBlueprint();

        $link = $this->root.'-link';
        symlink($this->root, $link);

        config([
            'blacksmith.project' => 'acme',
            'blacksmith.path' => $link,
            'blacksmith.backup_storage' => ['driver' => 'local', 'root' => $this->root.'/backups'],
        ]);
        $this->app->forgetInstance(BlueprintRepository::class);

        try {
            $this->artisan('blacksmith:backup')->assertSuccessful();
        } finally {
            unlink($link);
        }

        $zip = new ZipArchive;
        $zip->open(glob($this->root.'/backups/blacksmith_backups/*.zip')[0]);
        $this->assertNotFalse($zip->locateName('sites/example.com/.env'));
        $zip->close();
    }
}
