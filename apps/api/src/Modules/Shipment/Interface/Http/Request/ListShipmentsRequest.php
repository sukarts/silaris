<?php

declare(strict_types=1);

namespace Silaris\Modules\Shipment\Interface\Http\Request;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class ListShipmentsRequest extends FormRequest
{
    /** Les drapeaux arrivent en texte dans l'URL (« true », « 0 ») ; la règle boolean n'accepte que 0/1. */
    protected function prepareForValidation(): void
    {
        $filter = (array) $this->input('filter', []);
        foreach (['open', 'closed', 'delayed'] as $flag) {
            if (isset($filter[$flag]) && is_string($filter[$flag])) {
                $filter[$flag] = filter_var($filter[$flag], FILTER_VALIDATE_BOOL, FILTER_NULL_ON_FAILURE) ?? $filter[$flag];
            }
        }
        $this->merge(['filter' => $filter]);
    }

    public function rules(): array
    {
        return [
            'filter.status' => ['sometimes', 'array'],
            'filter.status.*' => ['string', 'max:64'],
            'filter.mode' => ['sometimes', 'array'],
            'filter.mode.*' => [Rule::in(['sea_fcl', 'sea_lcl', 'air', 'road', 'multimodal'])],
            'filter.direction' => ['sometimes', Rule::in(['import', 'export', 'transit'])],
            'filter.client_id' => ['sometimes', 'uuid'],
            'filter.agent_id' => ['sometimes', 'uuid'],
            'filter.delayed' => ['sometimes', 'boolean'],
            'filter.open' => ['sometimes', 'boolean'],
            'filter.closed' => ['sometimes', 'boolean'],
            'filter.search' => ['sometimes', 'string', 'max:100'],
            'sort' => ['sometimes', Rule::in(['eta', '-eta', 'etd', '-etd', 'reference', '-reference', 'closed_at', '-closed_at'])],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
            'cursor' => ['sometimes', 'string'],
        ];
    }
}
