<?php

namespace App\Http\Controllers\Passenger;

use App\Http\Controllers\Controller;
use App\Models\Cargo;
use App\Models\Manifest;
use App\Models\PassengerTransaction;
use App\Models\Trip;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

/**
 * Manages passenger notifications, profile/username updates, password security, preferences, and transaction history.
 */
class PassengerAccountController extends PassengerBaseController
{
    public function notifications()
    {
        return view('passenger.notifications', [
            'notifications' => self::passengerNotifications(),
        ]);
    }

    public function notificationRead(Request $request, string $notificationId)
    {
        self::markNotificationsRead('passenger_notif_read', [$notificationId]);

        return self::safeNotificationRedirect($request, 'passenger.notifications');
    }

    public function notificationsReadAll()
    {
        $ids = array_map(fn ($n) => $n['id'], self::passengerNotifications());
        self::markNotificationsRead('passenger_notif_read', $ids);
        session()->forget('passenger_notif_all_read');

        return redirect()->route('passenger.notifications')
            ->with('status', 'All notifications marked as read.');
    }

    public function profile()
    {
        $passengerUser = session('user', [
            'name' => '',
            'username' => '',
            'email' => '',
            'contact' => '',
        ]);

        if (! empty($passengerUser['id'])) {
            $databaseUser = User::find($passengerUser['id']);
            if ($databaseUser) {
                $passengerUser = self::userToArray($databaseUser);
            }
        }

        return view('passenger.profile', [
            'user' => $passengerUser,
            'transactions' => self::passengerTransactions(),
            'activities' => self::passengerActivityLog(),
        ]);
    }

    public function profileSave(Request $request)
    {
        $request->merge([
            'username' => trim((string) $request->input('username')),
            'email' => trim((string) $request->input('email')),
            'contact' => self::normalizePhoneNumber($request->input('contact')),
            'emergency_contact' => $request->filled('emergency_contact')
                ? self::normalizePhoneNumber($request->input('emergency_contact'))
                : null,
        ]);

        $formData = $request->validate([
            'name' => 'required|string|max:100',
            'username' => ['required', 'string', 'min:3', 'max:50', 'regex:/^[A-Za-z0-9._-]+$/'],
            'email' => 'required|email|max:100',
            'contact' => ['required', 'string', 'max:20', 'regex:'.self::PH_PHONE_REGEX],
            'address' => 'nullable|string|max:150',
            'emergency_contact' => ['nullable', 'string', 'max:20', 'regex:'.self::PH_PHONE_REGEX],
        ], array_merge(
            self::phPhoneMessages(['contact', 'emergency_contact']),
            [
                'username.regex' => 'Username may only contain letters, numbers, dots, underscores, and hyphens.',
            ]
        ));

        $passengerUser = self::currentUser();
        if ($passengerUser) {
            $duplicateUsername = User::whereRaw('LOWER(username) = ?', [strtolower(trim($formData['username']))])
                ->where('id', '!=', $passengerUser->id)
                ->exists();
            if ($duplicateUsername) {
                return redirect()->back()
                    ->withErrors(['username' => 'That username is already used by another account.'])
                    ->withInput();
            }

            $duplicateEmail = User::whereRaw('LOWER(email) = ?', [strtolower(trim($formData['email']))])
                ->where('id', '!=', $passengerUser->id)
                ->exists();
            if ($duplicateEmail) {
                return redirect()->back()
                    ->withErrors(['email' => 'That email address is already used by another account.'])
                    ->withInput();
            }

            if (self::contactExists($formData['contact'], $passengerUser->id)) {
                return redirect()->back()
                    ->withErrors(['contact' => 'That contact number is already used by another account.'])
                    ->withInput();
            }

            $previousUsername = strtolower(trim((string) $passengerUser->username));
            $newUsername = trim($formData['username']);
            $normalizedNewUsername = strtolower($newUsername);

            $passengerUser->update([
                'name' => $formData['name'],
                'username' => $newUsername,
                'email' => $formData['email'],
                'contact' => $formData['contact'],
                'address' => $request->has('address') ? $formData['address'] : $passengerUser->address,
                'emergency_contact' => $request->has('emergency_contact') ? $formData['emergency_contact'] : $passengerUser->emergency_contact,
            ]);

            if ($previousUsername !== '' && $previousUsername !== $normalizedNewUsername) {
                Manifest::where('user_id', $passengerUser->id)
                    ->update(['username' => $normalizedNewUsername]);

                PassengerTransaction::where('user_id', $passengerUser->id)
                    ->update(['username' => $normalizedNewUsername]);
            }

            session(['user' => self::userToArray($passengerUser)]);
            $this->recordPassengerActivity('Profile', 'Updated profile details', $passengerUser->name.' ('.$passengerUser->email.')');
        }

        return redirect()->route('passenger.profile', ['tab' => 'settings'])
            ->with('status', 'Passenger profile details updated.');
    }

    public function profilePassword(Request $request)
    {
        $validator = \Illuminate\Support\Facades\Validator::make($request->all(), [
            'current_password' => 'required|string',
            'password' => 'required_without:new_password|nullable|string|min:6|confirmed',
            'new_password' => 'required_without:password|nullable|string|min:6|confirmed',
        ]);

        if ($validator->fails()) {
            return redirect()->route('passenger.profile', ['tab' => 'security'])
                ->withErrors($validator);
        }

        $formData = $validator->validated();

        $newPassword = null;
        if (isset($formData['new_password']) && $formData['new_password'] !== '') {
            $newPassword = $formData['new_password'];
        } elseif (isset($formData['password']) && $formData['password'] !== '') {
            $newPassword = $formData['password'];
        }
        $passengerUser = self::currentUser();

        if (! $passengerUser || ! Hash::check($formData['current_password'], $passengerUser->password)) {
            return redirect()->route('passenger.profile', ['tab' => 'security'])
                ->withErrors(['current_password' => 'Your current password is incorrect.']);
        }

        $passengerUser->password = Hash::make((string) $newPassword);
        $passengerUser->save();
        $this->recordPassengerActivity('Security', 'Updated account password', $passengerUser->username);

        return redirect()->route('passenger.profile', ['tab' => 'security'])
            ->with('status', 'Your account password has been updated.');
    }

    public function profileSettings(Request $request)
    {
        $preferences = [
            'sms_alerts' => $request->boolean('sms_alerts'),
            'email_receipts' => $request->boolean('email_receipts'),
            'waitlist_auto' => $request->boolean('waitlist_auto'),
        ];

        $passengerUser = self::currentUser();
        if ($passengerUser) {
            $existing = is_array($passengerUser->preferences) ? $passengerUser->preferences : [];
            $passengerUser->preferences = array_merge($existing, $preferences);
            $passengerUser->save();
        }

        session(['passenger_prefs' => $preferences]);
        $this->recordPassengerActivity('Preferences', 'Updated notification preferences', 'SMS alerts: '.($preferences['sms_alerts'] ? 'On' : 'Off'));

        return redirect()->route('passenger.profile')
            ->with('status', 'Notification and booking preferences saved.');
    }

    public function transactionDelete(string $referenceCode)
    {
        $username = strtolower(trim((string) (session('user.username') ?? '')));
        $userId = session('user.id');

        if (! $userId && $username === '') {
            return redirect()->route('passenger.profile');
        }

        $deleted = false;
        DB::transaction(function () use ($referenceCode, $userId, $username, &$deleted) {
            $txQuery = PassengerTransaction::where('ref', $referenceCode)->lockForUpdate();
            self::scopePassengerRecords($txQuery, $userId, $username);
            $transaction = $txQuery->first();

            if (! $transaction) {
                return;
            }

            $manifestQuery = Manifest::where('ref', $referenceCode)->lockForUpdate();
            self::scopePassengerRecords($manifestQuery, $userId, $username);
            $manifests = $manifestQuery->get();

            foreach ($manifests as $manifest) {
                $trip = self::findTripForRecord($manifest->trip_code, $manifest->lantsa, $manifest->route, $manifest->departure);
                $tripDepartedOrDone = $trip && (
                    in_array($trip->status, ['On Going', 'Completed'], true)
                    || in_array($trip->op_status, ['On Going', 'Completed'], true)
                );

                if ($manifest->status === 'Checked in') {
                    // Checked-in boarding record still counts toward active travel
                    continue;
                }

                $manifest->active_for_user = false;
                if (! $tripDepartedOrDone) {
                    if (self::manifestOccupiesSeats($manifest) && $trip) {
                        $trip = Trip::where('id', $trip->id)->lockForUpdate()->first();
                        self::adjustTripReservedSeats($trip, -((int) $manifest->passengers));
                    }
                    if (! in_array($manifest->status, ['Completed'], true)) {
                        $manifest->status = 'Cancelled';
                    }
                }
                $manifest->save();
            }

            $cargoQuery = Cargo::where('ref', $referenceCode)->lockForUpdate();
            if ($userId) {
                $cargoQuery->where(function ($q) use ($userId) {
                    $q->where('user_id', $userId)->orWhereNull('user_id');
                });
            }
            $cargos = $cargoQuery->get();
            foreach ($cargos as $cargo) {
                if ($cargo->status === 'Pending') {
                    $trip = self::findTripForRecord($cargo->trip_code, $cargo->lantsa, $cargo->route, $cargo->departure);
                    $tripDepartedOrDone = $trip && (
                        in_array($trip->status, ['On Going', 'Completed'], true)
                        || in_array($trip->op_status, ['On Going', 'Completed'], true)
                    );
                    if (! $tripDepartedOrDone) {
                        if ($trip) {
                            $trip = Trip::where('id', $trip->id)->lockForUpdate()->first();
                            self::adjustTripCargoCount($trip, -((int) $cargo->qty));
                        }
                        $cargo->delete();
                    }
                }
            }

            $transaction->delete();
            $deleted = true;
        });

        if (! $deleted) {
            return redirect()->route('passenger.profile')
                ->withErrors(['transaction' => 'Transaction '.$referenceCode.' could not be found.']);
        }

        $this->recordPassengerActivity('Transactions', 'Deleted transaction record', $referenceCode);

        foreach (['reservation', 'waitlist', 'cargo'] as $sessionKey) {
            if ((session($sessionKey.'.ref') ?? '') === $referenceCode) {
                session()->forget($sessionKey);
            }
        }

        return redirect()->route('passenger.profile')
            ->with('status', 'Transaction '.$referenceCode.' removed from your history.');
    }
}
