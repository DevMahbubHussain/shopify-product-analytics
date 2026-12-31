<?php

declare(strict_types=1);

namespace App\Http\Requests\Internal;

use App\Data\Mcp\McpOAuthDecisionData;

final class McpOAuthDecisionRequest extends IngestionRequest
{
    protected function prepareForValidation(): void
    {
        $this->merge(['shop_domain' => $this->shopDomain()]);
    }

    /**
     * @return array<string, list<string>>
     */
    public function rules(): array
    {
        return [
            'shop_domain' => ['required', 'string', 'max:255'],
            'pending_id' => ['required', 'string', 'uuid'],
            'staff_ref' => ['required', 'string', 'max:64'],
        ];
    }

    public function toDto(): McpOAuthDecisionData
    {
        /** @var array{shop_domain: string, pending_id: string, staff_ref: string} $data */
        $data = $this->validated();

        return McpOAuthDecisionData::fromArray($data);
    }
}
