<?php

declare(strict_types=1);

namespace Larena\Storage\Admin;

use Larena\Admin\Runtime\AdminRecordPanel;

/**
 * What the record form sent as a change of a stored record. A browser sends nothing for an unticked box or an empty
 * multiple choice, and a write keeps a field it does not name ({@see StorageSectionGateway}); so the form names the
 * fields it showed itself (`field_keys_json`, AdminRecordPanelPresenter), and one of them that came without a value is
 * emptied by name. A field the form did not show (a page's document) is not named and stays.
 */
final readonly class StorageRecordForm
{
    /**
     * @param callable(string): mixed $input reads one request input by name
     * @return array<string, mixed>|null the fields the form showed, null for an emptied one; null when it is not the record form
     */
    public static function changes(callable $input): ?array
    {
        $values = AdminRecordPanel::submittedValues($input);
        if ($values === null) {
            return null;
        }
        $shown = [];
        // submittedValues() has checked the list.
        foreach ((array) json_decode((string) $input('field_keys_json'), true) as $field) {
            $shown[(string) $field['key']] = null;
        }

        return array_replace($shown, $values);
    }
}
