<?php

declare(strict_types=1);

namespace App\Services;

use App\Contracts\PaymentProviderInterface;
use App\Services\Providers\BankCsvProvider;
use App\Services\Providers\MpesaDarajaProvider;
use InvalidArgumentException;

class PaymentProviderManager
{
    /**
     * @var array<string, PaymentProviderInterface>
     */
    private array $providers = [];

    public function __construct(
        MpesaDarajaProvider $mpesaProvider,
        BankCsvProvider $bankCsvProvider
    ) {
        $this->providers[$mpesaProvider->providerKey()] = $mpesaProvider;
        $this->providers[$bankCsvProvider->providerKey()] = $bankCsvProvider;
    }

    public function provider(string $key): PaymentProviderInterface
    {
        if (! isset($this->providers[$key])) {
            throw new InvalidArgumentException("Unsupported payment provider '{$key}'.");
        }

        return $this->providers[$key];
    }

    public function mpesa(): MpesaDarajaProvider
    {
        /** @var MpesaDarajaProvider $provider */
        $provider = $this->provider('mpesa');

        return $provider;
    }

    public function bankCsv(): BankCsvProvider
    {
        /** @var BankCsvProvider $provider */
        $provider = $this->provider('bank_csv');

        return $provider;
    }

    /**
     * Safe configuration readiness summaries for all registered integration channels.
     *
     * @return array<string, array<string, mixed>>
     */
    public function allSafeStatuses(): array
    {
        $out = [];
        foreach ($this->providers as $key => $provider) {
            $out[$key] = $provider->safeStatus();
        }

        return $out;
    }
}
