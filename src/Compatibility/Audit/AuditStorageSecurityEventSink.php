<?php

declare(strict_types=1);

namespace Larena\Storage\Compatibility\Audit;

use InvalidArgumentException;
use Larena\Audit\Contracts\AuditEvent;
use Larena\Audit\Contracts\AuditEventDescriptor;
use Larena\Audit\Runtime\AuditEventPipeline;
use Larena\Storage\Audit\LocalizedValueAuditEventDescriptor;
use Larena\Storage\Audit\StorageEncryptionAuditEventDescriptor;
use Larena\Storage\Audit\PublicationAuditEventDescriptor;
use Larena\Storage\Audit\RelationAuditEventDescriptor;
use Larena\Storage\Audit\StorageSchemaMigrationAuditEventDescriptor;
use Larena\Storage\Audit\StorageSitePackAuditEventDescriptor;
use Larena\Storage\Audit\StorageVersionAuditEventDescriptor;
use Larena\Storage\Audit\StructureRoleAuditEventDescriptor;
use Larena\Storage\Contracts\StorageSecurityEvent;
use Larena\Storage\Contracts\StorageSecurityEventsTogether;

final readonly class AuditStorageSecurityEventSink implements StorageSecurityEventsTogether
{
    private function __construct(private AuditEventPipeline $audit)
    {
    }

    public static function fromObject(object $audit): self
    {
        if (!$audit instanceof AuditEventPipeline) {
            throw new InvalidArgumentException('storage_security_event_sink_invalid');
        }

        return new self($audit);
    }

    public function emit(StorageSecurityEvent $event): void
    {
        $this->audit->route(...self::described($event));
    }

    public function emitAll(array $events): void
    {
        $this->audit->routeAll(array_map(self::described(...), $events));
    }

    /** @return array{0: AuditEventDescriptor, 1: AuditEvent} */
    private static function described(StorageSecurityEvent $event): array
    {
        $descriptor = match ($event->stream) {
            'schema_migration' => new StorageSchemaMigrationAuditEventDescriptor($event->type),
            'publication' => new PublicationAuditEventDescriptor($event->type),
            'locale' => new LocalizedValueAuditEventDescriptor($event->type),
            'relation' => new RelationAuditEventDescriptor($event->type),
            'role' => new StructureRoleAuditEventDescriptor($event->type),
            'sitepack' => new StorageSitePackAuditEventDescriptor($event->type),
            'encryption' => new StorageEncryptionAuditEventDescriptor($event->type),
            default => new StorageVersionAuditEventDescriptor($event->type),
        };

        return [$descriptor, AuditEvent::create(
            sourcePackage: $descriptor->sourcePackage(),
            category: $descriptor->category(),
            type: $descriptor->type(),
            actor: $event->actor,
            subject: $event->subject,
            severity: $descriptor->severity(),
            retentionClass: $descriptor->retentionClass(),
            correlationId: $event->correlationId,
            payload: $event->payload,
        )];
    }
}
