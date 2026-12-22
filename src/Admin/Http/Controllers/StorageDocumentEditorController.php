<?php

declare(strict_types=1);

namespace Larena\Storage\Admin\Http\Controllers;

use Illuminate\Contracts\Config\Repository as Config;
use Illuminate\Contracts\Translation\Translator;
use Illuminate\Contracts\View\Factory as ViewFactory;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Larena\Admin\Runtime\AdminControls;
use Larena\Admin\Runtime\AdminElement;
use Larena\Admin\Runtime\AdminElementDocumentRenderer;
use Larena\Admin\Runtime\AdminNode;
use Larena\Admin\Runtime\AdminSfElement;
use Larena\Storage\Admin\StorageDocumentEditor;
use Larena\Storage\DocumentPort\DocumentPort;
use Larena\Storage\DocumentPort\DocumentPortBinding;
use Larena\Storage\DocumentPort\DocumentPortJson;
use Larena\Storage\SitePage\SitePageBlocksGuard;
use Larena\Ui\Frontend\SourceBackedComponentRegistry;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Throwable;

/**
 * The page editor of a record's page document (document port, block 2): one screen per page at
 * /admin/storage/{structure}/{record}/document/{field}, the port the editor talks to beside it, and its pictures and
 * files. The page draws the Framework's sf-editor with the port's address on it; form-state.js hands the editor that
 * port (connect-port) and the editor loads, saves and shows a conflict itself. No editor script is Larena's.
 *
 * «Опубликовать» and «История» are the editor's own buttons, drawn from its `page-settings` and never from the port's
 * capabilities (Editor set 1.7.0): the page gives them (pageSettings()) and form-state.js acts on a press — it
 * publishes through the port (document.publish, after the editor's own document.save) or opens the record's page,
 * where the admin shows the record's history.
 *
 * The port answers with HTTP 200 and the port's answer as it is, a refusal included: the editor reads the answer, not
 * the status. The reader and scope never come from input; without a reader the answer is `session-expired`.
 */
final readonly class StorageDocumentEditorController
{
    /** The pinned sf-editor edition that carries the document port is told apart by the port its manifest declares. */
    public const TAG = 'sf-editor';

    /**
     * The route of the editor's data sources (simai.composition.source-port) beside the document port: the
     * application's (Layout answers the sources, Storage does not know them), at `{document}/sources`. Named on the
     * editor only where the application has it and the person may save the page.
     */
    public const SOURCES_ROUTE = 'larena.storage-section.document-sources';

    private const MAX_PAYLOAD_BYTES = 1_200_000;

    /** The session key of what the last «Перевести» told the person. */
    private const FLASH = 'larena_storage_document_translate';

    /** The session key of what the last «Убрать черновик документа» told the person. */
    private const DRAFT_FLASH = 'larena_storage_document_draft';

    public function __construct(
        private StorageDocumentEditor $editor,
        private Config $config,
        private Translator $translator,
        private ViewFactory $views,
        private ?SourceBackedComponentRegistry $registry = null,
        private ?\Illuminate\Routing\Router $router = null,
        private ?\Larena\Layout\Blocks\BlockRegistry $blocks = null,
    ) {
    }

    /**
     * The page: the editor of the record's page document, or what keeps it from opening — a site page that shows its
     * «Блоки страницы» or its «Текст» is not opened in the editor (StorageDocumentEditor::kept()). Held only in another
     * language than its main one, it opens with a warning over the editor and that language's «Перевести».
     */
    public function page(Request $request, string $structure, string $record, string $field): View|Response
    {
        $actor = $this->actor($request) ?? throw new AccessDeniedHttpException('storage_document_editor_actor_missing');
        $bound = $this->editor->bind($actor, $structure, $record, $field);
        if ($bound === 'access-denied') {
            throw new AccessDeniedHttpException('storage_document_editor_denied');
        }
        if (is_string($bound)) {
            throw new NotFoundHttpException('storage_document_editor_unknown');
        }
        $rights = $this->editor->rights($actor, $bound['binding']) ?? throw new AccessDeniedHttpException('storage_document_editor_denied');
        $base = $this->sectionPath() . '/' . rawurlencode($structure) . '/' . rawurlencode($record) . '/document/' . rawurlencode($field);
        $recordPath = $this->sectionPath() . '/' . rawurlencode($structure) . '?record_id=' . rawurlencode($record) . '&record_mode=view&record_page=1';
        $heading = $bound['record_title'] . ' — ' . $bound['field_label'];

        $parts = [...$this->flashed($request), ...$this->draftFlashed($request)];
        $languages = $bound['binding']->languages;
        $kept = $this->editor->kept($actor, $bound['binding']);
        $shown = $kept[$languages[0] ?? ''] ?? null;
        $closed = $shown !== null || array_diff($languages, array_keys($kept)) === [];
        if ($kept !== []) {
            // A page made of «Блоки страницы» or of «Текст»: the editor does not read them and would open it empty, and its
            // publication would take the page's place on the site. The page says why instead of an editor.
            $shown ??= reset($kept);
            $parts[] = $closed ? AdminSfElement::alert($this->word($shown . '_kept'), 'warning', $this->word($shown . '_kept_title'))
                : AdminSfElement::alert($this->word('other_kept', ['languages' => implode(', ', array_keys($kept))]), 'warning', $this->word('other_kept_title'));
            foreach ($rights['save'] ? $kept : [] as $language => $content) {
                // The blocks are moved in the main language only (DatabaseDocumentPorts::translateBlocks()).
                if ($content === SitePageBlocksGuard::TEXT || $language === ($languages[0] ?? null)) {
                    $parts[] = $this->translatePanel($request, $base, $language, $content, $this->editor->hasDocument($actor, $bound['binding'], $language));
                }
            }
            if ($rights['save'] && $this->editor->draftKept($actor, $bound['binding'])) {
                $parts[] = $this->clearPanel($request, $base, $shown);
            }
        }
        if ($closed) {
            StorageSectionController::breadcrumbs($request, ['label' => $bound['structure_label']], $structure, $this->sectionPath(), $heading);

            return $this->views->make('larena-storage::admin.document-editor', [
                'structureId' => $structure,
                'heading' => $heading,
                'structureLabel' => $bound['structure_label'],
                'recordPath' => $recordPath,
                'content' => (new AdminElementDocumentRenderer())->tree(...$parts),
            ]);
        }
        if (!$rights['save']) {
            $parts[] = AdminSfElement::alert($this->word('read_only'));
        }
        // «История» opens the record's page: offered only to a reader that page shows the history to.
        $editor = $this->editorNode($bound, $rights, $base, $this->editor->historyShown($actor, $bound['binding']) ? $recordPath . '&focus=history' : null);
        if ($editor === null) {
            // The pinned Framework has no page editor yet: the page says so instead of a blank editor.
            $parts[] = AdminSfElement::alert($this->word('waiting_text'), 'info', $this->word('waiting_title'));
        } else {
            $parts[] = new AdminElement('p', ['class' => 'larena-muted', 'hidden' => null, 'data-larena-document-editor-waiting' => null], $this->word('waiting_text'));
            $parts[] = $editor;
        }

        StorageSectionController::breadcrumbs($request, ['label' => $bound['structure_label']], $structure, $this->sectionPath(), $heading);

        return $this->views->make('larena-storage::admin.document-editor', [
            'structureId' => $structure,
            'heading' => $heading,
            'structureLabel' => $bound['structure_label'],
            'recordPath' => $recordPath,
            'content' => (new AdminElementDocumentRenderer())->tree(...$parts),
        ]);
    }

    /**
     * «Перевести»: the page's «Блоки страницы» or «Текст» as a draft of its document (StorageDocumentEditor::translateBlocks()),
     * one page and one language (`language`; the first one held without it) at a time, then back to the page: the editor opens the draft, or the page says why nothing was moved. A draft
     * document already there is replaced only when the form asks (`replace`); a reader who may not save gets 403.
     */
    public function translate(Request $request, string $structure, string $record, string $field): RedirectResponse
    {
        $actor = $this->actor($request) ?? throw new AccessDeniedHttpException('storage_document_editor_actor_missing');
        $bound = $this->editor->bind($actor, $structure, $record, $field);
        if ($bound === 'access-denied') {
            throw new AccessDeniedHttpException('storage_document_editor_denied');
        }
        if (is_string($bound)) {
            throw new NotFoundHttpException('storage_document_editor_unknown');
        }
        $language = $request->input('language');
        $result = $this->editor->translateBlocks($actor, $bound['binding'], $request->input('replace') === '1', is_string($language) && $language !== '' ? $language : null);
        if (($result['reason'] ?? null) === 'access-denied') {
            throw new AccessDeniedHttpException('storage_document_editor_denied');
        }
        $base = $this->sectionPath() . '/' . rawurlencode($structure) . '/' . rawurlencode($record) . '/document/' . rawurlencode($field);
        if ($request->hasSession()) {
            $request->session()->flash(self::FLASH, ($result['answer'] ?? null) === 'translated'
                ? ['type' => 'success', 'text' => $this->word(($result['content'] ?? null) === SitePageBlocksGuard::TEXT ? 'translate.translated_text' : 'translate.translated', ['nodes' => (string) $result['nodes']])]
                : ['type' => 'danger', 'text' => $this->refusal($result)]);
        }

        return new RedirectResponse($base, 303);
    }

    /**
     * «Убрать черновик документа»: the editor's document out of the draft of a page made of «Блоки страницы» or «Текст»
     * (StorageDocumentEditor::clearDraft()), asked to confirm first on the page, then back to the page saying what was
     * done. That content and the revision out on the site stay; a reader who may not save the page gets 403.
     */
    public function clearDraft(Request $request, string $structure, string $record, string $field): RedirectResponse
    {
        $actor = $this->actor($request) ?? throw new AccessDeniedHttpException('storage_document_editor_actor_missing');
        $bound = $this->editor->bind($actor, $structure, $record, $field);
        if ($bound === 'access-denied') {
            throw new AccessDeniedHttpException('storage_document_editor_denied');
        }
        if (is_string($bound)) {
            throw new NotFoundHttpException('storage_document_editor_unknown');
        }
        $result = $this->editor->clearDraft($actor, $bound['binding']);
        if (($result['reason'] ?? null) === 'access-denied') {
            throw new AccessDeniedHttpException('storage_document_editor_denied');
        }
        $base = $this->sectionPath() . '/' . rawurlencode($structure) . '/' . rawurlencode($record) . '/document/' . rawurlencode($field);
        if ($request->hasSession()) {
            $reason = is_string($result['reason'] ?? null) ? $result['reason'] : 'storage-unavailable';
            $key = 'clear_draft.reasons.' . $reason;
            $refusal = $this->word($key);
            $request->session()->flash(self::DRAFT_FLASH, ($result['answer'] ?? null) === 'cleared'
                ? ['type' => 'success', 'text' => $this->word('clear_draft.cleared')]
                : ['type' => 'danger', 'text' => $refusal === 'larena-storage::admin.section.document_editor.' . $key ? $this->word('clear_draft.reasons.storage-unavailable') : $refusal]);
        }

        return new RedirectResponse($base, 303);
    }

    /** The port: {intent, payload} in, the port's answer out (HTTP 200), its empty objects kept. */
    public function port(Request $http, string $structure, string $record, string $field): Response
    {
        $raw = $http->getContent();
        if (!$http->isJson() || strlen($raw) > self::MAX_PAYLOAD_BYTES) {
            return $this->answer(['answer' => 'refused', 'reason' => 'invalid', 'message' => 'refused: invalid (not a JSON request)']);
        }
        // {intent, payload}: the payload is read by the port's JSON layer, which keeps a document's empty objects.
        $envelope = json_decode($raw, false, 512);
        $intent = $envelope instanceof \stdClass ? ($envelope->intent ?? null) : null;
        if (!is_string($intent) || strlen($intent) > 64) {
            return $this->answer(['answer' => 'refused', 'reason' => $envelope instanceof \stdClass ? 'unknown-intent' : 'invalid']);
        }
        $body = DocumentPortJson::payload((string) json_encode($envelope->payload ?? new \stdClass(), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION));
        if (isset($body['answer'])) {
            return $this->answer($body['answer']);
        }
        $payload = $body['payload'];
        try {
            $answer = $this->editor->port($this->actor($http), $structure, $record, $field)->send($intent, $payload);
        } catch (Throwable) {
            $answer = ['answer' => 'unavailable', 'reason' => 'storage-unavailable', 'retry_after' => DocumentPort::RETRY_AFTER];
        }

        return $this->answer($answer);
    }

    /**
     * The editor's pictures and files beside the port: a file (multipart `file`) is kept by the safe file service and
     * answered as media:<id> with its address; {ref} is answered with the address of a picture already on the page.
     */
    public function media(Request $request, string $structure, string $record, string $field): Response
    {
        $actor = $this->actor($request);
        if ($request->isJson()) {
            if (strlen($request->getContent()) > 4096) {
                return $this->answer(['answer' => 'refused', 'reason' => 'invalid']);
            }

            return $this->answer($this->editor->url($actor, $structure, $record, $field, $request->input('ref')));
        }

        $answer = $this->editor->upload($actor, $structure, $record, $field, $request->file('file'));
        // A limit of the picture route is said by its HTTP status too: 429 past the uploads a minute, 413 past the quota.
        $code = $answer['data']['diagnostics'][0]['code'] ?? null;

        return $this->answer($answer, match ($code) {
            \Larena\Storage\Admin\DocumentMediaLimits::RATE_LIMITED => 429,
            \Larena\Storage\Admin\DocumentMediaLimits::QUOTA_EXCEEDED => 413,
            default => 200,
        });
    }

    /**
     * The editor element, or null while the pinned Framework does not carry sf-editor.
     *
     * @param array{binding: \Larena\Storage\DocumentPort\DocumentPortBinding, field_label: string, record_title: string, structure_label: string} $bound
     * @param array{save: bool, publish: bool} $rights
     * @param string|null $recordPath the record's page, where the admin shows the record's history (null: no «История»)
     */
    public function editorNode(array $bound, array $rights, string $base, ?string $recordPath = null): ?AdminNode
    {
        try {
            ($this->registry ?? SourceBackedComponentRegistry::bundled())->get(self::TAG);
        } catch (Throwable) {
            return null;
        }
        $binding = $bound['binding'];
        $page = $this->pageSettings($binding, $rights, $recordPath !== null);

        return new AdminSfElement(self::TAG, [
            'heading' => $bound['record_title'],
            'caption' => $bound['field_label'],
            'label' => $this->word('label'),
            'preferences-key' => 'storage-document',
        ] + ($page === [] ? [] : ['page-settings' => $page]), [
            // The editor stays hidden until form-state.js has handed it the port; an editor without the port is never shown.
            'hidden' => '',
            'data-larena-document-port' => $base . '/port',
            'data-larena-document-media' => $base . '/media',
            'data-larena-document-port-edition' => DocumentPort::EDITION,
            'data-larena-document-capabilities' => (string) json_encode($binding->capabilities(), JSON_UNESCAPED_SLASHES),
            'data-larena-document-rights' => (string) json_encode($rights, JSON_UNESCAPED_SLASHES),
        ] + $this->packageBlocks() + ($rights['save'] && $this->router?->has(self::SOURCES_ROUTE) === true ? [
            // The blocks' data sources: only for a person who may save the page (the application's route asks again).
            'data-larena-source-port' => $base . '/sources',
        ] : []) + ($page === [] ? [] : [
            // What form-state.js needs to act on a press of the editor's page buttons: the same settings (it sets them
            // again with the page's state), the record's page for «История» and the page's words for a state or a refusal.
            'data-larena-document-page' => (string) json_encode([
                'settings' => $page,
                'history_url' => isset($page['history']) ? $recordPath : null,
                'words' => $this->pageWords(),
            ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
        ]));
    }

    /**
     * The packages' program blocks (Layout's BlockRegistry: their blocks.yaml) for the editor's catalogue, beside the
     * Framework's own: sf-editor `types` (their manifests) and `words` (their labels), which form-state.js sets on it.
     * Nothing where Layout is not installed or no package declares a block.
     *
     * @return array<string, string>
     */
    private function packageBlocks(): array
    {
        $manifests = $this->blocks?->manifests() ?? [];
        if ($this->blocks === null || $manifests === []) {
            return [];
        }

        return [
            'data-larena-document-types' => (string) json_encode(array_values($manifests), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
            'data-larena-document-words' => (string) json_encode((object) $this->blocks->words(), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
        ];
    }

    /**
     * The editor's page settings (sf-editor `page-settings`, Editor set 1.7.0), which alone draw its page buttons:
     * `publish` where the port announces publish and the reader may publish — $rights is the port's own answer
     * (DocumentPortRights, the one document.publish is checked against), not a second reckoning; `history` where the
     * port announces history and the admin has a place that shows it to this reader (the record's page, which reads
     * the history under storage.workbench.record.history: StorageDocumentEditor::historyShown()). No count: the versions are not counted by any
     * read the page already makes. The page's name, address, template and theme are not given: the editor would
     * draw them as fields to change, and this page saves none of them.
     *
     * @param array{save: bool, publish: bool} $rights
     * @return array{publish?: array{note: string}, history?: \stdClass}
     */
    public function pageSettings(DocumentPortBinding $binding, array $rights, bool $historyShown = true): array
    {
        $capabilities = $binding->capabilities();
        $settings = [];
        if (in_array('publish', $capabilities, true) && $rights['publish']) {
            $settings['publish'] = ['note' => $this->word('page.publish_note')];
        }
        if (in_array('history', $capabilities, true) && $historyShown) {
            $settings['history'] = new \stdClass();
        }

        return $settings;
    }

    /** The page's words for form-state.js: the page's state, why a publication was not made, and why publish is off after a save that was not kept. @return array<string, mixed> */
    private function pageWords(): array
    {
        $reasons = [];
        foreach (['access-denied', 'session-expired', 'stale-revision', 'environment-changed', 'storage-unavailable'] as $reason) {
            $reasons[$reason] = $this->word('page.reasons.' . $reason);
        }

        $saves = [];
        foreach (['access-denied', 'session-expired', 'stale-revision', 'storage-unavailable'] as $reason) {
            $saves[$reason] = $this->word('page.save_reasons.' . $reason);
        }

        return [
            'status_draft' => $this->word('page.status_draft'),
            'status_published' => $this->word('page.status_published'),
            'status_changed' => $this->word('page.status_changed'),
            'published_now' => $this->word('page.published_now'),
            'unsaved' => $this->word('page.unsaved'),
            'refused' => $this->word('page.refused'),
            // A publication the site's check refused: the heading of the host's notice, and the note where the check gave no words of its own.
            'not_published' => $this->word('page.not_published'),
            'not_shown' => $this->word('page.not_shown'),
            'reasons' => $reasons,
            'save_reasons' => $saves,
        ];
    }

    /**
     * The «Перевести» panel of a page made of blocks or text, one language: what it does, and its button; where the record already holds a
     * draft document, the button that replaces it and says so.
     */
    private function translatePanel(Request $request, string $base, string $language, string $content, bool $hasDocument): AdminNode
    {
        $id = 'storage-document-translate-' . $language;
        $token = $request->hasSession() ? (string) $request->session()->token() : '';
        $form = new AdminElement('form', ['method' => 'post', 'action' => $base . '/translate', 'data-larena-document-translate' => null], [
            new AdminElement('input', ['type' => 'hidden', 'name' => '_token', 'value' => $token, 'autocomplete' => 'off']),
            new AdminElement('input', ['type' => 'hidden', 'name' => 'language', 'value' => $language]),
            ...($hasDocument ? [new AdminElement('input', ['type' => 'hidden', 'name' => 'replace', 'value' => '1'])] : []),
            AdminControls::submitNode($this->word($hasDocument ? 'translate.replace_button' : 'translate.button'), $hasDocument ? 'danger' : 'primary'),
        ]);

        return new AdminElement('section', ['class' => 'larena-panel flex flex-col gap-1', 'aria-labelledby' => $id], [
            new AdminElement('h2', ['id' => $id], $this->word('translate.title')),
            new AdminElement('p', [], $this->word($content === SitePageBlocksGuard::TEXT ? 'translate.text_text' : 'translate.text', ['language' => $language])),
            ...($hasDocument ? [AdminSfElement::alert($this->word('translate.draft_exists'), 'warning')] : []),
            $form,
        ]);
    }

    /** @return list<AdminNode> what the last «Перевести» told the person */
    private function flashed(Request $request): array
    {
        $said = $request->hasSession() ? $request->session()->get(self::FLASH) : null;
        if (!is_array($said) || !is_string($said['text'] ?? null) || !in_array($said['type'] ?? null, ['success', 'danger'], true)) {
            return [];
        }

        return [new AdminElement('div', ['role' => $said['type'] === 'success' ? 'status' : 'alert'], [AdminSfElement::alert($said['text'], $said['type'])])];
    }

    /** Why nothing was moved, in the person's words. @param array<string, mixed> $result */
    private function refusal(array $result): string
    {
        $reason = is_string($result['reason'] ?? null) ? $result['reason'] : 'storage-unavailable';
        $details = [];
        foreach (array_slice(is_array($result['diagnostics'] ?? null) ? $result['diagnostics'] : [], 0, 3) as $diagnostic) {
            $details[] = is_string($diagnostic['message'] ?? null) ? $diagnostic['message'] : (string) ($diagnostic['code'] ?? '');
        }
        $key = 'translate.reasons.' . $reason;
        $word = $this->word($key, ['block' => (string) ($result['block'] ?? ''), 'nodes' => (string) ($result['nodes'] ?? ''),
            'max' => (string) \Larena\Property\Runtime\CompositionDocument::MAX_NODES, 'details' => implode('; ', $details)]);

        return $word === 'larena-storage::admin.section.document_editor.' . $key ? $this->word('translate.reasons.storage-unavailable') : $word;
    }

    /**
     * «Убрать черновик документа» of a page made of blocks or text whose draft keeps a document: what it does, and its button,
     * which asks first (the Framework question window, data-larena-confirm-*).
     */
    private function clearPanel(Request $request, string $base, string $content): AdminNode
    {
        $token = $request->hasSession() ? (string) $request->session()->token() : '';
        $form = new AdminElement('form', ['method' => 'post', 'action' => $base . '/clear-draft', 'data-larena-document-clear-draft' => null,
            'data-larena-confirm-submit' => $this->word('clear_draft.question'), 'data-larena-confirm-accept' => $this->word('clear_draft.button'),
            'data-larena-confirm-danger' => '1'], [
            new AdminElement('input', ['type' => 'hidden', 'name' => '_token', 'value' => $token, 'autocomplete' => 'off']),
            AdminControls::submitNode($this->word('clear_draft.button'), 'danger'),
        ]);

        return new AdminElement('section', ['class' => 'larena-panel flex flex-col gap-1', 'aria-labelledby' => 'storage-document-clear-draft'], [
            new AdminElement('h2', ['id' => 'storage-document-clear-draft'], $this->word('clear_draft.title')),
            new AdminElement('p', [], $this->word($content === SitePageBlocksGuard::TEXT ? 'clear_draft.text_text' : 'clear_draft.text')),
            $form,
        ]);
    }

    /** @return list<AdminNode> what the last «Убрать черновик документа» told the person */
    private function draftFlashed(Request $request): array
    {
        $said = $request->hasSession() ? $request->session()->get(self::DRAFT_FLASH) : null;
        if (!is_array($said) || !is_string($said['text'] ?? null) || !in_array($said['type'] ?? null, ['success', 'danger'], true)) {
            return [];
        }

        return [new AdminElement('div', ['role' => $said['type'] === 'success' ? 'status' : 'alert'], [AdminSfElement::alert($said['text'], $said['type'])])];
    }

    private function actor(Request $request): ?string
    {
        $actor = $request->attributes->get((string) $this->config->get('larena-auth.admin_entry.access_actor_attribute', 'larena_access_actor'));

        return is_string($actor) && trim($actor) !== '' && strlen($actor) <= 191 ? $actor : null;
    }

    /** @param array<string, mixed> $answer */
    private function answer(array $answer, int $status = 200): Response
    {
        $headers = ['Content-Type' => 'application/json', 'Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff'];
        if (($answer['answer'] ?? null) === 'unavailable' && is_int($answer['retry_after'] ?? null)) {
            $headers['Retry-After'] = (string) $answer['retry_after'];
        }

        return new Response(DocumentPortJson::answer($answer), $status, $headers);
    }

    /** @param array<string, string> $replace */
    private function word(string $key, array $replace = []): string
    {
        return (string) $this->translator->get('larena-storage::admin.section.document_editor.' . $key, $replace);
    }

    private function sectionPath(): string
    {
        return '/' . trim((string) $this->config->get('larena-admin.storage_section.uri', 'admin/storage'), '/');
    }
}
