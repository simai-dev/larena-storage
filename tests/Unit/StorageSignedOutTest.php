<?php

declare(strict_types=1);

use Illuminate\Container\Container;
use Illuminate\Translation\ArrayLoader;
use Illuminate\Translation\Translator;
use Larena\Storage\Admin\Http\Exceptions\StorageSignedOut;

require_once dirname(__DIR__, 2) . '/vendor/autoload.php';

// A request without a signed-in person is refused with a 403 in words, in both languages, never with a code.
$root = dirname(__DIR__, 2);
$loader = new ArrayLoader();
$words = [];
foreach (['ru', 'en'] as $locale) {
    $lines = require $root . '/resources/lang/' . $locale . '/admin.php';
    $words[$locale] = $lines['section']['signed_out'] ?? null;
    $loader->addMessages($locale, 'admin', $lines, 'larena-storage');
}
assert(is_string($words['ru']) && is_string($words['en']) && $words['ru'] !== $words['en']);
$before = Container::getInstance();
$container = new Container();
Container::setInstance($container);
try {
    assert((new StorageSignedOut())->getMessage() === $words['en'], 'words without a translator too');
    $container->instance('translator', $translator = new Translator($loader, 'ru'));
    foreach ($words as $locale => $said) {
        $translator->setLocale($locale);
        $refusal = new StorageSignedOut();
        assert($refusal->getStatusCode() === 403 && $refusal->getMessage() === $said, $locale);
    }
} finally {
    Container::setInstance($before);
}
foreach ((array) glob($root . '/src/Admin/Http/Controllers/*.php') as $file) {
    assert(!str_contains((string) file_get_contents((string) $file), '_actor_missing'), basename((string) $file) . ' says a code');
}

echo "StorageSignedOutTest passed\n";
