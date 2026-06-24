<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use RuntimeException;

class AppSetting extends Model
{
    use HasFactory, HasUuids;

    protected $primaryKey = 'uid';

    public const CASH_ACCOUNT_REGISTER_UID = 'cash_account_register_uid';
    public const CASH_ACCOUNT_MAIN_UID = 'cash_account_main_uid';
    public const CASH_ACCOUNT_BANK_UID = 'cash_account_bank_uid';

    protected $fillable = [
        'key',
        'value',
        'label',
        'description',
        'group_name',
        'value_type',
    ];

    protected function casts(): array
    {
        return [
            'value' => 'string',
        ];
    }

    public static function cashAccountSettings(): array
    {
        return [
            self::CASH_ACCOUNT_REGISTER_UID => [
                'label' => 'Kas Kasir',
                'description' => 'Akun kas yang dipakai untuk transaksi penjualan tunai dan split.',
                'group_name' => 'cash_accounts',
            ],
            self::CASH_ACCOUNT_MAIN_UID => [
                'label' => 'Kas Utama',
                'description' => 'Akun kas utama untuk penampungan saldo internal.',
                'group_name' => 'cash_accounts',
            ],
            self::CASH_ACCOUNT_BANK_UID => [
                'label' => 'Saldo Bank',
                'description' => 'Akun bank untuk dana yang sudah dipindahkan dari kas fisik.',
                'group_name' => 'cash_accounts',
            ],
        ];
    }

    public static function getValue(string $key, mixed $default = null): mixed
    {
        return static::query()->where('key', $key)->value('value') ?? $default;
    }

    public static function setValue(string $key, ?string $value, array $attributes = []): self
    {
        return static::updateOrCreate(
            ['key' => $key],
            array_merge($attributes, [
                'value' => $value,
            ])
        );
    }

    public static function resolveCashAccountUid(string $key): string
    {
        $definitions = static::cashAccountSettings();
        $definition = $definitions[$key] ?? null;

        if ($definition === null) {
            throw new RuntimeException("Unknown system setting: {$key}");
        }

        $storedUid = static::getValue($key);
        if (is_string($storedUid) && CashAccount::query()->where('uid', $storedUid)->exists()) {
            return $storedUid;
        }

        $account = CashAccount::query()
            ->where(function ($query) use ($key, $definition) {
                $query->where('tipe', match ($key) {
                    self::CASH_ACCOUNT_REGISTER_UID => 'register',
                    self::CASH_ACCOUNT_MAIN_UID => 'cash',
                    self::CASH_ACCOUNT_BANK_UID => 'bank',
                    default => null,
                });

                if (! empty($definition['label'])) {
                    $query->orWhere('nama', $definition['label']);
                }
            })
            ->first();
        if ($account) {
            static::setValue($key, $account->uid, $definition);
            return $account->uid;
        }

        throw new RuntimeException("System cash account not found for {$key}");
    }
}
