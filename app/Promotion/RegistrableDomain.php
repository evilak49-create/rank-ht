<?php

namespace App\Promotion;

use Pdp\Rules;

final class RegistrableDomain
{
    public static function fromHost(string $host): ?string
    {
        static $rules;
        $rules ??= Rules::fromPath(resource_path('data/public_suffix_list.dat'));

        return $rules->resolve(strtolower(rtrim($host, '.')))->registrableDomain()->toAscii()->value();
    }
}
