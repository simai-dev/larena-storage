<?php

declare(strict_types=1);

namespace Larena\Storage\Runtime;

use Closure;
use Illuminate\Contracts\Translation\Translator;
use Larena\Storage\Contracts\PublicationFileReach;
use Throwable;

/**
 * What a person is told once pages or records are published, or given a time: how many files in them fewer people get than
 * read the page (PublicationFileReach). Said beside the publication, never instead of it: when it cannot be found out,
 * nothing is said and the failure is reported.
 */
final readonly class PublicationFileWords
{
    private const WORDS = 'larena-storage::admin.section.publication_files.';

    /**
     * @param Closure(): ?PublicationFileReach $reach null where the application tells nothing of its files
     * @param (Closure(Throwable): void)|null $failed
     */
    public function __construct(private Closure $reach, private Translator $translator, private ?Closure $failed = null)
    {
    }

    /**
     * The sentences about what has just gone out, '' when there is nothing to say: for one record its files, for several
     * the number of those with such files.
     *
     * @param list<array<string, mixed>>|(Closure(): list<array<string, mixed>>) $records each with `schema_id`,
     *     `record_id`, `site`, `locale` and `revision`; a closure is asked only where there is somebody to ask
     */
    public function of(string $actor, array|Closure $records): string
    {
        try {
            $reach = $records === [] ? null : ($this->reach)();
            if ($reach === null) {
                return '';
            }
            $records = $records instanceof Closure ? $records() : $records;
            $sites = $named = [];
            foreach ($records as $record) {
                $sites[(string) $record['site']][] = ['schema_id' => (string) $record['schema_id'], 'record_id' => (string) $record['record_id'],
                    'locale' => (string) $record['locale'], 'revision' => (int) $record['revision']];
                $named[$record['schema_id']."\n".$record['record_id']] = true;
            }
            $found = [];
            foreach ($sites as $site => $of) {
                $found = [...$found, ...$reach->outOfReach($actor, (string) $site, $of)];
            }

            return match (true) {
                $found === [] => '',
                count($named) > 1 => $this->word('pages', count($found)),
                default => $this->one($found[0]),
            };
        } catch (Throwable $failure) {
            if ($this->failed !== null) {
                ($this->failed)($failure);
            }

            return '';
        }
    }

    /** The publication's own words with the ones about its files after them. */
    public static function after(string $said, ?string $files): string
    {
        return trim($said.' '.($files ?? ''));
    }

    /** @param array{files: int, guests: bool, nobody: int, spaces: int, space: string|null} $found */
    private function one(array $found): string
    {
        $count = $found['files'];
        $nobody = $found['nobody'] === $count;
        $who = $this->word(match (true) {
            $found['guests'] => 'guests',
            $nobody => 'readers',
            default => 'some',
        }, $count);

        return match (true) {
            $nobody => $who.' '.$this->word('nobody', $count),
            // Some are kept for a space, some are given to nobody: no one reason is true of them all.
            $found['nobody'] > 0 => $who,
            $found['spaces'] > 1 => $who.' '.$this->word('in_several', $count),
            $found['space'] !== null => $who.' '.$this->word('in_named', $count, ['name' => $found['space']]),
            default => $who.' '.$this->word('in_one', $count),
        };
    }

    /** @param array<string, string> $replace */
    private function word(string $key, int $count, array $replace = []): string
    {
        return $this->translator->choice(self::WORDS.$key, $count, $replace + ['count' => (string) $count]);
    }
}
