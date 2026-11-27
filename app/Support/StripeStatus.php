<?php

namespace App\Support;

// Whether Stripe can take a real payment here: a secret key is set and, in
// production, it's a live one (sk_/rk_live_). Until the account is
// activated and its live keys are in, clients aren't offered card payment
// at all -- they'd only reach an error (or, on test keys, a fake checkout).
// Locally and in tests any key will do, so the flow can still be tried.
class StripeStatus
{
    public static function canTakePayments(): bool
    {
        $secret = (string) config('services.stripe.secret');
        if ($secret === '') {
            return false;
        }

        return ! app()->isProduction() || str_starts_with($secret, 'sk_live_') || str_starts_with($secret, 'rk_live_');
    }
}
