<?php

declare(strict_types=1);

namespace Larena\Storage\PackageSchemas;

use Illuminate\Console\Events\CommandFinished;
use Illuminate\Console\Events\CommandStarting;
use Illuminate\Contracts\Events\Dispatcher;
use InvalidArgumentException;
use Larena\Storage\Contracts\StoragePackageSchemas;
use Larena\Storage\Contracts\StorageSchemaVersion;

/**
 * The console command a package transfers its own records into its schema by: the one import that may bring a record
 * without its `required_on_create` values (RecordWriteRules::transfers()). The package names it by its full name, from
 * its service provider:
 *
 *     $this->app->make(PackageSchemaTransfers::class)->declare('larena/example', 'example.client', 'example:clients:transfer');
 *
 * Nothing is a transfer until it is named, and it is one only while the named command is the outermost command of the
 * process, as Laravel says it starts (CommandStarting, so by its full name) and ends (CommandFinished). The same command
 * called from inside another one, a queue worker or the scheduler among them, is not. The declaration holds only for a
 * schema of the same package.
 */
final class PackageSchemaTransfers
{
    /** The commands that carry out what somebody else asked for: none of them is a transfer. */
    private const BACKGROUND = '/^(queue|schedule|horizon|octane|reverb)(:|$)|^larena:(queue-work|scheduler-tick)$/';

    private const SCHEMA_ID = '/\A[a-z][a-z0-9_.:-]{1,119}\z/';

    private const COMMAND = '/\A[a-z][a-z0-9_-]*(:[a-z0-9][a-z0-9_-]*)+\z/';

    /** @var array<string, array{package: string, command: string}> by schema id */
    private array $declared = [];

    /** @var list<string> the commands of this process that run now, the outermost first */
    private array $running = [];

    /** Declaring the same again changes nothing; another package's schema or another command for it is refused. */
    public function declare(string $package, string $schemaId, string $command): void
    {
        PackageSchemaOwnership::assertPackage($package);
        if (str_starts_with($schemaId, PackageSchemaOwnership::PEOPLE_SCHEMA_PREFIX)) {
            throw new InvalidArgumentException('storage_package_schema_transfer_reserved');
        }
        if (preg_match(self::SCHEMA_ID, $schemaId) !== 1 || preg_match(self::COMMAND, $command) !== 1 || preg_match(self::BACKGROUND, $command) === 1) {
            throw new InvalidArgumentException('storage_package_schema_transfer_invalid');
        }
        $declaration = ['package' => $package, 'command' => $command];
        if (($this->declared[$schemaId] ?? $declaration) !== $declaration) {
            throw new InvalidArgumentException('storage_package_schema_transfer_mismatch');
        }
        $this->declared[$schemaId] = $declaration;
    }

    /** Follows the console commands of the process (StorageServiceProvider::boot()). */
    public function watch(Dispatcher $events): void
    {
        $events->listen(CommandStarting::class, function (CommandStarting $event): void {
            $this->running[] = $event->command;
        });
        $events->listen(CommandFinished::class, function (): void {
            array_pop($this->running);
        });
    }

    /** Whether the command its package named for the schema is the outermost one that runs now. */
    public function runs(StorageSchemaVersion $schema): bool
    {
        $declaration = $this->declared[$schema->ref->schemaId] ?? null;

        return $declaration !== null && $schema->ownerPackage !== StoragePackageSchemas::PEOPLE_STORAGES_OWNER
            && $declaration['package'] === $schema->ownerPackage && $declaration['command'] === ($this->running[0] ?? null);
    }
}
