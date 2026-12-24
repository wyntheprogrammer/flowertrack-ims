<?php

namespace App\Support;

use App\Models\Order;
use App\Models\SalesRecord;
use Illuminate\Support\Facades\DB;

class PresentationClient
{
    /** Show renamed presentation clients without rewriting historical transactions. */
    public static function displayName(Order|SalesRecord $record): string
    {
        $name = $record->client_name;
        if (! app()->environment('local', 'testing') || ! str_starts_with($name, 'Demo ')) {
            return $name;
        }

        $legacy = [
            'CLI-001' => 'Demo Ana Flores',
            'CLI-002' => 'Demo Ben Mercado',
            'CLI-003' => 'Demo Clara Reyes',
            'CLI-004' => 'Demo Diego Cruz',
            'CLI-005' => 'Demo Elena Santos',
            'CLI-006' => 'Demo Felix Ramos',
        ];
        if (($legacy[$record->client_code] ?? null) !== $name) {
            return $name;
        }

        // Load the matching local profiles once per request, including for report exports.
        $profiles = once(fn () => DB::table('clients')
            ->join('users', 'users.id', '=', 'clients.user_id')
            ->whereIn('clients.code', array_keys($legacy))
            ->whereIn('users.email', array_column(config('presentation'), 'email'))
            ->pluck('users.name', 'clients.id'));

        return $profiles->get($record->client_id, $name);
    }
}
