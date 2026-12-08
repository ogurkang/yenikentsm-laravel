<?php

namespace App\Support;

use App\Models\User;
use Illuminate\Support\Facades\DB;

final class CustomerHistory
{
    public static function record(User $actor, int $customer, string $operation, array $changes, ?int $address = null): void
    {
        DB::table('customer_history')->insert([
            'customer_id' => $customer,
            'address_id' => $address,
            'actor_id' => $actor->getKey(),
            'actor_name' => $actor->name,
            'operation' => $operation,
            'changes' => json_encode($changes, JSON_THROW_ON_ERROR),
            'recorded_at' => now('UTC'),
        ]);
    }
}
