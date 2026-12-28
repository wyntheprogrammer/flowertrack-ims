<?php

namespace Database\Seeders;

use Illuminate\Support\Facades\Auth;

class DeliveryPaymentSeeder extends FlowerTrack
{
    public function run(): void
    {
        $previous = Auth::user();
        try {
            foreach ($this->addDeliveryPayments() as $message) {
                $this->command?->info($message);
            }
        } finally {
            if ($previous) {
                Auth::setUser($previous);
            } else {
                Auth::forgetUser();
            }
        }
    }
}
