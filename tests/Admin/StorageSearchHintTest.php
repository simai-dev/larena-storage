<?php

declare(strict_types=1);

require_once __DIR__ . '/bootstrap.php';

use Larena\Storage\Admin\StorageSearchHint;

// The records list's search box says what it looks in (owner remark 07.12, T3): the fields Storage searches that the
// list shows, the title first, in the storage's words — «Название или код решения»; a field turned out of the search,
// an encrypted one or one of a type that is never searched is not named; no searched field, no hint of ours.

final class SearchHintTranslator implements \Illuminate\Contracts\Translation\Translator
{
    /** @var array<string, mixed> */
    private array $words;

    public function __construct(private string $locale = 'ru')
    {
        $this->words = storage_admin_words($locale);
    }

    public function get($key, array $replace = [], $locale = null)
    {
        $value = $this->words;
        foreach (explode('.', substr(storage_admin_key((string) $key), strlen('larena-admin::admin.'))) as $part) {
            $value = is_array($value) ? ($value[$part] ?? null) : null;
        }
        $text = is_string($value) ? $value : (string) $key;
        foreach ($replace as $name => $with) {
            $text = str_replace(':'.$name, (string) $with, $text);
        }

        return $text;
    }

    public function choice($key, $number, array $replace = [], $locale = null)
    {
        return (string) $key;
    }

    public function getLocale()
    {
        return $this->locale;
    }

    public function setLocale($locale)
    {
        $this->locale = $locale;
    }
}

$hint = static fn (array $fields, ?string $titleKey, string $locale = 'ru'): ?string => (new StorageSearchHint(new SearchHintTranslator($locale)))->of($fields, $titleKey);

$fields = [
    ['key' => 'code', 'label' => 'Код решения', 'type' => 'string'],
    ['key' => 'title', 'label' => 'Название', 'type' => 'string'],
    ['key' => 'version', 'label' => 'Последняя версия', 'type' => 'string', 'searchable' => false],
    ['key' => 'qty', 'label' => 'Количество', 'type' => 'integer'],
];
// The title first, then the other searched field with a small letter.
assert($hint($fields, 'title') === 'Название или код решения');
assert($hint($fields, 'title', 'en') === 'Название or код решения');
// One searched field: its name alone.
assert($hint([$fields[1], $fields[2], $fields[3]], 'title') === 'Название');
// More than two: the first two and «и другие поля».
assert($hint([...$fields, ['key' => 'body', 'label' => 'Описание', 'type' => 'text']], 'title') === 'Название, код решения и другие поля');
// Nothing searched: the table keeps its own word.
assert($hint([$fields[2], $fields[3]], null) === null);
// An encrypted field is never searched, so never named.
assert($hint([$fields[1], ['key' => 'secret', 'label' => 'Секрет', 'type' => 'string', 'encrypted' => true]], 'title') === 'Название');

echo "StorageSearchHintTest passed.\n";
