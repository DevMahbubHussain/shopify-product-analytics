<?php

declare(strict_types=1);

namespace App\Mcp\Exceptions;

use Illuminate\Contracts\Debug\ShouldntReport;
use Illuminate\Http\JsonResponse;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;

/**
 * Expected merchant-facing outcomes, rendered as 4xx and never logged as errors.
 */
final class McpOAuthDecisionException extends RuntimeException implements ShouldntReport
{
    private function __construct(
        private readonly string $errorCode,
        string $description,
        private readonly int $status,
    ) {
        parent::__construct($description);
    }

    /** Unknown, malformed, or bound to another shop: existence is never revealed. */
    public static function notFound(): self
    {
        return new self('not_found', 'Authorization request not found.', Response::HTTP_NOT_FOUND);
    }

    public static function expired(): self
    {
        return new self('expired', 'Authorization request has expired. Start the connection again from the client.', Response::HTTP_GONE);
    }

    public static function alreadyDecided(): self
    {
        return new self('already_decided', 'Authorization request has already been decided.', Response::HTTP_CONFLICT);
    }

    public static function entitlementDenied(): self
    {
        return new self('entitlement_denied', 'The current subscription plan does not allow AI & MCP integrations. Upgrade to Pro to connect AI clients.', Response::HTTP_FORBIDDEN);
    }

    public static function consentRequired(): self
    {
        return new self('consent_required', 'Cannot approve connections without active merchant data-sharing authorization.', Response::HTTP_FORBIDDEN);
    }

    public static function clientRevoked(): self
    {
        return new self('client_revoked', 'The requesting client is no longer registered.', Response::HTTP_CONFLICT);
    }

    public static function resourceMismatch(): self
    {
        return new self('resource_mismatch', 'The requested resource no longer matches this MCP server.', Response::HTTP_CONFLICT);
    }

    public function errorCode(): string
    {
        return $this->errorCode;
    }

    public function status(): int
    {
        return $this->status;
    }

    public function render(): JsonResponse
    {
        return new JsonResponse([
            'error' => $this->errorCode,
            'error_description' => $this->getMessage(),
        ], $this->status);
    }
}
