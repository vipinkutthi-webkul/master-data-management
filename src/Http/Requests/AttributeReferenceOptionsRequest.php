<?php

namespace Webkul\MasterDataManagement\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class AttributeReferenceOptionsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, array<int, string>>
     */
    public function rules(): array
    {
        return [
            'query'                => ['nullable', 'string', 'max:255'],
            'page'                 => ['nullable', 'integer', 'min:1'],
            'identifiers'          => ['nullable', 'array'],
            'identifiers.values'   => ['nullable', 'array', 'max:50'],
            'identifiers.values.*' => ['string', 'max:255'],
        ];
    }
}
