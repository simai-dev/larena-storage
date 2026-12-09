<?php

declare(strict_types=1);

use Larena\Storage\FirstRun\SitePagesStorage;
use Larena\Storage\SitePage\SitePageDocument;

require_once __DIR__ . '/../../vendor/autoload.php';

// The document of a site page as its visitor reads it: the language's Composition Document out of the published
// values' field «Страница»; anything else is no document, and nothing is read.

$document = static fn (string $locale, string $text): array => ['schema' => 'simai.composition.document', 'schema_version' => 1, 'id' => 'page',
    'profile' => 'ui-layout', 'locale' => $locale, 'root' => ['id' => 'root', 'type' => 'layout.page', 'slots' => ['default' => [
        ['id' => 'p1', 'type' => 'content.paragraph', 'data' => ['content' => [['type' => 'text', 'value' => $text]]]],
    ]]]];
$field = SitePagesStorage::DOCUMENT_FIELD;

$values = ['title' => 'About', 'body' => '<p>Before</p>', $field => ['en' => $document('en', 'English'), 'ru' => $document('ru', 'Русский')]];
assert(SitePageDocument::of($values, 'en') === $document('en', 'English'), 'the language\'s document as stored');
assert(SitePageDocument::of($values, 'ru') === $document('ru', 'Русский'));
assert(SitePageDocument::has($values, 'ru') === true);

// Another language only: no document in this one, and no other language's instead.
assert(SitePageDocument::of($values, 'de') === null);
assert(SitePageDocument::has($values, 'de') === false);

// A site view may hand the value as its JSON.
assert(SitePageDocument::of([$field => json_encode([ 'en' => $document('en', 'From JSON')], JSON_THROW_ON_ERROR)], 'en') === $document('en', 'From JSON'));

// No field, an empty one, a value that is not a map of documents, a document without a root: no document.
foreach ([[], [$field => null], [$field => []], [$field => ''], [$field => '{broken'], [$field => 'text'], [$field => [$document('en', 'a list')]],
    [$field => ['en' => null]], [$field => ['en' => 'text']], [$field => ['en' => []]], [$field => ['en' => ['schema' => 'simai.composition.document']]],
    [$field => ['en' => [['id' => 'root']]]]] as $index => $none) {
    assert(SitePageDocument::of($none, 'en') === null, 'case ' . $index . ' is no document');
}

// The page's other fields are not a document, whatever they hold.
assert(SitePageDocument::of(['blocks' => ['en' => $document('en', 'Not the field')], 'body' => json_encode(['en' => $document('en', 'x')])], 'en') === null);

// The words a visitor reads, for the site search: text runs, filled fields, titles, labels, code and picture
// descriptions; no address, no id, no markup; a preserved block gives nothing.
$rich = ['schema' => 'simai.composition.document', 'schema_version' => 1, 'id' => 'page', 'profile' => 'ui-layout', 'locale' => 'en',
    'root' => ['id' => 'root', 'type' => 'layout.page', 'slots' => ['default' => [
        ['id' => 's', 'type' => 'layout.section', 'props' => ['width' => 'narrow'], 'slots' => ['default' => [
            ['id' => 'h', 'type' => 'content.heading', 'data' => ['level' => 2, 'content' => [['type' => 'text', 'value' => 'Open'], ['type' => 'text', 'value' => 'ing hours', 'marks' => ['strong']]]]],
            ['id' => 'p', 'type' => 'content.paragraph', 'data' => ['content' => [
                ['type' => 'link', 'href' => 'https://hidden.example/secret-address', 'children' => [['type' => 'text', 'value' => 'Write to ']]],
                ['type' => 'field', 'ref' => 'who', 'value' => 'the registry'], ['type' => 'break'], ['type' => 'text', 'value' => 'daily'],
                ['type' => 'component', 'name' => 'badge', 'props' => ['text' => 'new', 'icon' => 'bolt']]]]],
            ['id' => 'm', 'type' => 'content.media', 'data' => ['src' => 'media:42', 'alt' => 'The front door']],
            ['id' => 'c', 'type' => 'content.code', 'data' => ['code' => 'ping()'], 'props' => ['lang' => 'php']],
            ['id' => 't', 'type' => 'content.table', 'data' => ['rows' => [[[['type' => 'text', 'value' => 'Monday']], [['type' => 'text', 'value' => 'nine']]]]]],
            ['id' => 'd', 'type' => 'content.file', 'data' => ['href' => 'media:43', 'label' => 'The price list', 'mime' => 'application/pdf']],
            ['id' => 'x', 'type' => 'content.html', 'data' => ['markup' => '<p>Plain&nbsp;words</p><script>stolen()</script><b>bold</b>']],
            ['id' => 'f', 'type' => 'content.foreign', 'data' => ['source' => 'other', 'payload' => ['text' => 'never shown']]],
        ]]],
    ]]]];
$words = SitePageDocument::text($rich);
foreach (['Opening hours', 'Write to the registry daily new', 'The front door', 'ping()', 'Monday nine', 'The price list', 'bold'] as $found) {
    assert(str_contains($words, $found), 'the words «' . $found . '» are found');
}
foreach (['hidden.example', 'media:4', 'never shown', '<', 'layout.section', 'narrow', 'pdf', 'who', 'bolt', 'php'] as $absent) {
    assert(!str_contains($words, $absent), '«' . $absent . '» is not among the words');
}
assert(preg_match('/Plain\Wwords/u', $words) === 1, 'stored markup gives its text');
assert(SitePageDocument::text($document('en', 'One line')) === 'One line');
assert(SitePageDocument::text([]) === '' && SitePageDocument::text(['root' => 'text']) === '');


echo "SitePageDocumentTest passed.\n";
