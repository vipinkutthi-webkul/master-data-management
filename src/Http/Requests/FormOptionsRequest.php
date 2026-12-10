<?php

namespace Webkul\MasterDataManagement\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * The query of a form dropdown of admins, roles or parent types: which one (`for`), a search term, the page and the
 * entity type a parent list leaves out.
 */
class FormOptionsRequest extends FormRequest
{
    /**
     * The permissions that open each dropdown; any one of them is enough.
     */
    protected const array PERMISSIONS = [
        'owner'       => [EntityTypeRequest::GOVERNANCE_ACL],
        'parents'     => ['masterdata.entity_types.create', 'masterdata.entity_types.edit'],
        'access-user' => ['masterdata.access.create', 'masterdata.access.edit'],
        'access-role' => ['masterdata.access.create', 'masterdata.access.edit'],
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
            'for'    => ['required', Rule::in(array_keys(self::PERMISSIONS))],
            'query'  => ['nullable', 'string', 'max:255'],
            'page'   => ['nullable', 'integer', 'min:1'],
            'except' => ['nullable', 'integer'],
        ];
    }
}
