<?php

declare(strict_types=1);

use App\Models\McpOAuthPendingAuthorization;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;

it('schedules daily pruning of expired OAuth pending authorizations', function (): void {
    $events = collect(app(Schedule::class)->events())
        ->filter(static fn (Event $event): bool => str_contains((string) $event->command, 'model:prune')
            && str_contains((string) $event->command, McpOAuthPendingAuthorization::class));

    expect($events)->toHaveCount(1)
        ->and($events->first()->expression)->toBe('0 0 * * *');
});

it('schedules a daily purge of revoked and long-expired Passport tokens and codes', function (): void {
    $events = collect(app(Schedule::class)->events())
        ->filter(static fn (Event $event): bool => str_contains((string) $event->command, 'passport:purge'));

    expect($events)->toHaveCount(1)
        ->and($events->first()->expression)->toBe('0 0 * * *')
        ->and((string) $events->first()->command)->not->toContain('--revoked')
        ->and((string) $events->first()->command)->not->toContain('--expired');
});
