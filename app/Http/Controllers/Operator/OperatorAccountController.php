<?php

namespace App\Http\Controllers\Operator;

use App\Models\Cargo;
use App\Models\Lantsa;
use App\Models\Manifest;
use App\Models\PassengerTransaction;
use App\Models\RouteRequest;
use App\Models\Trip;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;

/**
 * Manages operator notifications, business/vessel profile updates (with cascading renames), password, and preferences.
 */
class OperatorAccountController extends OperatorBaseController
{
    public function notificationRead(Request $request, string $notificationId)
    {
        self::markNotificationsRead('operator_notif_read', [$notificationId]);

        return self::safeNotificationRedirect($request, 'operator.module', ['module' => 'notifications']);
    }

    public function notificationsReadAll()
    {
        $ids = array_map(fn ($n) => $n['id'], self::operatorNotifications());
        self::markNotificationsRead('operator_notif_read', $ids);
        session()->forget('operator_notif_all_read');

        return redirect()->route('operator.module', 'notifications')
            ->with('status', 'All operator notifications marked as read.');
    }

    public function profileSave(Request $request)
    {
        $request->merge([
            'contact' => self::normalizePhoneNumber($request->input('contact')),
        ]);

        $formData = $request->validate([
            'business' => 'required|string|max:100',
            'lantsa' => 'required|string|max:100',
            'service' => 'nullable|string|max:60',
            'seats' => 'nullable|integer|min:0|max:200',
            'email' => 'required|email|max:100',
            'contact' => ['required', 'string', 'max:20', 'regex:'.self::PH_PHONE_REGEX],
            'address' => 'required|string|max:150',
        ], self::phPhoneMessages(['contact']));

        $formData['service'] = $formData['service'] ?? 'Passenger & Cargo';
        $formData['seats'] = (int) ($formData['seats'] ?? 40);

        $operatorUser = self::currentUser();
        if ($operatorUser) {
            if (self::accountExists($operatorUser->username, $formData['email'], $operatorUser->id)) {
                return redirect()->back()
                    ->withErrors(['email' => 'That email address is already used by another account.'])
                    ->withInput();
            }

            if (self::contactExists($formData['contact'], $operatorUser->id)) {
                return redirect()->back()
                    ->withErrors(['contact' => 'That contact number is already used by another account.'])
                    ->withInput();
            }

            $newVesselName = trim($formData['lantsa']);
            $previousVesselName = (string) ($operatorUser->lantsa ?? '');
            $normalizedNewVessel = strtolower($newVesselName);
            $normalizedPrevVessel = strtolower(trim($previousVesselName));

            $vesselConflict = User::where('role', 'operator')
                ->where('id', '!=', $operatorUser->id)
                ->whereRaw('LOWER(lantsa) = ?', [$normalizedNewVessel])
                ->exists();

            if (! $vesselConflict && $normalizedNewVessel !== $normalizedPrevVessel) {
                $vesselConflict = Lantsa::whereRaw('LOWER(lantsa) = ?', [$normalizedNewVessel])->exists()
                    || Trip::whereRaw('LOWER(lantsa) = ?', [$normalizedNewVessel])->exists()
                    || RouteRequest::whereRaw('LOWER(lantsa) = ?', [$normalizedNewVessel])
                        ->where(function ($query) use ($operatorUser) {
                            $query->whereNull('user_id')
                                ->orWhere('user_id', '!=', $operatorUser->id);
                        })
                        ->exists();
            }

            if ($vesselConflict) {
                return redirect()->back()
                    ->withErrors(['lantsa' => 'That vessel / lantsa name is already assigned to another operator or existing vessel.'])
                    ->withInput();
            }

            $previousBusinessName = (string) ($operatorUser->business ?? '');
            $newBusinessName = trim($formData['business']);

            $operatorUser->update([
                'business' => $newBusinessName,
                'lantsa' => $newVesselName,
                'service' => $formData['service'],
                'seats' => $formData['seats'],
                'email' => $formData['email'],
                'contact' => $formData['contact'],
                'address' => $formData['address'],
            ]);

            $isUnassignedPlaceholder = $previousVesselName === '' || str_starts_with($previousVesselName, 'Unassigned Vessel');
            if (! $isUnassignedPlaceholder && $previousVesselName !== $newVesselName) {
                Trip::where('lantsa', $previousVesselName)->update([
                    'lantsa' => $newVesselName,
                    'operator' => $newBusinessName,
                ]);
                Manifest::where('lantsa', $previousVesselName)->update(['lantsa' => $newVesselName]);
                Cargo::where('lantsa', $previousVesselName)->update(['lantsa' => $newVesselName]);
                PassengerTransaction::where('lantsa', $previousVesselName)->update(['lantsa' => $newVesselName]);
                RouteRequest::where(function ($query) use ($operatorUser, $previousVesselName) {
                    $query->where('lantsa', $previousVesselName)
                        ->orWhere('user_id', $operatorUser->id);
                })->update([
                    'lantsa' => $newVesselName,
                    'business' => $newBusinessName,
                ]);
                Lantsa::where('lantsa', $previousVesselName)->update([
                    'lantsa' => $newVesselName,
                    'operator' => $newBusinessName,
                ]);
            } elseif ($previousBusinessName !== '' && $previousBusinessName !== $newBusinessName) {
                Trip::where('lantsa', $newVesselName)->update(['operator' => $newBusinessName]);
                RouteRequest::where(function ($query) use ($operatorUser, $newVesselName) {
                    $query->where('lantsa', $newVesselName)
                        ->orWhere('user_id', $operatorUser->id);
                })->update(['business' => $newBusinessName]);
                Lantsa::where('lantsa', $newVesselName)->update(['operator' => $newBusinessName]);
            }

            session(['user' => self::userToArray($operatorUser)]);
            $this->recordActivity('Profile', 'Updated business & vessel profile', $newBusinessName.' · '.$newVesselName);
        }

        $operatorProfile = $formData;
        $operatorProfile['seats'] = (string) $formData['seats'];
        session(['operator_profile' => $operatorProfile]);

        return redirect()->route('operator.module', 'profile')
            ->with('status', 'Business & vessel profile updated.');
    }

    public function profilePassword(Request $request)
    {
        $validator = \Illuminate\Support\Facades\Validator::make($request->all(), [
            'current_password' => 'required|string',
            'new_password' => 'required_without:password|nullable|string|min:6|confirmed',
            'password' => 'required_without:new_password|nullable|string|min:6|confirmed',
        ]);
        if ($validator->fails()) {
            return redirect()->route('operator.module', 'profile')
                ->with('active_tab', 'security')
                ->withErrors($validator);
        }

        $formData = $validator->validated();
        $newPassword = null;
        if (isset($formData['new_password']) && $formData['new_password'] !== '') {
            $newPassword = $formData['new_password'];
        } elseif (isset($formData['password']) && $formData['password'] !== '') {
            $newPassword = $formData['password'];
        }
        $operatorUser = self::currentUser();
        if (! $operatorUser || ! Hash::check($formData['current_password'], $operatorUser->password)) {
            return redirect()->route('operator.module', 'profile')
                ->with('active_tab', 'security')
                ->withErrors(['current_password' => 'Your current password is incorrect.']);
        }

        $operatorUser->password = Hash::make((string) $newPassword);
        $operatorUser->save();
        $this->recordActivity('Profile', 'Updated operator account password', $operatorUser->username);

        return redirect()->route('operator.module', 'profile')
            ->with('active_tab', 'security')
            ->with('status', 'Operator account password updated.');
    }

    public function profilePreferences(Request $request)
    {
        $preferences = [
            'auto_waitlist_promote' => $request->boolean('auto_waitlist_promote'),
            'qr_sound_alert' => $request->boolean('qr_sound_alert'),
            'cargo_sms_receipt' => $request->boolean('cargo_sms_receipt'),
        ];

        $operatorUser = self::currentUser();
        if ($operatorUser) {
            $existing = is_array($operatorUser->preferences) ? $operatorUser->preferences : [];
            $operatorUser->preferences = array_merge($existing, $preferences);
            $operatorUser->save();
            $this->recordActivity('Profile', 'Updated operational preferences', $operatorUser->username);
        }

        session(['operator_prefs' => $preferences]);

        return redirect()->route('operator.module', 'profile')
            ->with('active_tab', 'preferences')
            ->with('status', 'Operator operational preferences saved.');
    }
}
