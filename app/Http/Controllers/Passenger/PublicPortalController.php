<?php

namespace App\Http\Controllers\Passenger;

use App\Http\Controllers\Controller;
use App\Models\Cargo;
use App\Models\Setting;
use Illuminate\Http\Request;

/**
 * Renders public-facing landing, live schedule search, route board, and legal policy pages.
 */
class PublicPortalController extends Controller
{
    public function home()
    {
        $boardPreview = [];
        $count = 0;
        foreach (self::routeBoard() as $boardRow) {
            if ($count >= 4) {
                break;
            }
            $boardPreview[] = $boardRow;
            $count++;
        }

        return view('passenger.home', [
            'places' => self::places(),
            'board' => $boardPreview,
        ]);
    }

    public function schedules(Request $request)
    {
        $selectedOrigin = trim((string) $request->query('from', ''));
        if (strtolower($selectedOrigin) === 'all') {
            $selectedOrigin = '';
        }

        $selectedDestination = trim((string) $request->query('to', ''));
        if (strtolower($selectedDestination) === 'all') {
            $selectedDestination = '';
        }

        $selectedDate = trim((string) $request->query('date', ''));
        $minPassengers = max(0, (int) $request->query('passengers', 0));
        $selectedDateTs = $selectedDate !== '' ? strtotime($selectedDate) : false;

        $filteredTrips = [];
        foreach (self::trips() as $tripId => $trip) {
            $matchesOrigin = $this->matchesLocation((string) ($trip['from'] ?? ''), $selectedOrigin);
            $matchesDestination = $this->matchesLocation((string) ($trip['to'] ?? ''), $selectedDestination);

            $matchesDate = true;
            if ($selectedDateTs !== false) {
                $tripDateRaw = trim((string) ($trip['date'] ?? ''));
                $tripDateTs = $tripDateRaw !== '' ? strtotime($tripDateRaw) : false;
                if ($tripDateTs !== false) {
                    $matchesDate = (date('Y-m-d', $tripDateTs) === date('Y-m-d', $selectedDateTs));
                }
            }

            $matchesSeats = true;
            if ($minPassengers > 0) {
                $matchesSeats = empty($trip['cargo_only']) && ((int) ($trip['left'] ?? 0) >= $minPassengers);
            }

            if ($matchesOrigin && $matchesDestination && $matchesDate && $matchesSeats) {
                $filteredTrips[$tripId] = $trip;
            }
        }

        return view('passenger.schedules', [
            'trips' => $filteredTrips,
            'places' => self::places(),
            'from' => $selectedOrigin,
            'to' => $selectedDestination,
            'date' => $selectedDate,
            'passengers' => $minPassengers,
            'reservation' => self::activePassengerTicket('reservation'),
            'cargoReservation' => self::activeCargoTicket(),
        ]);
    }

    private function matchesLocation(string $tripLocation, string $searchInput): bool
    {
        $rawSearch = strtolower(trim((string) preg_replace('/\s+/', ' ', $searchInput)));
        if ($rawSearch === '' || $rawSearch === 'all') {
            return true;
        }

        $rawTrip = strtolower(trim((string) preg_replace('/\s+/', ' ', $tripLocation)));
        if ($rawTrip === '') {
            return false;
        }

        if (str_contains($rawTrip, $rawSearch)) {
            return true;
        }

        $normalizedTrip = trim((string) preg_replace('/\s+(port|pier)$/i', '', $rawTrip));
        $normalizedSearch = trim((string) preg_replace('/\s+(port|pier)$/i', '', $rawSearch));

        if ($normalizedSearch !== '' && str_contains($normalizedTrip, $normalizedSearch)) {
            return true;
        }

        return $normalizedTrip !== '' && str_contains($normalizedSearch, $normalizedTrip);
    }

    public function routeList()
    {
        return view('passenger.routes', ['board' => self::routeBoard()]);
    }

    public function privacyPolicy()
    {
        return view('public.legal', [
            'eyebrow' => 'LEGAL & COMPLIANCE',
            'pageTitle' => 'Privacy Policy',
            'effectiveDate' => 'January 1, 2026',
            'supportContact' => Setting::where('key', 'support_contact')->value('value') ?: 'support@sursea.example',
            'sections' => [
                [
                    'heading' => '1. Information We Collect',
                    'body' => 'SURSEA collects passenger contact details, trip reservations, waiting list entries, cargo declarations, and operator verification documents (business permit, government ID, vessel registration) solely to coordinate safe island-to-island travel in Surigao City.',
                ],
                [
                    'heading' => '2. How Your Data Is Used',
                    'body' => 'Reservation and cargo details are used to issue QR boarding passes, maintain accurate Philippine Coast Guard passenger manifests, manage vessel capacity limits, and send real-time schedule or waiting list notifications.',
                ],
                [
                    'heading' => '3. Access Control & Retention',
                    'body' => 'Account access is protected with hashed passwords, rate-limited authentication, and role-scoped Sanctum tokens. Operators can only view manifests and cargo assigned to their own registered vessel.',
                ],
                [
                    'heading' => '4. Your Rights',
                    'body' => 'You may update your profile details, change your password, or review your transaction history at any time from your account portal, or contact the Surigao City Maritime Development Office for account assistance.',
                ],
            ],
        ]);
    }

    public function termsOfService()
    {
        return view('public.legal', [
            'eyebrow' => 'LEGAL & COMPLIANCE',
            'pageTitle' => 'Terms of Service',
            'effectiveDate' => 'January 1, 2026',
            'supportContact' => Setting::where('key', 'support_contact')->value('value') ?: 'support@sursea.example',
            'sections' => [
                [
                    'heading' => '1. Seat Reservations & Boarding',
                    'body' => 'Passengers may hold one active seat or cargo booking at a time to ensure fair access to limited outrigger capacity. Please present your digital QR ticket at Surigao Port priority lanes before scheduled departure.',
                ],
                [
                    'heading' => '2. Waiting List & Cancellations',
                    'body' => 'When a trip reaches full capacity, passengers may join the waiting list. Operators promote queued passengers in order when seats open. Cancelled reservations automatically release seats back to the trip.',
                ],
                [
                    'heading' => '3. Cargo Declarations',
                    'body' => 'All cargo items must be accurately declared prior to boarding so operators can enforce safe vessel weight limits. Standard cargo fees are calculated per declared item unless adjusted by the vessel operator.',
                ],
                [
                    'heading' => '4. Operator Responsibilities',
                    'body' => 'Lantsa operators must submit valid maritime and business documentation for administrator approval before scheduling trips, and must keep departure statuses and passenger manifests up to date.',
                ],
            ],
        ]);
    }
}
