<?php

namespace Database\Seeders;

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
            foreach (config('presentation') as $login => $profile) {
                $user = DB::table('users')->where('email', $login.'@demo.example.test')->where('name', 'like', 'Demo %')->lockForUpdate()->first();
                if (! $user) {
                    $user = DB::table('users')
                        ->where('email', 'ft195.'.$profile['avatar'].'@gmail.com')
                        ->where('name', $profile['name'])->lockForUpdate()->first();
                }
                if (! $user) {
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
}
