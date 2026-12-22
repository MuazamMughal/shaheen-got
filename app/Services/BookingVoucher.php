<?php

namespace App\Services;

use App\Enums\BookingStatus;
use App\Models\Booking;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Support\Facades\Storage;

/** Builds the booking PDF. Used by the download buttons and the confirmation email. */
class BookingVoucher
{
    public function __construct(private readonly SettingsService $settings) {}

    public function render(Booking $booking, bool $showPrices, bool $showPnr): string
    {
        return Pdf::loadHTML($this->html($booking, $showPrices, $showPnr))
            ->setPaper('a4')->setOption('isFontSubsettingEnabled', true)->output();
    }

    /** The ticket as HTML (what goes into the PDF). */
    public function html(Booking $booking, bool $showPrices, bool $showPnr): string
    {
        $booking->loadMissing(['passengers', 'agent.agency', 'flight' => fn ($q) => $q->with(['sector', 'category', 'airline', 'baggageType', 'returnBaggageType'])]);

        $logo = $this->settings->get('site.logo')
            ? storage_path('app/public/'.$this->settings->get('site.logo'))
            : public_path('images/logo.png');

        $airlineLogo = $booking->flight->airline?->logo
            ? Storage::disk('public')->path($booking->flight->airline->logo)
            : null;

        return view('pdf.booking', [
            'booking' => $booking,
            'showPrices' => $showPrices,
            'showPnr' => $showPnr,
            'site' => $this->settings->publicSettings(),
            'theme' => $this->settings->theme(),
            'terms' => $this->settings->voucherTerms(),
            'logo' => self::dataUri($logo),
            'airlineLogo' => self::dataUri($airlineLogo),
        ])->render();
    }

    /** Inline an image file for dompdf (it can't fetch the app's own URLs). */
    private static function dataUri(?string $path): ?string
    {
        if (! $path || ! is_file($path)) {
            return null;
        }
        $mime = mime_content_type($path) ?: 'image/png';

        return str_starts_with($mime, 'image/') ? "data:{$mime};base64,".base64_encode(file_get_contents($path)) : null;
    }

    /** PNR is shown to admins always, to everyone else once confirmed. */
    public static function pnrVisible(Booking $booking, bool $isAdmin): bool
    {
        return $isAdmin || $booking->status === BookingStatus::Confirmed;
    }
}
