<?php

namespace App\Http\Controllers\Admin;

use App\Models\Manifest;
use App\Models\PassengerTransaction;
use App\Models\PasswordResetToken;
use App\Models\Setting;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;

/**
 * Manages workspace settings, user account provisioning/deletion, admin profile, password, and notifications.
 */
class AdminAccountController extends AdminBaseController
{
    public function settings()
    {
        $managedAccounts = self::managedAccounts();

        return view('admin.settings', [
            'settings' => self::defaultSettings(),
            'managedAccounts' => $managedAccounts,
            'operatorAccounts' => array_values(array_filter($managedAccounts, fn ($a) => $a['role'] === 'Operator')),
            'passengerAccounts' => array_values(array_filter($managedAccounts, fn ($a) => $a['role'] === 'Passenger')),
            'adminAccounts' => array_values(array_filter($managedAccounts, fn ($a) => $a['role'] === 'Admin')),
        ]);
    }

    public function settingsSave(Request $request)
    {
        $formData = $request->validate([
            'workspace_name' => 'required|string|max:100',
            'service_area' => 'required|string|max:100',
            'timezone' => 'required|string|max:100',
            'support_contact' => 'required|email|max:100',
        ]);

        foreach ($formData as $settingKey => $settingValue) {
            Setting::updateOrCreate(['key' => $settingKey], ['value' => $settingValue]);
        }

        $this->recordAudit('Settings', 'Updated workspace settings', $formData['workspace_name'].' ('.$formData['service_area'].')');

        return redirect()->route('admin.settings')->with('status', 'Workspace settings saved.');
    }

    public function accountStore(Request $request)
    {
        $formData = $request->validate([
            'name' => 'required|string|min:3|max:100',
            'email' => 'required|email|max:100',
            'role' => 'required|in:Admin,Operator,Passenger',
            'password' => 'required|string|min:6',
        ]);

        $generatedUsername = substr(
            trim((string) preg_replace('/[^A-Za-z0-9._-]+/', '_', trim($formData['name'])), '._-'),
            0,
            50
        );
        if ($generatedUsername === '') {
            $emailLocalPart = explode('@', trim($formData['email']))[0] ?? 'user';
            $generatedUsername = substr(
                trim((string) preg_replace('/[^A-Za-z0-9._-]+/', '_', $emailLocalPart), '._-'),
                0,
                50
            );
            if ($generatedUsername === '') {
                $generatedUsername = 'user_'.time();
            }
        }

        if (self::accountExists($generatedUsername, $formData['email'])) {
            return redirect()->route('admin.settings')
                ->with('active_tab', 'accounts')
                ->withErrors(['email' => 'An account with that username or email already exists.'])
                ->withInput($request->except('password'));
        }

        $roleName = strtolower($formData['role']);
        $isOperator = $roleName === 'operator';
        $applicationId = $isOperator
            ? self::nextSequentialCode(User::class, 'app_id', 'OP-2026-', User::where('role', 'operator')->count() + 1, 3)
            : null;

        User::create([
            'username' => $generatedUsername,
            'name' => $formData['name'],
            'email' => $formData['email'],
            'password' => Hash::make($formData['password']),
            'role' => $roleName,
            'contact' => null,
            'business' => $isOperator ? $formData['name'] : null,
            'lantsa' => $isOperator ? 'Unassigned Vessel ('.$formData['name'].')' : null,
            'app_id' => $applicationId,
            'approved' => true,
            'application_status' => 'Approved',
        ]);

        $this->recordAudit('Settings', 'Created '.$roleName.' account', $formData['name'].' ('.$formData['email'].')');

        return redirect()->route('admin.settings')
            ->with('active_tab', 'accounts')
            ->with('status', 'Account created for '.$formData['name'].' ('.$formData['role'].').');
    }

    public function accountResetPassword(Request $request, string $accountCode)
    {
        $formData = $request->validate([
            'new_password' => 'required|string|min:6|confirmed',
        ]);

        $databaseId = preg_match('/^ACC-(\d+)$/', $accountCode, $matches) ? (int) $matches[1] : 0;
        $user = $databaseId > 0 ? User::find($databaseId) : null;

        if (! $user) {
            return redirect()->route('admin.settings')
                ->with('active_tab', 'accounts')
                ->withErrors(['account' => 'Account '.$accountCode.' could not be found.']);
        }

        $currentAdmin = self::currentUser();
        if ($user->isSpecialAdmin() || ($currentAdmin && (int) $currentAdmin->id === (int) $user->id)) {
            return redirect()->route('admin.settings')
                ->with('active_tab', 'accounts')
                ->withErrors(['account' => 'Use the Password & Security tab to change your own or the primary administrator password.']);
        }

        $user->password = Hash::make($formData['new_password']);
        $user->save();
        $user->tokens()->delete();

        $normalizedEmail = strtolower(trim((string) $user->email));
        if ($normalizedEmail !== '') {
            PasswordResetToken::where('email', $normalizedEmail)->delete();
        }

        $this->recordAudit('Settings', 'Reset account password', $accountCode.' ('.$user->username.')');

        return redirect()->route('admin.settings')
            ->with('active_tab', 'accounts')
            ->with('status', 'Password reset for '.$user->name.' ('.$accountCode.'). Existing sessions/tokens were signed out.');
    }

    public function accountDelete(string $accountCode)
    {
        $databaseId = (int) str_replace('ACC-', '', $accountCode);
        $user = User::with('documents')->find($databaseId);

        if (! $user) {
            return redirect()->route('admin.settings')
                ->with('active_tab', 'accounts')
                ->withErrors(['account' => 'Account '.$accountCode.' could not be found.']);
        }

        $currentAdmin = self::currentUser();
        if ($user->isSpecialAdmin() || ($currentAdmin && (int) $currentAdmin->id === (int) $user->id)) {
            return redirect()->route('admin.settings')
                ->with('active_tab', 'accounts')
                ->withErrors(['account' => 'The primary administrator account cannot be deleted.']);
        }

        self::deleteUserDocuments($user);

        // Prevent a later registration with the deleted username from inheriting orphaned bookings
        Manifest::where('user_id', $user->id)->update(['username' => null]);
        PassengerTransaction::where('user_id', $user->id)->update(['username' => null]);

        $deletedUsername = $user->username;
        $user->tokens()->delete();
        $user->delete();

        $this->recordAudit('Settings', 'Deleted account', $accountCode.' ('.$deletedUsername.')');

        return redirect()->route('admin.settings')
            ->with('active_tab', 'accounts')
            ->with('status', 'Account '.$accountCode.' removed.');
    }

    public function passwordUpdate(Request $request)
    {
        $formData = $request->validate([
            'current_password' => 'required|string',
            'new_password' => 'required|string|min:6|confirmed',
        ]);

        $adminUser = self::currentUser();
        if (! $adminUser || $adminUser->role !== 'admin' || ! Hash::check($formData['current_password'], $adminUser->password)) {
            return redirect()->back()
                ->withErrors(['current_password' => 'Your current password is incorrect.']);
        }

        $adminUser->password = Hash::make($formData['new_password']);
        $adminUser->save();

        $this->recordAudit('Profile', 'Updated administrator password', $adminUser->username);

        return redirect()->back()
            ->with('status', 'Administrator password updated.');
    }

    public function profile()
    {
        return view('admin.profile', [
            'pendingApprovalsCount' => self::pendingCount(),
            'pendingRouteRequestsCount' => self::pendingRouteRequestsCount(),
            'activeVesselsCount' => count(array_filter(self::lantsaRecords(), fn ($v) => ($v['status'] ?? '') === 'Active')),
            'auditLogs' => self::adminAuditLogs(),
        ]);
    }

    public function profileSave(Request $request)
    {
        $request->merge([
            'contact' => self::normalizePhoneNumber($request->input('contact')),
        ]);

        $formData = $request->validate([
            'name' => 'required|string|max:100',
            'title' => 'required|string|max:120',
            'email' => 'required|email|max:100',
            'contact' => ['required', 'string', 'max:20', 'regex:'.self::PH_PHONE_REGEX],
            'department' => 'required|string|max:120',
            'office' => 'required|string|max:150',
        ], self::phPhoneMessages(['contact']));

        $adminUser = self::currentUser();
        if ($adminUser && $adminUser->role === 'admin') {
            if (self::accountExists($adminUser->username, $formData['email'], $adminUser->id)) {
                return redirect()->back()
                    ->withErrors(['email' => 'That email address is already used by another account.'])
                    ->withInput();
            }

            if (self::contactExists($formData['contact'], $adminUser->id)) {
                return redirect()->back()
                    ->withErrors(['contact' => 'That contact number is already used by another account.'])
                    ->withInput();
            }

            $adminUser->update([
                'name' => $formData['name'],
                'title' => $formData['title'],
                'email' => $formData['email'],
                'contact' => $formData['contact'],
                'department' => $formData['department'],
                'office' => $formData['office'],
            ]);
            session(['user' => self::userToArray($adminUser)]);
        }

        session(['admin_profile' => $formData]);
        $this->recordAudit('Profile', 'Updated administrator profile', $formData['name'].' ('.$formData['email'].')');

        return redirect()->route('admin.profile')
            ->with('status', 'Administrator profile updated.');
    }

    public function notificationRead(Request $request, string $notificationId)
    {
        self::markNotificationsRead('admin_notif_read', [$notificationId]);

        return self::safeNotificationRedirect($request, 'admin.module', ['module' => 'notifications']);
    }

    public function notificationsReadAll()
    {
        $ids = array_map(fn ($n) => $n['id'], self::adminNotifications());
        self::markNotificationsRead('admin_notif_read', $ids);
        session()->forget('admin_notif_all_read');

        return redirect()->route('admin.module', 'notifications')
            ->with('status', 'All notifications marked as read.');
    }
}
