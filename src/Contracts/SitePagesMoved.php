<?php

declare(strict_types=1);

namespace Larena\Storage\Contracts;

/**
 * What a branch of site pages had where it stood before its place changed, for whoever follows its pages
 * (SitePageMovesObserver), at once or later: the innermost space, and the files kept for that space which the
 * published pages of the branch linked to there, each with those pages. Read before the new place is written, so
 * nothing published afterwards is in it.
 */
final readonly class SitePagesMoved
{
    /**
     * @param string $space the scope of the space
     * @param array<string, list<string>> $files the pages of the branch by the file they linked, by its public id
     */
    public function __construct(public string $space, public array $files)
    {
    }

    /**
     * The same in parts of at most $links links each, all of them together: a file many pages link is in several parts.
     *
     * @return list<self>
     */
    public function parts(int $links): array
    {
        $parts = [];
        $part = [];
        $left = max(1, $links);
        foreach ($this->files as $file => $pages) {
            while ($pages !== []) {
                $part[$file] = array_splice($pages, 0, $left);
                $left -= count($part[$file]);
                if ($left === 0) {
                    $parts[] = new self($this->space, $part);
                    $part = [];
                    $left = max(1, $links);
                }
            }
        }

        return $part === [] ? $parts : [...$parts, new self($this->space, $part)];
    }

    /** @return array{space: string, files: array<string, list<string>>} */
    public function toArray(): array
    {
        return ['space' => $this->space, 'files' => $this->files];
    }

    /** What toArray() gave; null for anything else. */
    public static function from(mixed $given): ?self
    {
        $space = is_array($given) ? ($given['space'] ?? null) : null;
        $files = is_array($given) ? ($given['files'] ?? null) : null;
        if (!is_string($space) || $space === '' || !is_array($files)) {
            return null;
        }
        $kept = [];
        foreach ($files as $file => $pages) {
            if (is_string($file) && is_array($pages)) {
                $kept[$file] = array_values(array_filter($pages, 'is_string'));
            }
        }

        return new self($space, $kept);
    }
}
