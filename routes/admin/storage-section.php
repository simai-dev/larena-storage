<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use Larena\Admin\Http\Controllers\RecordFilterOptionsController;
use Larena\Admin\Http\Controllers\RecordRelationOptionsController;
use Larena\Storage\Admin\Http\Controllers\FormerCmsAddressController;
use Larena\Storage\Admin\Http\Controllers\StorageDocumentEditorController;
use Larena\Storage\Admin\Http\Controllers\StorageFieldRevealController;
use Larena\Storage\Admin\Http\Controllers\StorageJobsController;
use Larena\Storage\Admin\Http\Controllers\StorageSectionController;
use Larena\Storage\Admin\Http\Controllers\StorageSitePackController;
use Larena\Storage\Admin\Http\Controllers\StorageSectionPublicationPortController;
use Larena\Storage\Admin\Http\Controllers\StorageSitePackImportController;
use Larena\Storage\Admin\Http\Controllers\StoragePropertyViewPortController;
use Larena\Storage\Admin\Http\Controllers\StorageWorkbenchDataviewPortController;
use Larena\Storage\Admin\Http\Controllers\StorageWorkbenchExportController;
use Larena\Storage\Licensing\StorageDataWrites;

// Storage's own section of the admin (/admin/storage): loaded by Storage's provider only where larena/admin is installed
// (Larena\Storage\Admin\StorageSectionBindings::adminInstalled()), under the section's flag. The list and card ports below
// answer without it too, for the schemas packages declare only (T-040).
if ((bool) config('larena-admin.storage_section.enabled', false)) {
    Route::prefix((string) config('larena-admin.storage_section.uri', 'admin/storage'))
        ->name((string) config('larena-admin.storage_section.name_prefix', 'larena.admin.storage.'))
        ->middleware([...(array) config('larena-admin.storage_section.middleware', ['web', 'access:admin.frontend.read']), 'larena-admin.framework-form'])
        ->group(static function (): void {
            $structure = 'workbench\.[a-z][a-z0-9_.:-]{0,109}';
            // The data rules of larena/licensing on every write route (matrices 20 and 26): a removed addon's data and
            // data above the plan's limit after the grace period are read-only, refused before the controller. Reading
            // and the exports (jobs.export, sitepack.export, reveal) never take it. Without larena/licensing: nothing.
            $write = class_exists(StorageDataWrites::GUARD_CLASS) ? [StorageDataWrites::MIDDLEWARE] : [];
            Route::get('/', [StorageSectionController::class, 'index'])->name('index');
            Route::post('/', [StorageSectionController::class, 'dispatch'])->name('dispatch')->middleware($write);
            // Paged, scope-bound choices for the list filters and the record panel's user, file,
            // record and relation fields; the shared record option sources.
            Route::get('/filter-options', RecordFilterOptionsController::class)->name('filter-options');
            Route::get('/relation-options', RecordRelationOptionsController::class)->name('relation-options');
            // «Перенос на другой сайт» (storage.sitepack.export): a run is the person's own, by its ref; a storage ID always
            // starts with «workbench.», so these never meet the /{structure} routes.
            $run = 'storage-sitepack-[0-9a-f]{32}';
            Route::post('/sitepack/{run}/cancel', [StorageSitePackController::class, 'cancel'])->where('run', $run)->name('sitepack.cancel');
            Route::post('/sitepack/{run}/retry', [StorageSitePackController::class, 'retry'])->where('run', $run)->name('sitepack.retry');
            Route::get('/sitepack/{run}/download', [StorageSitePackController::class, 'download'])->where('run', $run)->name('sitepack.download');
            // «Загрузить хранилище» (storage.sitepack.import): the upload, then the person's run by its ref, its plan
            // again, «Загрузить», cancel and retry. «sitepack» is never a storage ID, so these never meet /{structure}.
            Route::get('/sitepack/import', [StorageSitePackImportController::class, 'form'])->name('sitepack.import');
            Route::post('/sitepack/import', [StorageSitePackImportController::class, 'upload'])->name('sitepack.import.upload')->middleware($write);
            Route::get('/sitepack/import/{run}', [StorageSitePackImportController::class, 'show'])->where('run', $run)->name('sitepack.import.show');
            Route::post('/sitepack/import/{run}/plan', [StorageSitePackImportController::class, 'plan'])->where('run', $run)->name('sitepack.import.plan')->middleware($write);
            Route::post('/sitepack/import/{run}/apply', [StorageSitePackImportController::class, 'apply'])->where('run', $run)->name('sitepack.import.apply')->middleware($write);
            Route::post('/sitepack/import/{run}/cancel', [StorageSitePackImportController::class, 'cancel'])->where('run', $run)->name('sitepack.import.cancel')->middleware($write);
            Route::post('/sitepack/import/{run}/retry', [StorageSitePackImportController::class, 'retry'])->where('run', $run)->name('sitepack.import.retry')->middleware($write);
            Route::post('/{structure}/sitepack/export', [StorageSitePackController::class, 'export'])->where('structure', $structure)->name('sitepack.export');
            Route::get('/{structure}', [StorageSectionController::class, 'records'])->where('structure', $structure)->name('records');
            Route::post('/{structure}', [StorageSectionController::class, 'dispatch'])->where('structure', $structure)->name('structure.dispatch')->middleware($write);
            Route::get('/{structure}/settings', [StorageSectionController::class, 'settings'])->where('structure', $structure)->name('settings');
            // «Отменить изменение» of the storage's field change running in the background (storage.workbench.structure.migrate).
            Route::post('/{structure}/field-change/cancel', [StorageSectionController::class, 'cancelFieldChange'])->where('structure', $structure)->name('field-change.cancel')->middleware($write);
            // «Шифрование» (storage.encryption.manage, Storage asks for it too): «Сменить ключ шифрования» and «Повторить» of a
            // stopped encryption run. Both stand under /{structure}/encryption, so they never meet another storage route.
            Route::post('/{structure}/encryption/rotate', [StorageSectionController::class, 'rotateEncryptionKey'])->where('structure', $structure)->name('encryption.rotate')->middleware($write);
            Route::post('/{structure}/encryption/retry', [StorageSectionController::class, 'retryEncryptionRun'])->where('structure', $structure)->name('encryption.retry')->middleware($write);
            // «Показать» of an encrypted field in the record panel (storage.workbench.record.decrypt, every reveal audited by Storage).
            Route::post('/{structure}/reveal', StorageFieldRevealController::class)->where('structure', $structure)->name('reveal');
            // Records from a CSV file: the file, its plan, then the write (owner decision 2026-10-19).
            Route::get('/{structure}/import', [StorageSectionController::class, 'import'])->where('structure', $structure)->name('import');
            Route::post('/{structure}/import', [StorageSectionController::class, 'importPreview'])->where('structure', $structure)->name('import.preview')->middleware($write);
            Route::post('/{structure}/import/apply', [StorageSectionController::class, 'importApply'])->where('structure', $structure)->name('import.apply')->middleware($write);
            // The person's background imports and exports (storage.import.plan, storage.import.apply, storage.export.csv):
            // progress, «Применить» of a checked import, retry, cancel, an export of the list by the queue and its
            // download, to the person who started it only.
            $job = '[a-f0-9]{32}';
            // The list sends its query to the page in the body (POST): what was searched for stays out of the address and the log.
            Route::match(['GET', 'POST'], '/{structure}/jobs', [StorageJobsController::class, 'index'])->where('structure', $structure)->name('jobs');
            Route::post('/{structure}/jobs/export', [StorageJobsController::class, 'export'])->where('structure', $structure)->name('jobs.export');
            Route::post('/{structure}/jobs/{job}/apply', [StorageJobsController::class, 'apply'])->where(['structure' => $structure, 'job' => $job])->name('jobs.apply')->middleware($write);
            Route::post('/{structure}/jobs/{job}/retry', [StorageJobsController::class, 'retry'])->where(['structure' => $structure, 'job' => $job])->name('jobs.retry');
            Route::post('/{structure}/jobs/{job}/cancel', [StorageJobsController::class, 'cancel'])->where(['structure' => $structure, 'job' => $job])->name('jobs.cancel');
            Route::get('/{structure}/jobs/{job}/download', [StorageJobsController::class, 'download'])->where(['structure' => $structure, 'job' => $job])->name('jobs.download');
            // The records list of a storage bound to a publishable role: the badges and «Опубликовать» beside the list's own port.
            Route::post('/{structure}/publication-port', StorageSectionPublicationPortController::class)->where('structure', $structure)->name('publication-port');
            // The page editor of a record's page document (composition@1): one screen per page, the Framework's sf-editor.
            Route::get('/{structure}/{record}/document/{field}', [StorageDocumentEditorController::class, 'page'])
                ->where(['structure' => $structure, 'record' => 'record-[a-f0-9]{32}', 'field' => '[a-z][a-z0-9_]{0,63}'])->name('document');
            // «Перевести»: a page made of «Блоки страницы» into a draft of its document, one page at a time.
            Route::post('/{structure}/{record}/document/{field}/translate', [StorageDocumentEditorController::class, 'translate'])
                ->where(['structure' => $structure, 'record' => 'record-[a-f0-9]{32}', 'field' => '[a-z][a-z0-9_]{0,63}'])->name('document.translate')->middleware($write);
            // «Убрать черновик документа»: the editor's document out of the draft of a page made of «Блоки страницы».
            Route::post('/{structure}/{record}/document/{field}/clear-draft', [StorageDocumentEditorController::class, 'clearDraft'])
                ->where(['structure' => $structure, 'record' => 'record-[a-f0-9]{32}', 'field' => '[a-z][a-z0-9_]{0,63}'])->name('document.clear-draft')->middleware($write);
            // The storage's settings as lists (owner decision 2026-10-16): its fields as records of a host port.
            Route::post('/{structure}/schema-port', [StorageSectionController::class, 'schemaPort'])->where('structure', $structure)->name('schema-port');
        });
    // A storage's records as CSV, as the list shows them; the list's own port checks rights and scope. The list sends its
    // search and filters in the body (POST); an address with them (GET) still answers.
    Route::match(['GET', 'POST'], trim((string) config('larena-admin.storage_section.uri', 'admin/storage'), '/').'/{structure}/export.csv',
        StorageWorkbenchExportController::class)
        ->middleware((array) config('larena-admin.storage_section.middleware', ['web', 'access:admin.frontend.read']))
        ->where('structure', 'workbench\.[a-z][a-z0-9_.:-]{0,109}')
        ->name('larena.storage-section.export');
    // The page editor's document port (simai.document-port) and its pictures and files (safe file service). Outside the
    // group, under the section's middleware alone: they answer JSON, the port's answer with HTTP 200, and a picture travels
    // as multipart.
    $document = trim((string) config('larena-admin.storage_section.uri', 'admin/storage'), '/').'/{structure}/{record}/document/{field}';
    $documentWhere = ['structure' => 'workbench\.[a-z][a-z0-9_.:-]{0,109}', 'record' => 'record-[a-f0-9]{32}', 'field' => '[a-z][a-z0-9_]{0,63}'];
    Route::post($document.'/port', [StorageDocumentEditorController::class, 'port'])
        ->middleware((array) config('larena-admin.storage_section.middleware', ['web', 'access:admin.frontend.read']))
        ->where($documentWhere)->name('larena.storage-section.document-port');
    Route::post($document.'/media', [StorageDocumentEditorController::class, 'media'])
        ->middleware((array) config('larena-admin.storage_section.middleware', ['web', 'access:admin.frontend.read']))
        ->where($documentWhere)->name('larena.storage-section.document-media');
    // The address of the removed Larena CMS demo (owner decision 2026-10-29): a permanent redirect into the section,
    // /admin/cms?structure_id=X to that storage.
    Route::get('admin/cms', FormerCmsAddressController::class)->middleware(['web'])
        ->name((string) config('larena-admin.storage_section.name_prefix', 'larena.admin.storage.').'former-cms');
}

// The records list's data view port (simai.dataview-port), the same owner port as the workbench stand's, and a record
// in the Framework property view (simai.property-view-port 1.0.0). Outside the group, under the section's middleware
// alone: they answer JSON, not a Framework form, and a file travels as multipart beside its payload. With the section
// off they stay for the schemas packages declare (StorageSchemaScreens, T-040: a package's own pages list and open
// them); each controller then answers `storage_section_disabled` for anything else (a workbench storage, its fields).
Route::post(trim((string) config('larena-admin.storage_section.uri', 'admin/storage'), '/').'/port',
    StorageWorkbenchDataviewPortController::class)
    ->middleware((array) config('larena-admin.storage_section.middleware', ['web', 'access:admin.frontend.read']))
    ->name('larena.storage-section.port');
Route::post(trim((string) config('larena-admin.storage_section.uri', 'admin/storage'), '/').'/property-port',
    StoragePropertyViewPortController::class)
    ->middleware((array) config('larena-admin.storage_section.middleware', ['web', 'access:admin.frontend.read']))
    ->name('larena.storage-section.property-port');
