<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;

return static function (string $group, string $name, array $values): void {
    $key = ['group' => $group, 'name' => $name];
    $payload = DB::table('app_setting_values')->where($key)->value('payload');
    $previous = $payload === null ? [] : json_decode($payload, true, flags: JSON_THROW_ON_ERROR);
    if (! is_array($previous)) {
        throw new UnexpectedValueException('Historical settings archive must contain an object.');
    }

    // Values from columns already removed survive the resumed copy.
    DB::table('app_setting_values')->updateOrInsert($key, [
        'payload' => json_encode(array_replace($previous, $values), JSON_THROW_ON_ERROR),
    ]);
};
