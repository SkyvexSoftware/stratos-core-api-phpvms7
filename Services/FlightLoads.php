<?php

namespace Modules\StratosCore\Services;

use App\Contracts\Service;
use App\Models\Aircraft;
use App\Models\Enums\FareType;
use App\Models\Enums\FlightType;
use App\Models\Flight;
use App\Models\PirepFare;
use App\Services\FareService;

/**
 * A load for a flight with no SimBrief OFP to take one from, drawn from phpVMS's load
 * factor settings the same way its SimBrief form loads the aircraft
 */
class FlightLoads extends Service
{
    public function __construct(
        private readonly FareService $fares
    ) {}

    /**
     * A count for each passenger and cargo fare the aircraft's subfleet carries on this
     * flight, as fares for PirepService::prefile and file
     *
     * @return PirepFare[]
     */
    public function generate(?Flight $flight, Aircraft $aircraft): array
    {
        if ($aircraft->subfleet === null) {
            return [];
        }

        $fares = $this->fares->getAllFares($flight, $aircraft->subfleet);

        [$paxMin, $paxMax] = $this->range(
            $flight?->load_factor,
            $flight?->load_factor_variance,
            'flights.default_load_factor',
            'flights.load_factor_variance'
        );

        [$cargoMin, $cargoMax] = setting('flights.use_cargo_load_factor', false)
            ? $this->range(
                $flight?->load_factor,
                $flight?->load_factor_variance,
                'flights.default_cargo_load_factor',
                'flights.cargo_load_factor_variance'
            )
            : [$paxMin, $paxMax];

        $loads = [];
        $passengers = 0;
        foreach ($fares as $fare) {
            if ($fare->type !== FareType::PASSENGER || empty($fare->capacity)) {
                continue;
            }

            $count = (int) floor($fare->capacity * random_int($paxMin, $paxMax) / 100);
            $passengers += $count;
            $loads[] = new PirepFare(['fare_id' => $fare->id, 'count' => $count]);
        }

        // The passengers' bags take up hold space the cargo fares would otherwise fill
        $baggage = $passengers * $this->bagWeight($flight);
        foreach ($fares as $fare) {
            if ($fare->type !== FareType::CARGO || empty($fare->capacity)) {
                continue;
            }

            $space = max($fare->capacity - $baggage, 0);
            $loads[] = new PirepFare([
                'fare_id' => $fare->id,
                'count' => (int) ceil($space * random_int($cargoMin, $cargoMax) / 100),
            ]);
        }

        return $loads;
    }

    /**
     * The lowest and highest load factor, in whole percent. A flight's own load factor
     * and variance win over the settings. A load factor of 0 counts as unset, because the
     * Dynamic Fares add-on writes 0 to flights to turn phpVMS's static fares off.
     *
     * @return array{int, int}
     */
    private function range(?float $factor, ?float $variance, string $factorSetting, string $varianceSetting): array
    {
        if (empty($factor)) {
            $factor = (float) setting($factorSetting, 82);
            $variance = null;
        }
        $variance ??= (float) setting($varianceSetting, 0);

        $min = (int) round(min(max($factor - $variance, 0), 100));
        $max = (int) round(min(max($factor + $variance, 0), 100));

        return [$min, $max];
    }

    /**
     * Baggage per passenger in the airline's weight unit. phpVMS keeps the SimBrief
     * baggage weights in pounds.
     */
    private function bagWeight(?Flight $flight): float
    {
        $pounds = $flight?->flight_type === FlightType::CHARTER_PAX_ONLY
            ? (float) setting('simbrief.charter_baggage_weight', 28)
            : (float) setting('simbrief.noncharter_baggage_weight', 35);

        return setting('units.weight') === 'kg' ? $pounds / 2.205 : $pounds;
    }
}
