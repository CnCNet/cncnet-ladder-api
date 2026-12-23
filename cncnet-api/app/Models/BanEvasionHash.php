<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class BanEvasionHash extends Model
{
    const TYPE_EMAIL = 'email';
    const TYPE_IP = 'ip';
    const TYPE_QM_USER_ID = 'qm_user_id';

    protected $table = 'ban_evasion_hashes';

    protected $fillable = ['type', 'hash', 'source_user_id'];

    public static function hashValue(string $type, string $value): string
    {
        $normalised = trim($value);
        if ($type === self::TYPE_EMAIL)
        {
            $normalised = strtolower($normalised);
        }

        $secret = config('account_deletion.ban_hash_secret') ?: config('app.key');

        return hash_hmac('sha256', $normalised, (string) $secret);
    }

    public static function matches(string $type, string $value): bool
    {
        return self::where('type', $type)
            ->where('hash', self::hashValue($type, $value))
            ->exists();
    }
}
