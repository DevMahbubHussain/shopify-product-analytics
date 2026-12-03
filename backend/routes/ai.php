<?php

declare(strict_types=1);

use App\Http\Controllers\Mcp\OAuthAuthorizeController;
use App\Http\Controllers\Mcp\OAuthCompleteController;
use App\Mcp\Servers\AnalyticsServer;
use Illuminate\Support\Facades\Route;
use Laravel\Mcp\Facades\Mcp;
use Laravel\Passport\Http\Controllers\AccessTokenController;

Mcp::web('/mcp', AnalyticsServer::class)
    ->middleware(
        [
            'mcp.audit',
            'mcp.auth',
            'mcp.tenant',
            'mcp.consent',
            'mcp.entitlement',
            'throttle:mcp',
        ]
    );

Route::middleware('throttle:mcp-oauth')->group(function (): void {
    Mcp::oauthRoutes();

    Route::post('/oauth/token', [AccessTokenController::class, 'issueToken'])
        ->name('passport.token');

    Route::middleware('web')->group(function (): void {
        Route::get('/oauth/authorize', [OAuthAuthorizeController::class, 'show'])
            ->name('passport.authorizations.authorize');
        Route::post('/oauth/authorize', [OAuthAuthorizeController::class, 'submit'])
            ->name('passport.authorizations.approve');
        Route::get('/oauth/authorize/complete', OAuthCompleteController::class)
            ->name('mcp.oauth.complete');
    });
});
