<?php

namespace App\Support;

class HufConverter
{

    private array $rates;

    public function __construct(?array $rateOverrides = null)
    {

        $defaults = config('exchange_rates.huf_per_unit', ['HUF' => 1]);
        $this->rates = ['HUF' => 1.0];

        foreach ($defaults as $currency => $rate) {
            $this->rates[strtoupper((string) $currency)] = (float) $rate;
        }

        if ($rateOverrides !== null) {
            foreach ($rateOverrides as $currency => $rate) {
                $normalized = strtoupper(trim((string) $currency));
                $numeric = (float) $rate;
                if ($normalized !== '' && $numeric > 0) {
                    $this->rates[$normalized] = $numeric;
                }
            }
        }
    }

    public function hasRate(string $currency): bool
    {
        $currency = strtoupper(trim($currency)) ?: 'HUF';

        return $currency === 'HUF' || (float) ($this->rates[$currency] ?? 0) > 0;
    }

    /**
     * Convert to HUF, or null when the currency has no known rate.
     * Unknown currencies must never be summed silently at 1:1.
     */
    public function toHuf(float $amount, string $currency): ?float
    {
        $currency = strtoupper(trim($currency)) ?: 'HUF';
        if ($currency === 'HUF') {
            return $amount;
        }

        $perUnit = (float) ($this->rates[$currency] ?? 0);

        return $perUnit > 0 ? $amount * $perUnit : null;
    }

    /** Convert between two currencies via HUF, or null if either rate is unknown. */
    public function convert(float $amount, string $from, string $to): ?float
    {
        $from = strtoupper(trim($from)) ?: 'HUF';
        $to = strtoupper(trim($to)) ?: 'HUF';
        if ($from === $to) {
            return $amount;
        }

        $huf = $this->toHuf($amount, $from);
        if ($huf === null) {
            return null;
        }
        if ($to === 'HUF') {
            return $huf;
        }

        $perUnit = (float) ($this->rates[$to] ?? 0);

        return $perUnit > 0 ? $huf / $perUnit : null;
    }

    public function rates(): array
    {
        return $this->rates;
    }
}
