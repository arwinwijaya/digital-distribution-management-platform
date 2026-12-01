<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Whitelisted application settings. Only keys declared here can be stored, and
 * each one has an operational effect (POS receipt header/footer/default paper).
 */
class SettingsService
{
    /** @var array<string, string> key => default */
    public const DEFAULTS = [
        'company_name' => 'Digital Distribution',
        'company_address' => '',
        'company_phone' => '',
        'receipt_footer' => 'Terima kasih',
        'receipt_default_paper' => '80',
        // POS-2A: 'unconfigured' (default) refuses POS delivery checkout; it is never silently treated as free.
        'pos_delivery_fee_mode' => 'unconfigured',
        'pos_delivery_fee_amount' => '0',
    ];

    public const FEE_MODES = ['free', 'fixed'];

    public const PAPERS = ['a4', '80', '58'];

    /** @return array<string, string> */
    public function all(): array
    {
        $stored = DB::table('app_settings')->whereIn('key', array_keys(self::DEFAULTS))->pluck('value', 'key')->all();

        return array_merge(self::DEFAULTS, array_map(fn ($value) => (string) $value, $stored));
    }

    /**
     * Delivery fee for a new POS delivery order, in integer cents. Throws when the business has not configured one.
     *
     * @return array{mode: string, cents: int}
     */
    public function posDeliveryFee(): array
    {
        $all = $this->all();
        $mode = $all['pos_delivery_fee_mode'];
        if (! in_array($mode, self::FEE_MODES, true)) {
            throw ValidationException::withMessages(['fulfillment' => 'Biaya pengiriman belum dikonfigurasi di Pengaturan; pengiriman belum dapat dipakai.']);
        }

        return ['mode' => $mode, 'cents' => $mode === 'free' ? 0 : (int) round(((float) $all['pos_delivery_fee_amount']) * 100)];
    }

    /** @param array<string, string|null> $values */
    public function update(array $values, ?int $userId): void
    {
        DB::transaction(function () use ($values, $userId): void {
            foreach (array_intersect_key($values, self::DEFAULTS) as $key => $value) {
                DB::table('app_settings')->updateOrInsert(
                    ['key' => $key],
                    ['value' => (string) ($value ?? ''), 'updated_by' => $userId, 'updated_at' => now(), 'created_at' => now()],
                );
            }
        });
    }
}
