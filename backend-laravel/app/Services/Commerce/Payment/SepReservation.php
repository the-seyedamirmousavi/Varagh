<?php

namespace App\Services\Commerce\Payment;

use Illuminate\Database\Eloquent\Builder;

final class SepReservation
{
    // MID identifies the merchant. The terminal is part of the reference saved at checkout.
    public static function lookup(Builder $query, mixed $reservation): ?array
    {
        if (!is_string($reservation) || !preg_match('/\A[a-f0-9]{32}\z/iD', $reservation)) {
            return null;
        }
        $digest = hash('sha256', strtolower($reservation));
        $query->where('provider', SepGateway::ID);
        $current = (int) config('varagh.sep.terminal');
        $row = (clone $query)->where('provider_reference', $current.':'.$digest)->first();
        if (!$row) {
            // An in-flight payment can return after a change of terminal.
            $matches = $query->where('provider_reference', 'like', '%:'.$digest)->limit(2)->get();
            if ($matches->count() !== 1) return null;
            $row = $matches->first();
        }
        $terminal = filter_var(explode(':', $row->provider_reference, 2)[0], FILTER_VALIDATE_INT,
            ['options'=>['min_range'=>1]]);
        if (!$terminal || !hash_equals($terminal.':'.$digest, $row->provider_reference)) return null;
        return [$row, $terminal];
    }

    public static function fields(array $input): array
    {
        $input = array_change_key_case($input, CASE_LOWER);
        return ['ResNum'=>$input['resnum'] ?? null, 'RefNum'=>$input['refnum'] ?? null,
            'State'=>$input['state'] ?? null, 'Status'=>$input['status'] ?? null];
    }
}
