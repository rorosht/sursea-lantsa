<?php

namespace Database\Seeders;

use App\Models\ActivityLog;
use App\Models\Cargo;
use App\Models\Lantsa;
use App\Models\Manifest;
use App\Models\PassengerTransaction;
use App\Models\Trip;
use App\Models\User;
use App\Services\PortalDataService;
use App\Services\TripLifecycleService;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;

class PassengerTransactionsSeeder extends Seeder
{
    /**
     * Seed realistic passenger accounts and idempotent passenger/cargo transactions for active operators.
     */
    public function run(): void
    {
        $passengers = $this->seedPassengers();
        $lantsas = Lantsa::where('status', 'Active')->orderBy('id')->get();

        $vesselSlot = 0;
        $touchedTrips = [];

        foreach ($lantsas as $lantsa) {
            $openTrips = Trip::forVessel($lantsa->lantsa)->open()->orderBy('id')->get();
            if ($openTrips->isEmpty()) {
                continue;
            }

            $vesselSlot++;
            $primaryTrip = $openTrips->first();
            $secondaryTrip = $openTrips->get(1) ?? $primaryTrip;
            $fare = (int) ($lantsa->fare > 0 ? $lantsa->fare : 150);
            $cargoFee = PortalDataService::resolveRouteCargoFee($lantsa->lantsa, $primaryTrip->route);
            $operatorUserId = User::where('role', User::ROLE_OPERATOR)
                ->where('lantsa', $lantsa->lantsa)
                ->value('id');

            $vesselPassengers = $this->passengersForVessel($passengers, $vesselSlot);
            $supportsCargo = $lantsa->type !== 'Passenger Only'
                && (int) $primaryTrip->cargo_capacity > 0
                && $cargoFee > 0;

            $seatMap = [];

            if ((int) $primaryTrip->capacity > 0) {
                $manifestSpecs = [
                    [
                        'seq' => 1,
                        'passenger' => $vesselPassengers[0],
                        'trip' => $primaryTrip,
                        'category' => 'Seat Reservation',
                        'passengers' => 1,
                        'assign_seat' => true,
                        'cargo_qty' => 0,
                        'cargo_desc' => 'None',
                        'total' => $fare,
                        'is_waitlist' => false,
                        'active_for_user' => false,
                        'status' => 'Checked in',
                        'date' => $primaryTrip->date,
                        'operator_action' => 'Checked in passenger ticket',
                    ],
                    [
                        'seq' => 2,
                        'passenger' => $vesselPassengers[1],
                        'trip' => $primaryTrip,
                        'category' => 'Seat Reservation',
                        'passengers' => 2,
                        'assign_seat' => false,
                        'cargo_qty' => 0,
                        'cargo_desc' => 'None',
                        'total' => $fare * 2,
                        'is_waitlist' => false,
                        'active_for_user' => true,
                        'status' => 'Reserved',
                        'date' => $primaryTrip->date,
                        'operator_action' => null,
                    ],
                    [
                        'seq' => 3,
                        'passenger' => $vesselPassengers[2],
                        'trip' => $secondaryTrip,
                        'category' => 'Seat Reservation',
                        'passengers' => 1,
                        'assign_seat' => false,
                        'cargo_qty' => $supportsCargo ? 2 : 0,
                        'cargo_desc' => $supportsCargo ? 'Dry Goods (2)' : 'None',
                        'total' => $supportsCargo ? ($fare + (2 * $cargoFee)) : $fare,
                        'is_waitlist' => false,
                        'active_for_user' => true,
                        'status' => 'Reserved',
                        'date' => $secondaryTrip->date,
                        'operator_action' => null,
                    ],
                    [
                        'seq' => 4,
                        'passenger' => $vesselPassengers[3],
                        'trip' => $primaryTrip,
                        'category' => 'Waitlist Reservation',
                        'passengers' => 1,
                        'assign_seat' => false,
                        'cargo_qty' => 0,
                        'cargo_desc' => 'None',
                        'total' => $fare,
                        'is_waitlist' => true,
                        'active_for_user' => true,
                        'status' => 'Waiting',
                        'date' => 'Dec 12, 2026',
                        'operator_action' => null,
                    ],
                    [
                        'seq' => 5,
                        'passenger' => $vesselPassengers[4],
                        'trip' => $primaryTrip,
                        'category' => 'Waitlist Reservation',
                        'passengers' => 1,
                        'assign_seat' => true,
                        'cargo_qty' => 0,
                        'cargo_desc' => 'None',
                        'total' => $fare,
                        'is_waitlist' => true,
                        'active_for_user' => true,
                        'status' => 'Moved to seat',
                        'date' => $primaryTrip->date,
                        'operator_action' => 'Promoted passenger to confirmed seat',
                    ],
                    [
                        'seq' => 6,
                        'passenger' => $vesselPassengers[5],
                        'trip' => $secondaryTrip,
                        'category' => 'Seat Reservation',
                        'passengers' => 1,
                        'assign_seat' => false,
                        'cargo_qty' => 0,
                        'cargo_desc' => 'None',
                        'total' => $fare,
                        'is_waitlist' => false,
                        'active_for_user' => false,
                        'status' => 'Cancelled',
                        'date' => $secondaryTrip->date,
                        'operator_action' => null,
                    ],
                ];

                if ($vesselSlot === 1 || $vesselSlot === 2) {
                    $existingUsername = $vesselSlot === 1 ? 'passenger2' : 'passenger3';
                    $existingPassenger = User::where('username', $existingUsername)->first();
                    if ($existingPassenger && PassengerTransaction::forPassenger($existingPassenger->id, $existingPassenger->username)->count() === 0) {
                        $manifestSpecs[] = [
                            'seq' => 7,
                            'passenger' => $existingPassenger,
                            'trip' => $primaryTrip,
                            'category' => 'Seat Reservation',
                            'passengers' => 1,
                            'assign_seat' => false,
                            'cargo_qty' => 0,
                            'cargo_desc' => 'None',
                            'total' => $fare,
                            'is_waitlist' => false,
                            'active_for_user' => true,
                            'status' => 'Reserved',
                            'date' => $primaryTrip->date,
                            'operator_action' => null,
                        ];
                    }
                }

                foreach ($manifestSpecs as $spec) {
                    $ref = sprintf('1000-0%d00%d', $vesselSlot, $spec['seq']);
                    $txCode = sprintf('TX-S%dP%d', $vesselSlot, $spec['seq']);
                    /** @var Trip $trip */
                    $trip = $spec['trip'];
                    /** @var User $passenger */
                    $passenger = $spec['passenger'];

                    $touchedTrips[$trip->id] = $trip;

                    if (Manifest::where('ref', $ref)->exists()) {
                        continue;
                    }

                    $seatNumber = $spec['assign_seat']
                        ? $this->nextAvailableSeat($trip, $seatMap)
                        : null;

                    $departure = strtoupper((string) $trip->departure);

                    Manifest::create([
                        'ref' => $ref,
                        'user_id' => $passenger->id,
                        'username' => $passenger->username,
                        'trip_code' => $trip->code,
                        'name' => $passenger->name,
                        'contact' => $passenger->contact,
                        'route' => $trip->route,
                        'departure' => $departure,
                        'date' => $spec['date'],
                        'lantsa' => $lantsa->lantsa,
                        'passengers' => $spec['passengers'],
                        'seat_number' => $seatNumber,
                        'cargo_qty' => $spec['cargo_qty'],
                        'cargo_desc' => $spec['cargo_desc'],
                        'total' => $spec['total'],
                        'is_waitlist' => $spec['is_waitlist'],
                        'active_for_user' => $spec['active_for_user'],
                        'status' => $spec['status'],
                    ]);

                    if (! PassengerTransaction::where('tx_code', $txCode)->exists()) {
                        PassengerTransaction::create([
                            'tx_code' => $txCode,
                            'user_id' => $passenger->id,
                            'username' => $passenger->username,
                            'ref' => $ref,
                            'category' => $spec['category'],
                            'type' => 'passenger',
                            'name' => $passenger->name,
                            'contact' => $passenger->contact,
                            'route' => $trip->route,
                            'date' => $spec['date'].', '.$departure,
                            'lantsa' => $lantsa->lantsa,
                            'passengers' => $spec['passengers'],
                            'cargo_qty' => $spec['cargo_qty'],
                            'qty' => $spec['cargo_qty'],
                            'items' => $spec['cargo_desc'],
                            'total' => $spec['total'],
                            'status' => $spec['status'],
                        ]);
                    }

                    $passengerAction = $spec['is_waitlist']
                        ? 'Joined waiting list'
                        : 'Reserved seat ticket';
                    $passengerLogStatus = $spec['status'] === 'Cancelled' ? 'Cancelled' : 'Completed';

                    ActivityLog::create([
                        'user_id' => $passenger->id,
                        'role' => 'passenger',
                        'lantsa' => $lantsa->lantsa,
                        'module' => $spec['is_waitlist'] ? 'Waiting List' : 'Seat Reservation',
                        'action' => $passengerAction,
                        'detail' => $ref.' · '.$trip->route.' (₱'.$spec['total'].')',
                        'status' => $passengerLogStatus,
                    ]);

                    if ($spec['operator_action'] !== null) {
                        ActivityLog::create([
                            'user_id' => $operatorUserId,
                            'role' => 'operator',
                            'lantsa' => $lantsa->lantsa,
                            'module' => $spec['is_waitlist'] ? 'Waiting List' : 'Boarding & Manifest',
                            'action' => $spec['operator_action'],
                            'detail' => $ref.' ('.$passenger->name.')',
                            'status' => 'Completed',
                        ]);
                    }
                }
            }

            if ($supportsCargo) {
                $cargoPassengers = $this->cargoPassengersForVessel($vesselPassengers);
                $cargoSpecs = [
                    [
                        'seq' => 1,
                        'passenger' => $cargoPassengers[0],
                        'trip' => $primaryTrip,
                        'items' => 'Rice Sacks (3), Canned Goods (2)',
                        'qty' => 5,
                        'fee' => 5 * $cargoFee,
                        'receiver' => 'Elena Morales',
                        'receiver_contact' => '09172001001',
                        'status' => 'Checked in',
                        'operator_action' => 'Updated cargo status to Checked in',
                    ],
                    [
                        'seq' => 2,
                        'passenger' => $cargoPassengers[1],
                        'trip' => $primaryTrip,
                        'items' => 'Fresh Produce Box (2), Bottled Water (4)',
                        'qty' => 6,
                        'fee' => 6 * $cargoFee,
                        'receiver' => 'Roberto Cruz',
                        'receiver_contact' => '09172001002',
                        'status' => 'Pending',
                        'operator_action' => null,
                    ],
                    [
                        'seq' => 3,
                        'passenger' => $cargoPassengers[2],
                        'trip' => $secondaryTrip,
                        'items' => 'Hardware Supplies (2)',
                        'qty' => 2,
                        'fee' => 2 * $cargoFee,
                        'receiver' => 'Lorna Navarro',
                        'receiver_contact' => '09172001003',
                        'status' => 'Delivered',
                        'operator_action' => 'Updated cargo status to Delivered',
                    ],
                ];

                foreach ($cargoSpecs as $spec) {
                    $ref = sprintf('2000-0%d00%d', $vesselSlot, $spec['seq']);
                    $txCode = sprintf('TX-S%dC%d', $vesselSlot, $spec['seq']);
                    /** @var Trip $trip */
                    $trip = $spec['trip'];
                    /** @var User $passenger */
                    $passenger = $spec['passenger'];

                    $touchedTrips[$trip->id] = $trip;

                    if (Cargo::where('ref', $ref)->exists()) {
                        continue;
                    }

                    $departure = strtoupper((string) $trip->departure);

                    Cargo::create([
                        'ref' => $ref,
                        'user_id' => $passenger->id,
                        'trip_code' => $trip->code,
                        'sender' => $passenger->name,
                        'sender_contact' => $passenger->contact,
                        'receiver' => $spec['receiver'],
                        'receiver_contact' => $spec['receiver_contact'],
                        'items' => $spec['items'],
                        'qty' => $spec['qty'],
                        'route' => $trip->route,
                        'departure' => $departure,
                        'lantsa' => $lantsa->lantsa,
                        'fee' => $spec['fee'],
                        'status' => $spec['status'],
                    ]);

                    if (! PassengerTransaction::where('tx_code', $txCode)->exists()) {
                        PassengerTransaction::create([
                            'tx_code' => $txCode,
                            'user_id' => $passenger->id,
                            'username' => $passenger->username,
                            'ref' => $ref,
                            'category' => 'Cargo Delivery',
                            'type' => 'cargo',
                            'name' => $passenger->name,
                            'contact' => $passenger->contact,
                            'sender' => $passenger->name,
                            'sender_contact' => $passenger->contact,
                            'receiver' => $spec['receiver'],
                            'receiver_contact' => $spec['receiver_contact'],
                            'route' => $trip->route,
                            'date' => $trip->date.', '.$departure,
                            'lantsa' => $lantsa->lantsa,
                            'passengers' => 0,
                            'cargo_qty' => $spec['qty'],
                            'qty' => $spec['qty'],
                            'items' => $spec['items'],
                            'total' => $spec['fee'],
                            'status' => $spec['status'],
                        ]);
                    }

                    ActivityLog::create([
                        'user_id' => $passenger->id,
                        'role' => 'passenger',
                        'lantsa' => $lantsa->lantsa,
                        'module' => 'Cargo Delivery',
                        'action' => 'Booked cargo shipment',
                        'detail' => $ref.' · '.$spec['items'].' (₱'.$spec['fee'].')',
                        'status' => 'Completed',
                    ]);

                    if ($spec['operator_action'] !== null) {
                        ActivityLog::create([
                            'user_id' => $operatorUserId,
                            'role' => 'operator',
                            'lantsa' => $lantsa->lantsa,
                            'module' => 'Cargo',
                            'action' => $spec['operator_action'],
                            'detail' => $ref.' ('.$spec['items'].')',
                            'status' => 'Completed',
                        ]);
                    }
                }
            }
        }

        foreach ($touchedTrips as $trip) {
            $this->recalculateTripCounts($trip->fresh());
        }
    }

    /**
     * @return array<int, User>
     */
    private function seedPassengers(): array
    {
        $definitions = [
            ['username' => 'maria.santos', 'name' => 'Maria Santos', 'email' => 'maria.santos@example.com', 'contact' => '09171001001'],
            ['username' => 'juan.delacruz', 'name' => 'Juan Dela Cruz', 'email' => 'juan.delacruz@example.com', 'contact' => '09171001002'],
            ['username' => 'elena.reyes', 'name' => 'Elena Reyes', 'email' => 'elena.reyes@example.com', 'contact' => '09171001003'],
            ['username' => 'carlo.mendoza', 'name' => 'Carlo Mendoza', 'email' => 'carlo.mendoza@example.com', 'contact' => '09171001004'],
            ['username' => 'grace.villanueva', 'name' => 'Grace Villanueva', 'email' => 'grace.villanueva@example.com', 'contact' => '09171001005'],
            ['username' => 'mark.bautista', 'name' => 'Mark Bautista', 'email' => 'mark.bautista@example.com', 'contact' => '09171001006'],
            ['username' => 'angelica.ramos', 'name' => 'Angelica Ramos', 'email' => 'angelica.ramos@example.com', 'contact' => '09171001007'],
            ['username' => 'paolo.navarro', 'name' => 'Paolo Navarro', 'email' => 'paolo.navarro@example.com', 'contact' => '09171001008'],
            ['username' => 'sofia.garcia', 'name' => 'Sofia Garcia', 'email' => 'sofia.garcia@example.com', 'contact' => '09171001009'],
            ['username' => 'miguel.torres', 'name' => 'Miguel Torres', 'email' => 'miguel.torres@example.com', 'contact' => '09171001010'],
            ['username' => 'camille.flores', 'name' => 'Camille Flores', 'email' => 'camille.flores@example.com', 'contact' => '09171001011'],
            ['username' => 'daniel.aquino', 'name' => 'Daniel Aquino', 'email' => 'daniel.aquino@example.com', 'contact' => '09171001012'],
        ];

        $users = [];
        foreach ($definitions as $data) {
            $existingByUsername = User::where('username', $data['username'])->first();
            if ($existingByUsername) {
                $users[] = $existingByUsername;
                continue;
            }

            $existingByContact = User::where('contact', $data['contact'])->first();
            if ($existingByContact) {
                $users[] = $existingByContact;
                continue;
            }

            $users[] = User::firstOrCreate(
                ['username' => $data['username']],
                [
                    'name' => $data['name'],
                    'email' => $data['email'],
                    'password' => Hash::make('password'),
                    'role' => User::ROLE_PASSENGER,
                    'contact' => $data['contact'],
                    'approved' => true,
                    'application_status' => 'Approved',
                ]
            );
        }

        return $users;
    }

    /**
     * Select distinct passenger accounts per vessel slot without overlapping active bookings.
     *
     * @param  array<int, User>  $passengers
     * @return array<int, User>
     */
    private function passengersForVessel(array $passengers, int $vesselSlot): array
    {
        if ($vesselSlot === 1) {
            return [
                $passengers[0],
                $passengers[1],
                $passengers[2],
                $passengers[3],
                $passengers[4],
                $passengers[5],
                $passengers[6],
            ];
        }

        if ($vesselSlot === 2) {
            // Indices 7..11: index 7 is used for Checked in + Cancelled (both active_for_user = false).
            return [
                $passengers[7],
                $passengers[8],
                $passengers[9],
                $passengers[10],
                $passengers[11],
                $passengers[7],
                $passengers[7],
            ];
        }

        $total = count($passengers);
        $offset = (($vesselSlot - 1) * 5) % $total;

        return [
            $passengers[$offset % $total],
            $passengers[($offset + 1) % $total],
            $passengers[($offset + 2) % $total],
            $passengers[($offset + 3) % $total],
            $passengers[($offset + 4) % $total],
            $passengers[$offset % $total],
            $passengers[($offset + 5) % $total],
        ];
    }

    /**
     * Pick passengers from the vessel slice who do not hold an active seat reservation.
     *
     * @param  array<int, User>  $vesselPassengers
     * @return array<int, User>
     */
    private function cargoPassengersForVessel(array $vesselPassengers): array
    {
        return [
            $vesselPassengers[6],
            $vesselPassengers[0],
            $vesselPassengers[5],
        ];
    }

    /**
     * @param  array<int, array<int, string>>  $seatMap
     */
    private function nextAvailableSeat(Trip $trip, array &$seatMap): ?string
    {
        if (! isset($seatMap[$trip->id])) {
            $usedSeats = Manifest::where('trip_code', $trip->code)
                ->whereNull('archived_at')
                ->whereNotNull('seat_number')
                ->where('seat_number', '!=', '')
                ->get()
                ->filter(fn (Manifest $m): bool => $m->occupiesSeats())
                ->pluck('seat_number')
                ->map(fn (string $seat): string => strtoupper(trim($seat)))
                ->all();

            $seatMap[$trip->id] = array_flip($usedSeats);
        }

        foreach ($trip->seatGrid()['all'] as $candidate) {
            $code = strtoupper($candidate);
            if (! isset($seatMap[$trip->id][$code])) {
                $seatMap[$trip->id][$code] = true;

                return $code;
            }
        }

        return null;
    }

    private function recalculateTripCounts(?Trip $trip): void
    {
        if (! $trip) {
            return;
        }

        $reserved = (int) Manifest::where('trip_code', $trip->code)
            ->whereNull('archived_at')
            ->get()
            ->filter(fn (Manifest $m): bool => $m->occupiesSeats())
            ->sum('passengers');

        $cargoCount = (int) Cargo::where('trip_code', $trip->code)
            ->whereNull('archived_at')
            ->whereNotIn('status', ['Cancelled', 'Failed'])
            ->sum('qty');

        $capacity = max(0, (int) $trip->capacity);
        $clampedReserved = $capacity > 0 ? min($capacity, $reserved) : 0;
        $remaining = max(0, $capacity - $clampedReserved);

        $trip->reserved = $clampedReserved;
        $trip->cargo_count = max(0, $cargoCount);
        $trip->seats_left = TripLifecycleService::resolveSeatsLeftLabel($capacity, $clampedReserved, (string) $trip->status);

        if ($capacity > 0) {
            $derivedStatus = $remaining === 0
                ? 'Full'
                : ($remaining <= 5 ? 'Almost Full' : 'Available');

            if (! in_array($trip->op_status, ['Arrived', 'Completed', 'Cancelled', 'Not Available', 'On Going', 'Boarding'], true)) {
                $trip->op_status = $derivedStatus;
            }

            if (in_array($trip->status, ['Available', 'Almost Full', 'Full'], true)) {
                $trip->status = $derivedStatus;
            } elseif ($trip->status === 'Scheduled' && $remaining === 0) {
                $trip->status = 'Full';
            }
        }

        $trip->save();
    }
}
