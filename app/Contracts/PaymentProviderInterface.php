<?php

declare(strict_types=1);

namespace App\Contracts;

interface PaymentProviderInterface
{
    public function providerKey(): string;

    public function displayName(): string;

    public function mode(): string;

    public function isConfigured(): bool;

    /**
     * Public non-sensitive provider readiness summary safe for authenticated API responses.
     *
     * @return array<string, mixed>
     */
    public function safeStatus(): array;

    /**
     * Initiate a payment transaction against the provider where supported.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function initiatePayment(array $payload): array;

    /**
     * Query or verify an external provider transaction reference server-side.
     *
     * @param  array<string, mixed>  $context
     * @return array<string, mixed>
     */
    public function verifyTransaction(string $identifier, array $context = []): array;
}
