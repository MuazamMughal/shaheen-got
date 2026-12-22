@php
    /*
     * Ticket / booking voucher (dompdf). Layout: e-ticket header, booking info
     * box, passenger table (fare column only when $showPrices), one block per
     * flight leg, then terms. Prices never appear when $showPrices is false.
     */
    use Illuminate\Support\Carbon;

    $f = $booking->flight;
    $navy = $theme['secondary'];
    $gold = $theme['tertiary'];
    $confirmed = $booking->status === \App\Enums\BookingStatus::Confirmed;
    $legs = $f->legs();
    $agency = $booking->agent?->agency;

    $time12 = fn (?string $t) => $t ? Carbon::createFromFormat('H:i', substr($t, 0, 5))->format('h:i A') : '—';
    $longDate = fn (?string $d) => $d ? Carbon::parse($d)->format('D d M Y') : '—';
    $fareFor = fn ($p) => match ($p->pax_type->value) {
        'child' => $booking->child_price,
        'infant' => $booking->infant_price,
        default => $booking->adult_price,
    };
    // One meal value per passenger row: "YES", "NO", or "YES / NO" when the legs differ.
    $meals = array_unique(array_map(fn ($l) => $l['meal'] ? 'YES' : 'NO', $legs));
    $mealText = implode(' / ', array_map(fn ($l) => $l['meal'] ? 'YES' : 'NO', count($meals) === 1 ? [$legs[0]] : $legs));
@endphp
<!DOCTYPE html>
<html>
<head>
<meta charset="utf-8">
<title>{{ $booking->booking_no }}</title>
<style>
    @page { margin: 30px 34px 78px; }
    body { font-family: DejaVu Sans, sans-serif; font-size: 10.5px; color: #1e293b; }
    table { width: 100%; border-collapse: collapse; }
    .title { font-size: 19px; font-weight: bold; color: #0f172a; letter-spacing: .5px; }
    .pnr { font-size: 12px; font-weight: bold; margin-top: 2px; }
    .info { background: {{ $navy }}; color: #fff; border-radius: 8px; margin-top: 10px; }
    .info td { padding: 2px 14px; font-size: 10.5px; }
    .info .first td { padding-top: 12px; }
    .info .last td { padding-bottom: 12px; }
    .info .key { width: 45%; color: #e2e8f0; }
    .info .strong { font-weight: bold; color: #fff; }
    .pax { margin-top: 18px; }
    .pax th { background: {{ $gold }}; color: {{ $navy }}; font-weight: bold; text-align: left; padding: 6px 8px; font-size: 10.5px; }
    .pax td { padding: 5px 8px; border-bottom: 1px solid #334155; }
    .pax .total td { border-bottom: none; font-weight: bold; }
    .leg { margin-top: 18px; }
    .leg-head { background: {{ $navy }}; color: #fff; font-size: 13px; font-weight: bold; padding: 7px 12px; border-radius: 8px 8px 0 0; }
    .leg-head .route { color: {{ $gold }}; }
    .leg-body th { text-align: left; font-size: 10.5px; padding: 7px 12px 2px; color: #0f172a; }
    .leg-body td { vertical-align: top; padding: 2px 12px 9px; line-height: 1.45; }
    .leg-body { border-bottom: 2px solid #475569; }
    .plane { font-size: 26px; color: {{ $navy }}; text-align: center; vertical-align: middle !important; }
    .muted { color: #64748b; }
    .b { font-weight: bold; }
    h3 { color: {{ $navy }}; font-size: 14px; margin: 22px 0 8px; }
    .terms li { margin-bottom: 3px; text-transform: uppercase; font-size: 9.5px; }
    /* Pinned to the bottom of every page, inside the bottom page margin. */
    .footer { position: fixed; left: 0; right: 0; bottom: -52px; font-size: 9px; color: #64748b; border-top: 1px solid #e2e8f0; padding-top: 8px; }
    .footer td { padding: 0; }
    .footer .brand { font-size: 10.5px; font-weight: bold; color: {{ $navy }}; }
</style>
</head>
<body>
    {{-- Header: ticket title + PNR, airline logo on the right --}}
    <table>
        <tr>
            <td style="vertical-align: bottom;">
                <div class="title">{{ $confirmed ? 'ELECTRONIC TICKET' : 'BOOKING VOUCHER' }}</div>
                <div class="pnr">PNR: {{ $showPnr ? ($f->pnr ?: 'TO BE ISSUED') : 'SHOWN AFTER CONFIRMATION' }}</div>
                @unless ($confirmed)
                    <div class="muted" style="margin-top: 2px;">Status: {{ strtoupper($booking->status->label()) }} · not a valid travel document yet</div>
                @endunless
            </td>
            <td style="text-align: right; vertical-align: bottom; width: 40%;">
                @if ($airlineLogo)
                    <img src="{{ $airlineLogo }}" style="max-height: 46px; max-width: 170px;">
                @else
                    <div style="font-size: 16px; font-weight: bold; color: {{ $navy }};">{{ $f->airline?->name }}</div>
                @endif
            </td>
        </tr>
    </table>

    {{-- Booking info --}}
    <table class="info">
        <tr class="first"><td class="key strong">Invoice #</td><td>{{ $booking->booking_no }}</td></tr>
        <tr><td class="key strong">Group #</td><td>{{ $f->group_no }}</td></tr>
        <tr><td class="key">Agency</td><td>{{ strtoupper($agency?->agency_name ?? $booking->agent?->name ?? '') }}</td></tr>
        <tr><td class="key">Email</td><td>{{ $booking->agent?->email }}</td></tr>
        <tr><td class="key">Contact</td><td>{{ $agency?->phone ?? $booking->agent?->phone }}</td></tr>
        <tr class="last">
            <td class="key">{{ $confirmed ? 'Ticketed at' : 'Booked at' }}</td>
            <td>{{ ($confirmed ? ($booking->confirmed_at ?? $booking->created_at) : $booking->created_at)->format('d-M-Y H:i') }}</td>
        </tr>
    </table>

    {{-- Passengers --}}
    <table class="pax">
        <thead>
            <tr>
                <th style="width: 7%;">Sr #</th>
                <th>Passenger Name</th>
                <th>Passport</th>
                <th>Meal</th>
                @if ($showPrices)<th>Fare</th>@endif
                <th>Status</th>
            </tr>
        </thead>
        <tbody>
            @foreach ($booking->passengers as $i => $p)
                <tr>
                    <td>{{ $i + 1 }}</td>
                    <td>{{ strtoupper("{$p->title} {$p->given_name} {$p->surname}") }}@if ($p->pax_type->value !== 'adult') <span class="muted">({{ $p->pax_type->label() }})</span>@endif</td>
                    <td>{{ $p->passport_no }}</td>
                    <td>{{ $mealText }}</td>
                    @if ($showPrices)<td>PKR {{ number_format($fareFor($p)) }}/-</td>@endif
                    <td>{{ strtoupper($booking->status->label()) }}</td>
                </tr>
            @endforeach
            @if ($showPrices)
                <tr class="total">
                    <td colspan="3"></td>
                    <td>TOTAL</td>
                    <td>PKR {{ number_format($booking->total_price) }}/-</td>
                    <td></td>
                </tr>
            @endif
        </tbody>
    </table>

    {{-- One block per flight leg --}}
    @foreach ($legs as $n => $leg)
        <div class="leg">
            <div class="leg-head">
                Flight - {{ $n + 1 }}
                @if ($leg['from']) <span class="route">{{ strtoupper($leg['from']) }} TO {{ strtoupper($leg['to']) }}</span>@endif
            </div>
            <table class="leg-body">
                <tr>
                    <th style="width: 30%;">AIRLINE NAME</th>
                    <th style="width: 16%;">FLIGHT #</th>
                    <th style="width: 20%;">DEPARTURE</th>
                    <th style="width: 12%;"></th>
                    <th>ARRIVAL</th>
                </tr>
                <tr>
                    <td>{{ $f->airline?->name }}</td>
                    <td>
                        {{ $leg['flight_code'] }}<br>
                        <span class="b">Baggage</span><br>{{ $leg['baggage'] }}<br>
                        <span class="b">Meal</span> {{ $leg['meal'] ? 'YES' : 'NO' }}
                    </td>
                    <td>{{ $time12($leg['departure_time']) }}<br>{{ strtoupper($leg['from'] ?? '') }}<br>{{ $longDate($leg['departure_date']) }}</td>
                    <td class="plane">&#9992;</td>
                    <td>{{ $time12($leg['arrival_time']) }}<br>{{ strtoupper($leg['to'] ?? '') }}<br>{{ $longDate($leg['arrival_date']) }}</td>
                </tr>
            </table>
        </div>
    @endforeach

    @if ($f->isReturn())
        <p class="muted" style="margin-top: 8px;">Trip length: <span class="b">{{ $f->tripDays() }} days</span></p>
    @endif

    @if (count($terms))
        <h3>TERMS &amp; CONDITIONS:</h3>
        <ol class="terms">
            @foreach ($terms as $term)
                <li>{{ $term }}</li>
            @endforeach
        </ol>
    @endif

    {{-- Footer: logo + branding on the left, generated date on the right --}}
    <div class="footer">
        <table>
            <tr>
                @if ($logo)
                    <td style="width: 34px; vertical-align: middle;"><img src="{{ $logo }}" style="height: 28px; width: 28px;"></td>
                @endif
                <td style="vertical-align: middle;">
                    <div class="brand">{{ $site['site']['name'] }}</div>
                    @php
                        $contact = array_filter([
                            $site['contact']['phone'],
                            $site['contact']['whatsapp'] ? 'WhatsApp '.$site['contact']['whatsapp'] : null,
                            $site['contact']['email'],
                        ]);
                    @endphp
                    @if ($contact)<div>{{ implode(' · ', $contact) }}</div>@endif
                </td>
                <td style="text-align: right; vertical-align: middle; white-space: nowrap;">
                    Generated {{ now()->format('d M Y, h:i A') }}
                </td>
            </tr>
        </table>
    </div>
</body>
</html>
