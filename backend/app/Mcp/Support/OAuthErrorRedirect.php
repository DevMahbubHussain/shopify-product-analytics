<?php

declare(strict_types=1);

namespace App\Mcp\Support;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Laravel\Passport\Bridge\ClientRepository;
use League\OAuth2\Server\Exception\OAuthServerException;
use League\OAuth2\Server\RedirectUriValidators\RedirectUriValidator;
use League\OAuth2\Server\RequestTypes\AuthorizationRequestInterface;

/**
 * Authorization error responses per RFC 6749 §4.1.2.1 with the RFC 9207 issuer.
 */
final readonly class OAuthErrorRedirect
{
    public function __construct(
        private ClientRepository $clients,
    ) {}

    public function forAuthorizationRequest(AuthorizationRequestInterface $authRequest, string $error, string $description): RedirectResponse
    {
        return $this->build(self::redirectUriOf($authRequest), $error, $description, $authRequest->getState());
    }

    /**
     * Null unless the client is active and the redirect URI is registered: errors must never be sent to an unverified URI.
     */
    public function forRejectedRequest(Request $request, OAuthServerException $exception): ?RedirectResponse
    {
        if ($exception->getErrorType() === 'invalid_client') {
            return null;
        }

        $redirectUri = $this->verifiedRedirectUri($request->query('client_id'), $request->query('redirect_uri'));

        if ($redirectUri === null) {
            return null;
        }

        $state = $request->query('state');
        $error = $exception->getErrorType() === 'unsupported_grant_type' ? 'unsupported_response_type' : $exception->getErrorType();

        return $this->build($redirectUri, $error, $exception->getHint() ?? $exception->getMessage(), is_string($state) ? $state : null);
    }

    /**
     * RFC 9207 issuer: the same value the authorization-server metadata advertises.
     */
    public static function issuer(): string
    {
        return (string) (config('mcp.authorization_server') ?? url('/'));
    }

    public static function redirectUriOf(AuthorizationRequestInterface $authRequest): string
    {
        $redirectUri = $authRequest->getRedirectUri();

        if ($redirectUri !== null) {
            return $redirectUri;
        }

        $clientUris = Arr::wrap($authRequest->getClient()->getRedirectUri());

        return is_string($clientUris[0] ?? null) ? $clientUris[0] : '';
    }

    private function verifiedRedirectUri(mixed $clientId, mixed $redirectUri): ?string
    {
        $client = is_string($clientId) && $clientId !== '' ? $this->clients->getClientEntity($clientId) : null;

        if ($client === null) {
            return null;
        }

        if ($redirectUri === null) {
            $registered = Arr::wrap($client->getRedirectUri());

            return count($registered) === 1 && is_string($registered[0]) ? $registered[0] : null;
        }

        return is_string($redirectUri) && (new RedirectUriValidator($client->getRedirectUri()))->validateRedirectUri($redirectUri)
            ? $redirectUri
            : null;
    }

    private function build(string $redirectUri, string $error, string $description, ?string $state): RedirectResponse
    {
        $query = array_filter([
            'error' => $error,
            'error_description' => $description,
            'state' => $state,
            'iss' => self::issuer(),
        ], static fn (mixed $value): bool => is_string($value) && $value !== '');

        return redirect()->away($redirectUri.(str_contains($redirectUri, '?') ? '&' : '?').http_build_query($query));
    }
}
