<?php

declare(strict_types=1);

namespace App\Http\Controllers\Internal;

use App\Http\Controllers\Internal\Concerns\ResolvesTenantShop;
use App\Http\Requests\Internal\McpOAuthDecisionRequest;
use App\Http\Resources\Mcp\McpOAuthPendingResource;
use App\Mcp\Support\McpOAuthApprovalService;
use App\Models\McpOAuthPendingAuthorization;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class McpOAuthApprovalController
{
    use ResolvesTenantShop;

    public function __construct(
        private readonly McpOAuthApprovalService $approvals,
    ) {}

    public function show(Request $request, string $id): JsonResponse
    {
        $shop = $this->resolveShop($request);
        $pending = $this->approvals->pending($shop, $id);

        return new JsonResponse((new McpOAuthPendingResource(
            $pending,
            $this->approvals->planAllowsMcp($shop),
            $this->approvals->hasConsent($shop),
        ))->resolve($request));
    }

    public function approve(McpOAuthDecisionRequest $request): JsonResponse
    {
        return $this->completion($this->approvals->approve($this->resolveShop($request), $request->toDto()));
    }

    public function deny(McpOAuthDecisionRequest $request): JsonResponse
    {
        return $this->completion($this->approvals->deny($this->resolveShop($request), $request->toDto()));
    }

    /**
     * The merchant's browser follows this URL, so it is built from the public issuer, never the S2S request host.
     * The completion token reaches only the approving Admin session; completion requires it plus the browser binding.
     */
    private function completion(McpOAuthPendingAuthorization $pending): JsonResponse
    {
        $base = rtrim((string) (config('mcp.authorization_server') ?: config('app.url')), '/');

        return new JsonResponse([
            'complete_url' => $base.'/oauth/authorize/complete?'.http_build_query([
                'request' => $pending->id,
                'token' => $pending->completion_token,
            ]),
        ]);
    }
}
