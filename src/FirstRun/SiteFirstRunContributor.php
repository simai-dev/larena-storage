<?php

declare(strict_types=1);

namespace Larena\Storage\FirstRun;

use ArrayObject;
use Closure;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Contracts\Translation\Translator;
use Illuminate\Database\Connection;
use Larena\Core\Contracts\FirstRunContributor;
use Larena\Core\Contracts\FirstRunFollowUps;
use Larena\Core\Contracts\FirstRunOptions;
use Larena\Core\FirstRun\FirstRunContext;
use Larena\Core\FirstRun\FirstRunPayload;
use Throwable;

/**
 * The third first-run step: the starter site.
 *
 * It replaces larena/content's contributor and keeps its position, after the
 * administrator and the site settings, because the page is written by that
 * administrator under settings that already exist.
 *
 * The pages it writes become an ordinary storage, «Страницы сайта» (SitePagesStorage, owner decision 11), once
 * the first run has committed: the adoption builds the pages' витрина table, which is made outside a transaction.
 * If it fails, the installation stands, the pages are written all the same, and larena:storage:adopt-site-pages
 * adopts them. state() reads the pages, adopted or not.
 *
 * Then the Home page is published in the language chosen (P-022); if that fails, the page stays a draft to publish.
 *
 * After the pages, the site gets its «Переадресации» storage (SiteRedirectsStorage, step 2.6), by the same route and
 * for the same reason; if it fails, larena:storage:site-redirects makes it.
 *
 * It offers «Установить демо-данные» (off unless chosen, owner decision
 * 2026-10-29): the storage demo, written as that administrator into the scope
 * they work in once the first run has committed. A storage's витрина table is made
 * outside a transaction, so the demo cannot run inside the first run's; if it
 * fails, the installation stands and the demo can be installed again with
 * larena:storage:demo.
 *
 * Each of these reports its failure, and unfinished() names it: whoever ran the first run is told what is left to do.
 */
final readonly class SiteFirstRunContributor implements FirstRunContributor, FirstRunFollowUps, FirstRunOptions
{
    public const ID = 'site';

    public const DEMO_DATA = 'demo_data';

    /**
     * @param Closure(string): mixed $demo Installs the demo as the person, in the scope they work in.
     * @param Closure(string, string): mixed $pages Adopts the site pages as the person, labelled in the locale.
     * @param Closure(string, string): mixed $redirects Gives the site its redirects storage as the person, in the locale.
     * @param Closure(string, string, string): mixed $publishHome Publishes the Home page (actor, record id, locale).
     * @param (Closure(string): string)|null $sentences What to say of a MainSiteSections code left undone.
     * @param ArrayObject<int, string> $unfinished the codes the last apply() left undone
     */
    public function __construct(
        private StarterSite $site,
        private ?Connection $connection = null,
        private ?Closure $demo = null,
        private ?Translator $translator = null,
        private ?ExceptionHandler $errors = null,
        private ?Closure $pages = null,
        private ?Closure $redirects = null,
        private ?Closure $publishHome = null,
        private ?Closure $sentences = null,
        private ArrayObject $unfinished = new ArrayObject(),
    ) {
    }

    public function id(): string
    {
        return self::ID;
    }

    public function priority(): int
    {
        return 300;
    }

    public function validate(FirstRunPayload $payload): array
    {
        return trim($payload->siteName) === '' ? ['site_name' => 'required'] : [];
    }

    public function state(): string
    {
        return $this->site->state();
    }

    public function apply(FirstRunPayload $payload, FirstRunContext $context): FirstRunContext
    {
        $actor = $context->string('auth.subject_ref');
        $recordId = $this->site->apply(
            $actor,
            $payload->siteName,
            $payload->locale,
        );
        $locale = $payload->locale;
        // The transaction may be tried again: what an earlier try left does not count.
        $this->unfinished->exchangeArray([]);
        // Before the demo: the pages are the site's, the demo is an extra.
        $pages = $this->pages;
        $this->afterwards(MainSiteSections::PAGES, $pages === null ? null : static fn (): mixed => $pages($actor, $locale));
        // P-022: the Home page goes out in the language chosen, so a visitor finds the site at once instead of a 404
        // until an administrator publishes it. After the pages are adopted; a failure leaves the page a draft to publish.
        $publish = $this->publishHome;
        $this->afterwards(MainSiteSections::HOME, $publish === null ? null : static fn (): mixed => $publish($actor, $recordId, $locale));
        $redirects = $this->redirects;
        $this->afterwards(MainSiteSections::REDIRECTS, $redirects === null ? null : static fn (): mixed => $redirects($actor, $locale));
        $demo = $payload->option(self::DEMO_DATA) ? $this->demo : null;
        $this->afterwards(MainSiteSections::DEMO, $demo === null ? null : static fn (): mixed => $demo($actor));

        return $context->with('site.homepage_record_id', $recordId);
    }

    public function unfinished(): array
    {
        $said = [];
        foreach ($this->unfinished as $code) {
            $said[$code] = $this->sentences === null ? $code : ($this->sentences)($code);
        }

        return $said;
    }

    /**
     * Work for after the first run's commit. The installation stands when it fails: the failure is reported and named.
     *
     * @param (Closure(): mixed)|null $work
     */
    private function afterwards(string $code, ?Closure $work): void
    {
        if ($work === null || $this->connection === null) {
            return;
        }
        $errors = $this->errors;
        $unfinished = $this->unfinished;
        $this->connection->afterCommit(static function () use ($code, $work, $errors, $unfinished): void {
            try {
                $work();
            } catch (Throwable $failure) {
                $unfinished->append($code);
                $errors?->report($failure);
            }
        });
    }

    public function options(): array
    {
        if ($this->demo === null || $this->connection === null) {
            return [];
        }
        $label = $this->translator?->get('larena-storage::admin.first_run.demo_data');

        return [self::DEMO_DATA => is_string($label) && $label !== 'larena-storage::admin.first_run.demo_data' ? $label : 'Install demo data'];
    }
}
