<?php

namespace Grafite\Blacksmith\Commands;

use Illuminate\Support\Facades\Storage;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use ZipArchive;

class Backup extends BlacksmithCommand
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'blacksmith:backup';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Backup all the blacksmith files.';

    /**
     * Execute the console command.
     *
     * @return int
     */
    public function handle()
    {
        if (is_null(config('blacksmith.project'))) {
            $this->error('Please set the project name in the blacksmith config file.');

            return self::FAILURE;
        }

        $root = $this->blueprints()->root();

        if (! is_dir($root)) {
            $this->error("Nothing to back up, {$root} does not exist.");

            return self::FAILURE;
        }

        [$files, $unsafe] = $this->files($root);

        if ($unsafe) {
            $this->error('Nothing was backed up, these are symlinks or point outside of '.$root.':');

            foreach ($unsafe as $name) {
                $this->line('  '.$name);
            }

            $this->line('Replace them with real files, or remove them, and run the backup again.');

            return self::FAILURE;
        }

        $path = 'blacksmith_backups/'.date('Y-m-d-H-i').'-'.config('blacksmith.project').'-backup.zip';
        $archive = tempnam(sys_get_temp_dir(), 'blacksmith');

        $zip = new ZipArchive;
        $zip->open($archive, ZipArchive::CREATE | ZipArchive::OVERWRITE);

        foreach ($files as $name => $file) {
            $zip->addFile($file, $name);
        }

        $zip->close();

        Storage::build(config('blacksmith.backup_storage'))->put($path, file_get_contents($archive));

        unlink($archive);

        $this->info('Backup saved to '.$path);

        return self::SUCCESS;
    }

    /**
     * The files to back up (archive name => real path), and the names of any that would
     * copy something from outside of the blacksmith directory into the backup.
     */
    protected function files(string $root): array
    {
        $files = [];
        $unsafe = [];
        $realRoot = rtrim((string) realpath($root), DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR;

        $entries = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($root, RecursiveDirectoryIterator::SKIP_DOTS),
            RecursiveIteratorIterator::LEAVES_ONLY
        );

        foreach ($entries as $entry) {
            $name = substr($entry->getPathname(), strlen($root) + 1);

            // Checked before isDir(), which follows links and would leave a linked directory out unnoticed.
            if ($entry->isLink()) {
                $unsafe[] = $name;
            } elseif (! $entry->isDir()) {
                $path = $entry->getRealPath();

                if ($path !== false && str_starts_with($path, $realRoot)) {
                    $files[$name] = $path;
                } else {
                    $unsafe[] = $name;
                }
            }
        }

        return [$files, $unsafe];
    }
}
