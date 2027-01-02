<?php

declare(strict_types=1);

namespace Larena\Storage\Providers;

use Closure;
use Illuminate\Console\Scheduling\Schedule;
use Larena\Storage\Console\Commands\DocumentPortReceiptSweepCommand;
use Larena\Storage\Console\Commands\PublicationSweepCommand;
use Larena\Storage\Console\Commands\PublishedKeyRebuildCommand;
use Larena\Storage\Console\Commands\StorageBenchCommand;
use Larena\Storage\Console\Commands\StorageDemoCommand;
use Larena\Storage\Console\Commands\StorageSitePagesAdoptCommand;
use Larena\Storage\Console\Commands\StorageSiteRedirectsCommand;
use Larena\Storage\Console\Commands\StorageSiteStructuresCommand;
use Larena\Core\Contracts\SiteBindings;
use Larena\Storage\Contracts\RequestSiteScope;
use Larena\Storage\Contracts\StructureRoleChoice;
use Larena\Storage\Contracts\SitePageAddressObserver;
use Larena\Storage\Licensing\StorageDataWrites;
use Larena\Storage\Runtime\KnownTables;
use Larena\Storage\Runtime\PublicationGuardChain;
use Larena\Storage\Runtime\RecordWriteRules;
use Larena\Storage\SitePage\SitePageAddressCache;
use Larena\Storage\SitePage\SitePageAddressChanges;
use Larena\Storage\SitePage\SiteRecordAddresses;
use Larena\Storage\SitePage\SiteRecordValidator;
use Larena\Storage\Presets\StoragePresets;
use Larena\Storage\SitePage\SitePageAddresses;
use Larena\Storage\SitePage\SitePagePlacement;
use Larena\Storage\SitePage\SitePageRecordValidator;
use Larena\Storage\SitePage\SitePageReservedSlugs;
use Larena\Storage\SitePage\SitePageRules;
use Larena\Storage\SitePage\ArchivedSpaceMaintenance;
use Larena\Storage\SitePage\SitePageSpaces;
use Larena\Storage\SitePage\SitePageTree;
use Larena\Storage\SitePage\SpacePublishedReadVisibility;
use Larena\Access\Runtime\SpaceReadDecision;
use Larena\Access\Contracts\NodeGrantReader;
use Larena\Access\Runtime\EffectiveAccessReader;
use Larena\Access\ValueObjects\AdminArea;
use Larena\Storage\SitePage\SpaceAreaRecordAuthorizer;
use Larena\Storage\SitePage\SpaceRecordArea;
use Larena\Storage\SiteRedirect\PublicationObserverChain;
use Larena\Storage\SiteRedirect\SiteRedirectCache;
use Larena\Storage\SiteRedirect\SiteRedirectInvalidation;
use Larena\Storage\SiteRedirect\SiteRedirectPack;
use Larena\Storage\SiteRedirect\SiteRedirectMiddleware;
use Larena\Storage\SiteRedirect\SiteRedirectTargets;
use Larena\Storage\SiteRedirect\SiteRedirectRules;
use Larena\Storage\SiteRedirect\SiteRedirects;
use Larena\Storage\SiteRedirect\SiteRedirectsStorage;
use Larena\Storage\SiteRedirect\SiteRedirectValidator;
use Larena\Storage\Exceptions\StorageRejected;
use Illuminate\Contracts\Cache\Repository as CacheRepository;
use Larena\Core\Enums\ScopeKind;
use Larena\Core\Scope\DatabaseScopeRegistry;
use Larena\Core\Scope\ScopeRef;
use Larena\Storage\Console\Commands\StorageViewCheckCommand;
use Larena\Storage\Console\Commands\StorageViewRebuildCommand;
use Larena\Storage\Console\Commands\StorageSitePackExportCommand;
use Larena\Storage\Console\Commands\StorageSitePackSweepCommand;
use Larena\Storage\Console\Commands\StorageSitePackImportCommand;
use Larena\Storage\SitePack\StorageSitePackFileImports;
use Larena\Storage\SitePack\StorageSitePackImportJob;
use Larena\Access\Contracts\AccessSubjectDirectory;
use Larena\Access\Contracts\WorkingSite;
use Larena\Access\Runtime\ScopeMembershipQueryScopeProvider;
use Larena\Storage\PackageSchemas\PackageSchemaRights;
use Larena\Storage\PackageSchemas\PackageSchemaTransfers;
use Larena\Access\Exceptions\AccessMutationRejected;
use Larena\Storage\Sites\AccessWorkingSites;
use Larena\Storage\Sites\OperationSites;
use Larena\Storage\Sites\SchemaSites;
use Larena\Storage\Sites\WorkingSites;
use Larena\Core\Contracts\ScopeRegistry;
use Larena\Core\SitePack\SitePackLimits;
use Larena\Storage\Contracts\StorageSitePack;
use Larena\Storage\SitePack\DatabaseStorageSitePack;
use Larena\Storage\SitePack\StorageScenarioDemoContent;
use Larena\Storage\SitePack\StorageSitePackFiles;
use Larena\Storage\SitePack\StorageSitePackJob;
use Larena\Storage\SitePack\StorageSitePackOperationHandlers;
use Larena\Storage\SitePack\UnavailableStorageSitePackFiles;
use Larena\Queue\Contracts\QueueClock;
use Larena\Queue\Runtime\DurableQueueDispatcher;
use Larena\Queue\Runtime\JobTypeRegistry;
use Larena\Storage\Runtime\StorageMetrics;
use Larena\Storage\View\StorageViewRebuildDeferredHandler;
use Larena\Storage\View\StorageViewRebuildJob;
use Larena\Storage\View\StorageViewRebuildQueue;
use Larena\Storage\View\StorageViewCounter;
use Larena\Storage\View\StorageViewSync;
use Larena\Storage\View\Site\PublishedSiteViewIndex;
use Larena\Storage\View\Site\PublishedSiteViewReader;
use Larena\Storage\View\Site\PublishedSiteViewRegistry;
use Larena\Storage\Runtime\LocalizedValueObserverChain;
use Larena\Storage\Runtime\PublicationIndexChain;
use Larena\Storage\Contracts\LocaleFallbackResolver;
use Larena\Storage\Contracts\PublicationObserver;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\DatabaseManager;
use Illuminate\Http\Request;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Support\ServiceProvider;
use Larena\Access\Contracts\ActorOperationAuthorizer;
use Larena\Access\Contracts\QueryScopeProvider;
use Larena\Access\Runtime\AccessOperationRegistry;
use Larena\Access\ValueObjects\AccessOperationDescriptor;
use Larena\Core\Contracts\ScopeRefResolver;
use Larena\Core\Registry\DeclaredOperationRegistry;
use Larena\Property\Contracts\PropertyTypeRegistry;
use Larena\Property\Runtime\PropertyOptionSourceRegistry;
use Larena\Storage\Runtime\StorageStructureOptionSource;
use Larena\Storage\Contracts\StorageSchemaEvolution as StorageSchemaEvolutionContract;
use Larena\Storage\Contracts\StorageSchemaVersion;
use Larena\Storage\Contracts\StorageSecurityEventSink;
use Larena\Core\Contracts\SiteLanguages;
use Larena\Core\Contracts\SiteLanguageStructure;
use Larena\Core\Site\SiteLanguageFolders;
use Larena\Core\Site\SiteMapStore;
use Larena\Storage\SitePage\SiteLanguageScheme;
use Larena\Storage\Contracts\StorageWorkbench as StorageWorkbenchContract;
use Larena\Storage\Contracts\VersionedStorage as VersionedStorageContract;
use Larena\Storage\Contracts\StorageRecordSearch as StorageRecordSearchContract;
use Larena\Storage\Runtime\DatabaseStorageRecordSearch;
use Larena\Storage\Contracts\StorageSchemaEvolutionOwnerContext;
use Larena\Storage\Contracts\LocalizedValues;
use Larena\Storage\Contracts\PublicationLifecycle;
use Larena\Storage\Contracts\LocalizedValueObserver;
use Larena\Storage\Contracts\PublishedKeyPolicy;
use Larena\Storage\Contracts\PublishedListReads;
use Larena\Storage\Contracts\PublishedReadVisibility;
use Larena\Storage\Contracts\ReadContracts;
use Larena\Storage\Contracts\RecordReadVisibility;
use Larena\Storage\Contracts\RecordRelations;
use Larena\Storage\Contracts\StructureRoleRegistry;
use Larena\Storage\BlockDocuments\Access\AccessBlockDocumentAuthorization;
use Larena\Storage\BlockDocuments\BlockDocumentAuthorization;
use Larena\Storage\BlockDocuments\BlockDocumentFileInspector;
use Larena\Storage\BlockDocuments\BlockDocumentService;
use Larena\Storage\BlockDocuments\StorageBackedBlockDocumentService;
use Larena\Storage\BlockDocuments\UnavailableBlockDocumentFileInspector;
use Larena\Core\Contracts\FirstRunContributor;
use Larena\Core\Starter\ScopeBaselineInstaller;
use Larena\Storage\FirstRun\MainSiteSections;
use Larena\Storage\FirstRun\SiteFirstRunContributor;
use Larena\Storage\Demo\StorageDemoData;
use Larena\Storage\FirstRun\NewSiteStorages;
use Larena\Storage\FirstRun\SitePagesStorage;
use Larena\Storage\FirstRun\StarterSite;
use Larena\Storage\Registry\StorageOperationProvider;
use Larena\Storage\Contracts\StoragePackageRecordStates;
use Larena\Storage\Contracts\StoragePackageSchemas;
use Larena\Storage\PackageSchemas\DatabasePackageRecordStates;
use Larena\Storage\PackageSchemas\PackageSchemaAuthorizer;
use Larena\Storage\PackageSchemas\PackageSchemaRegistration;
use Larena\Storage\PackageSchemas\ShortTokenSchemas;
use Larena\Storage\Admin\StorageSectionBindings;
use Larena\Storage\Runtime\DatabaseStorageWorkbench;
use Larena\Storage\Runtime\DatabaseLocalizedValues;
use Larena\Storage\Runtime\DatabasePublicationLifecycle;
use Larena\Storage\Runtime\DatabaseReadContracts;
use Larena\Storage\Runtime\RequestedLocaleOnly;
use Larena\Storage\Runtime\AllRecordsVisible;
use Larena\Storage\Runtime\DatabaseRecordRelations;
use Larena\Storage\Runtime\DatabaseRelationTargets;
use Larena\Storage\Runtime\DatabaseStructureRoleRegistry;
use Larena\Storage\Runtime\LocaleOperationHandlers;
use Larena\Storage\Runtime\PublicationOperationHandlers;
use Larena\Storage\Runtime\NoPublishedKeys;
use Larena\Storage\Runtime\PublishedKeyIndex;
use Larena\Storage\Runtime\PublishedKeyUniqueness;
use Larena\Storage\Runtime\PublishedRecordsArePublic;
use Larena\Storage\Runtime\ReadContractOperationHandlers;
use Larena\Storage\Runtime\RecordOperationHandlers;
use Larena\Storage\Compatibility\Rest\RecordApiHandlers;
use Larena\Storage\Runtime\SchemaOperationHandlers;
use Larena\Storage\Runtime\WorkbenchOperationHandlers;
use Larena\Storage\Runtime\DatabaseAdminRecordTreeReader;
use Larena\Storage\Contracts\AdminRecordTreeLevels;
use Larena\Storage\Contracts\AdminRecordTreeReader;
use Larena\Core\Runtime\OperationHandlerCatalog;
use Larena\Core\Contracts\OperationHandler;
use Larena\Storage\Runtime\SlugUniquenessGuard;
use Larena\Storage\Runtime\RelationOperationHandlers;
use Larena\Storage\Runtime\StarterStructureRoles;
use Larena\Storage\Runtime\StructureRoleDependencies;
use Larena\Storage\Runtime\StructureRoleOperationHandlers;
use Larena\Storage\Runtime\NullStorageSecurityEventSink;
use Larena\Storage\Runtime\StorageScopeRefs;
use Larena\Storage\Runtime\VersionedStorage;
use Larena\Storage\SchemaEvolution\DatabaseStorageSchemaEvolution;
use Larena\Storage\SchemaEvolution\StorageFieldChangeJob;
use Larena\Storage\SchemaEvolution\StorageRecordConverter;
use Larena\Storage\SchemaEvolution\StorageSchemaEvolutionOwnerPolicyRegistry;
use Larena\Secret\Contracts\DataKeyWrapper;
use Larena\Secret\Local\AppKeyDerivedDataKeyWrapper;
use Larena\Storage\Encryption\StorageDataKeys;
use Larena\Storage\Encryption\StorageEncryptionExplain;
use Larena\Storage\Encryption\StorageEncryptionOperationHandlers;
use Larena\Storage\Encryption\StorageFieldReveal;
use Larena\Storage\Encryption\StorageFieldSealer;
use Larena\Storage\Encryption\StorageFieldEncryptionJob;
use Larena\Storage\Encryption\StorageFieldEncryptionRunner;
use Larena\Storage\Contracts\StorageWorkbenchEncryption;
use Larena\Storage\Console\Commands\StorageEncryptionRewrapCommand;
use Larena\Storage\Console\Commands\StorageEncryptionRotateCommand;
use Larena\Storage\Console\Commands\StorageEncryptionStatusCommand;

final class StorageServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // The data rules of larena/licensing where it is installed (a removed addon's storages read-only, the plan's
        // `storage.records` limit); without it every write goes as before.
        $this->app->singletonIf(StorageDataWrites::class, static fn (Application $app): StorageDataWrites => StorageDataWrites::fromContainer($app));
        // `site:main` and its `scope:` alias both name a scope wherever a person types one (commands).
        $this->app->singletonIf(\Larena\Storage\Runtime\StorageScopeRefs::class, static fn (Application $app): \Larena\Storage\Runtime\StorageScopeRefs => \Larena\Storage\Runtime\StorageScopeRefs::fromContainer($app));
        if (!$this->app->bound(StorageSecurityEventSink::class)) {
            $this->app->singleton(StorageSecurityEventSink::class, NullStorageSecurityEventSink::class);
        }
        // Field encryption (larena-specs docs/architecture/2026-10-22-storage-field-encryption.md). The KEK is
        // larena/secret's, derived from APP_KEY (previous keys keep unwrapping); a host may bind its own wrapper. Made
        // at the first encrypted write or reveal, never at boot: without APP_KEY or sodium the application boots and
        // every encrypted write is refused.
        $this->app->singletonIf(DataKeyWrapper::class, static function (Application $app): DataKeyWrapper {
            $config = $app->make('config');
            $key = $config->get('app.key');
            $previous = $config->get('app.previous_keys', []);

            return new AppKeyDerivedDataKeyWrapper(is_string($key) ? $key : '', is_array($previous) ? $previous : []);
        });
        $this->app->singleton(StorageDataKeys::class, static fn (Application $app): StorageDataKeys => new StorageDataKeys(
            $app->make(DatabaseManager::class)->connection(),
            static fn (): DataKeyWrapper => $app->make(DataKeyWrapper::class),
        ));
        $this->app->singleton(StorageFieldSealer::class, static fn (Application $app): StorageFieldSealer => new StorageFieldSealer(
            $app->make(StorageDataKeys::class),
        ));
        // The one way to plaintext: storage.workbench.record.decrypt, audited (storage.field.revealed).
        $this->app->singleton(StorageFieldReveal::class, static fn (Application $app): StorageFieldReveal => new StorageFieldReveal(
            $app->make(StorageDataKeys::class),
            $app->make(ActorOperationAuthorizer::class),
            $app->make(StorageSecurityEventSink::class),
            $app->make(StorageWorkbenchContract::class),
        ));
        $this->app->singleton(StorageEncryptionExplain::class, static fn (Application $app): StorageEncryptionExplain => new StorageEncryptionExplain(
            $app->make(StorageWorkbenchContract::class),
            $app->make(StorageDataKeys::class),
            $app->make(ActorOperationAuthorizer::class),
        ));
        $this->app->singleton(StorageEncryptionOperationHandlers::class, static fn (Application $app): StorageEncryptionOperationHandlers => new StorageEncryptionOperationHandlers(
            $app->make(StorageEncryptionExplain::class),
        ));
        $this->app->singleton(DatabaseStructureRoleRegistry::class, static function (Application $app): DatabaseStructureRoleRegistry {
            return new DatabaseStructureRoleRegistry(
                $app->make(DatabaseManager::class)->connection(),
                $app->bound(ScopeRefResolver::class) ? $app->make(ScopeRefResolver::class) : null,
                $app->make(StorageSecurityEventSink::class),
            );
        });
        // Consumers declare the roles they read; the declarations are checked here.
        $this->app->singleton(StructureRoleDependencies::class, static fn (Application $app): StructureRoleDependencies => new StructureRoleDependencies(
            $app->make(StructureRoleRegistry::class),
        ));
        $this->app->alias(DatabaseStructureRoleRegistry::class, StructureRoleRegistry::class);

        $this->app->singleton(StarterStructureRoles::class, static function (Application $app): StarterStructureRoles {
            return new StarterStructureRoles($app->make(StructureRoleRegistry::class));
        });

        $this->app->singleton(StructureRoleOperationHandlers::class, static function (Application $app): StructureRoleOperationHandlers {
            return new StructureRoleOperationHandlers($app->make(StructureRoleRegistry::class), $app->make(OperationSites::class));
        });

        $this->app->singleton(DatabaseRecordRelations::class, static function (Application $app): DatabaseRecordRelations {
            $connection = $app->make(DatabaseManager::class)->connection();

            // Relations are checked against what their records are, and audited.
            return new DatabaseRecordRelations(
                $connection,
                new DatabaseRelationTargets($connection),
                $app->make(StorageSecurityEventSink::class),
                // A site page's address follows its place in the tree.
                static fn (): SitePageAddressChanges => $app->make(SitePageAddressChanges::class),
                self::recordWriteRules($app),
            );
        });
        $this->app->alias(DatabaseRecordRelations::class, RecordRelations::class);
        // The records a person limited to spaces works on (stage «Э1»), one for the workbench, the tree's and the
        // publication's operations and the document port: the area of each operation from access.
        $this->app->singleton(SpaceRecordArea::class, static fn (Application $app): SpaceRecordArea => new SpaceRecordArea(
            static fn (string $actor, string $operation): AdminArea => $app->make(EffectiveAccessReader::class)->adminArea($actor, $operation),
            $app->make(SitePageTree::class),
            $app->make(DatabaseScopeRegistry::class),
            static fn (string $actor, string $operation): bool => $app->bound(NodeGrantReader::class)
                && $app->make(NodeGrantReader::class)->allowsThroughNodeGrants($actor, $operation),
        ));

        $this->app->singleton(RelationOperationHandlers::class, static function (Application $app): RelationOperationHandlers {
            return new RelationOperationHandlers($app->make(RecordRelations::class), $app->make(RecordReadVisibility::class), self::spaceArea($app), $app->make(OperationSites::class),
                static fn (): ?string => $app->make(SitePageAddressChanges::class)->filesNotice());
        });

        $this->app->singleton(DatabaseLocalizedValues::class, static function (Application $app): DatabaseLocalizedValues {
            $primary = $app->make('config')->get('app.locale');

            return new DatabaseLocalizedValues(
                $app->make(DatabaseManager::class)->connection(),
                $app->make(PropertyTypeRegistry::class),
                // The shared values are written in the application's locale.
                is_string($primary) && $primary !== '' ? $primary : null,
                $app->make(StorageSecurityEventSink::class),
                // A translation of a published revision moves its published key and its
                // site витрина rows. The indexes read through this class, so they are built
                // at the first write.
                static fn (): LocalizedValueObserver => new LocalizedValueObserverChain([
                    $app->make(PublishedKeyIndex::class),
                    $app->make(PublishedSiteViewIndex::class),
                    $app->make(SitePageAddressChanges::class),
                ]),
                // A translation of an encrypted field is sealed for its locale.
                $app->make(StorageFieldSealer::class),
                self::recordWriteRules($app),
            );
        });
        $this->app->alias(DatabaseLocalizedValues::class, LocalizedValues::class);

        $this->app->singleton(LocaleOperationHandlers::class, static function (Application $app): LocaleOperationHandlers {
            return new LocaleOperationHandlers($app->make(LocalizedValues::class), $app->make(LocaleFallbackResolver::class), $app->make(OperationSites::class));
        });

        $this->app->singleton(DatabasePublicationLifecycle::class, static function (Application $app): DatabasePublicationLifecycle {
            $connection = $app->make(DatabaseManager::class)->connection();

            // The composed application can check that a revision really belongs to the
            // record, so it does: a head pointing at a revision nobody can read would
            // be worse than no head at all.
            return new DatabasePublicationLifecycle(
                $connection,
                static fn (string $schemaId, string $recordId, int $revision): bool => $connection
                    ->table('larena_storage_record_versions')
                    ->where('schema_id', $schemaId)
                    ->where('record_id', $recordId)
                    ->where('revision', $revision)
                    ->exists(),
                // A derived index the application binds (Search) hears of every change, and so do the site redirect maps.
                new PublicationObserverChain(array_values(array_filter([
                    $app->bound(PublicationObserver::class) ? $app->make(PublicationObserver::class) : null,
                    $app->make(SiteRedirectInvalidation::class),
                    $app->make(SitePageAddressChanges::class),
                ])), $connection),
                // Every transition is audited, whatever path called it.
                $app->make(StorageSecurityEventSink::class),
                // A key the application routes by stays unique among published records; a site page's address, among its siblings.
                new PublicationGuardChain([
                    new PublishedKeyUniqueness($app->make(DatabaseReadContracts::class), $app->make(PublishedKeyPolicy::class)),
                    $app->make(SitePageAddressChanges::class),
                ]),
                // The indexed published keys and the site витрина move with the head, in its transaction.
                new PublicationIndexChain([
                    $app->make(PublishedKeyIndex::class),
                    $app->make(PublishedSiteViewIndex::class),
                ]),
                self::recordWriteRules($app),
                $app->make(SchemaSites::class),
            );
        });
        // The site витрина: the published public fields of each storage, one row per record and slot.
        $this->app->singleton(PublishedSiteViewIndex::class, static fn (Application $app): PublishedSiteViewIndex => new PublishedSiteViewIndex(
            $app->make(DatabaseManager::class)->connection(),
            $app->make(DatabaseReadContracts::class),
        ));
        $this->app->singleton(PublishedKeyIndex::class, static fn (Application $app): PublishedKeyIndex => new PublishedKeyIndex(
            $app->make(DatabaseManager::class)->connection(),
            $app->make(DatabaseReadContracts::class),
            $app->make(PublishedKeyPolicy::class),
        ));
        $this->app->alias(DatabasePublicationLifecycle::class, PublicationLifecycle::class);

        $this->app->singleton(PublicationOperationHandlers::class, static function (Application $app): PublicationOperationHandlers {
            return new PublicationOperationHandlers($app->make(PublicationLifecycle::class), self::spaceArea($app), $app->make(OperationSites::class));
        });

        $this->app->singleton(DatabaseReadContracts::class, static function (Application $app): DatabaseReadContracts {
            $connection = $app->make(DatabaseManager::class)->connection();

            return new DatabaseReadContracts(
                $connection,
                $app->make(LocalizedValues::class),
                $app->make(LocaleFallbackResolver::class),
                $app->make(StorageMetrics::class),
                new StorageRecordConverter($connection, $app->make(PropertyTypeRegistry::class)),
                // A ready site витрина slot answers the public reads, checked against the publication states.
                $app->make(PublishedSiteViewReader::class),
                DatabaseReadContracts::KEY_SCAN_LIMIT,
                // A public list normalizes its filter values by the fields' types and seals its cursor with the app key.
                $app->make(PropertyTypeRegistry::class),
                is_string($app->make('config')->get('app.key')) ? $app->make('config')->get('app.key') : '',
                // A host may bind its own counter (a threshold, a time budget); the default counts as decided.
                $app->bound(StorageViewCounter::class) ? $app->make(StorageViewCounter::class) : null,
                DatabaseReadContracts::LIST_FALLBACK_LIMIT,
                // A host may say which storage answers a role where a site has several bound.
                $app->bound(StructureRoleChoice::class) ? $app->make(StructureRoleChoice::class) : null,
            );
        });
        // The reader holds the connection only; it reads at the first public read. A rebuild it asks
        // for (a mismatch it found, public fields changed under a ready slot) goes through the queue.
        $this->app->singleton(PublishedSiteViewReader::class, static fn (Application $app): PublishedSiteViewReader => new PublishedSiteViewReader(
            $app->make(DatabaseManager::class)->connection(),
            static function (string $schemaId) use ($app): void {
                if ($app->bound(JobTypeRegistry::class) && $app->bound(DurableQueueDispatcher::class) && $app->bound(QueueClock::class)) {
                    $app->make(StorageViewRebuildQueue::class)->enqueueSite($schemaId);
                }
            },
        ));
        $this->app->alias(DatabaseReadContracts::class, ReadContracts::class);
        $this->app->alias(DatabaseReadContracts::class, PublishedListReads::class);
        // Lang owns the fallback order; the application binds its policy. Without it,
        // a read uses the requested locale alone.
        if (!$this->app->bound(LocaleFallbackResolver::class)) {
            $this->app->singleton(LocaleFallbackResolver::class, RequestedLocaleOnly::class);
        }

        // Block documents moved here from larena/content; they always lived in
        // Storage's tables. The two ports have defaults so Storage boots alone:
        // authorization goes through Access, and without a file owner composed
        // every file is unavailable, which fails an image block closed.
        $this->app->bindIf(BlockDocumentFileInspector::class, UnavailableBlockDocumentFileInspector::class);
        $this->app->bindIf(BlockDocumentAuthorization::class, static fn (Application $app): BlockDocumentAuthorization => new AccessBlockDocumentAuthorization(
            $app->make(ActorOperationAuthorizer::class),
            $app->make(QueryScopeProvider::class),
        ));
        // The starter site is Storage's now: the third first-run step, after the
        // administrator and the site settings.
        $this->app->singleton(StarterSite::class, static fn (Application $app): StarterSite => new StarterSite(
            $app->make(DatabaseManager::class)->connection(),
            $app->make(VersionedStorageContract::class),
            $app->make(StructureRoleRegistry::class),
            $app->make(StarterStructureRoles::class),
            $app->make(ScopeBaselineInstaller::class),
        ));
        // The storage demo: installed by larena:storage:demo, or by the site step when the person turns on
        // «Установить демо-данные»; removed by deleting its storages like any other.
        $this->app->singleton(StorageDemoData::class, static fn (Application $app): StorageDemoData => new StorageDemoData(
            $app->make(StorageWorkbenchContract::class),
            $app->bound(AccessSubjectDirectory::class) ? $app->make(AccessSubjectDirectory::class) : null,
            $app->make(StorageDataWrites::class),
        ));
        // The site pages as an ordinary storage, «Страницы сайта», in the scope the administrator works in: adopted
        // by the site step once the first run has committed, or by larena:storage:adopt-site-pages.
        $this->app->singleton(SitePagesStorage::class, static fn (Application $app): SitePagesStorage => new SitePagesStorage(
            $app->make(DatabaseManager::class)->connection(),
            $app->make(DatabaseStorageWorkbench::class),
            static fn (string $actor): string => $app->make(ScopeMembershipQueryScopeProvider::class)->scopeForActor($actor),
            $app->bound('translator') ? $app->make('translator') : null,
            $app->make(SchemaSites::class),
        ));
        $this->app->singleton(SiteFirstRunContributor::class, static fn (Application $app): SiteFirstRunContributor => new SiteFirstRunContributor(
            $app->make(StarterSite::class),
            $app->make(DatabaseManager::class)->connection(),
            static fn (string $actor): array => $app->make(StorageDemoData::class)->install(
                $actor,
                $app->make(ScopeMembershipQueryScopeProvider::class)->scopeForActor($actor),
            ),
            $app->bound('translator') ? $app->make('translator') : null,
            $app->bound(ExceptionHandler::class) ? $app->make(ExceptionHandler::class) : null,
            static fn (string $actor, string $locale): array => $app->make(SitePagesStorage::class)->adopt($actor, null, $locale),
            static function (string $actor, string $locale) use ($app): void {
                // A site that was refused its storage is said in the receipt, not thrown: here it is a failure like any other.
                foreach ($app->make(SiteRedirectsStorage::class)->create($actor, null, $locale)['sites'] as $receipt) {
                    if (($receipt['state'] ?? null) === SiteRedirectsStorage::REFUSED) {
                        throw new StorageRejected((string) ($receipt['reason_code'] ?? 'storage_site_redirects_failed'));
                    }
                }
            },
            static function (string $actor, string $recordId, string $locale) use ($app): void {
                $revision = $app->make(DatabaseManager::class)->connection()->table('larena_storage_records')
                    ->where('schema_id', StarterSite::SCHEMA_ID)->where('record_id', $recordId)->value('current_revision');
                $app->make(PublicationLifecycle::class)->publish(StarterSite::SCHEMA_ID, $recordId,
                    $app->make(ScopeBaselineInstaller::class)->defaultSiteRef()->toString(), $locale, (int) $revision, $actor);
            },
            static fn (string $code): string => $app->make(MainSiteSections::class)->sentence($code),
        ));
        // Which of the main site's sections are missing: the check of an installation asks.
        $this->app->bind(MainSiteSections::class, static fn (Application $app): MainSiteSections => new MainSiteSections(
            $app->make(DatabaseManager::class)->connection(),
            $app->make(StructureRoleRegistry::class),
            $app->make(SiteRedirectRules::class),
            $app->make(ScopeBaselineInstaller::class)->defaultSiteRef(),
            $app->bound('translator') ? $app->make('translator') : null,
        ));
        $this->app->tag(SiteFirstRunContributor::class, FirstRunContributor::class);
        // A new site's storages («Создать сайт», sites plan step 2.9): its pages, a Home page and its redirects.
        $this->app->singleton(NewSiteStorages::class, static fn (Application $app): NewSiteStorages => new NewSiteStorages(
            $app->make(DatabaseManager::class)->connection(),
            $app->make(StorageWorkbenchContract::class),
            $app->make(StructureRoleRegistry::class),
            $app->make(StarterStructureRoles::class),
            $app->make(SitePagesStorage::class),
            $app->make(SiteRedirectsStorage::class),
            $app->make(PublicationLifecycle::class),
        ));
        $this->registerSiteRedirects();
        $this->registerSitePages();

        $this->app->bindIf(BlockDocumentService::class, static fn (Application $app): BlockDocumentService => new StorageBackedBlockDocumentService(
            // The documents of every site's pages are one schema: their service asks the site by the document.
            self::versionedStorage($app, $app->make(ActorOperationAuthorizer::class), $app->make(ShortTokenSchemas::class)->askingSites(
                $app->make(SchemaSites::class)->except(StorageBackedBlockDocumentService::STORAGE_SCHEMA_ID),
            )),
            $app->make(BlockDocumentAuthorization::class),
            $app->make(BlockDocumentFileInspector::class),
        ));

        $this->app->singleton(SlugUniquenessGuard::class, static function (Application $app): SlugUniquenessGuard {
            return new SlugUniquenessGuard($app->make(DatabaseReadContracts::class));
        });

        $treeReader = static function (Application $app): DatabaseAdminRecordTreeReader {
            $connection = $app->make(DatabaseManager::class)->connection();

            return new DatabaseAdminRecordTreeReader(
                $connection,
                $app->make(ActorOperationAuthorizer::class),
                new StorageRecordConverter($connection, $app->make(PropertyTypeRegistry::class)),
                self::spaceArea($app),
                $app->make(ShortTokenSchemas::class),
            );
        };
        $this->app->bind(AdminRecordTreeReader::class, $treeReader);
        // The same reader in parts, for a tree bigger than one read (a page past the first 500, a level at a time).
        $this->app->bind(AdminRecordTreeLevels::class, $treeReader);
        $this->app->singleton(RecordOperationHandlers::class, static fn (Application $app): RecordOperationHandlers => new RecordOperationHandlers(
            $app->make(VersionedStorageContract::class),
            static fn (): DatabaseLocalizedValues => $app->make(DatabaseLocalizedValues::class),
            self::spaceArea($app),
            $app->make(DatabaseManager::class)->connection(),
            // The list of a schema's records reads the search the admin's lists of a package schema read.
            static fn (): StorageRecordSearchContract => $app->make(StorageRecordSearchContract::class),
            $app->make(ShortTokenSchemas::class),
            // A schema whose admin screen only reads (T-040): the screens exist only where larena/admin is composed.
            static fn (string $schemaId): bool => $app->bound(\Larena\Storage\Admin\StorageSchemaScreens::class)
                && $app->make(\Larena\Storage\Admin\StorageSchemaScreens::class)->readonly($schemaId),
            $app->make(OperationSites::class),
            $app->make(ActorOperationAuthorizer::class),
            static fn (): StorageFieldSealer => $app->make(StorageFieldSealer::class),
        ));

        // Storage serves its own handler references when an operation runs
        // inside the application.
        $this->app->extend(
            OperationHandlerCatalog::class,
            static function (OperationHandlerCatalog $catalog, Application $app): OperationHandlerCatalog {
                foreach ([
                    'storage.handler.structure_role' => StructureRoleOperationHandlers::class,
                    'storage.handler.relation' => RelationOperationHandlers::class,
                    'storage.handler.locale' => LocaleOperationHandlers::class,
                    'storage.handler.publication' => PublicationOperationHandlers::class,
                    'storage.handler.read_contract' => ReadContractOperationHandlers::class,
                    'storage.handler.record' => RecordOperationHandlers::class,
                    'storage.handler.sitepack' => StorageSitePackOperationHandlers::class,
                    'storage.handler.encryption' => StorageEncryptionOperationHandlers::class,
                    'storage.handler.workbench' => WorkbenchOperationHandlers::class,
                    'storage.handler.schema' => SchemaOperationHandlers::class,
                ] as $ref => $class) {
                    if (!$catalog->has($ref)) {
                        $catalog->register($ref, static fn (): OperationHandler => $app->make($class));
                    }
                }

                return $catalog;
            },
        );

        // A composition with record-level read rules binds its own visibility first.
        $this->app->singletonIf(PublishedReadVisibility::class, PublishedRecordsArePublic::class);
        // Closed spaces (stage «Э1») narrow whatever visibility the composition bound: a page in a space is read only
        // by whom access's SpaceReadDecision allows.
        $this->app->extend(PublishedReadVisibility::class, static fn (PublishedReadVisibility $inner, Application $app): PublishedReadVisibility => $inner instanceof SpacePublishedReadVisibility
            ? $inner
            : new SpacePublishedReadVisibility(
                $inner,
                $app->make(SitePageTree::class),
                $app->make(DatabaseScopeRegistry::class),
                $app->make(SpaceReadDecision::class),
            ));
        $this->app->singletonIf(PublishedKeyPolicy::class, NoPublishedKeys::class);
        $this->app->singletonIf(RecordReadVisibility::class, AllRecordsVisible::class);
        $this->app->singleton(ReadContractOperationHandlers::class, static function (Application $app): ReadContractOperationHandlers {
            return new ReadContractOperationHandlers($app->make(ReadContracts::class), $app->make(PublishedReadVisibility::class), null, $app->make(OperationSites::class));
        });

        // The core registry is composed from a hard-coded provider list inside
        // larena/core, so a package cannot contribute by binding a tag. Extending
        // the resolved instance is the way in that does not require changing core,
        // and it keeps the single-registry guarantee: these operations land in the
        // same catalogue REST parity and the MCP projection read.
        $this->app->extend(
            DeclaredOperationRegistry::class,
            static function (DeclaredOperationRegistry $registry): DeclaredOperationRegistry {
                foreach ((new StorageOperationProvider())->operations() as $operation) {
                    if ($registry->has($operation['declaration']->name)) {
                        continue;
                    }

                    $registry->register($operation['declaration'], $operation['descriptor'], $operation['handler_ref']);
                }

                return $registry;
            },
        );

        $this->app->singleton(
            StorageSchemaEvolutionOwnerPolicyRegistry::class,
            static function (): StorageSchemaEvolutionOwnerPolicyRegistry {
                $registry = new StorageSchemaEvolutionOwnerPolicyRegistry();
                $registry->protect(
                    'larena/storage',
                    static function (StorageSchemaEvolutionOwnerContext $context, ?object $capability): void {
                        if (!$capability instanceof DatabaseStorageWorkbench
                            || !str_starts_with($context->source->schemaId, 'workbench.')
                            || !in_array($context->operation, ['plan', 'apply'], true)) {
                            throw new \InvalidArgumentException('storage_workbench_schema_evolution_capability_invalid');
                        }
                    },
                    'workbench.',
                );

                return $registry;
            },
        );
        // Hot-path metrics for larena/monitoring; a no-op when monitoring is absent.
        $this->app->singleton(StorageMetrics::class, static fn (Application $app): StorageMetrics => StorageMetrics::fromContainer($app));
        $this->registerMetricCatalog();
        // Each storage's витрина (typed read table), kept in the write transaction.
        $this->app->singleton(StorageViewSync::class, static function (Application $app): StorageViewSync {
            $connection = $app->make(DatabaseManager::class)->connection();
            $views = StorageViewSync::for($connection);
            // A rebuild reads older record versions through the converter, with the application's Property types.
            $views->useConverter(new StorageRecordConverter($connection, $app->make(PropertyTypeRegistry::class)));
            // Structure changes silence the site витрина and queue its rebuild; the index and the
            // queue are made only when a change needs them.
            $views->useSiteViews(
                new PublishedSiteViewRegistry($connection),
                static fn (): PublishedSiteViewIndex => $app->make(PublishedSiteViewIndex::class),
                static function (string $schemaId) use ($app): void {
                    if ($app->bound(JobTypeRegistry::class) && $app->bound(DurableQueueDispatcher::class) && $app->bound(QueueClock::class)) {
                        $app->make(StorageViewRebuildQueue::class)->enqueueSite($schemaId);
                    }
                },
            );

            return $views;
        });
        // The витрина rebuild as a durable queue job (storage.view.rebuild).
        $this->app->bind(StorageViewRebuildJob::class, static fn (Application $app): StorageViewRebuildJob => new StorageViewRebuildJob(
            $app->make(StorageViewSync::class),
            $app->make(StorageMetrics::class),
            // A `view: site` job builds the site витрина; its index is made only then.
            static fn (): PublishedSiteViewIndex => $app->make(PublishedSiteViewIndex::class),
        ));
        $this->app->bind(StorageViewRebuildQueue::class, static fn (Application $app): StorageViewRebuildQueue => new StorageViewRebuildQueue(
            $app->make(StorageViewSync::class),
            $app->make(JobTypeRegistry::class),
            $app->make(DurableQueueDispatcher::class),
            $app->make(QueueClock::class),
        ));
        // A field change that checks every record, as a durable queue job (storage.schema.migrate).
        $this->app->bind(StorageFieldChangeJob::class, static fn (Application $app): StorageFieldChangeJob => new StorageFieldChangeJob(
            $app->make(DatabaseStorageWorkbench::class),
        ));
        // An encryption run that rewrites every version and translation, as a durable queue job
        // (storage.field.encryption.rewrite).
        $this->app->bind(StorageFieldEncryptionJob::class, static fn (Application $app): StorageFieldEncryptionJob => new StorageFieldEncryptionJob(
            $app->make(DatabaseStorageWorkbench::class),
        ));
        $this->app->afterResolving(JobTypeRegistry::class, static function (JobTypeRegistry $registry, Application $app): void {
            self::registerQueueJobs($registry, $app);
        });
        // «Выбор из справочника» over storages (Property's option source storage.structures): what a «Storage record»
        // field points to, listed per scope as the person sees it.
        $this->callAfterResolving(PropertyOptionSourceRegistry::class, static function (PropertyOptionSourceRegistry $sources, Application $app): void {
            if (!$sources->has(StorageStructureOptionSource::KEY)) {
                $sources->register(StorageStructureOptionSource::KEY, static fn (): StorageStructureOptionSource => new StorageStructureOptionSource(
                    $app->make(DatabaseManager::class)->connection(),
                    $app->make(StorageWorkbenchContract::class),
                ));
            }
        });
        // The schemas their packages open to people acting through another server's short token (T-039): one registry
        // a package's provider fills, asked by every versioned storage, the record search and the schemas' screens.
        $this->app->singleton(ShortTokenSchemas::class, static fn (Application $app): ShortTokenSchemas => new ShortTokenSchemas(
            $app->make(DatabaseManager::class)->connection(),
            sites: $app->make(SchemaSites::class),
        ));
        // Whose storage a schema is, and whether a person works there: asked wherever a schema's records are reached.
        $this->app->singleton(WorkingSites::class, static fn (Application $app): WorkingSites => new AccessWorkingSites(
            static fn (string $contract): ?object => $app->bound($contract) ? $app->make($contract) : null,
        ));
        // Which rights the packages' own schemas take: a package's provider names them.
        $this->app->singleton(PackageSchemaRights::class);
        // The command a package transfers its records into its schema by: its provider names it.
        $this->app->singleton(PackageSchemaTransfers::class);
        $this->app->singleton(SchemaSites::class, static fn (Application $app): SchemaSites => new SchemaSites(
            $app->make(DatabaseManager::class)->connection(),
            $app->make(WorkingSites::class),
            static fn (string $scopeRef): ?string => $app->make(ScopeRefResolver::class)->resolve($scopeRef)?->dataRef(),
            static fn (): array => array_map(static fn ($site): string => $site->dataRef(), $app->make(DatabaseScopeRegistry::class)->list(ScopeKind::Site, true)),
            $app->make(PackageSchemaRights::class),
            static function (string $actor, string $right) use ($app): bool {
                try {
                    $app->make(ActorOperationAuthorizer::class)->assertAllowed($actor, $right);
                } catch (AccessMutationRejected) {
                    return false;
                }

                return true;
            },
        ));
        $this->app->singleton(OperationSites::class, static fn (Application $app): OperationSites => new OperationSites($app->make(SchemaSites::class)));
        $this->app->singleton(VersionedStorage::class, static fn (Application $app): VersionedStorage => self::versionedStorage($app, $app->make(ActorOperationAuthorizer::class)));
        $this->app->alias(VersionedStorage::class, VersionedStorageContract::class);
        // A package registers its own schemas with no person (from its migration or provider), through a versioned
        // storage of its own that lets only a package actor create a schema; no route or operation offers it. A changed
        // definition moves its schema through a schema evolution of its own, where the package actor only plans and
        // applies (T-038).
        $this->app->singleton(StoragePackageSchemas::class, static fn (Application $app): StoragePackageSchemas => new PackageSchemaRegistration(
            self::versionedStorage($app, new PackageSchemaAuthorizer()),
            $app->make(PropertyTypeRegistry::class),
            self::schemaEvolution($app, new PackageSchemaAuthorizer()),
            $app->make(StorageViewSync::class),
        ));
        // Whether the records of a package's own schema are archived, for its code with no person: states only, no right
        // is asked, so no route or operation offers it either.
        $this->app->singleton(StoragePackageRecordStates::class, static fn (Application $app): StoragePackageRecordStates => new DatabasePackageRecordStates(
            $app->make(DatabaseManager::class)->connection(),
        ));
        // Search, sort and numbered pages of a package schema's records on its витрина (B1 of the server's «Clients»).
        $this->app->singleton(StorageRecordSearchContract::class, static fn (Application $app): DatabaseStorageRecordSearch => new DatabaseStorageRecordSearch(
            $app->make(DatabaseManager::class)->connection(),
            $app->make(PropertyTypeRegistry::class),
            $app->make(ActorOperationAuthorizer::class),
            $app->make(VersionedStorageContract::class),
            $app->make(StorageViewSync::class),
            $app->bound(StorageViewCounter::class) ? $app->make(StorageViewCounter::class) : null,
            self::viewBuilds($app),
            DatabaseStorageWorkbench::INLINE_VIEW_BUILD_LIMIT,
            $app->make(StorageMetrics::class),
            $app->make(ShortTokenSchemas::class),
            self::spaceArea($app),
        ));

        $this->app->singleton(DatabaseStorageSchemaEvolution::class, static fn (Application $app): DatabaseStorageSchemaEvolution => self::schemaEvolution(
            $app,
            $app->make(ActorOperationAuthorizer::class),
        ));
        $this->app->alias(DatabaseStorageSchemaEvolution::class, StorageSchemaEvolutionContract::class);

        $this->app->singleton(DatabaseStorageWorkbench::class, static function (Application $app): DatabaseStorageWorkbench {
            /** @var DatabaseManager $database */
            $database = $app->make(DatabaseManager::class);

            return new DatabaseStorageWorkbench(
                $database->connection(),
                $app->make(PropertyTypeRegistry::class),
                $app->make(ActorOperationAuthorizer::class),
                $app->make(QueryScopeProvider::class),
                // The workbench's own copy of the versioned storage where people are limited to spaces (stage «Э1»):
                // its record rights are asked as the workbench's narrowed ones for such a person (SpaceAreaRecordAuthorizer).
                self::spaceArea($app) === null ? $app->make(VersionedStorage::class)
                    : self::versionedStorage($app, new SpaceAreaRecordAuthorizer($app->make(ActorOperationAuthorizer::class), $app->make(SpaceRecordArea::class))),
                $app->make(StorageSchemaEvolutionOwnerPolicyRegistry::class),
                is_string($app->make('config')->get('app.key'))
                    ? $app->make('config')->get('app.key')
                    : '',
                $app->make(StorageSecurityEventSink::class),
                $app->make(StorageViewSync::class),
                // A host may bind its own counter (a threshold, a time budget); the default counts as decided.
                $app->bound(StorageViewCounter::class) ? $app->make(StorageViewCounter::class) : null,
                $app->make(StorageMetrics::class),
                // A change of field options queues the витрина backfill; the queue is resolved only then.
                static function (string $schemaId) use ($app): void {
                    if ($app->bound(JobTypeRegistry::class) && $app->bound(DurableQueueDispatcher::class) && $app->bound(QueueClock::class)) {
                        $app->make(StorageViewRebuildQueue::class)->enqueue($schemaId);
                    }
                },
                // A large field change runs as storage.schema.migrate; without a queue it runs in the request.
                static function (string $changeRef) use ($app): bool {
                    if (!$app->bound(JobTypeRegistry::class) || !$app->bound(DurableQueueDispatcher::class)
                        || !$app->make(JobTypeRegistry::class)->has(StorageFieldChangeJob::JOB_TYPE)) {
                        return false;
                    }
                    $app->make(DurableQueueDispatcher::class)->dispatch(StorageFieldChangeJob::request($changeRef));

                    return true;
                },
                encryption: $app->make(StorageFieldSealer::class),
                // A large encryption run goes to the queue as storage.field.encryption.rewrite; without one it runs in
                // the request.
                encryptionJobs: static function (string $runRef, string $stamp) use ($app): bool {
                    if (!$app->bound(JobTypeRegistry::class) || !$app->bound(DurableQueueDispatcher::class)
                        || !$app->make(JobTypeRegistry::class)->has(StorageFieldEncryptionJob::JOB_TYPE)) {
                        return false;
                    }
                    $app->make(DurableQueueDispatcher::class)->dispatch(StorageFieldEncryptionJob::request($runRef, StorageFieldEncryptionRunner::DEFAULT_CHUNK, $stamp));

                    return true;
                },
                // The roles' record rules: the site redirects' and the site pages'.
                recordValidators: static fn (): array => [$app->make(SiteRedirectValidator::class), $app->make(SitePageRecordValidator::class), $app->make(SiteRecordValidator::class)],
                translations: static fn (): DatabaseLocalizedValues => $app->make(DatabaseLocalizedValues::class),
                // A person whose roles come only from a space works on the pages of that space (stage «Э1»).
                area: self::spaceArea($app),
                archivedSpaces: self::archivedSpaceMaintenance($app),
            );
        });
        $this->app->alias(DatabaseStorageWorkbench::class, StorageWorkbenchContract::class);
        // Encryption runs of structures: key rotation and the retry of a failed run.
        $this->app->alias(DatabaseStorageWorkbench::class, StorageWorkbenchEncryption::class);

        // SitePack export of a storage (storage.sitepack.export). Files are read through a port the application
        // binds over Filesystem; without one, a storage with file values cannot be exported.
        $this->app->bindIf(StorageSitePackFiles::class, UnavailableStorageSitePackFiles::class);
        // An import writes files through the import side of that port; without one, a pack with files cannot be imported.
        $this->app->bindIf(StorageSitePackFileImports::class, UnavailableStorageSitePackFiles::class);
        $this->app->singleton(DatabaseStorageSitePack::class, static function (Application $app): DatabaseStorageSitePack {
            /** @var DatabaseManager $database */
            $database = $app->make(DatabaseManager::class);
            $config = $app->make('config');
            $directory = $config->get('larena-storage.sitepack.directory');

            return new DatabaseStorageSitePack(
                database: $database->connection(),
                workbench: $app->make(StorageWorkbenchContract::class),
                storage: $app->make(VersionedStorageContract::class),
                propertyTypes: $app->make(PropertyTypeRegistry::class),
                authorizer: $app->make(ActorOperationAuthorizer::class),
                scopes: $app->make(QueryScopeProvider::class),
                // Private: 0700 directories, 0600 files, outside any public disk.
                directory: is_string($directory) && $directory !== '' ? $directory : self::sitePackDirectory($app),
                files: $app->make(StorageSitePackFiles::class),
                limits: $app->bound(SitePackLimits::class) ? $app->make(SitePackLimits::class) : null,
                events: $app->make(StorageSecurityEventSink::class),
                // Export, plan and import run as their queue jobs when there is a queue; otherwise the caller runs them.
                jobs: static function (string $runRef, int $generation, string $jobType = StorageSitePackJob::JOB_TYPE) use ($app): ?string {
                    if (!$app->bound(JobTypeRegistry::class) || !$app->bound(DurableQueueDispatcher::class)
                        || !$app->make(JobTypeRegistry::class)->has($jobType)) {
                        return null;
                    }
                    $request = $jobType === StorageSitePackJob::JOB_TYPE
                        ? StorageSitePackJob::request($runRef, $generation)
                        : StorageSitePackImportJob::request($jobType, $runRef, $generation);

                    return $app->make(DurableQueueDispatcher::class)->dispatch($request)->jobId;
                },
                // The site the person works in: an export carries its publication states, an import goes into it.
                // One who works in no site is refused. The baseline's site is taken for an installation that has no site
                // yet and for Larena's own actor, who works in none.
                siteOf: static function (string $actor) use ($app): string {
                    $access = $app->bound(WorkingSite::class) ? $app->make(WorkingSite::class) : null;
                    $works = $access instanceof WorkingSite ? $access->siteOf($actor) : throw new StorageRejected(AccessWorkingSites::UNAVAILABLE);
                    $site = $works === null ? null : $app->make(ScopeRefResolver::class)->resolve($works);
                    if ($site !== null) {
                        return $site->ref->toString();
                    }
                    if ($works === null && (in_array($actor, SchemaSites::INTERNAL, true) || $app->make(ScopeRegistry::class)->list(ScopeKind::Site, true) === [])) {
                        return 'site:' . ScopeBaselineInstaller::DEFAULT_SITE_IDENTIFIER;
                    }

                    throw new StorageRejected('storage_sitepack_site_invalid');
                },
                fileImports: $app->make(StorageSitePackFileImports::class),
                localized: $app->make(LocalizedValues::class),
                publication: $app->make(PublicationLifecycle::class),
                roles: $app->make(StructureRoleRegistry::class),
                siteBindings: $app->bound(SiteBindings::class) ? $app->make(SiteBindings::class) : null,
                // An import that would go above the plan's records limit is refused before its first record.
                dataWrites: $app->make(StorageDataWrites::class),
                // An import puts no page under a page of an archived space.
                rules: self::recordWriteRules($app),
                // And its rollback says in the audit when it removed records of an archived space.
                archivedSpaces: self::archivedSpaceMaintenance($app),
                // A pack carries which content of a page was moved into the page editor, and an import takes it over.
                pageContent: $app->make(\Larena\Storage\SitePage\SitePageBlocksGuard::class),
                // A user@1 value keeps its user when Access knows it (larena_admin_identities); without Access every
                // user counts as missing.
                userExists: static function (string $userRef) use ($app): bool {
                    if (!$app->bound(AccessSubjectDirectory::class)) {
                        return false;
                    }
                    try {
                        return $app->make(AccessSubjectDirectory::class)->exists($userRef);
                    } catch (\Throwable) {
                        return false;
                    }
                },
                // The locales a site declares: its own list (setting site.languages, sites plan step 4.2) when it has
                // one, then the storage's own setting, else the admin's editor locales, else the application locale.
                siteLocales: static function (string $siteRef) use ($app): array {
                    $config = $app->make('config');
                    if ($app->bound(SiteLanguages::class)) {
                        $languages = $app->make(SiteLanguages::class)->languages($siteRef);
                        if ($languages !== []) {
                            return $languages;
                        }
                    }
                    foreach (['larena-storage.sitepack.locales', 'larena-admin.structure_editors.locales'] as $key) {
                        $locales = $config->get($key);
                        if (is_array($locales) && $locales !== []) {
                            return array_values(array_filter($locales, 'is_string'));
                        }
                    }
                    $locale = $config->get('app.locale');

                    return is_string($locale) && $locale !== '' ? [$locale] : [];
                },
                // An imported storage's витрины are rebuilt by the queue (storage.view.rebuild, admin and site).
                viewRebuilds: static function (string $schemaId) use ($app): void {
                    if ($app->bound(JobTypeRegistry::class) && $app->bound(DurableQueueDispatcher::class) && $app->bound(QueueClock::class)) {
                        $queue = $app->make(StorageViewRebuildQueue::class);
                        $queue->enqueue($schemaId);
                        $queue->enqueueSite($schemaId);
                    }
                },
                // An export with the encrypted values in plaintext opens them (decrypt right, audited).
                keys: $app->make(StorageDataKeys::class),
            );
        });
        $this->app->alias(DatabaseStorageSitePack::class, StorageSitePack::class);
        $this->app->bind(StorageSitePackJob::class, static fn (Application $app): StorageSitePackJob => new StorageSitePackJob(
            $app->make(DatabaseStorageSitePack::class),
        ));
        $this->app->bind(StorageSitePackImportJob::class, static fn (Application $app): StorageSitePackImportJob => new StorageSitePackImportJob(
            $app->make(DatabaseStorageSitePack::class),
            StorageSitePackImportJob::IMPORT_JOB_TYPE,
        ));
        // A scenario's demo pages (core's SiteScenarioApplier) through the SitePack import, as a merge that only adds.
        if (interface_exists(\Larena\Core\Contracts\SiteScenarioDemoContent::class)) {
            $this->app->singleton(\Larena\Core\Contracts\SiteScenarioDemoContent::class, static fn (Application $app): StorageScenarioDemoContent => new StorageScenarioDemoContent(
                $app->make(DatabaseManager::class)->connection(),
                $app->make(StorageSitePack::class),
            ));
        }
        $this->app->singleton(StorageSitePackOperationHandlers::class, static fn (Application $app): StorageSitePackOperationHandlers => new StorageSitePackOperationHandlers(
            $app->make(StorageSitePack::class),
        ));

        $this->app->afterResolving(
            AccessOperationRegistry::class,
            static fn (AccessOperationRegistry $registry): bool => self::registerAccessOperations($registry),
        );
        // The site's blocks with data («Список записей», «Меню»: blocks.yaml), where Layout is installed: their source is
        // chosen in the page editor through Layout's source port, the page is drawn by their server classes.
        if (class_exists(\Larena\Layout\Blocks\BlockRegistry::class)) {
            $declare = static fn (\Larena\Layout\Blocks\BlockRegistry $registry) => $registry->declare('larena/storage', dirname(__DIR__, 2).'/blocks.yaml');
            $this->app->afterResolving(\Larena\Layout\Blocks\BlockRegistry::class, $declare);
            if ($this->app->resolved(\Larena\Layout\Blocks\BlockRegistry::class)) {
                $declare($this->app->make(\Larena\Layout\Blocks\BlockRegistry::class));
            }
        }
        // The admin's Storage section and the storage workbench stand are Storage's own UI (owner decision 2026-10-29),
        // contributed into larena/admin only where the admin is installed: a site without it loads none of it.
        if ($this->composesAdmin()) {
            $this->mergeConfigFrom(__DIR__ . '/../../config/larena-admin-storage.php', 'larena-admin');
            StorageSectionBindings::register($this->app);
        }
    }

    public function boot(): void
    {
        $this->app->make(StorageSchemaEvolutionOwnerPolicyRegistry::class)->seal();
        $this->registerRecordCounter();
        // A space set up on a page (access's SpaceSetup, stage «Э1+»): its pages change who reads them, so a search
        // index rewrites them (address epoch up, observer told). Read by name: an access without the event sends none.
        if ($this->app->bound('events')) {
            $this->app->make(PackageSchemaTransfers::class)->watch($this->app->make('events'));
            KnownTables::watch($this->app->make('events'));
            $this->app->make('events')->listen('Larena\\Access\\Events\\SpaceCreating', function (object $event): void {
                $root = $event->rootRecordId ?? null;
                if (is_string($root) && $root !== '') {
                    $this->app->make(SitePageAddressChanges::class)->spaceCreating($root);
                }
            });
            $this->app->make('events')->listen('Larena\\Access\\Events\\SpaceCreated', function (object $event): void {
                $root = $event->rootRecordId ?? null;
                if (is_string($root) && $root !== '') {
                    $this->app->make(SitePageAddressChanges::class)->spaceChanged($root);
                }
            });
        }
        $this->loadMigrationsFrom(__DIR__ . '/../../database/migrations');
        // Platform schema that is not part of the guarded installer bootstrap
        // lives in its own registered path, exactly as larena/core does.
        $this->loadMigrationsFrom(__DIR__ . '/../../database/migrations/platform');
        // The names of Storage's access operations (larena-storage::operations.*), as a role's rights list shows them.
        $this->loadTranslationsFrom(__DIR__ . '/../../resources/lang', 'larena-storage');
        if ($this->composesAdmin()) {
            // The Storage section's pages (larena-storage::admin.*), its routes, menu, search sources and queue jobs.
            $this->loadViewsFrom(__DIR__ . '/../../resources/views', 'larena-storage');
            $this->loadRoutesFrom(__DIR__ . '/../../routes/admin/workbench.php');
            $this->loadRoutesFrom(__DIR__ . '/../../routes/admin/storage-section.php');
            StorageSectionBindings::boot($this->app);
        }

        if ($this->app->bound(AccessOperationRegistry::class)) {
            self::registerAccessOperations($this->app->make(AccessOperationRegistry::class));
        }
        // The history of a person limited to spaces (T-041, the journal by area): the events of the pages of their
        // spaces only. Declared where larena/audit reads an area and access gives one; read by name, as Storage does
        // not require Audit.
        $auditArea = 'Larena\\Audit\\Contracts\\AuditHistoryArea';
        if (interface_exists($auditArea) && $this->app->bound(EffectiveAccessReader::class)
            && $this->app->bound('config')) {
            $this->app->make('config')->push('larena-audit.history_areas', \Larena\Storage\Compatibility\Audit\SpaceAuditHistoryArea::class);
        }
        if ($this->app->bound(JobTypeRegistry::class)) {
            self::registerQueueJobs($this->app->make(JobTypeRegistry::class), $this->app);
        }
        // The records of a schema over the administration API (api.yaml: create, read, update, list, history, archive,
        // restore), where REST is composed. Read by name: Storage does not require REST.
        $restHandlers = 'Larena\\Rest\\Contracts\\OperationHandlerRegistry';
        if (interface_exists($restHandlers) && $this->app->bound($restHandlers)) {
            RecordApiHandlers::register(
                $this->app->make($restHandlers),
                fn (): RecordOperationHandlers => $this->app->make(RecordOperationHandlers::class),
                fn (): VersionedStorageContract => $this->app->make(VersionedStorageContract::class),
                // A plaintext over REST goes the one way it goes in the admin: storage.workbench.record.decrypt, audited.
                fn (): StorageFieldReveal => $this->app->make(StorageFieldReveal::class),
            );
        }

        // Scheduled publications are published by the sweep, never by a read. The
        // Laravel scheduler runs it every minute; one cron line starts the scheduler.
        if ($this->app->runningInConsole()) {
            // The benchmark measures the engine on a disposable database only.
            // The витрина rebuild builds the typed read tables of existing storages
            // (inline or as queue jobs); the check compares them with the versions.
            $this->commands([
                PublicationSweepCommand::class,
                PublishedKeyRebuildCommand::class,
                StorageBenchCommand::class,
                StorageViewRebuildCommand::class,
                StorageViewCheckCommand::class,
                StorageSitePackExportCommand::class,
                StorageSitePackSweepCommand::class,
                StorageSitePackImportCommand::class,
                StorageEncryptionRotateCommand::class,
                StorageEncryptionRewrapCommand::class,
                StorageEncryptionStatusCommand::class,
                StorageDemoCommand::class,
                StorageSitePagesAdoptCommand::class,
                StorageSiteRedirectsCommand::class,
                StorageSiteStructuresCommand::class,
                DocumentPortReceiptSweepCommand::class,
            ]);
            $this->callAfterResolving(Schedule::class, static function (Schedule $schedule): void {
                $schedule->command('storage:publication:sweep')
                    ->everyMinute()
                    ->when(static fn (Container $app): bool => PublicationSweepCommand::due($app))
                    ->withoutOverlapping()
                    ->runInBackground();
                // The document port's client_keys past their retention (DocumentPortReceiptSweep::RETENTION_DAYS).
                $schedule->command('larena:storage:document-port:sweep')
                    ->daily()
                    ->withoutOverlapping();
            });
        }
    }

    /** The default home of SitePack runs: the application's private storage. */
    private static function sitePackDirectory(Application $app): string
    {
        return rtrim($app->storagePath(), '/') . '/app/private/larena-storage-sitepack';
    }

    /**
     * The site redirects (larena-specs docs/architecture/2026-10-29-sites-work-plan.md, steps 2.4–2.6): the rules'
     * checks on every write, the per-site maps (the configured cache and the request), their invalidation, the
     * programmatic SiteRedirects::ensure(), each site's «Переадресации» storage and the middleware, which the
     * application adds to its web group after the site is resolved. The request's site is RequestSiteScope when the
     * application binds it, else the default site.
     */
    private function registerSiteRedirects(): void
    {
        $this->app->singleton(SiteRedirectRules::class, static fn (Application $app): SiteRedirectRules => new SiteRedirectRules(
            $app->make(DatabaseManager::class)->connection(),
        ));
        // One per request: its maps are the request's; the configured cache keeps them across requests.
        $this->app->scoped(SiteRedirectCache::class, static fn (Application $app): SiteRedirectCache => new SiteRedirectCache(
            $app->make(SiteRedirectRules::class),
            $app->bound(CacheRepository::class) ? $app->make(CacheRepository::class) : null,
        ));
        $cache = fn (): SiteRedirectCache => $this->app->make(SiteRedirectCache::class);
        $this->app->singleton(SiteRedirectInvalidation::class, static fn (Application $app): SiteRedirectInvalidation => new SiteRedirectInvalidation(
            $app->make(DatabaseManager::class)->connection(),
            $app->make(SiteRedirectRules::class),
            $cache,
        ));
        $this->app->singleton(SiteRedirectValidator::class, static fn (Application $app): SiteRedirectValidator => new SiteRedirectValidator(
            $app->make(DatabaseManager::class)->connection(),
            $app->make(SiteRedirectRules::class),
            $app->make(PublicationLifecycle::class),
            $cache,
        ));
        $this->app->singleton(SiteRedirects::class, static fn (Application $app): SiteRedirects => new SiteRedirects(
            $app->make(DatabaseManager::class)->connection(),
            $app->make(StorageWorkbenchContract::class),
            $app->make(PublicationLifecycle::class),
            $app->make(SiteRedirectRules::class),
            $app->make(SiteRedirectValidator::class),
            // An automatic rule is published in the application's language; any language publishes it for the site.
            static function (string $siteRef) use ($app): string {
                $locale = $app->make('config')->get('app.locale');

                return is_string($locale) && $locale !== '' ? $locale : 'en';
            },
            // One move's own: made for it, never kept. A host with a workbench or a lifecycle of its own goes without.
            static function (string $actor) use ($app, $cache): ?SiteRedirectPack {
                $workbench = $app->make(StorageWorkbenchContract::class);
                $publication = $app->make(PublicationLifecycle::class);

                return !$workbench instanceof DatabaseStorageWorkbench || !$publication instanceof DatabasePublicationLifecycle ? null : new SiteRedirectPack(
                    $app->make(DatabaseManager::class)->connection(),
                    $app->make(SiteRedirectRules::class),
                    $workbench,
                    $publication,
                    $app->make(ShortTokenSchemas::class),
                    $app->make(SchemaSites::class),
                    $app->make(StorageSecurityEventSink::class),
                    $cache,
                    $actor,
                );
            },
        ));
        $this->app->singleton(SiteRedirectsStorage::class, static fn (Application $app): SiteRedirectsStorage => new SiteRedirectsStorage(
            $app->make(DatabaseManager::class)->connection(),
            $app->make(StorageWorkbenchContract::class),
            $app->make(StructureRoleRegistry::class),
            $app->make(StarterStructureRoles::class),
            $app->make(SiteRedirectRules::class),
            // Every active site; before any is recorded, the default one.
            static function () use ($app): array {
                $sites = array_map(static fn ($site): string => $site->ref->toString(), $app->make(DatabaseScopeRegistry::class)->list(ScopeKind::Site));

                return $sites !== [] ? $sites : [$app->make(ScopeBaselineInstaller::class)->defaultSiteRef()->toString()];
            },
            // A site's storages live in its data scope (scope:main for Root's main site on a new installation).
            static function (string $siteRef, string $actor) use ($app): string {
                $ref = ScopeRef::tryParse($siteRef) ?? throw new StorageRejected('site_redirects_site_unknown');
                $site = $app->make(DatabaseScopeRegistry::class)->read($ref) ?? throw new StorageRejected('site_redirects_site_unknown');

                return $site->dataRef();
            },
            $app->bound('translator') ? $app->make('translator') : null,
        ));
        $this->app->bind(SiteRedirectMiddleware::class, static fn (Application $app): SiteRedirectMiddleware => new SiteRedirectMiddleware(
            $app->make(SiteRedirectCache::class),
            static fn (): string => $app->make(ScopeBaselineInstaller::class)->defaultSiteRef()->toString(),
            $app->bound(RequestSiteScope::class) ? $app->make(RequestSiteScope::class) : null,
            SiteRedirectMiddleware::SKIPPED,
            static fn (string $site, string $segment): bool => $app->make(SitePageRules::class)->keepsSegment($site, $segment),
            $app->bound(SiteLanguageFolders::class) ? $app->make(SiteLanguageFolders::class) : null,
            $app->bound(SiteMapStore::class) ? $app->make(SiteMapStore::class) : null,
            // Asked only when a rule answers: a rule to a page of the site leads only the reader the page is shown to.
            static fn (): SiteRedirectTargets => new SiteRedirectTargets($app->make(SitePageAddressCache::class), $app->make(PublishedReadVisibility::class), $app->make(SiteLanguages::class), $app->make(SitePageTree::class)),
            // The reader the site's sign-in put on the request, where it has run before this middleware; else the visitor.
            static function (Request $request) use ($app): string {
                $actor = $request->attributes->get((string) $app->make('config')->get('larena-auth.admin_entry.access_actor_attribute', 'larena_access_actor'));

                return is_string($actor) && $actor !== '' ? $actor : SpaceReadDecision::ANONYMOUS;
            },
        ));
    }

    /**
     * A site page's address by its place in the tree (larena-specs docs/architecture/2026-10-29-sites-work-plan.md, stage
     * 3): the map in the cache, the rules of a slug, and what follows a change of address.
     */
    private function registerSitePages(): void
    {
        $this->app->singleton(SitePageTree::class, static fn (Application $app): SitePageTree => new SitePageTree(
            $app->make(DatabaseManager::class)->connection(),
            $app->make(DatabaseReadContracts::class),
        ));
        $this->app->singleton(SitePageAddresses::class);
        $this->app->singleton(SitePagePlacement::class);
        $this->app->singleton(SiteRecordAddresses::class, static fn (Application $app): SiteRecordAddresses => new SiteRecordAddresses(
            $app->make(SitePageTree::class),
            $app->make(SitePageAddresses::class),
            $app->make(DatabaseReadContracts::class),
            $app->bound(SiteLanguages::class) ? $app->make(SiteLanguages::class) : null,
        ));
        $this->app->singleton(SiteRecordValidator::class);
        $this->app->singleton(StoragePresets::class, static fn (Application $app): StoragePresets => new StoragePresets(
            $app->make(StorageWorkbenchContract::class),
            $app->make(StructureRoleRegistry::class),
            $app->make(StarterStructureRoles::class),
            $app->make(SitePagesStorage::class),
            // The site whose data lives in a workbench scope.
            static function (string $scopeRef) use ($app): ?string {
                foreach ($app->make(DatabaseScopeRegistry::class)->list(ScopeKind::Site) as $site) {
                    if ($site->dataRef() === $scopeRef) {
                        return $site->ref->toString();
                    }
                }

                return null;
            },
            $app->bound('translator') ? $app->make('translator') : null,
        ));
        $this->app->scoped(SitePageAddressCache::class, static fn (Application $app): SitePageAddressCache => new SitePageAddressCache(
            $app->make(SitePageTree::class),
            $app->make(SitePageAddresses::class),
            $app->bound('cache.store') ? $app->make('cache.store') : null,
            $app->bound(StructureRoleChoice::class) ? $app->make(StructureRoleChoice::class) : null,
            $app->make(SiteRecordAddresses::class),
        ));
        $this->app->singleton(\Larena\Storage\Runtime\RecordTreeParents::class, static fn (Application $app): \Larena\Storage\Runtime\RecordTreeParents => new \Larena\Storage\Runtime\RecordTreeParents(
            $app->make(DatabaseManager::class)->connection(),
        ));
        $this->app->scoped(\Larena\Storage\SitePage\SitePageMenu::class, static fn (Application $app): \Larena\Storage\SitePage\SitePageMenu => new \Larena\Storage\SitePage\SitePageMenu(
            $app->make(SitePageAddressCache::class),
            $app->make(SitePageTree::class),
            $app->make(DatabaseReadContracts::class),
            $app->make(SitePageAddresses::class),
            $app->bound('cache.store') ? $app->make('cache.store') : null,
        ));
        // What is said beside a publication of the files fewer people get than read the page; the application knows who does.
        $this->app->singleton(\Larena\Storage\Runtime\PublicationFileWords::class, static fn (Application $app): \Larena\Storage\Runtime\PublicationFileWords
            => new \Larena\Storage\Runtime\PublicationFileWords(
                static fn (): ?\Larena\Storage\Contracts\PublicationFileReach => $app->bound(\Larena\Storage\Contracts\PublicationFileReach::class)
                    ? $app->make(\Larena\Storage\Contracts\PublicationFileReach::class) : null,
                $app->make('translator'),
                static function (\Throwable $failure) use ($app): void {
                    if ($app->bound(ExceptionHandler::class)) {
                        $app->make(ExceptionHandler::class)->report($failure);
                    }
                },
            ));
        // Bound, so that the page editor's port gets it too (DatabaseDocumentPorts): a class left unbound is not given to
        // an optional argument.
        $this->app->singleton(\Larena\Storage\SitePage\SitePageBlocksGuard::class, static fn (Application $app): \Larena\Storage\SitePage\SitePageBlocksGuard
            => new \Larena\Storage\SitePage\SitePageBlocksGuard(
                $app->make(DatabaseReadContracts::class),
                $app->make(DatabaseManager::class)->connection(),
                $app->bound(SiteLanguages::class) ? $app->make(SiteLanguages::class) : null,
            ));
        $this->app->singleton(SitePageRules::class, static fn (Application $app): SitePageRules => new SitePageRules(
            $app->make(SitePageTree::class),
            $app->make(SitePageAddresses::class),
            $app->make(DatabaseReadContracts::class),
            static function () use ($app): array {
                $uris = [];
                if ($app->bound('router')) {
                    foreach ($app->make('router')->getRoutes()->getRoutes() as $route) {
                        if (!$route->isFallback) {
                            $uris[] = $route->uri();
                        }
                    }
                }
                $public = is_dir($app->publicPath()) ? scandir($app->publicPath()) : false;

                return SitePageReservedSlugs::from($uris, is_array($public) ? array_diff($public, ['.', '..']) : []);
            },
            $app->bound(SiteLanguages::class) ? $app->make(SiteLanguages::class) : null,
            $app->make(SiteRecordAddresses::class),
            // The host's «the site would show it» (Root binds it beside Layout); none bound, nothing is refused here.
            static function (string $recordId, string $locale, array $document) use ($app): bool {
                if (!$app->bound(\Larena\Storage\DocumentPort\DocumentPublishCheck::class)) {
                    return false;
                }
                $binding = new \Larena\Storage\DocumentPort\DocumentPortBinding('', SitePagesStorage::STRUCTURE_ID, $recordId, SitePagesStorage::DOCUMENT_FIELD, null, [], []);

                return $app->make(\Larena\Storage\DocumentPort\DocumentPublishCheck::class)->refusals($binding, $locale, $document) !== [];
            },
            // A document does not take the place of a page's «Блоки страницы» or «Текст» (SitePageBlocksGuard).
            $app->make(\Larena\Storage\SitePage\SitePageBlocksGuard::class),
        ));
        $this->app->singleton(SitePageRecordValidator::class, static fn (Application $app): SitePageRecordValidator => new SitePageRecordValidator(
            $app->make(SitePageRules::class),
            $app->make(SitePageTree::class),
            $app->make(SitePageAddresses::class),
            $app->make(SitePagePlacement::class),
            $app->make(SiteRecordAddresses::class),
            // A page made with its parent is placed by its own write (stage «Э1»).
            static fn (): RecordRelations => $app->make(RecordRelations::class),
        ));
        $this->app->bind(SiteLanguageStructure::class, static fn (Application $app): SiteLanguageStructure => new SiteLanguageScheme(
            $app->make(SitePageTree::class),
            $app->make(DatabaseReadContracts::class),
            static fn (): SitePageAddressCache => $app->make(SitePageAddressCache::class),
            $app->make(SiteLanguages::class),
            $app->make(SiteRedirects::class),
            $app->make(SiteRedirectRules::class),
            $app->make(SiteRedirectsStorage::class),
            static fn (): ?SitePageAddressObserver => $app->bound(SitePageAddressObserver::class) ? $app->make(SitePageAddressObserver::class) : null,
            $app->bound('translator') ? $app->make('translator') : null,
        ));
        $this->app->singleton(SitePageAddressChanges::class, static fn (Application $app): SitePageAddressChanges => new SitePageAddressChanges(
            $app->make(SitePageTree::class),
            $app->make(SitePageAddresses::class),
            $app->make(SitePageRules::class),
            static fn (): SitePageAddressCache => $app->make(SitePageAddressCache::class),
            static fn (): SiteRedirects => $app->make(SiteRedirects::class),
            static fn (): ?SitePageAddressObserver => $app->bound(SitePageAddressObserver::class) ? $app->make(SitePageAddressObserver::class) : null,
            $app->bound('log') ? $app->make('log') : null,
            $app->bound('translator') ? $app->make('translator') : null,
            $app->bound(SiteLanguageFolders::class) ? $app->make(SiteLanguageFolders::class) : null,
            $app->bound(SiteLanguages::class) ? $app->make(SiteLanguages::class) : null,
            $app->make(SiteRecordAddresses::class),
            $app->bound(ScopeRegistry::class) ? self::pageSpaces($app) : null,
        ));
    }

    /**
     * How many records the site keeps, for the plan limit `storage.records` (larena/licensing's SiteUsage, matrix 26),
     * when licensing is installed. Counted only when a write or the admin asks, never at boot.
     */
    private function registerRecordCounter(): void
    {
        if (!class_exists(StorageDataWrites::USAGE_CLASS)) {
            return;
        }
        $app = $this->app;
        $this->callAfterResolving(StorageDataWrites::USAGE_CLASS, static function (object $usage) use ($app): void {
            if ($usage instanceof \Larena\Licensing\Site\SiteUsage) {
                $usage->register(StorageDataWrites::LIMIT, static fn (): int => StorageDataWrites::countRecords(
                    $app->make(DatabaseManager::class)->connection()));
            }
        });
    }

    /** Declares Storage's metrics in larena/monitoring's catalog when monitoring is installed. */
    private function registerMetricCatalog(): void
    {
        if (!class_exists(StorageMetrics::CATALOG_CLASS)) {
            return;
        }
        $this->callAfterResolving(StorageMetrics::CATALOG_CLASS, static function (object $catalog): void {
            $register = [$catalog, 'register'];
            if (is_callable($register)) {
                $register(StorageMetrics::PACKAGE, StorageMetrics::catalogPath());
            }
        });
    }

    private static function registerQueueJobs(JobTypeRegistry $registry, Application $app): void
    {
        if (!$registry->has(StorageViewRebuildJob::JOB_TYPE)) {
            $registry->register(StorageViewRebuildJob::descriptor(), new StorageViewRebuildDeferredHandler(
                static fn (): StorageViewRebuildJob => $app->make(StorageViewRebuildJob::class),
            ));
        }
        // Deferred as well: the workbench (and its connection) is made only when a worker runs the job.
        if (!$registry->has(StorageFieldChangeJob::JOB_TYPE)) {
            $registry->register(StorageFieldChangeJob::descriptor(), new StorageViewRebuildDeferredHandler(
                static fn (): StorageFieldChangeJob => $app->make(StorageFieldChangeJob::class),
            ));
        }
        if (!$registry->has(StorageFieldEncryptionJob::JOB_TYPE)) {
            $registry->register(StorageFieldEncryptionJob::descriptor(), new StorageViewRebuildDeferredHandler(
                static fn (): StorageFieldEncryptionJob => $app->make(StorageFieldEncryptionJob::class),
            ));
        }
        if (!$registry->has(StorageSitePackJob::JOB_TYPE)) {
            $registry->register(StorageSitePackJob::descriptor(), new StorageViewRebuildDeferredHandler(
                static fn (): StorageSitePackJob => $app->make(StorageSitePackJob::class),
            ));
        }
        // The import's plan and import jobs; deferred like the others, so nothing touches the database at boot.
        foreach ([StorageSitePackImportJob::PLAN_JOB_TYPE, StorageSitePackImportJob::IMPORT_JOB_TYPE] as $jobType) {
            if (!$registry->has($jobType)) {
                $registry->register(StorageSitePackImportJob::descriptor($jobType), new StorageViewRebuildDeferredHandler(
                    static fn (): StorageSitePackImportJob => new StorageSitePackImportJob($app->make(DatabaseStorageSitePack::class), $jobType),
                ));
            }
        }
    }

    private static function registerAccessOperations(AccessOperationRegistry $registry): bool
    {
        $registered = false;
        foreach ([
            ['storage.schema.create', 'schema_create', 'create', 'critical'],
            ['storage.schema.version', 'schema_version', 'version', 'critical'],
            ['storage.schema_migration.diff', 'schema_migration_diff', 'diff', 'high'],
            ['storage.schema_migration.plan', 'schema_migration_plan', 'plan', 'critical'],
            ['storage.schema_migration.dispatch', 'schema_migration_dispatch', 'dispatch', 'critical'],
            ['storage.schema_migration.explain', 'schema_migration_explain', 'read', 'high'],
            ['storage.record.create', 'record_create', 'create', 'high'],
            ['storage.record.read', 'record_read', 'read', 'high'],
            ['storage.record.list', 'record_list', 'read', 'high'],
            ['storage.record.update', 'record_update', 'update', 'high'],
            ['storage.record.delete', 'record_delete', 'delete', 'critical'],
            ['storage.record.restore', 'record_restore', 'restore', 'critical'],
            ['storage.record.purge', 'record_purge', 'delete', 'critical'],
            // A record's saved versions, by a right of their own: a role may read the history without changing it
            // (VersionedStorage::readRecordHistory()).
            ['storage.record.history.read', 'record_history_read', 'read', 'high'],
            ['storage.workbench.structure.create', 'workbench_structure_create', 'create', 'critical'],
            ['storage.workbench.structure.read', 'workbench_structure_read', 'read', 'high'],
            ['storage.workbench.structure.list', 'workbench_structure_list', 'read', 'high'],
            ['storage.workbench.structure.update', 'workbench_structure_update', 'update', 'critical'],
            ['storage.workbench.structure.migrate', 'workbench_structure_migrate', 'update', 'critical'],
            ['storage.workbench.structure.archive', 'workbench_structure_archive', 'delete', 'critical'],
            ['storage.workbench.structure.restore', 'workbench_structure_restore', 'restore', 'critical'],
            ['storage.workbench.structure.purge', 'workbench_structure_purge', 'delete', 'critical'],
            ['storage.workbench.record.create', 'workbench_record_create', 'create', 'high'],
            ['storage.workbench.record.read', 'workbench_record_read', 'read', 'high'],
            ['storage.workbench.record.list', 'workbench_record_list', 'read', 'high'],
            ['storage.workbench.record.update', 'workbench_record_update', 'update', 'high'],
            ['storage.workbench.record.archive', 'workbench_record_archive', 'delete', 'critical'],
            ['storage.workbench.record.restore', 'workbench_record_restore', 'restore', 'critical'],
            ['storage.workbench.record.bulk_archive', 'workbench_record_bulk_archive', 'delete', 'critical'],
            ['storage.workbench.record.history', 'workbench_record_history', 'read', 'high'],
            ['storage.workbench.record.purge', 'workbench_record_purge', 'delete', 'critical'],
            // Block document codes. They keep the content.item spelling because
            // system role presets and every existing role grant name them;
            // renaming them would change an accepted access contract.
            ['content.item.list', 'block_document_list', 'list', 'high'],
            ['content.item.read', 'block_document_read', 'read', 'high'],
            ['content.item.create', 'block_document_create', 'create', 'high'],
            ['content.item.update', 'block_document_update', 'update', 'high'],
            // The codes the registry operations name (access.yaml). They were
            // declared but not registered, so every check on them denied.
            ['storage.role.manage', 'role_manage', 'manage', 'critical'],
            ['storage.role.read', 'role_read', 'read', 'high'],
            ['storage.relation.manage', 'relation_manage', 'manage', 'high'],
            ['storage.relation.read', 'relation_read', 'read', 'high'],
            ['storage.locale.read', 'locale_read', 'read', 'high'],
            ['storage.locale.write', 'locale_write', 'update', 'high'],
            ['storage.publication.publish', 'publication_publish', 'publish', 'high'],
            ['storage.publication.unpublish', 'publication_unpublish', 'unpublish', 'high'],
            ['storage.publication.schedule', 'publication_schedule', 'schedule', 'high'],
            ['storage.publication.archive', 'publication_archive', 'archive', 'critical'],
            ['storage.publication.read', 'publication_read', 'read', 'high'],
            ['storage.read.public', 'read_public', 'read', 'normal'],
            // A whole storage leaves the site in one archive: high risk, always audited.
            ['storage.sitepack.export', 'sitepack_export', 'export', 'high'],
            // A whole storage enters the site from an archive: critical, always audited.
            ['storage.sitepack.import', 'sitepack_import', 'import', 'critical'],
            // Field encryption: plaintext of an encrypted value (critical, every reveal audited), making or switching
            // encrypted fields (critical), reading what a structure's encryption is (high).
            ['storage.workbench.record.decrypt', 'workbench_record_decrypt', 'decrypt', 'critical'],
            ['storage.encryption.manage', 'encryption_manage', 'manage', 'critical'],
            ['storage.encryption.explain', 'encryption_explain', 'read', 'high'],
        ] as [$code, $label, $grant, $risk]) {
            $registered = $registry->register(new AccessOperationDescriptor(
                code: $code,
                ownerPackage: 'larena/storage',
                labelKey: 'larena-storage::operations.' . $label,
                target: str_starts_with($code, 'content.item.')
                    ? 'content.item:all'
                    : (str_starts_with($code, 'storage.schema.') || str_starts_with($code, 'storage.schema_migration.')
                    ? 'storage.schema:all'
                    : (str_starts_with($code, 'storage.workbench.structure.')
                        ? 'storage.workbench.structure:all'
                        : (str_starts_with($code, 'storage.workbench.record.')
                            ? 'storage.workbench.record:all'
                            : (preg_match('/^storage\.(role|relation|locale|publication|read|sitepack|encryption)\./', $code, $area) === 1
                                ? 'storage.' . $area[1] . ':all'
                                : 'storage.record:all')))),
                requiredGrant: $grant,
                risk: $risk,
                auditDenials: true,
            )) || $registered;
        }

        return $registered;
    }

    /**
     * The admin's Storage section is composed: larena/admin is installed and the host is an application with a
     * configuration repository (a bare container composes no admin).
     */
    private function composesAdmin(): bool
    {
        return StorageSectionBindings::adminInstalled() && $this->app->bound('config')
            && $this->app->make('config') instanceof \Illuminate\Contracts\Config\Repository;
    }

    /** The space area, where access can tell it (larena/access installed); null otherwise: nobody is limited. */
    /** The versioned storage with the authorizer its record rights are asked through. */
    /** A large schema's витрина is built by the queue; the queue is resolved only then. */
    private static function viewBuilds(Application $app): \Closure
    {
        return static function (string $schemaId) use ($app): void {
            if ($app->bound(JobTypeRegistry::class) && $app->bound(DurableQueueDispatcher::class) && $app->bound(QueueClock::class)) {
                $app->make(StorageViewRebuildQueue::class)->enqueue($schemaId);
            }
        };
    }

    /**
     * The schema evolution under an authorizer: the application's, or a package's own (PackageSchemaAuthorizer), which
     * lets a package actor only plan and apply the move of its schema.
     */
    private static function schemaEvolution(Application $app, ActorOperationAuthorizer $authorizer): DatabaseStorageSchemaEvolution
    {
        /** @var DatabaseManager $database */
        $database = $app->make(DatabaseManager::class);

        return new DatabaseStorageSchemaEvolution(
            $database->connection(),
            $app->make(PropertyTypeRegistry::class),
            $authorizer,
            $app->make(StorageSecurityEventSink::class),
            $app->make(StorageSchemaEvolutionOwnerPolicyRegistry::class),
            $app->make(StorageViewSync::class),
            self::archivedSpaceMaintenance($app),
        );
    }

    private static function versionedStorage(Application $app, ActorOperationAuthorizer $authorizer, ?ShortTokenSchemas $schemas = null): VersionedStorage
    {
        /** @var DatabaseManager $database */
        $database = $app->make(DatabaseManager::class);

        return new VersionedStorage(
            $database->connection(),
            $app->make(PropertyTypeRegistry::class),
            $authorizer,
            $app->make(StorageSecurityEventSink::class),
            $app->bound(QueryScopeProvider::class) ? $app->make(QueryScopeProvider::class) : null,
            is_string($app->make('config')->get('app.key'))
                ? $app->make('config')->get('app.key')
                : null,
            $app->make(DatabaseRecordRelations::class),
            $app->make(StorageViewSync::class),
            $app->make(StorageMetrics::class),
            // Encrypted fields are sealed on every write.
            $app->make(StorageFieldSealer::class),
            // Every record write asks the site's data rules (larena/licensing) here, whoever writes it.
            $app->make(StorageDataWrites::class),
            // And whether the record lies in an archived space, which takes no write.
            self::recordWriteRules($app),
            // Through another server's short token, only the schemas their packages opened.
            $schemas ?? $app->make(ShortTokenSchemas::class),
            // A page document keeps only the blocks' data sources its writer may choose, whoever writes it (the host
            // binds the check: Root's bridge to Layout's source port); read at the write.
            static fn (): ?\Larena\Storage\Contracts\CompositionWriteCheck => $app->bound(\Larena\Storage\Contracts\CompositionWriteCheck::class)
                ? $app->make(\Larena\Storage\Contracts\CompositionWriteCheck::class)
                : null,
            // A record may name its site by either of the site's names.
            static fn (string $scopeRef): array => StorageScopeRefs::namesOf($app, $scopeRef),
        );
    }

    /**
     * Whether a record takes a write at all (RecordWriteRules): the one place every writer of Storage asks — the
     * versioned storage, the publication, the tree and the translations — and the admin's upload, the document editor
     * and the SitePack import with them. The spaces are read at each write, so a space archived or restored a moment
     * ago is already counted.
     */
    public static function recordWriteRules(Application $app): RecordWriteRules
    {
        return RecordWriteRules::forSpaces(static fn (): SitePageSpaces => new SitePageSpaces(
            $app->make(SitePageTree::class),
            $app->make(DatabaseScopeRegistry::class),
        ), static fn (StorageSchemaVersion $schema): bool => $app->runningInConsole() && $app->make(PackageSchemaTransfers::class)->runs($schema));
    }

    /**
     * The spaces a page lies in, the innermost first (SitePageSpaces::readPathOf(): the archived ones on the way up too),
     * by schema id and record id; read afresh at each call, so a space made or archived a moment ago is counted. What
     * the page editor keeps a picture of the page for (StorageDocumentEditor).
     *
     * @return Closure(string, string): list<string>
     */
    public static function pageSpaces(Application $app): Closure
    {
        return static fn (string $schemaId, string $recordId): array => (new SitePageSpaces(
            $app->make(SitePageTree::class),
            $app->make(DatabaseScopeRegistry::class),
        ))->readPathOf($schemaId, $recordId);
    }

    /**
     * Where a person holds the right to upload files (`file_manager.file.upload`), for the page editor's pictures
     * (StorageDocumentEditor, security review of T-041): the whole site when a role assigned to the person holds it
     * (EffectiveAccessReader::adminArea() with the operation); otherwise the spaces whose node grants reach the person
     * through a role that holds it (uploadRoots()). Null where access is not installed: the right to upload then adds no
     * picture of a space. Only a narrowing: the editor still asks the right itself (ActorOperationAuthorizer).
     *
     * @return (Closure(string): AdminArea)|null
     */
    public static function uploadArea(Application $app): ?Closure
    {
        if (!$app->bound(EffectiveAccessReader::class)) {
            return null;
        }

        return static function (string $actor) use ($app): AdminArea {
            $area = $app->make(EffectiveAccessReader::class)->adminArea($actor, \Larena\Storage\Admin\StorageDocumentEditor::UPLOAD);
            if ($area->whole || !$app->bound(\Larena\Access\Contracts\NodeGrantReader::class)) {
                return $area;
            }

            return self::uploadRoots($actor, $app->make(\Larena\Access\Contracts\NodeGrantReader::class));
        };
    }

    /**
     * The spaces where the person holds the right to upload through node grants, as access narrows an operation in
     * EffectiveAccessReader::adminArea(): every grant's root with its role (NodeGrantReader::adminAreaRootsFor()), those
     * whose role holds the right, and only then folded (AdminArea::nodes()). Folding first would keep a reader's root
     * above an author's node, or one of two roles on a node, and drop the author's right with the reader's role.
     */
    public static function uploadRoots(string $actor, \Larena\Access\Contracts\NodeGrantReader $grants): AdminArea
    {
        $holding = [];
        foreach ($grants->sourcesForSubject($actor, \Larena\Storage\Admin\StorageDocumentEditor::UPLOAD) as $source) {
            $holding[$source->roleCode] = true;
        }

        return AdminArea::nodes($actor, array_values(array_filter($grants->adminAreaRootsFor($actor),
            static fn ($root): bool => isset($holding[$root->roleCode]))));
    }

    /**
     * The audit of the three writes that pass the archive — a schema migration, a fields' re-encryption and an import's
     * rollback (ArchivedSpaceMaintenance): the archived spaces are read at the write, as in spaceWrites().
     */
    public static function archivedSpaceMaintenance(Application $app): ArchivedSpaceMaintenance
    {
        return new ArchivedSpaceMaintenance(
            static fn (string $schemaId, ?array $recordIds): array => (new SitePageSpaces(
                $app->make(SitePageTree::class),
                $app->make(DatabaseScopeRegistry::class),
            ))->archivedSpacesOf($schemaId, $recordIds),
            $app->make(StorageSecurityEventSink::class),
        );
    }

    private static function spaceArea(Application $app): ?SpaceRecordArea
    {
        return $app->bound(EffectiveAccessReader::class) ? $app->make(SpaceRecordArea::class) : null;
    }
}
