<?php

namespace App\Http\Controllers\Operator;

use App\Models\Cargo;
use App\Models\PassengerTransaction;
use App\Services\CargoItemParser;
use App\Services\PortalDataService;
use App\Services\TripLifecycleService;
use Illuminate\Http\Request;

/**
 * Handles operator-side cargo registration, fee adjustments, item edits, and delivery status updates.
 */
class OperatorCargoController extends OperatorBaseController
{
    public function cargoStore(Request $request)
    {
        $request->merge([
            'sender_contact' => self::normalizePhoneNumber($request->input('sender_contact')),
            'receiver_contact' => self::normalizePhoneNumber($request->input('receiver_contact')),
        ]);

        $formData = $request->validate([
            'sender' => 'required|string|max:100',
            'sender_contact' => ['required', 'string', 'max:20', 'regex:'.self::PH_PHONE_REGEX],
            'receiver' => 'required|string|max:100',
            'receiver_contact' => ['required', 'string', 'max:20', 'regex:'.self::PH_PHONE_REGEX],
            'route' => 'nullable|string|max:100',
            'fee' => 'nullable|integer|min:0|max:10000000',
            'cargo_name' => 'nullable|array|max:20',
            'cargo_name.*' => 'nullable|string|max:80',
            'cargo_qty' => 'nullable|array|max:20',
            'cargo_qty.*' => 'nullable|integer|min:1|max:99',
            'items' => 'nullable|string|max:255',
            'qty' => 'nullable|integer|min:1|max:9999',
        ], self::phPhoneMessages(['sender_contact', 'receiver_contact']));

        $parsedCargo = CargoItemParser::parse($formData);
        if ($parsedCargo['error'] !== null) {
            return redirect()->route('operator.module', 'cargo')
                ->withErrors(['cargo_name' => $parsedCargo['error']])
                ->withInput();
        }
        $itemsDescription = $parsedCargo['items'];
        $totalQuantity = $parsedCargo['qty'];

        $vesselName = $this->currentVessel() ?: $request->session()->get('user.lantsa', 'Lantsa');
        $routeName = (isset($formData['route']) && $formData['route'] !== '') ? $formData['route'] : 'Surigao City → Dinagat';
        $unitCargoFee = PortalDataService::resolveRouteCargoFee($vesselName, $routeName);

        $cargoFee = (array_key_exists('fee', $formData) && $formData['fee'] !== null && $formData['fee'] !== '')
            ? (int) $formData['fee']
            : ($totalQuantity * $unitCargoFee);

        $referenceCode = self::generateReferenceCode(Cargo::class, self::CARGO_TICKET_PREFIX);
        $trip = TripLifecycleService::findOpenOrLatestTrip($vesselName, $routeName);
        if ($trip && $trip->isClosed()) {
            return redirect()->route('operator.module', 'cargo')
                ->withErrors(['cargo' => 'The selected route trip is already '.$trip->status.' and cannot accept new cargo.'])
                ->withInput();
        }
        $tripCode = null;
        $tripDeparture = '12:00 PM';
        if ($trip !== null) {
            $tripCode = $trip->code;
            $tripDeparture = $trip->departure;
        }

        Cargo::create([
            'ref' => $referenceCode,
            'user_id' => null,
            'trip_code' => $tripCode,
            'sender' => $formData['sender'],
            'sender_contact' => $formData['sender_contact'],
            'receiver' => $formData['receiver'],
            'receiver_contact' => $formData['receiver_contact'],
            'items' => $itemsDescription,
            'qty' => $totalQuantity,
            'route' => $routeName,
            'departure' => $tripDeparture,
            'lantsa' => $vesselName,
            'fee' => $cargoFee,
            'status' => 'Pending',
        ]);

        self::adjustTripCargoCount($trip, $totalQuantity);

        $this->recordActivity('Cargo', 'Recorded new cargo', $referenceCode.' (₱'.$cargoFee.')');

        return redirect()->route('operator.module', 'cargo')
            ->with('status', 'Cargo '.$referenceCode.' ('.$itemsDescription.' · ₱'.$cargoFee.') recorded for '.$vesselName.'.');
    }

    public function cargoAmount(Request $request)
    {
        $formData = $request->validate([
            'ref' => 'required|string',
            'fee' => 'required|integer|min:0|max:10000000',
        ]);

        $cargo = Cargo::where('ref', $formData['ref'])
            ->where('lantsa', $this->currentVessel())
            ->first();

        if (! $cargo) {
            return redirect()->route('operator.module', 'cargo')
                ->withErrors(['cargo' => 'Cargo '.$formData['ref'].' could not be found for your vessel.']);
        }

        if ($cargo->status === 'Cancelled') {
            return redirect()->route('operator.module', 'cargo')
                ->withErrors(['cargo' => 'Cancelled cargo '.$cargo->ref.' cannot have its amount updated.']);
        }

        $cargo->fee = (int) $formData['fee'];
        $cargo->save();

        PassengerTransaction::where('ref', $cargo->ref)
            ->update(['total' => (int) $formData['fee']]);

        $this->recordActivity('Cargo', 'Updated cargo amount', $cargo->ref.' (₱'.(int) $formData['fee'].')');

        return redirect()->route('operator.module', 'cargo')
            ->with('status', 'Cargo '.$formData['ref'].' total amount set to ₱'.number_format((int) $formData['fee']).'.');
    }

    public function cargoUpdate(Request $request)
    {
        $request->merge([
            'sender_contact' => self::normalizePhoneNumber($request->input('sender_contact')),
            'receiver_contact' => self::normalizePhoneNumber($request->input('receiver_contact')),
        ]);

        $formData = $request->validate([
            'ref' => 'required|string',
            'sender' => 'required|string|max:100',
            'sender_contact' => ['required', 'string', 'max:20', 'regex:'.self::PH_PHONE_REGEX],
            'receiver' => 'required|string|max:100',
            'receiver_contact' => ['required', 'string', 'max:20', 'regex:'.self::PH_PHONE_REGEX],
            'cargo_name' => 'nullable|array|max:20',
            'cargo_name.*' => 'nullable|string|max:80',
            'cargo_qty' => 'nullable|array|max:20',
            'cargo_qty.*' => 'nullable|integer|min:1|max:99',
            'items' => 'required_without:cargo_name|nullable|string|max:255',
            'qty' => 'required_without:cargo_name|nullable|integer|min:1|max:9999',
            'fee' => 'required|integer|min:0|max:10000000',
            'status' => 'required|in:Pending,In transit,Delivered,Failed',
        ], self::phPhoneMessages(['sender_contact', 'receiver_contact']));

        $cargo = Cargo::where('ref', $formData['ref'])
            ->where('lantsa', $this->currentVessel())
            ->first();

        if (! $cargo) {
            return redirect()->route('operator.module', 'cargo')
                ->withErrors(['cargo' => 'Cargo '.$formData['ref'].' could not be found for your vessel.']);
        }

        if ($cargo->status === 'Cancelled') {
            return redirect()->route('operator.module', 'cargo')
                ->withErrors(['cargo' => 'Cancelled cargo '.$cargo->ref.' cannot be reactivated or edited.']);
        }

        $parsedCargo = CargoItemParser::parse(
            $formData,
            ! (isset($formData['cargo_name']) && is_array($formData['cargo_name']))
        );
        if ($parsedCargo['error'] !== null) {
            $message = $parsedCargo['error'] === 'Please enter at least one cargo item.'
                ? 'Please add at least one cargo item.'
                : $parsedCargo['error'];

            return back()->withErrors(['cargo_name' => $message])->withInput();
        }
        $itemsDescription = $parsedCargo['items'];
        $newQty = $parsedCargo['qty'];

        $oldQty = (int) $cargo->qty;
        $oldActive = ! in_array($cargo->status, ['Cancelled', 'Failed'], true);
        $newActive = ! in_array($formData['status'], ['Cancelled', 'Failed'], true);

        $cargo->update([
            'sender' => $formData['sender'],
            'sender_contact' => $formData['sender_contact'],
            'receiver' => $formData['receiver'],
            'receiver_contact' => $formData['receiver_contact'],
            'items' => $itemsDescription,
            'qty' => $newQty,
            'fee' => (int) $formData['fee'],
            'status' => $formData['status'],
        ]);

        $trip = self::findTripForRecord($cargo->trip_code, $cargo->lantsa, $cargo->route, $cargo->departure);
        $oldQtyForTrip = $oldActive ? $oldQty : 0;
        $newQtyForTrip = $newActive ? $newQty : 0;
        $delta = $newQtyForTrip - $oldQtyForTrip;
        self::adjustTripCargoCount($trip, $delta);

        PassengerTransaction::where('ref', $cargo->ref)->update([
            'name' => $formData['sender'],
            'sender' => $formData['sender'],
            'sender_contact' => $formData['sender_contact'],
            'receiver' => $formData['receiver'],
            'receiver_contact' => $formData['receiver_contact'],
            'items' => $itemsDescription,
            'cargo_qty' => $newQty,
            'qty' => $newQty,
            'total' => (int) $formData['fee'],
            'status' => $formData['status'],
        ]);

        $this->recordActivity('Cargo', 'Updated cargo details', $cargo->ref.' ('.$itemsDescription.' · ₱'.(int) $formData['fee'].')');

        return redirect()->route('operator.module', 'cargo')
            ->with('status', 'Cargo '.$formData['ref'].' details updated.');
    }

    public function cargoStatus(Request $request, string $referenceCode)
    {
        $formData = $request->validate(['status' => 'required|in:Pending,In transit,Delivered,Failed']);

        $cargo = Cargo::where('ref', $referenceCode)
            ->where('lantsa', $this->currentVessel())
            ->first();

        if (! $cargo) {
            return redirect()->route('operator.module', 'cargo')
                ->withErrors(['cargo' => 'Cargo '.$referenceCode.' could not be found for your vessel.']);
        }
        if ($cargo->status === 'Cancelled') {
            return redirect()->route('operator.module', 'cargo')
                ->withErrors(['cargo' => 'Cancelled cargo '.$referenceCode.' cannot be updated.']);
        }

        self::updateCargoStatusRecord($cargo, $formData['status']);
        $this->recordActivity('Cargo', 'Updated cargo status to '.$formData['status'], $referenceCode);

        return redirect()->route('operator.module', 'cargo')
            ->with('status', 'Cargo '.$referenceCode.' updated to "'.$formData['status'].'".');
    }

    public function cargoDelete(string $referenceCode)
    {
        $cargo = Cargo::where('ref', $referenceCode)
            ->where('lantsa', $this->currentVessel())
            ->first();

        if (! $cargo) {
            return redirect()->route('operator.module', 'cargo')
                ->withErrors(['cargo' => 'Cargo '.$referenceCode.' could not be found for your vessel.']);
        }

        self::deleteCargoRecord($cargo);
        $this->recordActivity('Cargo', 'Deleted cargo shipment', $referenceCode);

        return redirect()->route('operator.module', 'cargo')
            ->with('status', 'Cargo '.$referenceCode.' deleted from cargo list.');
    }
}
