<?php

declare(strict_types=1);

namespace N3XT0R\FilamentPassportUi\Tests\Integration\Commands;

use Illuminate\Support\Facades\File;
use Illuminate\Support\ServiceProvider;
use N3XT0R\FilamentPassportUi\Tests\TestCase;

final class InstallCommandTest extends TestCase
{
    private ?string $publishRoot = null;

    private string $sharedDatabasePath;

    private string $sharedConfigPath;

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        $this->sharedDatabasePath = $app->databasePath();
        $this->sharedConfigPath = $app->configPath();
        $this->publishRoot = sys_get_temp_dir() . '/passport-ui-install-' . bin2hex(random_bytes(16));

        File::ensureDirectoryExists($this->publishRoot . '/database/migrations');
        File::ensureDirectoryExists($this->publishRoot . '/config');

        // Testbench calls this before booting providers, so publish mappings use these paths too.
        $app->useDatabasePath($this->publishRoot . '/database');
        $app->useConfigPath($this->publishRoot . '/config');
    }

    protected function tearDown(): void
    {
        try {
            parent::tearDown();
        } finally {
            if ($this->publishRoot !== null) {
                (new \Illuminate\Filesystem\Filesystem)->deleteDirectory($this->publishRoot);
            }
        }
    }

    public function testInstallPublishesCoreMigrationsWithoutChangingSharedFiles(): void
    {
        $migrationsPath = database_path('migrations');
        $sharedMigrations = $this->migrationContents($this->sharedDatabasePath . '/migrations');
        $sharedConfigFile = $this->sharedConfigPath . '/passport-ui.php';
        $sharedConfig = is_file($sharedConfigFile) ? File::get($sharedConfigFile) : null;

        // Guard the registered mappings, not just the application path helpers.
        $migrationTargets = ServiceProvider::pathsToPublish(null, 'passport-authorization-core-migrations');
        self::assertNotEmpty($migrationTargets);
        foreach ($migrationTargets as $target) {
            self::assertSame(realpath($this->publishRoot . '/database/migrations'), realpath(dirname($target)));
        }
        self::assertContains(
            $this->publishRoot . '/config/passport-ui.php',
            ServiceProvider::pathsToPublish(null, 'filament-passport-ui-config'),
        );
        self::assertSame([], $this->migrationContents($migrationsPath));

        $this->artisan('filament-passport-ui:install')
            ->expectsConfirmation('Would you like to run the migrations now?', 'no')
            ->expectsConfirmation('Would you like to star our repo on GitHub?', 'no')
            ->expectsConfirmation('Do you want to seed default Passport scope resources and actions?', 'no')
            ->assertSuccessful();

        $published = collect(File::files($migrationsPath))->map->getFilename();
        $suffixes = [
            'create_passport_scope_resources_table.php',
            'create_passport_scope_actions_table.php',
            'create_passport_scope_grant_table.php',
            'add_client_id_to_passport_scope_grants_table.php',
            'change_passport_scope_grant_unique_index.php',
            'fix_passport_scope_grants_context_client_id_type.php',
        ];

        foreach ($suffixes as $suffix) {
            self::assertTrue(
                $published->contains(static fn (string $file): bool => str_ends_with($file, $suffix)),
                'Missing published migration ' . $suffix,
            );
        }
        self::assertFileExists($this->publishRoot . '/config/passport-ui.php');
        self::assertSame($sharedMigrations, $this->migrationContents($this->sharedDatabasePath . '/migrations'));
        self::assertSame($sharedConfig, is_file($sharedConfigFile) ? File::get($sharedConfigFile) : null);
    }

    /** @return array<string, string> */
    private function migrationContents(string $path): array
    {
        $contents = [];
        foreach (File::files($path) as $file) {
            $contents[$file->getFilename()] = File::get($file->getPathname());
        }
        ksort($contents);

        return $contents;
    }
}
