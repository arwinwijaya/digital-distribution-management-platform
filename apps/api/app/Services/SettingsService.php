<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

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
    ];

    public const PAPERS = ['a4', '80', '58'];

    /** @return array<string, string> */
    public function all(): array
    {
        $stored = DB::table('app_settings')->whereIn('key', array_keys(self::DEFAULTS))->pluck('value', 'key')->all();

        return array_merge(self::DEFAULTS, array_map(fn ($value) => (string) $value, $stored));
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
