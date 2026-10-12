<?php

namespace App\Services\Fraud;

use App\Exceptions\FraudCheckUnavailableException;

/**
 * A fraud-check service: how a mobile number's parcels have gone across the
 * couriers, as the provider knows them.
 */
interface FraudCheckProvider
{
    /**
     * The provider's own name, shown beside its figures.
     */
    public function name(): string;

    /**
     * `risk` is the provider's own verdict in its own words, when it gives one.
     *
     * @return array{total: int, delivered: int, returned: int, success_rate: int|null, risk?: string|null, couriers: list<array{name: string, total: int, delivered: int, returned: int}>}
     *
     * @throws FraudCheckUnavailableException when the provider cannot answer
     */
    public function check(string $phone): array;
}
