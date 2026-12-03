<?php

declare(strict_types=1);

namespace Glueful\Extensions\Commerce\Tax;

/**
 * The tax contained in a gross amount at a basis-point rate (tax-inclusive prices design §4):
 * `gross × bps / (10000 + bps)`, rounded half-up like the exclusive house rounding
 * (`intdiv(x × bps + 5000, 10000)`). At 20%, 1200 contains 200; 1199 contains 200 (199.83).
 */
final class InclusiveTax
{
    /** @throws TaxRateOverflowException when `$gross × $bps` would overflow */
    public static function extract(int $gross, int $bps): int
    {
        if ($gross <= 0 || $bps <= 0) {
            return 0;
        }

        $divisor = 10000 + $bps;
        $half = intdiv($divisor, 2);
        if ($gross > intdiv(PHP_INT_MAX - $half, $bps)) {
            throw new TaxRateOverflowException($gross, $bps);
        }

        return intdiv($gross * $bps + $half, $divisor);
    }
}
