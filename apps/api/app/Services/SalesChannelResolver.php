<?php

namespace App\Services;

use App\Models\Outlet;
use App\Models\SalesChannel;

/**
 * Authoritative server-side sales-channel assignment for B2B orders (approved CH-1).
 *
 * Precedence, evaluated at order acceptance (never trusted from the client, never at offline-queue time):
 *   1. the outlet's configured `default_sales_channel_id`, if that channel is active;
 *   2. the source mapping: `B2B-SALES` when a sales rep creates the order, else `B2B-OUTLET`, if active;
 *   3. otherwise NULL. The order is still accepted (a queued order is never discarded); it is left
 *      unattributed rather than assigned an arbitrary channel, and the caller audits the gap.
 */
class SalesChannelResolver
{
    public const SOURCE_OUTLET = 'outlet';

    public const SOURCE_SALES = 'sales';

    public function resolve(Outlet $outlet, string $source): ?SalesChannel
    {
        if ($outlet->default_sales_channel_id !== null) {
            $configured = SalesChannel::query()->whereKey($outlet->default_sales_channel_id)->where('is_active', true)->first();
            if ($configured) {
                return $configured;
            }
        }

        $code = $source === self::SOURCE_SALES ? 'B2B-SALES' : 'B2B-OUTLET';

        return SalesChannel::query()->where('code', $code)->where('is_active', true)->first();
    }
}
