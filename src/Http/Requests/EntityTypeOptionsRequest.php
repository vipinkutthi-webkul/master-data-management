<?php

namespace Webkul\MasterDataManagement\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * The query of an entity type dropdown: the screen it is on (`for`), a search term and the page.
 */
class EntityTypeOptionsRequest extends FormRequest
{
    /**
     * The permissions that open each screen's dropdown; any one of them is enough.
     */
    protected const array PERMISSIONS = [
        'crosswalk' => ['masterdata.crosswalk'],
        'matching'  => ['masterdata.matching.create'],
        'access'    => ['masterdata.access'],
        'webhooks'  => ['configuration.webhook'],
        'catalog'   => ['catalog.attributes.create', 'catalog.attributes.edit'],
    ];

    public function authorize(): bool
    {
        $for = $this->input('for');
        $permissions = is_string($for) ? (self::PERMISSIONS[$for] ?? []) : [];

        return array_any($permissions, fn (string $permission): bool => bouncer()->hasPermission($permission));
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'for'   => ['required', Rule::in(array_keys(self::PERMISSIONS))],
            'query' => ['nullable', 'string', 'max:255'],
            'page'  => ['nullable', 'integer', 'min:1'],
        ];
    }
}
