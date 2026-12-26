<?php
declare(strict_types=1);

namespace Hms;

final class Demo
{
    public static function available(): bool
    {
        return getenv('HMS_DEMO_MODE') === '1'
            && str_ends_with((string)getenv('HMS_DB_NAME'), '_demo')
            && strlen((string)getenv('HMS_DEMO_SECRET')) >= 32;
    }

    public static function profiles(): array
    {
        if (!self::available()) {
            return [];
        }
        $profiles = [
            ['username' => 'demo-reception', 'name' => 'Demo Reception', 'department' => 'Front Office', 'outlet' => 'Check-in Desk'],
            ['username' => 'demo-cashier', 'name' => 'Demo Cashier', 'department' => 'Food and Beverage', 'outlet' => 'Hotel Bar'],
        ];
        foreach ($profiles as &$profile) {
            $profile['password'] = substr(hash_hmac('sha256', 'hms-preview:' . $profile['username'], (string)getenv('HMS_DEMO_SECRET')), 0, 24);
        }
        return $profiles;
    }
}
