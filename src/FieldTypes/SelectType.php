<?php

namespace Webkul\MasterDataManagement\FieldTypes;

use Closure;
use Illuminate\Support\Str;
use Webkul\MasterDataManagement\Contracts\CodeLookup;
use Webkul\MasterDataManagement\Models\Field;

class SelectType extends AbstractFieldType
{
    public function __construct(protected CodeLookup $codeLookup) {}

    /**
     * {@inheritdoc}
     */
    public function code(): string
    {
        return 'select';
    }

    /**
     * {@inheritdoc}
     */
    public function rules(Field $field, ?array $storedValues = null): array
    {
        return ['bail', 'string', $this->codeRule($field, $storedValues)];
    }

    /**
     * {@inheritdoc}
     */
    public function cast(mixed $raw, Field $field): mixed
    {
        return is_string($raw) && $raw !== '' ? $raw : null;
    }

    /**
     * A rule that fails unless every code of the value is in the field's code list, or is already stored under the
     * same key of the given values, so a code retired since does not block saving the record.
     */
    protected function codeRule(Field $field, ?array $storedValues = null): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail) use ($field, $storedValues): void {
            $stored = (array) data_get($storedValues, Str::after($attribute, 'values.'));

            foreach ((array) $value as $code) {
                if (! in_array($code, $stored, true) && ! $this->isValidCode($field, $code)) {
                    $fail('masterdata::app.fields.validation.invalid-code')->translate();

                    return;
                }
            }
        };
    }

    /**
     * Whether the code is a string in the field's code list.
     */
    protected function isValidCode(Field $field, mixed $code): bool
    {
        return is_string($code)
            && $field->code_list_id !== null
            && $this->codeLookup->isValid($field->code_list_id, $code);
    }
}
