<?php

declare(strict_types=1);

namespace Larena\Storage\Contracts;

/**
 * Who gets the files of what is published, for an application that gives some files to some readers only. Optional: without
 * it a publication says nothing of its files. It only reads and changes nobody's access.
 */
interface PublicationFileReach
{
    /**
     * The records of a site, each at the revision and in the language it goes out with, whose files fewer people get than
     * read the record. A record with no such file is not among the answers; one named in several languages is one answer.
     *
     * @param string $actor whoever publishes: a space they do not read is not named to them
     * @param list<array{schema_id: string, record_id: string, locale: string, revision: int}> $records
     * @return list<array{files: int, guests: bool, nobody: int, spaces: int, space: string|null}> how many such files; whether
     *     guests read the record; how many of the files no reader of the site gets; in how many places the files are kept and,
     *     for one place, its name
     */
    public function outOfReach(string $actor, string $site, array $records): array;
}
