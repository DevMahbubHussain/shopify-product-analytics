<?php

declare(strict_types=1);

namespace App\Mcp\Support;

use App\Models\McpOAuthGrant;
use App\Models\McpOAuthPendingAuthorization;
use App\Models\Shop;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\DB;
use Laravel\Passport\Passport;

final class McpOAuthGrantRevoker
{
    public function revoke(Shop $shop, string $grantId): bool
    {
        return DB::transaction(function () use ($shop, $grantId): bool {
            $grants = McpOAuthGrant::query()->where('shop_id', $shop->id)->whereKey($grantId);

            if ($this->markRevoked($grants->clone()->active(), CarbonImmutable::now()) === 0) {
                return false;
            }

            $this->revokeCredentials($grants->select('id'));

            return true;
        }, 5);
    }

    /**
     * Revokes every unrevoked grant of the shop, activated or not, and returns how many.
     */
    public function revokeAllForShop(string $shopId, CarbonImmutable $at): int
    {
        return DB::transaction(function () use ($shopId, $at): int {
            $revoked = $this->markRevoked(McpOAuthGrant::query()->where('shop_id', $shopId)->active(), $at);
            $this->revokeCredentials(McpOAuthGrant::query()->where('shop_id', $shopId)->select('id'));

            return $revoked;
        }, 5);
    }

    /**
     * Passport rows reference grants only by user_id, so the shop cascade does not remove them.
     */
    public function purgeForShop(string $shopId): void
    {
        DB::transaction(function () use ($shopId): void {
            $grantIds = McpOAuthGrant::query()->where('shop_id', $shopId)->select('id');

            Passport::refreshToken()->newQuery()->whereIn('access_token_id', $this->accessTokenIds($grantIds))->delete();
            Passport::token()->newQuery()->whereIn('user_id', $grantIds)->delete();
            Passport::authCode()->newQuery()->whereIn('user_id', $grantIds)->delete();
            McpOAuthGrant::query()->where('shop_id', $shopId)->delete();
            McpOAuthPendingAuthorization::query()->where('shop_id', $shopId)->delete();
        }, 5);
    }

    /**
     * @param  Builder<McpOAuthGrant>  $grants
     */
    private function markRevoked(Builder $grants, CarbonImmutable $at): int
    {
        $timestamp = McpOAuthGrant::microsecondTimestamp($at);

        return $grants->toBase()->update(['revoked_at' => $timestamp, 'updated_at' => $timestamp]);
    }

    /**
     * @param  Builder<McpOAuthGrant>  $grantIds
     */
    private function revokeCredentials(Builder $grantIds): void
    {
        Passport::refreshToken()->newQuery()
            ->whereIn('access_token_id', $this->accessTokenIds($grantIds))
            ->where('revoked', false)
            ->update(['revoked' => true]);
        Passport::token()->newQuery()->whereIn('user_id', $grantIds)->where('revoked', false)->update(['revoked' => true]);
        Passport::authCode()->newQuery()->whereIn('user_id', $grantIds)->update(['revoked' => true]);
    }

    /**
     * @param  Builder<McpOAuthGrant>  $grantIds
     */
    private function accessTokenIds(Builder $grantIds): QueryBuilder
    {
        return Passport::token()->newQuery()->whereIn('user_id', $grantIds)->select('id')->toBase();
    }
}
