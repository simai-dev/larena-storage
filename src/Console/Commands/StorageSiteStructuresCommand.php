<?php

declare(strict_types=1);

namespace Larena\Storage\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Larena\Core\Contracts\ScopeMembershipRegistry;
use Larena\Core\Contracts\ScopeRecord;
use Larena\Core\Enums\ScopeKind;
use Larena\Core\Enums\ScopeStatus;
use Larena\Core\Scope\DatabaseScopeRegistry;
use Larena\Core\Scope\ScopeRef;
use Larena\Core\Starter\ScopeBaselineInstaller;
use Larena\Storage\Contracts\StructureRoleRegistry;
use Larena\Storage\FirstRun\NewSiteStorages;
use Larena\Storage\FirstRun\StarterSite;
use Throwable;

/**
 * Gives each site of an existing installation that has no page tree what «Создать сайт» gives a new one
 * (NewSiteStorages): its «Страницы сайта» bound as the site's page tree with a published Home page, and its
 * «Переадресации», so the site opens at `/` without anyone choosing a «Дерево страниц» (larena-specs
 * docs/project-management/site-architecture/answers-layout-and-sites.md §4, block 1). The first site keeps the pages
 * it has had since the first run (`site.pages`) and is left alone. Run once after the update; running it again
 * changes nothing. --dry-run prints which sites it would finish and writes nothing.
 *
 * It runs as the administrator named by --actor, who must be a member of each site: the workbench checks the rights in
 * the site the person works in, so the run works in each site for that moment and returns to the person's own site.
 * A site it cannot finish is reported `refused` with the reason (the command then ends with a failure), and the other
 * sites go on.
 *
 *   larena:storage:site-structures --actor=user:admin_identity:1 [--dry-run]
 *   … --site=site:shop   one site only
 *   … --locale=ru        the language of the storages and the Home page (the application's by default)
 *   … --json             the machine-readable receipt only
 */
final class StorageSiteStructuresCommand extends Command
{
    public const FINISHED = 'finished';
    public const PLANNED = 'planned';
    public const REFUSED = 'refused';

    protected $signature = 'larena:storage:site-structures
        {--actor= : The administrator the run goes as (required)}
        {--site= : One site, by its scope ref (every site by default)}
        {--locale= : The language of the storages and the Home page}
        {--dry-run : Print the plan without writing anything}
        {--json : Emit the machine-readable receipt only}';

    protected $description = 'Give each site without a page tree its pages with a published Home and its redirects; idempotent.';

    public function handle(
        NewSiteStorages $storages,
        StructureRoleRegistry $roles,
        DatabaseScopeRegistry $scopes,
        ScopeMembershipRegistry $memberships,
        ScopeBaselineInstaller $baseline,
        ExceptionHandler $errors,
        Repository $config,
    ): int {
        $actor = trim((string) $this->option('actor'));
        $only = trim((string) $this->option('site'));
        $locale = trim((string) $this->option('locale'));
        if (preg_match('/\Auser:admin_identity:[1-9][0-9]*\z/D', $actor) !== 1
            || ($only !== '' && preg_match('/\Asite:[a-z0-9][a-z0-9_-]{0,62}\z/D', $only) !== 1)
            || ($locale !== '' && preg_match('/\A[a-z]{2}(?:[-_][A-Za-z0-9]{2,8})?\z/D', $locale) !== 1)) {
            return $this->refuse('storage_site_structures_input_invalid');
        }
        $appLocale = $config->get('app.locale');
        $locale = $locale !== '' ? $locale : (is_string($appLocale) && $appLocale !== '' ? $appLocale : 'en');
        $dryRun = (bool) $this->option('dry-run');
        $first = $baseline->defaultSiteRef()->toString();

        $sites = [];
        foreach ($scopes->list(ScopeKind::Site) as $site) {
            $ref = $site->ref->toString();
            if ($site->status !== ScopeStatus::Active || $ref === $first || ($only !== '' && $ref !== $only)
                || $roles->listStructures($ref, StarterSite::ROLE_REF) !== []) {
                continue;
            }
            $sites[] = $dryRun ? ['site_ref' => $ref, 'state' => self::PLANNED] : $this->finish($site, $actor, $locale, $storages, $memberships, $errors);
        }
        $refused = in_array(self::REFUSED, array_column($sites, 'state'), true);
        $this->line(json_encode(['schema' => 'larena.storage_site_structures', 'status' => $refused ? 'partial' : ($dryRun ? 'planned' : 'ready'),
            'dry_run' => $dryRun, 'sites' => $sites], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | ($this->option('json') ? 0 : JSON_PRETTY_PRINT)));

        return $refused ? self::FAILURE : self::SUCCESS;
    }

    /** @return array{site_ref: string, state: string, reason_code?: string, schema_id?: string, home_record_id?: ?string} */
    private function finish(ScopeRecord $site, string $actor, string $locale, NewSiteStorages $storages, ScopeMembershipRegistry $memberships, ExceptionHandler $errors): array
    {
        $ref = $site->ref->toString();
        if (!$memberships->isMember($site->ref, $actor)) {
            return ['site_ref' => $ref, 'state' => self::REFUSED, 'reason_code' => 'storage_site_structures_not_a_member'];
        }
        $before = $memberships->defaultScopeOf($actor)?->ref;
        $memberships->setDefault($actor, $site->ref);
        try {
            $receipt = $storages->create($ref, $site->dataRef(), $site->name, $locale, $actor);

            return ['site_ref' => $ref, 'state' => self::FINISHED, 'schema_id' => $receipt['schema_id'], 'home_record_id' => $receipt['home_record_id']];
        } catch (Throwable $failure) {
            $errors->report($failure);

            return ['site_ref' => $ref, 'state' => self::REFUSED, 'reason_code' => 'storage_site_structures_failed'];
        } finally {
            if ($before instanceof ScopeRef) {
                $memberships->setDefault($actor, $before);
            }
        }
    }

    private function refuse(string $reason): int
    {
        $this->line(json_encode(['schema' => 'larena.storage_site_structures', 'status' => 'refused', 'reason_code' => $reason], JSON_THROW_ON_ERROR));

        return self::FAILURE;
    }
}
