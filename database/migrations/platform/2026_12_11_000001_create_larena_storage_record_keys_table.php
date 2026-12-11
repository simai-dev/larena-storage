<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The keys of the records (larena-specs docs/architecture/storage-write-rules-in-schema-design-2026-12-08.md §5).
 *
 * A schema's rule «one record holds a value» (`unique`, `uniques`) or «at most one main record in a group» (`primary`)
 * is kept by a row per record and rule under a unique index of the database: of two writes at once one gets its row in,
 * the other is refused. The key is the sha256 of the rule's values, so a long value fits the index; the value itself is
 * not kept. Written in the transaction of the record's version (RecordWriteRules), rebuilt when a rule is switched on.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('larena_storage_record_keys')) {
            Schema::create('larena_storage_record_keys', static function (Blueprint $table): void {
                $table->string('schema_id', 120);
                $table->string('rule_key', 64);
                $table->char('key_hash', 64);
                $table->string('record_id', 39);

                $table->primary(['schema_id', 'rule_key', 'key_hash'], 'storage_record_keys_pk');
                $table->index(['schema_id', 'record_id'], 'storage_record_keys_record_idx');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('larena_storage_record_keys');
    }
};
