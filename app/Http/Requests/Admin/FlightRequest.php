<?php

namespace App\Http\Requests\Admin;

use App\Enums\TripType;
use App\Models\Flight;
use App\Models\Sector;
use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Validator;

class FlightRequest extends FormRequest
{
    public function authorize(): bool
    {
        $user = $this->user();

        // Creating a flight means setting its prices, so it also needs prices.view.
        return $this->flight()
            ? (bool) $user?->can('flights.edit')
            : (bool) ($user?->can('flights.create') && $user->canViewPrices());
    }

    protected function prepareForValidation(): void
    {
        $code = fn ($v) => $v === null || $v === '' ? null : mb_strtoupper(preg_replace('/\s+/', ' ', trim((string) $v)));

        $this->merge([
            'flight_code' => $code($this->flight_code) ?? '',
            'return_flight_code' => $code($this->return_flight_code),
            'pnr' => $this->pnr ? mb_strtoupper(trim($this->pnr)) : null,
        ]);

        // One-way flights have no return leg: drop whatever the form sent.
        if (! $this->isReturnSector()) {
            $this->merge(array_fill_keys(self::RETURN_FIELDS, null));
        }
    }

    private const RETURN_FIELDS = [
        'return_flight_code', 'return_departure_date', 'return_departure_time',
        'return_arrival_date', 'return_arrival_time', 'return_baggage_type_id', 'return_meal',
    ];

    private function isReturnSector(): bool
    {
        $sectorId = $this->input('sector_id');

        return is_scalar($sectorId) && Sector::whereKey($sectorId)->value('trip_type') === TripType::Return;
    }

    public function rules(): array
    {
        $flight = $this->flight();
        $pricesRule = $this->user()->canViewPrices() ? ['required', 'integer', 'min:0', 'max:10000000'] : ['prohibited'];

        return [
            'category_id' => ['required', $this->activeOrUnchanged('categories', 'category_id')],
            'sector_id' => ['required', $this->activeOrUnchanged('sectors', 'sector_id'), $this->sectorInCategory()],
            'airline_id' => ['required', $this->activeOrUnchanged('airlines', 'airline_id')],
            'baggage_type_id' => ['required', $this->activeOrUnchanged('baggage_types', 'baggage_type_id')],
            'departure_date' => array_filter(['required', 'date', $flight ? null : 'after_or_equal:today']),
            'arrival_date' => ['required', 'date', 'after_or_equal:departure_date'],
            'flight_code' => ['required', 'string', 'max:60'],
            'departure_time' => ['required', 'date_format:H:i'],
            'arrival_time' => ['required', 'date_format:H:i'],
            'meal' => ['required', 'boolean'],
            'fare_price' => $pricesRule,
            'adult_price' => $pricesRule,
            'child_price' => $pricesRule,
            'infant_price' => $pricesRule,
            'total_seats' => ['required', 'integer', 'min:'.max(1, (int) $flight?->seats_confirmed), 'max:1000'],
            'pnr' => ['nullable', 'string', 'max:30'],
            'publish' => ['sometimes', 'boolean'],
            ...$this->returnLegRules(),
        ];
    }

    /** The return leg is required for return sectors and must be empty otherwise. */
    private function returnLegRules(): array
    {
        if (! $this->isReturnSector()) {
            return array_fill_keys(self::RETURN_FIELDS, ['nullable']);
        }

        return [
            'return_flight_code' => ['required', 'string', 'max:60'],
            'return_departure_date' => ['required', 'date', 'after_or_equal:arrival_date'],
            'return_departure_time' => ['required', 'date_format:H:i'],
            'return_arrival_date' => ['required', 'date', 'after_or_equal:return_departure_date'],
            'return_arrival_time' => ['required', 'date_format:H:i'],
            'return_baggage_type_id' => ['required', $this->activeOrUnchanged('baggage_types', 'return_baggage_type_id')],
            'return_meal' => ['required', 'boolean'],
        ];
    }

    /** On a same-day leg the plane must land after it takes off. */
    public function after(): array
    {
        return [function (Validator $validator) {
            $legs = [
                ['departure_date', 'departure_time', 'arrival_date', 'arrival_time'],
                ['return_departure_date', 'return_departure_time', 'return_arrival_date', 'return_arrival_time'],
            ];
            foreach ($legs as [$depDate, $depTime, $arrDate, $arrTime]) {
                if ($validator->errors()->hasAny([$depDate, $depTime, $arrDate, $arrTime]) || ! $this->input($depDate)) {
                    continue;
                }
                if ($this->input($depDate) === $this->input($arrDate) && $this->input($arrTime) <= $this->input($depTime)) {
                    $validator->errors()->add($arrTime, 'Arrival time must be after the departure time on the same day. For an overnight flight, set the next day as the arrival date.');
                }
            }
        }];
    }

    public function messages(): array
    {
        return [
            'departure_date.after_or_equal' => 'Departure date cannot be in the past.',
            'arrival_date.after_or_equal' => 'Arrival date must be on or after the departure date.',
            'return_departure_date.after_or_equal' => 'The return flight cannot leave before the outbound flight arrives.',
            'return_arrival_date.after_or_equal' => 'Return arrival date must be on or after the return departure date.',
            'total_seats.min' => 'Quantity cannot be less than :min (seats already confirmed).',
            '*.prohibited' => 'You do not have permission to set prices.',
        ];
    }

    public function attributes(): array
    {
        return [
            'category_id' => 'main category', 'sector_id' => 'sub category', 'airline_id' => 'airline',
            'baggage_type_id' => 'bag type', 'total_seats' => 'quantity available',
            'return_flight_code' => 'return flight code', 'return_departure_date' => 'return departure date',
            'return_departure_time' => 'return departure time', 'return_arrival_date' => 'return arrival date',
            'return_arrival_time' => 'return arrival time', 'return_baggage_type_id' => 'return bag type',
            'return_meal' => 'return meal',
        ];
    }

    private function flight(): ?Flight
    {
        $flight = $this->route('flight');

        return $flight instanceof Flight ? $flight : null;
    }

    /** Must exist and be active — unless it's the value the flight already has. */
    private function activeOrUnchanged(string $table, string $field): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail) use ($table, $field) {
            if ($this->flight() && (int) $this->flight()->{$field} === (int) $value
                && DB::table($table)->where('id', $value)->exists()) {
                return;
            }
            if (! DB::table($table)->where('id', $value)->where('is_active', true)->exists()) {
                $fail('Please choose an active :attribute.');
            }
        };
    }

    private function sectorInCategory(): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail) {
            if (! Sector::whereKey($value)->where('category_id', $this->input('category_id'))->exists()) {
                $fail('The sub category does not belong to the selected main category.');
            }
        };
    }
}
