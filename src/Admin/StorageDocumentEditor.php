<?php

declare(strict_types=1);

namespace Larena\Storage\Admin;

use Closure;
use Illuminate\Http\UploadedFile;
use Larena\Access\Contracts\ActorOperationAuthorizer;
use Larena\Access\ValueObjects\AdminArea;
use Larena\Core\Contracts\ScopeRefResolver;
use Larena\Core\Contracts\ScopeResourceBindings;
use Larena\Core\Contracts\SiteLanguages;
use Larena\Filesystem\Services\SafeFileService;
use Larena\Storage\Admin\Contracts\StorageWorkbenchGateway;
use Larena\Storage\Contracts\StorageWorkbench;
use Larena\Storage\DocumentPort\DatabaseDocumentPorts;
use Larena\Storage\DocumentPort\DocumentPort;
use Larena\Storage\DocumentPort\DocumentPortBinding;
use Larena\Storage\DocumentPort\DocumentPortRights;
use Larena\Storage\SitePage\SitePageBlocksGuard;
use Throwable;

/**
 * The page editor of a record's `composition@1` field in the Storage section (document port, block 2): which element
 * a request stands on, the port over it for this reader, and the editor's pictures and files beside the port.
 *
 * The element is bound here, never named by the browser: the scope is the reader's own (the section's gateway), the
 * storage and record come from the address and the field must be a composition field of that storage. The site is the
 * one the storage is published to (then the port announces `publish`), and the languages are that site's, the main one
 * first; a storage without a site has the section's languages.
 *
 * Pictures and files go through the safe file service (its kinds and sizes), as files of the record's site: a page
 * shows them to its visitors. A page that lies in a space (SitePageSpaces::readPathOf(), stage «Э2») keeps them for
 * the space, protected (larena/filesystem: given only to the space's readers, 404 to everyone else); any other page
 * keeps them public. The document keeps only `media:<id>`; its address is asked for by that name.
 *
 * Who may add one (T-041, the author of В1 adds a picture): a person who may save the page and attach files
 * (`filesystem.file.attach`), anywhere; in a page of a space also a person who may save it and holds the right to
 * upload files (`file_manager.file.upload`) — the right a space's author holds by the space's role and a node grant
 * opens on the editor's picture route only (access NodeGrantAdmission::ROUTE_OPERATIONS), and only where it is held:
 * the area of that right covers the page's space (uploadsIn(); the author of space A uploads nothing to a page of
 * space B they may save). The page is bound in the person's own area first (bind()). How much is taken is limited by
 * DocumentMediaLimits: uploads a minute per person, bytes kept per space.
 * Every answer is one of the port's four, with the port's reasons.
 */
final readonly class StorageDocumentEditor
{
    public const MEDIA_PREFIX = 'media:';

    public const FILE = 'filesystem.logical_file';

    /** Attaching a file anywhere. */
    public const ATTACH = 'filesystem.file.attach';

    /** Uploading a file: enough for a picture of a page that lies in a space, kept for that space. */
    public const UPLOAD = 'file_manager.file.upload';

    /** The safe file service's refusals, by name: they extend Laravel's validation error, which a package install may lack. */
    private const UNSAFE_UPLOAD = 'Larena\\Filesystem\\Exceptions\\UnsafeUploadRefused';

    private const VALIDATION = 'Illuminate\\Validation\\ValidationException';

    /** @param list<string> $languages the section's languages for a storage published to no site, the main one first */
    public function __construct(
        private StorageWorkbenchGateway $gateway,
        private StorageWorkbench $workbench,
        private DatabaseDocumentPorts $ports,
        private DocumentPortRights $rights,
        private ?StorageSectionPublicationActions $publication = null,
        private ?SiteLanguages $siteLanguages = null,
        private array $languages = ['ru', 'en'],
        private ?SafeFileService $files = null,
        private ?ActorOperationAuthorizer $authorizer = null,
        private ?ScopeRefResolver $scopes = null,
        private ?ScopeResourceBindings $resources = null,
        // Whether the record takes a write (RecordWriteRules: an archived space): asked before a file is taken for the
        // record's document, so no file is kept that the document cannot name.
        private ?\Larena\Storage\Runtime\RecordWriteRules $rules = null,
        // The spaces a record's page lies in, the innermost first (schema id, record id => SitePageSpaces::readPathOf()):
        // a file of such a page is kept for its innermost space. Without it every file is the site's public one.
        private ?Closure $spaces = null,
        // Where the person holds the right to upload files (actor => access AdminArea, StorageServiceProvider::uploadArea()):
        // a picture of a page of a space is taken on that right only when the area covers the page's space. Without it
        // the right to upload adds no picture anywhere; filesystem.file.attach still does.
        private ?Closure $uploadArea = null,
        // How much the picture route takes: uploads a minute per person and the bytes kept for a space. Without it, no limit
        // but the safe file service's size of one file.
        private ?DocumentMediaLimits $limits = null,
    ) {
    }

    /**
     * The element a request stands on, or the port's reason it cannot be bound: `session-expired` without a reader,
     * `access-denied` for a reader the section does not let in, `not-found` for a storage, record or field that is
     * not there (or a field that is not a page document).
     *
     * @return array{binding: DocumentPortBinding, field_label: string, record_title: string, structure_label: string}|string
     */
    public function bind(?string $actor, string $structure, string $recordId, string $field): array|string
    {
        if ($actor === null || trim($actor) === '') {
            return 'session-expired';
        }
        try {
            $state = $this->gateway->snapshot($actor, null, ['surface' => 'storage_section', 'records' => 'skip', 'structure_id' => $structure, 'permissions' => []]);
            if (($state['status'] ?? null) === 'denied') {
                return 'access-denied';
            }
            $scope = $state['scope_ref'] ?? null;
            if (($state['status'] ?? null) !== 'ok' || !is_string($scope) || ($state['selected_structure']['structure_id'] ?? null) !== $structure) {
                return 'not-found';
            }
            $definition = $this->workbench->readStructure($scope, $structure, $actor);
            $declared = null;
            foreach ($definition->fields as $candidate) {
                if (($candidate['key'] ?? null) === $field && ($candidate['type'] ?? null) === 'composition') {
                    $declared = $candidate;
                }
            }
            if ($declared === null) {
                return 'not-found';
            }
            $record = $this->workbench->readRecord($scope, $structure, $recordId, $actor);
            $site = $this->publication?->binding($actor, $scope, $structure)['site'] ?? null;
            $title = $this->recordTitle($record->values, $recordId);

            return [
                'binding' => new DocumentPortBinding($scope, $structure, $recordId, $field, $site,
                    ['level' => 'page', 'ref' => 'record:' . $structure . '/' . $recordId . '/' . $field, 'title' => mb_substr($title, 0, 300)],
                    $this->languagesOf($site)),
                'field_label' => is_string($declared['label'] ?? null) && trim($declared['label']) !== '' ? $declared['label'] : $field,
                'record_title' => $title,
                'structure_label' => is_string($state['selected_structure']['label'] ?? null) ? $state['selected_structure']['label'] : $structure,
            ];
        } catch (Throwable) {
            return 'not-found';
        }
    }

    /** The port of the element for this reader; a request that cannot be bound gets a port that answers its reason. */
    public function port(?string $actor, string $structure, string $recordId, string $field): DocumentPort
    {
        $bound = $this->bind($actor, $structure, $recordId, $field);

        return is_string($bound) ? DocumentPort::refusing($bound) : $this->ports->open($bound['binding'], (string) $actor);
    }

    /**
     * What the reader may do on the page before the editor loads: read only, save, publish (the port's own rights,
     * read again on every load). Null: the reader may not read the record.
     *
     * @return array{save: bool, publish: bool}|null
     */
    public function rights(string $actor, DocumentPortBinding $binding): ?array
    {
        try {
            $rights = $this->rights->rights($binding, $actor);
        } catch (Throwable) {
            return null;
        }

        return $rights === null ? null : ['save' => $rights['save'] === true, 'publish' => $rights['publish'] === true];
    }

    /** Whether the person may change the page in the editor: the editor's own right to save, as its address asks it. */
    public function mayEdit(string $actor, string $structure, string $recordId, string $field): bool
    {
        $bound = $this->bind($actor, $structure, $recordId, $field);

        return !is_string($bound) && ($this->rights($actor, $bound['binding'])['save'] ?? false);
    }

    /**
     * The languages in which the element is a site page's document over content of its own the page shows, `blocks` or
     * `text` (DatabaseDocumentPorts::kept()): the port keeps no document there, and the editor is not opened on a page
     * held so in its main language.
     *
     * @return array<string, string>
     */
    public function kept(string $actor, DocumentPortBinding $binding): array
    {
        return $this->ports->kept($binding, $actor);
    }

    /**
     * «Перевести»: the page's «Блоки страницы» or «Текст» as a draft of the editor's document in one language
     * (DatabaseDocumentPorts::translateBlocks()).
     *
     * @return array<string, mixed>
     */
    public function translateBlocks(string $actor, DocumentPortBinding $binding, bool $replace, ?string $language = null): array
    {
        return $this->ports->translateBlocks($binding, $actor, $replace, $language);
    }

    /** Whether the record already holds a document in the language: a translation would replace it. */
    public function hasDocument(string $actor, DocumentPortBinding $binding, string $language): bool
    {
        try {
            $values = $this->workbench->readRecord($binding->scopeRef, $binding->structureId, $binding->recordId, $actor)->values;
        } catch (Throwable) {
            return false;
        }
        $document = is_array($values[$binding->fieldKey] ?? null) ? $values[$binding->fieldKey][$language] ?? null : null;

        return is_array($document) && $document !== [];
    }

    /**
     * Whether the page's draft keeps a document where the page shows its «Блоки страницы» or its «Текст»: such a draft is
     * not published (SitePageBlocksGuard), and the person who may save the page is offered «Убрать черновик документа».
     * An empty document over blocks does not hold the page back (SitePageDocument::of()), so it is not offered for one;
     * over a text it does.
     */
    public function draftKept(string $actor, DocumentPortBinding $binding): bool
    {
        $kept = $this->ports->kept($binding, $actor);
        if ($kept === []) {
            return false;
        }
        try {
            $field = $this->workbench->readRecord($binding->scopeRef, $binding->structureId, $binding->recordId, $actor)->values[$binding->fieldKey] ?? null;
        } catch (Throwable) {
            return false;
        }
        if (is_string($field) && $field !== '') {
            $field = json_decode($field, true);
        }
        foreach ($kept as $language => $shown) {
            $document = is_array($field) ? ($field[$language] ?? null) : null;
            if (is_array($document) && $document !== []
                && ($shown === SitePageBlocksGuard::TEXT || !\Larena\Storage\SitePage\SitePageDocument::empty($document))) {
                return true;
            }
        }

        return false;
    }

    /**
     * «Убрать черновик документа»: DatabaseDocumentPorts::clearDraft() for the person.
     *
     * @return array<string, mixed>
     */
    public function clearDraft(string $actor, DocumentPortBinding $binding): array
    {
        return $this->ports->clearDraft($binding, $actor);
    }

    /**
     * Whether the record's page shows this reader the record's history: the read that page itself makes (the
     * workbench's recordHistory, `storage.workbench.record.history` in the record's scope), asked for one version. A
     * reader it refuses is refused the record's page too, so the editor offers them no «История».
     */
    public function historyShown(string $actor, DocumentPortBinding $binding): bool
    {
        try {
            $this->workbench->recordHistory($binding->scopeRef, $binding->structureId, $binding->recordId, $actor, 1);
        } catch (Throwable) {
            return false;
        }

        return true;
    }

    /**
     * A picture or file the reader adds to the page: kept by the safe file service as a file of the record's site,
     * protected for the page's innermost space where it lies in one and public otherwise, answered as `media:<id>` and
     * its address. The reader must be able to save the page and to attach files, or, in a page of a space, to upload
     * them; a kind the service refuses is `invalid` with the service's diagnostic.
     *
     * @return array<string, mixed> the answer
     */
    public function upload(?string $actor, string $structure, string $recordId, string $field, mixed $file): array
    {
        $bound = $this->bind($actor, $structure, $recordId, $field);
        if (is_string($bound)) {
            return self::refused($bound);
        }
        if ($this->files === null || $this->authorizer === null || $this->scopes === null || $this->resources === null) {
            return ['answer' => 'unavailable', 'reason' => 'storage-unavailable', 'retry_after' => DocumentPort::RETRY_AFTER];
        }
        $rights = $this->rights((string) $actor, $bound['binding']);
        if ($rights === null || !$rights['save']) {
            return self::refused('access-denied');
        }
        try {
            $schema = $this->workbench->readStructure($bound['binding']->scopeRef, $structure, (string) $actor)->schema->schemaId;
            $spaces = $this->spacesOf($schema, $recordId);
            $space = $spaces[0] ?? null;
        } catch (Throwable) {
            return ['answer' => 'unavailable', 'reason' => 'storage-unavailable', 'retry_after' => DocumentPort::RETRY_AFTER];
        }
        if (!$this->allowed((string) $actor, self::ATTACH)
            && ($space === null || !$this->allowed((string) $actor, self::UPLOAD) || !$this->uploadsIn((string) $actor, $spaces))) {
            return self::refused('access-denied');
        }
        if (!$file instanceof UploadedFile) {
            return self::refused('invalid', 'file-missing');
        }
        // Past the person's uploads a minute: nothing is read or kept; the editor may try again after the wait.
        $wait = $this->limits?->throttled((string) $actor);
        if ($wait !== null) {
            return ['answer' => 'unavailable', 'reason' => 'storage-unavailable', 'retry_after' => $wait,
                'data' => ['diagnostics' => [['code' => DocumentMediaLimits::RATE_LIMITED, 'severity' => 'error', 'path' => '/file']]]];
        }
        if ($this->rules !== null) {
            try {
                $why = $this->rules->whyNotWritable($schema, $recordId);
            } catch (Throwable) {
                return ['answer' => 'unavailable', 'reason' => 'storage-unavailable', 'retry_after' => DocumentPort::RETRY_AFTER];
            }
            if ($why !== null) {
                // The document's own save would be refused the same way: the file is not taken at all.
                return self::refused(DocumentPort::reason($why), $why);
            }
        }
        try {
            $over = $this->limits?->overQuota($space, (int) $file->getSize()) ?? false;
        } catch (Throwable) {
            return ['answer' => 'unavailable', 'reason' => 'storage-unavailable', 'retry_after' => DocumentPort::RETRY_AFTER];
        }
        if ($over) {
            // The space's files and this one would pass the space's quota: the file is not taken.
            return self::refused('too-large', DocumentMediaLimits::QUOTA_EXCEEDED);
        }
        $site = $this->scopes->resolve($bound['binding']->siteScopeRef ?? $bound['binding']->scopeRef);
        if ($site === null) {
            return ['answer' => 'unavailable', 'reason' => 'storage-unavailable', 'retry_after' => DocumentPort::RETRY_AFTER];
        }
        $label = mb_substr(trim(pathinfo($file->getClientOriginalName(), PATHINFO_FILENAME)), 0, 120) ?: 'file';
        $actorId = self::actorId((string) $actor);
        $stored = null;
        try {
            // A file of a space is never public, not even for a moment: it is kept private, then for the space.
            $stored = $this->files->store($file, $label, $space === null ? 'public' : 'private', null, $actorId);
            if ($space !== null) {
                $stored = $this->files->protectFor((string) $stored->logical_ref, $space, $actorId);
            }
            $this->resources->bind(self::FILE, (string) $stored->logical_ref, $site->ref);
        } catch (Throwable $failure) {
            if ($stored !== null && $space !== null) {
                // Kept but not for its space or not of the site: to the trash, never left for the editor to name.
                try {
                    $this->files->delete((string) $stored->logical_ref, $actorId);
                } catch (Throwable) {
                    // The failure that brought us here is the one to answer.
                }
            }
            // The service's own refusals: a kind it never keeps (a page, a script, a program), or a file it does not take
            // (a kind outside larena-filesystem.allowed_types, content of another kind than its name, too large).
            return match (true) {
                self::refusal($failure, self::UNSAFE_UPLOAD) => self::refused('invalid', 'file-kind-refused'),
                self::refusal($failure, self::VALIDATION) => self::refused('invalid', 'file-refused'),
                default => ['answer' => 'unavailable', 'reason' => 'storage-unavailable', 'retry_after' => DocumentPort::RETRY_AFTER],
            };
        }

        // Without the public file address (larena-filesystem.public_routes off) the file is kept and named; its address
        // is asked for again by url().
        return ['answer' => 'applied', 'data' => ['ref' => self::MEDIA_PREFIX . $stored->logical_ref, 'mime' => (string) $stored->mime_type, 'name' => $label]
            + (($address = $this->address($stored)) === null ? [] : ['url' => $address])];
    }

    /**
     * The address a page's `media:<id>` is drawn at, for a reader of the page: a file of the record's site, public or
     * kept for one of the spaces the page lies in; any other name is `not-found` — a file of another site, of another
     * space, or one that is private.
     *
     * @return array<string, mixed> the answer
     */
    public function url(?string $actor, string $structure, string $recordId, string $field, mixed $ref): array
    {
        $bound = $this->bind($actor, $structure, $recordId, $field);
        if (is_string($bound)) {
            return self::refused($bound);
        }
        if ($this->files === null || $this->scopes === null || $this->resources === null) {
            return ['answer' => 'unavailable', 'reason' => 'storage-unavailable', 'retry_after' => DocumentPort::RETRY_AFTER];
        }
        if ($this->rights((string) $actor, $bound['binding']) === null) {
            return self::refused('access-denied');
        }
        $id = is_string($ref) && str_starts_with($ref, self::MEDIA_PREFIX) ? substr($ref, strlen(self::MEDIA_PREFIX)) : '';
        if (preg_match('/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/D', $id) !== 1) {
            return self::refused('not-found');
        }
        try {
            $site = $this->scopes->resolve($bound['binding']->siteScopeRef ?? $bound['binding']->scopeRef);
            $file = $this->files->require($id);
            if ($site === null || !$this->resources->belongsTo(self::FILE, $id, $site->ref)) {
                return self::refused('not-found');
            }
            if ($file->visibility !== 'public' && !($file->visibility === 'protected' && is_string($file->access_scope_ref)
                && in_array($file->access_scope_ref, $this->spacesOf($this->workbench->readStructure($bound['binding']->scopeRef, $structure, (string) $actor)->schema->schemaId, $recordId), true))) {
                return self::refused('not-found');
            }

            $address = $this->address($file);

            return $address === null
                ? ['answer' => 'unavailable', 'reason' => 'storage-unavailable', 'retry_after' => DocumentPort::RETRY_AFTER]
                : ['answer' => 'applied', 'data' => ['ref' => self::MEDIA_PREFIX . $id, 'url' => $address]];
        } catch (Throwable $failure) {
            // A file the service does not know is its refusal; anything else is the store.
            return self::refusal($failure, self::VALIDATION) ? self::refused('not-found')
                : ['answer' => 'unavailable', 'reason' => 'storage-unavailable', 'retry_after' => DocumentPort::RETRY_AFTER];
        }
    }

    /**
     * The spaces a record's page lies in, the innermost first; none without the spaces.
     *
     * @return list<string>
     */
    private function spacesOf(string $schemaId, string $recordId): array
    {
        if ($this->spaces === null) {
            return [];
        }

        return array_values(array_filter((array) ($this->spaces)($schemaId, $recordId), static fn (mixed $space): bool => is_string($space) && $space !== ''));
    }

    /** The public address of a kept file, or null where the site serves no public files. */
    private function address(\Larena\Filesystem\Models\LogicalFileRecord $file): ?string
    {
        try {
            return $this->files?->publicUrl($file);
        } catch (Throwable) {
            return null;
        }
    }

    /** @return list<string> the site's languages, its main one first; the section's without a site */
    private function languagesOf(?string $site): array
    {
        $languages = $this->languages;
        $main = $languages[0] ?? 'ru';
        if ($site !== null && $this->siteLanguages !== null) {
            $languages = $this->siteLanguages->languages($site);
            $main = $this->siteLanguages->main($site);
        }
        $languages = array_values(array_unique(array_filter([$main, ...$languages],
            static fn (string $language): bool => preg_match('/\A[a-z]{2,3}(?:-[A-Za-z0-9]{2,8})*\z/D', $language) === 1)));

        return $languages === [] ? ['ru'] : $languages;
    }

    /** @param array<string, mixed> $values */
    private function recordTitle(array $values, string $recordId): string
    {
        foreach (['title', 'name', 'label'] as $key) {
            if (is_string($values[$key] ?? null) && trim($values[$key]) !== '') {
                return trim($values[$key]);
            }
        }

        return $recordId;
    }

    /**
     * Whether the person holds the right to upload files in the page's space (security review of T-041): the area of
     * that right (access EffectiveAccessReader, the roles that hold it) covers the page's innermost space or a space it
     * is nested in — a grant on a space's node is a grant on its subtree, so the author of a space adds pictures to the
     * pages of a space inside theirs, as they save them (SpaceRecordArea::assertOpen()). The right held in another
     * space, the author of space A in a page of space B, adds nothing. Without the area: nowhere.
     *
     * @param list<string> $spaces the page's spaces, the innermost first
     */
    private function uploadsIn(string $actor, array $spaces): bool
    {
        if ($this->uploadArea === null || $spaces === []) {
            return false;
        }
        try {
            $area = ($this->uploadArea)($actor);
        } catch (Throwable) {
            return false;
        }
        if (!$area instanceof AdminArea) {
            return false;
        }
        foreach ($spaces as $space) {
            if ($area->containsScope($space)) {
                return true;
            }
        }

        return false;
    }

    private function allowed(string $actor, string $operation): bool
    {
        try {
            $this->authorizer?->assertAllowed($actor, $operation);
        } catch (Throwable) {
            return false;
        }

        return $this->authorizer !== null;
    }

    /** Whether a failure is of the named class, read by name: the class may not be installed where this is checked. */
    private static function refusal(Throwable $failure, string $class): bool
    {
        return in_array($class, [$failure::class, ...array_values(class_parents($failure) ?: [])], true);
    }

    private static function actorId(string $actor): ?int
    {
        $id = substr($actor, (int) strrpos($actor, ':') + 1);

        return ctype_digit($id) ? (int) $id : null;
    }

    /** @return array<string, mixed> */
    private static function refused(string $reason, ?string $diagnostic = null): array
    {
        return ['answer' => 'refused', 'reason' => $reason]
            + ($diagnostic === null ? [] : ['data' => ['diagnostics' => [['code' => $diagnostic, 'severity' => 'error', 'path' => '/file']]]]);
    }
}
