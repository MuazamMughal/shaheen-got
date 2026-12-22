<?php

namespace App\Http\Controllers\Concerns;

use App\Enums\BookingStatus;
use App\Models\Booking;
use App\Services\BookingVoucher;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Shared booking query filters, WhatsApp text and PDF export for agent + admin controllers. */
trait RendersBookings
{
    protected function bookingRelations(): array
    {
        return [
            'agent.agency',
            'leadPassenger',
            'flight' => fn ($q) => $q->with(['sector:id,name,origin,destination', 'category:id,name', 'airline:id,name,iata_code,logo', 'baggageType:id,label', 'returnBaggageType:id,label']),
        ];
    }

    protected function applyBookingFilters(Builder $query, Request $request, bool $withStatus = true): Builder
    {
        $status = $withStatus ? $this->textQuery($request, 'status') : null;

        return $query
            ->when($status && BookingStatus::tryFrom($status), fn ($q) => $q->where('status', $status))
            ->when($this->textQuery($request, 'search'), function ($q, $s) {
                $q->where(fn ($q) => $q
                    ->where('booking_no', 'like', "%{$s}%")
                    ->orWhere('booker_name', 'like', "%{$s}%")
                    ->orWhereHas('passengers', fn ($q) => $q->where('given_name', 'like', "%{$s}%")->orWhere('surname', 'like', "%{$s}%")->orWhere('passport_no', 'like', "%{$s}%"))
                    ->orWhereHas('flight', fn ($q) => $q->where('pnr', 'like', "%{$s}%")->orWhere('flight_code', 'like', "%{$s}%")->orWhere('return_flight_code', 'like', "%{$s}%"))
                    ->orWhereHas('agent.agency', fn ($q) => $q->where('agency_name', 'like', "%{$s}%")));
            })
            ->when($request->query('sector'), fn ($q, $v) => $q->whereHas('flight', fn ($q) => $q->where('sector_id', $v)))
            ->when($request->query('from'), fn ($q, $v) => $q->whereDate('created_at', '>=', $v))
            ->when($request->query('to'), fn ($q, $v) => $q->whereDate('created_at', '<=', $v))
            ->when($request->query('travel_from'), fn ($q, $v) => $q->whereHas('flight', fn ($q) => $q->whereDate('departure_date', '>=', $v)))
            ->when($request->query('travel_to'), fn ($q, $v) => $q->whereHas('flight', fn ($q) => $q->whereDate('departure_date', '<=', $v)));
    }

    /** Counts per status for the tab chips (on the same base query). */
    protected function statusCounts(Builder $base): array
    {
        $counts = (clone $base)->selectRaw('status, count(*) as total')->groupBy('status')->pluck('total', 'status');

        return collect(BookingStatus::cases())
            ->mapWithKeys(fn ($s) => [$s->value => (int) ($counts[$s->value] ?? 0)])
            ->put('all', (int) $counts->sum())
            ->all();
    }

    /** Prefilled WhatsApp message describing the booking. */
    protected function whatsappText(Booking $booking, bool $toAdmin): string
    {
        $f = $booking->flight;
        $lines = [
            $toAdmin ? 'Assalam o Alaikum, payment for my booking:' : 'Assalam o Alaikum, regarding your booking:',
            "Booking: {$booking->booking_no}",
            'Sector: '.($f->sector?->name ?? ''),
            "Flight: {$f->flightCodes()} · {$f->departure_date->format('d-m-Y')}".($f->isReturn() ? ' → '.$f->return_departure_date->format('d-m-Y')." ({$f->tripDays()} days)" : ''),
            'Passengers: '.$booking->totalPax().' ('.$booking->adults.' adult'.($booking->children ? ", {$booking->children} child" : '').($booking->infants ? ", {$booking->infants} infant" : '').')',
            'Lead: '.($booking->leadPassenger?->fullName() ?? $booking->booker_name),
        ];
        if (request()->user()?->canViewPrices()) {
            $lines[] = 'Total: PKR '.number_format($booking->total_price);
        }
        if ($toAdmin) {
            $lines[] = 'Payment proof attached.';
        }

        return implode("\n", $lines);
    }

    /**
     * The ticket PDF. `?fare=0` downloads it without any prices (for handing to
     * the passenger); people who may not see prices always get that version.
     */
    protected function voucherPdf(Booking $booking, Request $request): Response
    {
        $user = $request->user();
        $withFare = $user->canViewPrices() && $this->textQuery($request, 'fare') !== '0';

        $pdf = app(BookingVoucher::class)->render(
            $booking,
            showPrices: $withFare,
            showPnr: BookingVoucher::pnrVisible($booking, $user->isAdminSide()),
        );
        $name = $booking->booking_no.($withFare ? '' : '-without-fare').'.pdf';

        return response($pdf, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="'.$name.'"',
        ]);
    }
}
