<?php

declare(strict_types=1);

require_once __DIR__ . '/../../vendor/autoload.php';

use Larena\Storage\Runtime\RecordWriteRules;
use Larena\Storage\SitePage\SitePageSpaces;

// Who writes the tables of records. A write of a record asks one place, RecordWriteRules (an archived space takes no
// write, an archived record takes no change but its restore), at the four writers and at the SitePack import's own
// tree edge; RecordWriteRules is the only one that asks SitePageSpaces::whyNotWritable(). The maintenance paths do not
// ask it (coordinator decision 2026-12-08): they change how the values are kept or take back what a run has written,
// and an archived space's records are converted, re-encrypted and rolled back with everybody else's.
// Each of the three says so in the audit, with the archived spaces whose records it wrote (methodologist's check
// 2026-12-09): `storage.record.archived_space_maintained`, ArchivedSpaceMaintenance.
//
// The list is closed: a file that starts to write these tables, or one more write in a listed file, stops this test.
// Then either the write goes through one of the writers, or it asks the rule, or it is a decision recorded here.
//
// What this scan does not see: it finds writers by the text of the code — `->table(<a name it knows>)` and a write verb
// in one statement. A write through a table name built at run time (a variable, a concatenation, a name another class
// returns), raw SQL (`DB::statement`, `DB::insert`, `unprepared`) or a statement put together from pieces in another
// place passes it unnoticed. It is a ratchet against the ordinary new writer, not a proof that no other write exists.
$root = dirname(__DIR__, 2);
$tables = [
    'larena_storage_records',
    'larena_storage_record_versions',
    'larena_storage_record_relations',
    'larena_storage_publication_states',
    'larena_storage_localized_values',
];
// The constants other classes name these tables by.
$shared = [
    'DatabaseReadContracts::RECORDS_TABLE',
    'DatabaseReadContracts::VERSIONS_TABLE',
    'DatabasePublicationLifecycle::STATES_TABLE',
    'DatabaseRecordRelations::TABLE',
    'DatabaseLocalizedValues::TABLE',
];
$writes = ['insert', 'insertOrIgnore', 'insertUsing', 'insertGetId', 'update', 'updateOrInsert', 'upsert', 'delete', 'increment', 'decrement', 'truncate'];

/**
 * @param list<string> $tables
 * @param list<string> $shared
 * @return Closure(string): list<int> the line of every statement that writes one of the tables
 */
$scanner = static fn (array $tables, array $shared): Closure => static function (string $source) use ($tables, $shared, $writes): array {
    $own = [];
    if (preg_match_all("/const\\s+(?:string\\s+)?([A-Z_]+)\\s*=\\s*'(" . implode('|', $tables) . ")'/", $source, $matches) > 0) {
        $own = $matches[1];
    }
    $names = array_merge(
        array_map(static fn (string $table): string => "'" . $table, $tables),
        array_map(static fn (string $constant): string => 'self::' . $constant, $own),
        $shared,
    );
    $lines = [];
    $statement = '';
    $line = 0;
    foreach (PhpToken::tokenize($source) as $token) {
        if ($token->is([T_COMMENT, T_DOC_COMMENT])) {
            continue;
        }
        if ($token->is(T_STRING) && $token->text === 'table' && !str_contains($statement, '->table(')) {
            $line = $token->line;
        }
        if ($token->text !== ';') {
            $statement .= $token->text;
            continue;
        }
        $compact = (string) preg_replace('/\s+/', '', $statement);
        $statement = '';
        $at = strpos($compact, '->table(');
        if ($at === false || preg_match('/->(' . implode('|', $writes) . ')\(/', $compact) !== 1) {
            continue;
        }
        $argument = substr($compact, $at + 8, 80);
        foreach ($names as $name) {
            // The name, then the end of the name: `self::RECORDS` is not `self::RECORDS_LOG`.
            if (preg_match('/^' . preg_quote($name, '/') . "(?![A-Za-z_])/", $argument) === 1) {
                $lines[] = $line;
                break;
            }
        }
    }

    return $lines;
};
$found = $scanner($tables, $shared);
// The scanner itself.
assert($found("<?php \$db->table('larena_storage_records')->insert(\$rows);") === [1]);
assert($found("<?php class A { const RECORDS = 'larena_storage_records'; function f() {\n\$this->db->table(self::RECORDS)\n->where('a', 1)->delete(); } }") === [2]);
assert($found('<?php $db->table(DatabaseRecordRelations::TABLE)->where("a", 1)->update([]);') === [1]);
assert($found("<?php \$db->table('larena_storage_records')->where('a', 1)->get();") === []);
assert($found("<?php \$db->table('larena_storage_records_log')->insert([]);") === []);
assert($found("<?php // \$db->table('larena_storage_records')->insert([]);\n\$a = 1;") === []);

// The writers: each asks RecordWriteRules before it writes (tests/Integration/ArchivedSpaceWritesTest.php), so the number of
// their writes is not counted.
$asking = [
    'src/Runtime/VersionedStorage.php',
    'src/Runtime/DatabasePublicationLifecycle.php',
    'src/Runtime/DatabaseRecordRelations.php',
    'src/Runtime/DatabaseLocalizedValues.php',
];
// Past the rule, and how many writes each has. A new one is a decision, not a number to raise.
$pastTheRule = [
    // The schema migration: the records' values take the new shape of the schema.
    'src/SchemaEvolution/DatabaseStorageSchemaEvolution.php' => 2,
    // The fields' re-encryption: the same values, kept another way.
    'src/Encryption/StorageFieldEncryptionRunner.php' => 3,
    // The SitePack import: its tree edge asks the rule itself (one write of the six, StorageSitePackArchivedSpaceTest.php);
    // the rest takes back what a failed or cancelled run has written.
    'src/SitePack/StorageSitePackImporter.php' => 6,
    // The paths of a tree: its callers write the edge and have asked the rule; a repair writes what the edges already say.
    'src/Runtime/RelationTreePaths.php' => 2,
    // Not a site's path: the benchmark fills and clears the storages it makes for itself.
    'src/Benchmark/StorageBenchmark.php' => 6,
];

$seen = [];
foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root . '/src', FilesystemIterator::SKIP_DOTS)) as $file) {
    if (!$file instanceof SplFileInfo || $file->getExtension() !== 'php') {
        continue;
    }
    $lines = $found((string) file_get_contents($file->getPathname()));
    if ($lines !== []) {
        $seen[substr($file->getPathname(), strlen($root) + 1)] = $lines;
    }
}

$problems = [];
foreach ($seen as $relative => $lines) {
    if (in_array($relative, $asking, true)) {
        continue;
    }
    if (!isset($pastTheRule[$relative])) {
        $problems[] = $relative . ':' . implode(',', $lines) . ' writes the records past the four writers and is not listed';
    } elseif (count($lines) !== $pastTheRule[$relative]) {
        $problems[] = $relative . ':' . implode(',', $lines) . ' has ' . count($lines) . ' writes of the records, listed ' . $pastTheRule[$relative];
    }
}
foreach (array_merge($asking, array_keys($pastTheRule)) as $relative) {
    if (!isset($seen[$relative])) {
        $problems[] = $relative . ' is listed and writes no record: take it off the list';
    }
}
if ($problems !== []) {
    throw new RuntimeException("The list of who writes the records past RecordWriteRules is closed:\n" . implode("\n", $problems));
}

// The writers and the import do ask the guard, by its own type (no closure of their own), and the rule says who does
// not.
foreach ([...$asking, 'src/SitePack/StorageSitePackImporter.php'] as $relative) {
    $source = (string) file_get_contents($root . '/' . $relative);
    assert(preg_match('/RecordWriteRules \$rules\b/', $source) === 1 && str_contains($source, '$this->rules'), $relative . ' does not take RecordWriteRules');
    assert(!str_contains($source, 'Closure $whyNotWritable'), $relative . ' still takes the rule as a closure');
}
// An archived record takes no change: the record's version and its translations ask, in their transactions.
foreach (['src/Runtime/VersionedStorage.php', 'src/Runtime/DatabaseLocalizedValues.php'] as $relative) {
    assert(preg_match('/\$this->rules->(assertChangeable|whyNotChangeable)\(/', (string) file_get_contents($root . '/' . $relative)) === 1, $relative . ' does not ask about an archived record');
}
// Nobody but the guard asks the spaces' rule: every other `->whyNotWritable(` in src is the guard's.
$callers = [];
foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root . '/src', FilesystemIterator::SKIP_DOTS)) as $file) {
    if (!$file instanceof SplFileInfo || $file->getExtension() !== 'php') {
        continue;
    }
    $relative = substr($file->getPathname(), strlen($root) + 1);
    if ($relative === 'src/Runtime/RecordWriteRules.php') {
        continue;
    }
    $code = '';
    foreach (PhpToken::tokenize((string) file_get_contents($file->getPathname())) as $token) {
        if (!$token->is([T_COMMENT, T_DOC_COMMENT])) {
            $code .= $token->text;
        }
    }
    if (preg_match_all('/(\S{0,40})->whyNotWritable\(/', $code, $calls) > 0) {
        foreach ($calls[1] as $receiver) {
            if (preg_match('/rules\??\z/', $receiver) !== 1) {
                $callers[] = $relative . ': ' . $receiver . '->whyNotWritable(';
            }
        }
    }
}
if ($callers !== []) {
    throw new RuntimeException("SitePageSpaces::whyNotWritable() is asked past RecordWriteRules:\n" . implode("\n", $callers));
}
assert(str_contains((string) file_get_contents($root . '/src/Runtime/RecordWriteRules.php'), '->whyNotWritable('));
$rule = new ReflectionMethod(SitePageSpaces::class, 'whyNotWritable');
assert(str_contains((string) $rule->getDocComment(), 'tests/Unit/RecordTablesWritersTest.php'));
assert(str_contains((string) (new ReflectionClass(RecordWriteRules::class))->getDocComment(), 'tests/Unit/RecordTablesWritersTest.php'));

// The records' keys (a schema's unique and main-record rules, larena_storage_record_keys) are written by the guard alone,
// in the transaction of the record's version; a purge and a discarded SitePack import take them back with the records
// (VersionedStorage, StorageSitePackImporter: through RecordWriteRules::forgetKeys() and the importer's list of the
// records' tables).
$foundKeys = $scanner([RecordWriteRules::KEYS], ['RecordWriteRules::KEYS']);
assert($foundKeys("<?php \$db->table(RecordWriteRules::KEYS)->insert([]);") === [1]);
$keyWriters = [];
foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root . '/src', FilesystemIterator::SKIP_DOTS)) as $file) {
    if ($file instanceof SplFileInfo && $file->getExtension() === 'php' && ($lines = $foundKeys((string) file_get_contents($file->getPathname()))) !== []) {
        $keyWriters[substr($file->getPathname(), strlen($root) + 1)] = count($lines);
    }
}
if ($keyWriters !== ['src/Runtime/RecordWriteRules.php' => 5]) {
    throw new RuntimeException('The records\' keys are written past RecordWriteRules: ' . json_encode($keyWriters));
}
foreach (['src/Runtime/VersionedStorage.php' => 'RecordWriteRules::forgetKeys(', 'src/SitePack/StorageSitePackImporter.php' => 'RecordWriteRules::KEYS'] as $relative => $taken) {
    assert(str_contains((string) file_get_contents($root . '/' . $relative), $taken), $relative . ' does not take the keys back with the records');
}

echo "Storage record tables writers ok\n";
