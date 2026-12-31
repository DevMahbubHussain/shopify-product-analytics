<?php

declare(strict_types=1);

namespace App\Data\Mcp;

final readonly class McpOAuthDecisionData
{
    public function __construct(
        public string $shopDomain,
        public string $pendingId,
        public string $staffRef,
    ) {}

    /**
     * @param  array{shop_domain: string, pending_id: string, staff_ref: string}  $data
     */
    public static function fromArray(array $data): self
    {
        return new self(
            shopDomain: $data['shop_domain'],
            pendingId: $data['pending_id'],
            staffRef: $data['staff_ref'],
        );
    }
}
