<?php

namespace Modules\CustomerPortalApi\Services\Pricing;

use DomainException;

final class ImportQuoteCurrency
{
    /** Convert the full calculation before the server snapshots or signs it. */
    public static function inUsd(array $calculation, string $source, float $rate): array
    {
        if ($source === '' || !is_finite($rate) || $rate <= 0 || ($source === 'USD' && $rate !== 1.0)) {
            throw new DomainException('A valid USD exchange rate is required.');
        }

        $minor = (int) round($calculation['total'] * 100);
        $converted = (int) round($minor * $rate);
        if ($converted <= 0) throw new DomainException('A positive import price is required.');

        // Round cumulative amounts so the last cent always reconciles with the total.
        $running = $previous = 0;
        foreach ($calculation['breakdown'] as $i => $line) {
            $running += (int) round($line['amount'] * 100);
            $next = (int) round($running * $rate);
            $calculation['breakdown'][$i]['amount'] = ($next - $previous) / 100;
            $previous = $next;
        }
        if ($running !== $minor) throw new DomainException('Freight charges do not match the total.');
        $calculation['conversion'] = ['source_currency'=>$source, 'source_minor'=>$minor, 'rate'=>$rate];
        $calculation['currency'] = 'USD';
        $calculation['total'] = $converted / 100;
        return $calculation;
    }
}
