<?php

namespace Database\Factories;

use App\Enums\FlightStatus;
use App\Enums\TripType;
use App\Models\Airline;
use App\Models\BaggageType;
use App\Models\Sector;
use Illuminate\Database\Eloquent\Factories\Factory;

class FlightFactory extends Factory
{
    public function definition(): array
    {
        $departure = fake()->dateTimeBetween('+5 days', '+60 days');
        $price = fake()->numberBetween(150, 230) * 1000;

        return [
            'sector_id' => Sector::factory(),
            'category_id' => fn (array $a) => Sector::find($a['sector_id'])->category_id,
            'airline_id' => Airline::factory(),
            'baggage_type_id' => BaggageType::factory(),
            // Sectors are return trips by default, so flights get both legs.
            'departure_date' => $departure,
            'arrival_date' => $departure,
            'flight_code' => 'SV801',
            'departure_time' => '16:35',
            'arrival_time' => '19:55',
            'return_flight_code' => 'SV800',
            'return_departure_date' => (clone $departure)->modify('+20 days'),
            'return_departure_time' => '03:15',
            'return_arrival_date' => (clone $departure)->modify('+20 days'),
            'return_arrival_time' => '09:40',
            'return_baggage_type_id' => fn (array $a) => $a['baggage_type_id'],
            'return_meal' => true,
            'meal' => true,
            'fare_price' => $price,
            'adult_price' => $price,
            'child_price' => $price,
            'infant_price' => 35000,
            'total_seats' => 20,
            'pnr' => strtoupper(fake()->bothify('??####')),
        ];
    }

    public function configure(): static
    {
        return $this->afterMaking(function ($flight) {
            $flight->status ??= FlightStatus::Draft;
        });
    }

    /** A one-way flight on a one-way sector (no return leg). */
    public function oneWay(): static
    {
        return $this->state(fn () => [
            'sector_id' => Sector::factory()->state(['trip_type' => TripType::OneWay]),
            'return_flight_code' => null,
            'return_departure_date' => null,
            'return_departure_time' => null,
            'return_arrival_date' => null,
            'return_arrival_time' => null,
            'return_baggage_type_id' => null,
            'return_meal' => null,
        ]);
    }

    public function live(): static
    {
        return $this->afterMaking(fn ($f) => $f->status = FlightStatus::Live);
    }

    public function status(FlightStatus $status): static
    {
        return $this->afterMaking(fn ($f) => $f->status = $status);
    }
}
