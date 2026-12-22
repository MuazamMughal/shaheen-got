<?php

namespace App\Models;

use App\Enums\FlightStatus;
use App\Models\Concerns\RecordsActivity;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;

class Flight extends Model
{
    use HasFactory, RecordsActivity, SoftDeletes;

    /** Price columns — always pass through HidesPrices before reaching the browser. */
    public const PRICE_FIELDS = ['fare_price', 'adult_price', 'child_price', 'infant_price'];

    protected $fillable = [
        'category_id', 'sector_id', 'airline_id', 'baggage_type_id',
        'departure_date', 'arrival_date', 'flight_code', 'departure_time', 'arrival_time',
        'return_flight_code', 'return_departure_date', 'return_departure_time',
        'return_arrival_date', 'return_arrival_time', 'return_baggage_type_id', 'return_meal',
        'meal', 'fare_price', 'adult_price', 'child_price', 'infant_price',
        'total_seats', 'pnr',
    ];

    protected function casts(): array
    {
        return [
            'departure_date' => 'date',
            'arrival_date' => 'date',
            'return_departure_date' => 'date',
            'return_arrival_date' => 'date',
            'meal' => 'boolean',
            'return_meal' => 'boolean',
            'fare_price' => 'integer',
            'adult_price' => 'integer',
            'child_price' => 'integer',
            'infant_price' => 'integer',
            'total_seats' => 'integer',
            'seats_confirmed' => 'integer',
            'status' => FlightStatus::class,
        ];
    }

    protected static function booted(): void
    {
        // Keep live <-> sold_out in step with the seat counters.
        static::creating(function (Flight $flight) {
            $flight->group_no ??= self::nextGroupNo((string) Sector::whereKey($flight->sector_id)->value('name'));
        });

        static::saving(function (Flight $flight) {
            if ($flight->status === FlightStatus::Live && $flight->seats_available <= 0) {
                $flight->status = FlightStatus::SoldOut;
            } elseif ($flight->status === FlightStatus::SoldOut && $flight->seats_available > 0) {
                $flight->status = FlightStatus::Live;
            }
        });
    }

    /** Store times as HH:MM:SS on every database (MySQL and SQLite tests alike). */
    public function setDepartureTimeAttribute(?string $value): void
    {
        $this->attributes['departure_time'] = self::normalizeTime($value);
    }

    public function setArrivalTimeAttribute(?string $value): void
    {
        $this->attributes['arrival_time'] = self::normalizeTime($value);
    }

    public function setReturnDepartureTimeAttribute(?string $value): void
    {
        $this->attributes['return_departure_time'] = self::normalizeTime($value);
    }

    public function setReturnArrivalTimeAttribute(?string $value): void
    {
        $this->attributes['return_arrival_time'] = self::normalizeTime($value);
    }

    private static function normalizeTime(?string $value): ?string
    {
        return $value === null ? null : (strlen($value) === 5 ? $value.':00' : $value);
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(Category::class);
    }

    public function sector(): BelongsTo
    {
        return $this->belongsTo(Sector::class);
    }

    public function airline(): BelongsTo
    {
        return $this->belongsTo(Airline::class);
    }

    public function baggageType(): BelongsTo
    {
        return $this->belongsTo(BaggageType::class);
    }

    public function returnBaggageType(): BelongsTo
    {
        return $this->belongsTo(BaggageType::class, 'return_baggage_type_id');
    }

    // ---- Group number ----------------------------------------------------
    // Set once when the flight is created and never changed afterwards, so it
    // stays the same even if the sector is renamed or the flight moved.

    /** Initials of each part of the sector name: "LAHORE-JEDDAH-LAHORE" → "LJL". */
    public static function groupPrefix(string $sectorName): string
    {
        preg_match_all('/[A-Za-z]+/', $sectorName, $words);
        $prefix = strtoupper(implode('', array_map(fn ($w) => $w[0], $words[0])));

        return $prefix !== '' ? substr($prefix, 0, 10) : 'GRP';
    }

    public static function formatGroupNo(string $prefix, int $n): string
    {
        return $prefix.'-'.str_pad((string) $n, 3, '0', STR_PAD_LEFT);
    }

    /** Next free number for this sector's initials, e.g. LJL-004 after LJL-003. */
    public static function nextGroupNo(string $sectorName): string
    {
        $prefix = self::groupPrefix($sectorName);
        $last = static::withTrashed()->where('group_no', 'like', $prefix.'-%')->pluck('group_no')
            ->map(fn ($no) => (int) substr($no, strlen($prefix) + 1))
            ->max() ?? 0;

        return self::formatGroupNo($prefix, $last + 1);
    }

    // ---- Legs ---------------------------------------------------------
    // The departure_* / arrival_* columns are the outbound leg (or the only leg
    // of a one-way flight). A return flight also has the return_* columns.

    public function isReturn(): bool
    {
        return $this->return_departure_date !== null;
    }

    /**
     * Length of a return trip in days, counting both the departure day and the
     * return day: out 4 Dec, back 24 Dec = 21 days. Null for one-way flights.
     */
    public function tripDays(): ?int
    {
        return $this->isReturn()
            ? (int) $this->departure_date->diffInDays($this->return_departure_date) + 1
            : null;
    }

    /** The last day of travel: passports must still be valid after it. */
    public function lastTravelDate(): Carbon
    {
        return $this->return_arrival_date ?? $this->arrival_date;
    }

    /**
     * Each leg, ready for pages, emails and the PDF voucher. The return leg flies
     * the sector backwards (destination → origin). Load `baggageType`,
     * `returnBaggageType` and `sector` first to get bag labels and cities.
     *
     * @return list<array<string, mixed>>
     */
    public function legs(): array
    {
        $sector = $this->relationLoaded('sector') ? $this->sector : null;
        $leg = fn (string $label, ?string $code, ?Carbon $depDate, $depTime, ?Carbon $arrDate, $arrTime, ?BaggageType $bag, ?bool $meal, ?string $from, ?string $to) => [
            'label' => $label,
            'from' => $from,
            'to' => $to,
            'flight_code' => $code,
            'departure_date' => $depDate?->toDateString(),
            'departure_date_label' => $depDate?->format('d-m-Y'),
            'departure_day' => $depDate?->format('D'),
            'departure_time' => $depTime ? substr((string) $depTime, 0, 5) : null,
            'arrival_date' => $arrDate?->toDateString(),
            'arrival_date_label' => $arrDate?->format('d-m-Y'),
            'arrival_time' => $arrTime ? substr((string) $arrTime, 0, 5) : null,
            'baggage' => $bag?->label,
            'meal' => (bool) $meal,
        ];

        $legs = [$leg(
            $this->isReturn() ? 'Outbound' : 'Flight', $this->flight_code,
            $this->departure_date, $this->departure_time, $this->arrival_date, $this->arrival_time, $this->baggageType,
            $this->meal, $sector?->origin, $sector?->destination,
        )];

        if ($this->isReturn()) {
            $legs[] = $leg(
                'Return', $this->return_flight_code,
                $this->return_departure_date, $this->return_departure_time, $this->return_arrival_date, $this->return_arrival_time,
                $this->returnBaggageType, $this->return_meal ?? $this->meal, $sector?->destination, $sector?->origin,
            );
        }

        return $legs;
    }

    /** "SV801 / SV800" for one-line summaries (search results, emails, activity log). */
    public function flightCodes(): string
    {
        return $this->isReturn() ? "{$this->flight_code} / {$this->return_flight_code}" : $this->flight_code;
    }

    public function bookings(): HasMany
    {
        return $this->hasMany(Booking::class);
    }

    /** Eager-load the seats held by open (pending / payment approved) requests as `seats_pending`. */
    public function scopeWithPendingSeats(Builder $query): Builder
    {
        return $query->withSum(['bookings as seats_pending_adults' => fn ($q) => $q->open()], 'adults')
            ->withSum(['bookings as seats_pending_children' => fn ($q) => $q->open()], 'children');
    }

    public function getSeatsPendingAttribute(): int
    {
        if (array_key_exists('seats_pending_adults', $this->attributes)) {
            return (int) $this->seats_pending_adults + (int) $this->seats_pending_children;
        }

        return (int) $this->bookings()->open()->sum(\DB::raw('adults + children'));
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function getSeatsAvailableAttribute(): int
    {
        return max(0, (int) $this->total_seats - (int) $this->seats_confirmed);
    }

    /** Flights agents can see and book. */
    public function scopeBookable(Builder $query): Builder
    {
        return $query->where('status', FlightStatus::Live)
            ->whereColumn('seats_confirmed', '<', 'total_seats')
            ->whereDate('departure_date', '>=', today());
    }

    public function scopeUpcoming(Builder $query): Builder
    {
        return $query->whereDate('departure_date', '>=', today());
    }

    /** Reason this flight can't be deleted, or null. */
    public function deleteBlocker(): ?string
    {
        if ($this->seats_confirmed > 0) {
            return 'This flight has confirmed seats and cannot be deleted. Close it instead.';
        }

        return $this->bookings()->exists()
            ? 'This flight has bookings and cannot be deleted. Close it instead.'
            : null;
    }

    protected function activityAttributes(): array
    {
        return [...$this->getFillable(), 'status', 'seats_confirmed'];
    }
}
