<?php

declare(strict_types=1);

namespace Larena\Storage\FirstRun;

use Illuminate\Contracts\Translation\Translator;
use Illuminate\Database\ConnectionInterface;
use Larena\Core\Scope\ScopeRef;
use Larena\Storage\Contracts\StructureRoleRegistry;
use Larena\Storage\SiteRedirect\SiteRedirectRules;

/**
 * The sections a site with Storage has: «Страницы сайта» and «Переадресации», each an ordinary storage. Which of them are
 * missing, for the check of an installation, and what to say about each. Read only.
 */
final readonly class MainSiteSections
{
    public const PAGES = 'site.pages';

    public const REDIRECTS = 'site.redirects';

    /** What the first run left undone, beside the two sections. */
    public const HOME = 'site.home';

    public const DEMO = 'site.demo_data';

    private const WORDS = 'larena-storage::admin.first_run.unfinished.';

    private const DEFAULT_WORDS = [
        self::PAGES => 'The site pages section was not made: larena:storage:adopt-site-pages makes it.',
        self::REDIRECTS => 'The redirects section was not made: larena:storage:site-redirects makes it.',
        self::PAGES . '.archived' => 'The site pages section is in the archive of Storage.',
        self::REDIRECTS . '.archived' => 'The redirects section is in the archive of Storage.',
        self::HOME => 'The home page was not published.',
        self::DEMO => 'The demo data was not installed: larena:storage:demo installs it.',
    ];

    public function __construct(
        private ConnectionInterface $database,
        private StructureRoleRegistry $roles,
        private SiteRedirectRules $redirects,
        private ScopeRef $mainSite,
        private ?Translator $translator = null,
    ) {
    }

    /** @return list<string> PAGES and REDIRECTS, those the main site has no working storage of: never made, archived or purged */
    public function missing(): array
    {
        return array_keys(array_filter($this->storages(), static fn (array $storages): bool => !in_array(false, $storages, true)));
    }

    /** @return list<string> those of missing() whose storage is there, in the archive: somebody put it away */
    public function archived(): array
    {
        return array_values(array_intersect($this->missing(), array_keys(array_filter($this->storages()))));
    }

    /** @return array<string, list<bool>> of each section, whether each of its storages is archived */
    private function storages(): array
    {
        $site = $this->mainSite->toString();
        $pages = [];
        foreach ($this->roles->listStructures($site, StarterSite::ROLE_REF) as $binding) {
            $pages[] = $binding->schemaId;
        }
        $found = [];
        foreach ([self::PAGES => $pages, self::REDIRECTS => $this->redirects->schemas($site)] as $code => $schemas) {
            $rows = $schemas === [] ? [] : $this->database->table('larena_storage_workbench_structures')
                ->whereIn('storage_schema_id', $schemas)->whereNull('import_run_ref')->pluck('archived_at')->all();
            $found[$code] = array_values(array_map(static fn (mixed $at): bool => $at !== null, $rows));
        }

        return $found;
    }

    /** That a section's storage is in the archive, in the current locale. */
    public function archivedSentence(string $code): string
    {
        return $this->say($code . '.archived', $code);
    }

    /** What is missing and what to do, in the current locale. */
    public function sentence(string $code): string
    {
        return $this->say($code, $code);
    }

    private function say(string $name, string $code): string
    {
        $key = self::WORDS . str_replace('.', '_', $name);
        $text = $this->translator?->get($key);

        return is_string($text) && $text !== '' && $text !== $key ? $text : (self::DEFAULT_WORDS[$name] ?? $code);
    }
}
