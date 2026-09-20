<?php

namespace App\Console\Commands;

use App\Enums\RefundState;
use App\Models\Refund;
use App\Services\Payments\SslCommerzClient;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Collection;

/**
 * Asks the gateway how the refunds it accepted are getting on.
 *
 * SSLCommerz takes a refund request and works on it; nothing calls back when
 * the money has actually gone. Without this, every refund would sit at
 * "processing" for ever and nobody could tell a slow one from a failed one.
 */
#[Signature('payments:poll-refunds')]
#[Description('Update refunds the gateway is still processing')]
class PollRefunds extends Command
{
    public function handle(SslCommerzClient $gateway): int
    {
        if (! $gateway->isConfigured()) {
            $this->components->info('No payment gateway is configured.');

            return self::SUCCESS;
        }

        $settled = 0;

        Refund::query()
            ->where('state', RefundState::Processing)
            ->whereNotNull('refund_ref_id')
            ->chunkById(100, function (Collection $refunds) use ($gateway, &$settled): void {
                foreach ($refunds as $refund) {
                    /** @var Refund $refund */
                    $answer = $gateway->refundStatus((string) $refund->refund_ref_id);
                    $status = is_string($answer['status'] ?? null) ? $answer['status'] : null;

                    $state = match ($status) {
                        'refunded', 'success' => RefundState::Completed,
                        'cancelled', 'failed' => RefundState::Failed,
                        // Still working on it, or the gateway could not be
                        // reached: leave it alone and ask again next time.
                        default => null,
                    };

                    if ($state === null) {
                        continue;
                    }

                    $refund->forceFill([
                        'state' => $state,
                        'gateway_status' => $status,
                        'completed_at' => $state === RefundState::Completed ? now() : null,
                    ])->save();

                    $settled++;
                }
            });

        $this->components->info("Settled {$settled} refund(s).");

        return self::SUCCESS;
    }
}
