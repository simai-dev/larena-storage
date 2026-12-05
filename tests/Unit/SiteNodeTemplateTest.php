<?php

declare(strict_types=1);

use Larena\Storage\SitePage\SiteNodeTemplate;

require_once __DIR__ . '/../../vendor/autoload.php';

// The template of a dynamic node's address tail: parameters in order, the record's last.
assert(SiteNodeTemplate::parameters('{раздел?}/{новость?}') === ['раздел', 'новость']);
assert(SiteNodeTemplate::parameters('/{section}/{news?}/') === ['section', 'news']);
assert(SiteNodeTemplate::parameters(null) === [SiteNodeTemplate::DEFAULT_RECORD]);
assert(SiteNodeTemplate::parameters('  ') === [SiteNodeTemplate::DEFAULT_RECORD]);
foreach (['archive/{news?}', '{a}/{a}', '{раздел*}', '{}', '{a b}', 'x', 5, str_repeat('{p}/', 8) . '{q}'] as $broken) {
    assert(SiteNodeTemplate::parameters($broken) === null);
}

// The kind: stored, else dynamic when the node gives out a storage.
assert(SiteNodeTemplate::kind([]) === SiteNodeTemplate::STATIC);
assert(SiteNodeTemplate::kind(['records_storage' => 'workbench.news']) === SiteNodeTemplate::DYNAMIC);
assert(SiteNodeTemplate::kind(['node_kind' => 'static']) === SiteNodeTemplate::STATIC);

// A kind that contradicts the storage, and a template that is not one, are refused.
assert(SiteNodeTemplate::whyNot([]) === null);
assert(SiteNodeTemplate::whyNot(['records_storage' => 'workbench.news', 'node_template' => '{раздел?}/{новость?}']) === null);
assert(SiteNodeTemplate::whyNot(['node_kind' => 'dynamic']) === SiteNodeTemplate::KIND_CONFLICT);
assert(SiteNodeTemplate::whyNot(['node_kind' => 'static', 'records_storage' => 'workbench.news']) === SiteNodeTemplate::KIND_CONFLICT);
assert(SiteNodeTemplate::whyNot(['node_template' => '{a?}']) === SiteNodeTemplate::KIND_CONFLICT);
assert(SiteNodeTemplate::whyNot(['records_storage' => 'workbench.news', 'node_template' => '{a}/b']) === SiteNodeTemplate::TEMPLATE_INVALID);

// Saving binds each parameter before the record to its field's key, found by key or label; an address is read by the key.
$fields = [['key' => 'slug', 'label' => 'Address'], ['key' => 'section', 'label' => 'Раздел']];
assert(SiteNodeTemplate::bound('{раздел?}/{новость?}', $fields) === '{раздел:section?}/{новость?}');
assert(SiteNodeTemplate::bound('/{section}/{news?}/', $fields) === '{section}/{news?}');
assert(SiteNodeTemplate::bound('{раздел:section?}/{новость?}', $fields) === '{раздел:section?}/{новость?}');
assert(SiteNodeTemplate::bound('{year?}/{news?}', $fields) === null);
assert(SiteNodeTemplate::bound('{раздел:rubric?}/{news?}', $fields) === null);
assert(SiteNodeTemplate::bound(null, $fields) === null && SiteNodeTemplate::bound('', $fields) === '');
assert(SiteNodeTemplate::parse('{раздел:section?}/{новость?}') === ['раздел' => 'section', 'новость' => null]);
assert(SiteNodeTemplate::parse('{раздел?}/{новость:slug}') === null);
assert(SiteNodeTemplate::fieldsOf('{раздел:section?}/{новость?}', $fields) === ['раздел' => 'section']);
assert(SiteNodeTemplate::fieldsOf('{section}/{news}', $fields) === ['section' => 'section']);
assert(SiteNodeTemplate::fieldsOf('{news}', $fields) === []);
assert(SiteNodeTemplate::fieldsOf('{раздел?}/{новость?}', $fields) === null);
$renamed = [['key' => 'slug', 'label' => 'Address'], ['key' => 'section', 'label' => 'Рубрика']];
assert(SiteNodeTemplate::fieldsOf('{раздел:section?}/{новость?}', $renamed) === ['раздел' => 'section']);

echo "Site node template tests passed.\n";
