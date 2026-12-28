<?php

namespace Database\Seeders;

use App\Models\FinanceOperation;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

class PaymentProofSeeder extends Seeder
{
    // Update only exact copies of the two original presentation files.
    private const ORIGINALS = [
        'BT-240022' => ['bank.png', 'e09b83daf6f334670bf947275e9c0755c049e79d780ded83821ed4b2123a59c4'],
        'GC-240021' => ['gcash.png', 'd559369d9bbb58369d3a7f7e6cce161244fe25e03c49ab5b0dbe9b5e4e857109'],
    ];

    public function run(): void
    {
        if (! app()->environment('local', 'testing') ||
            ! DB::table('audit_events')->where('source', 'PresentationSeed')->where('action', 'FlowerTrack 195 Seeded')->exists()) {
            throw new RuntimeException('Only the local FlowerTrack presentation database can be updated.');
        }

        $disk = Storage::disk('local');
        $updated = 0;
        foreach (self::ORIGINALS as $reference => [$file, $originalHash]) {
            $paymentId = DB::table('order_payments')->where('reference', $reference)->value('id');
            if (! $paymentId) {
                continue;
            }
            $operation = FinanceOperation::where('kind', 'delivery_payment')->where('payment_id', $paymentId)->first();
            $path = $operation?->metadata['proof_path'] ?? '';
            if (! is_string($path) || dirname($path) !== 'payment-proofs' || ! $disk->exists($path)) {
                continue;
            }
            if (hash_file('sha256', $disk->path($path)) !== $originalHash) {
                continue;
            }
            $image = file_get_contents(database_path('data/payment-proofs/'.$file));
            if (! $image || ! $disk->put($path, $image)) {
                throw new RuntimeException("Could not refresh $file.");
            }
            $updated++;
        }
        $this->command?->info("Updated $updated payment photos.");
    }
}
