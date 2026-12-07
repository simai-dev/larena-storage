<?php

declare(strict_types=1);

namespace Larena\Storage\Contracts;

/**
 * «Проверять перед публикацией», a site's own choice (owner decision 2026-12-07, journal 68): while it is on, a save
 * of anyone stays a draft until it is published from «Изменения к публикации». The admin answers it from the site's
 * settings; without it bound a save of whoever may publish goes out at once.
 */
interface PublicationReview
{
    public function reviewFirst(string $site): bool;
}
