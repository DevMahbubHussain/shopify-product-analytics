<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Carbon\CarbonInterval;
use Laravel\Passport\Passport;

it('issues short-lived access tokens and bounded refresh tokens', function (): void {
    expect(CarbonInterval::instance(Passport::tokensExpireIn())->totalSeconds)->toEqual(3600)
        ->and(CarbonInterval::instance(Passport::refreshTokensExpireIn())->totalDays)->toEqual(30);
});

it('issues access tokens that expire one hour after creation', function (): void {
    $issuedAt = CarbonImmutable::parse('2026-12-03 10:00:00', 'UTC');

    expect($issuedAt->add(Passport::tokensExpireIn())->equalTo($issuedAt->addHour()))->toBeTrue();
});
