<?php

declare(strict_types=1);

namespace Larena\Storage\Admin;

use Closure;
use Illuminate\Cache\RateLimiter;

/**
 * How much the page editor takes through its picture route (security review of T-041: an author could fill the disk).
 * Two limits, from larena-admin.storage_section.document_media:
 *
 * - `uploads_per_minute` per person (Laravel's RateLimiter, a key per actor): a picture past it is answered
 *   `unavailable` with the seconds to wait (`storage_document_media_rate_limited`, HTTP 429). Every upload the person
 *   may make counts, a refused kind too.
 * - `space_quota_bytes` per space: the bytes of every file kept for the space (larena_files.access_scope_ref, the trash
 *   too — a file there still lies on the disk) and the new one stay within it, else the picture is refused `too-large`
 *   (`storage_document_media_quota_exceeded`, HTTP 413). Per space, not per person: a space's members share one disk
 *   allowance, so adding authors adds no room. A page in no space is added to by whoever holds filesystem.file.attach
 *   on the whole site, and is not counted here.
 *
 * The size of one file is the safe file service's own limit (larena-filesystem.max_bytes, 20 MB by default). A limit of
 * 0 is off.
 */
final readonly class DocumentMediaLimits
{
    public const RATE_LIMITED = 'storage_document_media_rate_limited';

    public const QUOTA_EXCEEDED = 'storage_document_media_quota_exceeded';

    public const UPLOADS_PER_MINUTE = 30;

    public const SPACE_QUOTA_BYTES = 500 * 1024 * 1024;

    private const KEY = 'larena-storage:document-media:';

    /** @param (Closure(string): int)|null $spaceBytes the bytes of the files kept for a space now */
    public function __construct(
        private ?RateLimiter $limiter,
        private ?Closure $spaceBytes,
        private int $uploadsPerMinute = self::UPLOADS_PER_MINUTE,
        private int $spaceQuotaBytes = self::SPACE_QUOTA_BYTES,
    ) {
    }

    /** From larena-admin.storage_section.document_media; a value that is no whole number keeps the default. */
    public static function fromConfig(mixed $config, ?RateLimiter $limiter, ?Closure $spaceBytes): self
    {
        $config = is_array($config) ? $config : [];

        return new self(
            $limiter,
            $spaceBytes,
            is_int($config['uploads_per_minute'] ?? null) ? $config['uploads_per_minute'] : self::UPLOADS_PER_MINUTE,
            is_int($config['space_quota_bytes'] ?? null) ? $config['space_quota_bytes'] : self::SPACE_QUOTA_BYTES,
        );
    }

    /** Counts one upload of the person: null while within the limit, else the seconds before the next one is taken. */
    public function throttled(string $actor): ?int
    {
        if ($this->limiter === null || $this->uploadsPerMinute < 1) {
            return null;
        }
        $key = self::KEY . hash('sha256', $actor);
        if ($this->limiter->tooManyAttempts($key, $this->uploadsPerMinute)) {
            return max(1, $this->limiter->availableIn($key));
        }
        $this->limiter->hit($key, 60);

        return null;
    }

    /** Whether a file of these bytes kept for the space would take it past its quota; a page in no space: never. */
    public function overQuota(?string $space, int $bytes): bool
    {
        if ($space === null || $this->spaceBytes === null || $this->spaceQuotaBytes < 1) {
            return false;
        }

        return ($this->spaceBytes)($space) + max(0, $bytes) > $this->spaceQuotaBytes;
    }
}
