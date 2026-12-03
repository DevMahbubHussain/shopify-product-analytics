<?php

declare(strict_types=1);

namespace App\Listeners;

use App\Events\TenantPurgeRequested;
use App\Mcp\Support\McpOAuthGrantRevoker;

final class PurgeMcpOAuthOnTenantPurge
{
    public function __construct(private readonly McpOAuthGrantRevoker $grantRevoker) {}

    public function handle(TenantPurgeRequested $event): void
    {
        $this->grantRevoker->purgeForShop($event->shopId);
    }
}
