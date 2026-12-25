<?php

declare(strict_types=1);

namespace Larena\Storage\Enums;

/** Whether the access to the files of pages follows the place the pages stand in now. */
enum SitePageFilesAccess: string
{
    case Current = 'current';
    /** Not yet: it is tried again without a person. */
    case Later = 'later';
    /** Not updated, and nobody tries again: a person runs the command. */
    case NotUpdated = 'not_updated';

    public function worse(self $other): self
    {
        $order = [self::Current->value => 0, self::Later->value => 1, self::NotUpdated->value => 2];

        return $order[$other->value] > $order[$this->value] ? $other : $this;
    }
}
