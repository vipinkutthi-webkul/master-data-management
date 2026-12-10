<?php

namespace Webkul\MasterDataManagement\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class RecordRetireRequest extends FormRequest
{
    /**
     * The `return_to` value of a grid row action, which stays on the grid instead of opening the record.
     */
    public const string RETURN_TO_GRID = 'grid';

    public function authorize(): bool
    {
        return bouncer()->hasPermission('masterdata.records.delete');
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'revision'  => ['required', 'integer', 'min:1'],
            'return_to' => ['nullable', 'string', 'in:'.self::RETURN_TO_GRID],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return [
            'revision' => trans('masterdata::app.hierarchy.revision'),
        ];
    }
}
