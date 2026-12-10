<?php

namespace Webkul\MasterDataManagement\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/**
 * The query of the webhook form's source system dropdown: a search term and the page.
 */
class SourceCodeOptionsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return bouncer()->hasPermission('configuration.webhook');
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'query' => ['nullable', 'string', 'max:255'],
            'page'  => ['nullable', 'integer', 'min:1'],
        ];
    }
}
