<?php

namespace Database\Seeders;

use App\Models\Client;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class PresentationAccountSeeder extends Seeder
{
    public function run(): void
    {
        if (! app()->environment('local', 'testing') ||
            ! DB::table('audit_events')->where('source', 'PresentationSeed')->where('action', 'FlowerTrack 195 Seeded')->exists()) {
            throw new RuntimeException('Only the local FlowerTrack 195 presentation database can be updated.');
        }

        DB::transaction(function () {
            $phone = 9000000006;
            $joined = now()->subDays(40);
            foreach (config('presentation') as $login => $profile) {
                if (isset($profile['role'])) {
                    if ($profile['role'] === User::ROLE_CLIENT) {
                        $phone++;
                    }
                    $joined->addDays(2);
                    \Illuminate\Support\Carbon::withTestNow($joined, fn () => $this->addAccount($profile, '0'.$phone));

                    continue;
                }
                $user = DB::table('users')->where('email', $login.'@demo.example.test')->where('name', 'like', 'Demo %')->lockForUpdate()->first();
                if (! $user) {
                    $user = DB::table('users')
                        ->whereIn('email', ['ft195.'.$profile['avatar'].'@gmail.com', $profile['previous']])
                        ->where('name', $profile['name'])->lockForUpdate()->first();
                }
                if (! $user || $user->email === $profile['email']) {
                    continue;
                }
                if (DB::table('users')->where('email', $profile['email'])->exists()) {
                    throw new RuntimeException('Email already assigned. No profiles changed.');
                }
                DB::table('users')->where('id', $user->id)->update([
                    'name' => $profile['name'], 'email' => $profile['email'], 'updated_at' => now(),
                ]);
                if (isset($profile['address'])) {
                    DB::table('clients')->where('user_id', $user->id)
                        ->where('address', 'like', 'Synthetic presentation address %')
                        ->update(['address' => $profile['address'], 'updated_at' => now()]);
                }
            }
        });
    }

    private function addAccount(array $profile, string $phone): void
    {
        if (DB::table('users')->where('email', $profile['email'])->exists()) {
            return;
        }

        $user = User::forceCreate([
            'name' => $profile['name'], 'email' => $profile['email'],
            'password' => '123', 'role' => $profile['role'], 'is_active' => true,
            'must_change_password' => false, 'email_verified_at' => now(),
        ]);
        if ($user->role === User::ROLE_CLIENT) {
            $client = Client::create([
                'code' => 'TMP-'.str()->ulid(), 'user_id' => $user->id,
                'phone' => $phone, 'address' => $profile['address'],
            ]);
            $client->code = 'CLI-'.str_pad((string) $client->id, 3, '0', STR_PAD_LEFT);
            $client->save();
        }
    }
}
