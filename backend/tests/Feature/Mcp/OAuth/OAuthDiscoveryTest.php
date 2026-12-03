<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

describe(
    'OAuth 2.1 Metadata & Dynamic Discovery (RFC 9728 & RFC 8414)', function (): void {
        it(
            'returns RFC 9728 protected resource metadata at /.well-known/oauth-protected-resource', function (): void {
                $response = $this->getJson('/.well-known/oauth-protected-resource');

                $response->assertOk()
                    ->assertHeader('Content-Type', 'application/json')
                    ->assertJsonStructure(
                        [
                            'resource',
                            'authorization_servers',
                            'scopes_supported',
                        ]
                    );

                $data = $response->json();
                expect($data['authorization_servers'])->toBeArray()->not->toBeEmpty()
                    ->and($data['scopes_supported'])->toContain('mcp:use');
            }
        );

        it(
            'returns RFC 9728 nested protected resource metadata for specific resource paths', function (): void {
                $response = $this->getJson('/.well-known/oauth-protected-resource/mcp');

                $response->assertOk()
                    ->assertHeader('Content-Type', 'application/json')
                    ->assertJsonPath('resource', url('/mcp'))
                    ->assertJsonPath('scopes_supported', ['mcp:use']);
            }
        );

        it(
            'returns RFC 8414 authorization server metadata at /.well-known/oauth-authorization-server', function (): void {
                $response = $this->getJson('/.well-known/oauth-authorization-server');

                $response->assertOk()
                    ->assertHeader('Content-Type', 'application/json')
                    ->assertJsonStructure(
                        [
                            'issuer',
                            'authorization_endpoint',
                            'token_endpoint',
                            'registration_endpoint',
                            'response_types_supported',
                            'code_challenge_methods_supported',
                            'scopes_supported',
                            'grant_types_supported',
                        ]
                    );

                $data = $response->json();
                expect($data['code_challenge_methods_supported'])->toContain('S256')
                    ->and($data['response_types_supported'])->toContain('code')
                    ->and($data['grant_types_supported'])->toContain('authorization_code')
                    ->and($data['scopes_supported'])->toContain('mcp:use')
                    ->and($data['authorization_endpoint'])->toContain('/oauth/authorize')
                    ->and($data['token_endpoint'])->toContain('/oauth/token');
            }
        );

        it(
            'exposes dynamic client registration endpoint at /oauth/register', function (): void {
                $response = $this->postJson('/oauth/register', []);

                // Endpoint exists and executes registration validation (422 for empty body)
                expect($response->status())->toBeIn([400, 422]);
            }
        );
    }
);
