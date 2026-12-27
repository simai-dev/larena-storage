<?php

declare(strict_types=1);

namespace Larena\Storage\Contracts;

use Larena\Storage\Exceptions\PublicationRejected;

/** An index that takes several publications of one storage and scope together, each as publicationWritten() takes it. */
interface PublicationIndexTogether extends PublicationIndex
{
    /**
     * @param list<PublicationState> $states of one storage and scope
     * @throws PublicationRejected
     */
    public function publicationsWritten(array $states): void;
}
