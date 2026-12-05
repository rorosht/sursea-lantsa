<?php

namespace App\Http\Controllers;

use App\Models\Cargo;
use App\Models\Lantsa;
use App\Models\Manifest;
use App\Models\PassengerTransaction;
use App\Models\RouteRequest;
use App\Models\Setting;
use App\Models\Trip;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;

class AdminController extends Controller
{
    public function dashboard()
    {
        $topApplications = [];
        $count = 0;
        foreach (self::applications() as $applicationId => $application) {
            if ($count >= 3) {
                break;
            }
            $topApplications[$applicationId] = $application;
            $count++;
        }

        return view('admin.dashboard', [
            'pending' => self::pendingCount(),
            'applications' => $topApplications,
            'lantsas' => self::lantsaPreview(),
            'report' => self::dailyReport(),
        ]);
    }

    // ---------------------------------------------------------------
    // OPERATOR APPROVALS, PDF FILE VIEW & ROUTE REQUESTS
    // ---------------------------------------------------------------

    public function approvals()
    {
        return view('admin.approvals', [
            'applications' => self::applications(),
            'pending' => self::pendingCount(),
        ]);
    }

    public function approvalShow(string $applicationId)
    {
        $allApplications = self::applications();
        if (! isset($allApplications[$applicationId])) {
            abort(404);
        }
        $application = $allApplications[$applicationId];

        $documents = [];
        if (isset($application['documents'])) {
            $documents = $application['documents'];
        }

        return view('admin.approval-review', [
            'app' => $application,
            'documents' => $documents,
        ]);
    }

    public function approvalFiles(Request $request, string $applicationId, int $fileIndex = 0)
    {
        $allApplications = self::applications();
        if (! isset($allApplications[$applicationId])) {
            abort(404);
        }
        $application = $allApplications[$applicationId];

        $documents = [];
        if (isset($application['documents']) && is_array($application['documents'])) {
            foreach ($application['documents'] as $document) {
                $documents[] = $document;
            }
        }

        if ($fileIndex < 0 || $fileIndex >= count($documents)) {
            $fileIndex = 0;
        }

        $activeDoc = null;
        if (isset($documents[$fileIndex])) {
            $activeDoc = $documents[$fileIndex];
        }

        return view('admin.approval-file-view', [
            'app' => $application,
            'documents' => $documents,
            'activeIndex' => $fileIndex,
            'activeDoc' => $activeDoc,
        ]);
    }

    public function approvalFileStream(Request $request, string $applicationId, int $fileIndex = 0)
    {
        $allApplications = self::applications();
        if (! isset($allApplications[$applicationId])) {
            abort(404);
        }
        $application = $allApplications[$applicationId];

        $documents = [];
        if (isset($application['documents']) && is_array($application['documents'])) {
            foreach ($application['documents'] as $document) {
                $documents[] = $document;
            }
        }

        if (! isset($documents[$fileIndex])) {
            abort(404);
        }
        $selectedDocument = $documents[$fileIndex];

        $relativePath = $selectedDocument['path'];
        if (Storage::disk('local')->exists($relativePath)) {
            $pdfContents = Storage::disk('local')->get($relativePath);
        } else {
            $fullFilePath = storage_path('app/'.$relativePath);
            if (! is_file($fullFilePath)) {
                abort(404, 'Uploaded PDF file not found on disk.');
            }
            $pdfContents = file_get_contents($fullFilePath);
        }

        $downloadFileName = 'operator-document.pdf';
        if (isset($selectedDocument['name']) && $selectedDocument['name'] !== '') {
            $downloadFileName = $selectedDocument['name'];
        } elseif (isset($selectedDocument['filename']) && $selectedDocument['filename'] !== '') {
            $downloadFileName = $selectedDocument['filename'];
        }

        $downloadFileName = preg_replace('/[^A-Za-z0-9._ -]/', '_', basename((string) $downloadFileName)) ?? 'operator-document.pdf';
        if ($downloadFileName === '' || $downloadFileName === '.' || $downloadFileName === '..') {
            $downloadFileName = 'operator-document.pdf';
        }
        if (strlen($downloadFileName) < 4 || strtolower(substr($downloadFileName, -4)) !== '.pdf') {
            $downloadFileName .= '.pdf';
        }

        $dispositionType = 'inline';
        if ($request->boolean('download')) {
            $dispositionType = 'attachment';
        }

        return response($pdfContents, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => $dispositionType.'; filename="'.$downloadFileName.'"',
        ]);
    }

    public function approvalDecide(Request $request, string $applicationId)
    {
        $operatorUser = $this->findOperatorByApplicationId($applicationId);
        if ($operatorUser === null) {
            abort(404);
        }

        $formData = $request->validate([
            'decision' => 'required|in:Approved,Needs info,Rejected',
            'note' => 'nullable|string|max:500',
        ]);

        $operatorUser->application_status = $formData['decision'];
        $operatorUser->approved = ($formData['decision'] === 'Approved');
        $operatorUser->decision_note = $request->filled('note') ? trim((string) $formData['note']) : null;
        $operatorUser->save();

        if ($formData['decision'] !== 'Approved') {
            $operatorUser->tokens()->delete();
        }

        $this->recordAudit('Operator Approvals', 'Marked application as '.$formData['decision'], $applicationId.' ('.$operatorUser->business.')');

        return redirect()->back()
            ->with('status', 'Application '.$applicationId.' updated to "'.$formData['decision'].'".');
    }

    public function approvalDelete(string $applicationId)
    {
        $operatorUser = $this->findOperatorByApplicationId($applicationId);

        if (! $operatorUser) {
            return redirect()->route('admin.approvals')
                ->withErrors(['approval' => 'Operator application '.$applicationId.' could not be found.']);
        }

        foreach ($operatorUser->documents as $document) {
            if (Storage::disk('local')->exists($document->path)) {
                Storage::disk('local')->delete($document->path);
            }
            $legacyFilePath = storage_path('app/'.$document->path);
            if (is_file($legacyFilePath)) {
                @unlink($legacyFilePath);
            }
        }
        Manifest::where('user_id', $operatorUser->id)->update(['username' => null]);
        PassengerTransaction::where('user_id', $operatorUser->id)->update(['username' => null]);
        $operatorUser->tokens()->delete();
        $operatorUser->delete();

        $this->recordAudit('Operator Approvals', 'Deleted operator application', $applicationId);

        return redirect()->route('admin.approvals')
            ->with('status', 'Operator application '.$applicationId.' deleted.');
    }

    public function routeRequestDecide(Request $request, string $requestCode)
    {
        $formData = $request->validate([
            'decision' => 'required|in:Approved,Rejected',
        ]);

        $routeRequest = RouteRequest::where('code', $requestCode)->firstOrFail();
        $routeRequest->status = $formData['decision'];
        $routeRequest->save();

        if ($formData['decision'] === 'Approved') {
            User::where('role', 'operator')
                ->where('lantsa', $routeRequest->lantsa)
                ->where('route', 'Pending route assignment')
                ->update(['route' => $routeRequest->route]);
        }

        $this->recordAudit('Route Requests', 'Marked route request as '.$formData['decision'], $requestCode.' ('.$routeRequest->route.')');

        return redirect()->back()
            ->with('status', 'Operator route request '.$requestCode.' marked as '.$formData['decision'].'.');
    }

    public function routeRequestDelete(string $requestCode)
    {
        RouteRequest::where('code', $requestCode)->delete();

        $this->recordAudit('Route Requests', 'Deleted route request', $requestCode);

        return redirect()->back()
            ->with('status', 'Operator route request '.$requestCode.' deleted.');
    }

    // ---------------------------------------------------------------
    // OPERATORS DIRECTORY
    // ---------------------------------------------------------------

    public function operators()
    {
        return view('admin.operators', [
            'operators' => self::operatorRecords(),
            'pending' => self::pendingCount(),
        ]);
    }

    public function operatorsExport()
    {
        $csvRows = [['Business', 'Assigned Vessel', 'Primary Route', 'Status']];
        foreach (self::operatorRecords() as $operator) {
            $csvRows[] = [$operator['business'], $operator['vessel'], $operator['route'], $operator['status']];
        }

        return $this->csvDownload('sursea-operators.csv', $csvRows);
    }

    // ---------------------------------------------------------------
    // NETWORK REPORTS
    // ---------------------------------------------------------------

    public function reports()
    {
        $allTrips = self::tripScheduleRecords();
        $completedTrips = 0;
        foreach ($allTrips as $trip) {
            if (($trip['status'] ?? '') === 'Completed') {
                $completedTrips++;
            }
        }

        return view('admin.reports', [
            'routes' => self::routeActivity(),
            'report' => self::dailyReport(),
            'completedTrips' => $completedTrips,
            'totalTripsCount' => count($allTrips),
        ]);
    }

    public function reportsExport()
    {
        $csvRows = [['Route', 'Completed Trips', 'Passengers Checked In', 'Cargo Items']];
        $totalCompletedTrips = 0;
        $totalCheckedInPassengers = 0;
        $totalCargoItems = 0;

        foreach (self::routeActivity() as $routeRow) {
            $csvRows[] = $routeRow;
            $totalCompletedTrips += (int) ($routeRow[1] ?? 0);
            $totalCheckedInPassengers += (int) ($routeRow[2] ?? 0);
            $totalCargoItems += (int) ($routeRow[3] ?? 0);
        }
        $csvRows[] = ['TOTAL', $totalCompletedTrips, $totalCheckedInPassengers, $totalCargoItems];

        return $this->csvDownload('sursea-daily-report.csv', $csvRows);
    }

    // ---------------------------------------------------------------
    // WORKSPACE SETTINGS, ACCOUNT MANAGEMENT & PROFILE
    // ---------------------------------------------------------------

    public function settings()
    {
        return view('admin.settings', [
            'settings' => self::defaultSettings(),
            'managedAccounts' => self::managedAccounts(),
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

        if (self::accountExists($formData['name'], $formData['email'])) {
            return redirect()->route('admin.settings')
                ->with('active_tab', 'accounts')
                ->withErrors(['email' => 'An account with that username or email already exists.'])
                ->withInput($request->except('password'));
        }

        $roleName = strtolower($formData['role']);
        $applicationId = null;
        if ($roleName === 'operator') {
            $nextOperatorNumber = User::where('role', 'operator')->count() + 1;
            do {
                $applicationId = sprintf('OP-2026-%03d', $nextOperatorNumber++);
            } while (User::where('app_id', $applicationId)->exists());
        }

        $businessName = null;
        $vesselName = null;
        if ($roleName === 'operator') {
            $businessName = $formData['name'];
            $vesselName = 'Unassigned Vessel ('.$formData['name'].')';
        }

        User::create([
            'username' => $formData['name'],
            'name' => $formData['name'],
            'email' => $formData['email'],
            'password' => Hash::make($formData['password']),
            'role' => $roleName,
            'contact' => '',
            'business' => $businessName,
            'lantsa' => $vesselName,
            'app_id' => $applicationId,
            'approved' => true,
            'application_status' => 'Approved',
        ]);

        return redirect()->route('admin.settings')
            ->with('active_tab', 'accounts')
            ->with('status', 'Account created for '.$formData['name'].' ('.$formData['role'].').');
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

        foreach ($user->documents as $document) {
            if (Storage::disk('local')->exists($document->path)) {
                Storage::disk('local')->delete($document->path);
            }
            $legacyFilePath = storage_path('app/'.$document->path);
            if (is_file($legacyFilePath)) {
                @unlink($legacyFilePath);
            }
        }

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

        return redirect()->back()
            ->with('status', 'Administrator password updated.');
    }

    public function profile()
    {
        return view('admin.profile');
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

    // ---------------------------------------------------------------
    // MODULES: LANTSA & ROUTES, TRIP SCHEDULE, MANIFEST, CARGO, NOTIFICATIONS
    // ---------------------------------------------------------------

    public function module(string $moduleName)
    {
        if ($moduleName === 'lantsa-routes') {
            return view('admin.lantsa-routes', [
                'lantsas' => self::lantsaRecords(),
            ]);
        } elseif ($moduleName === 'trip-schedule') {
            return view('admin.trip-schedule', [
                'trips' => self::tripScheduleRecords(),
                'lantsas' => self::lantsaRecords(),
            ]);
        } elseif ($moduleName === 'passenger-manifest') {
            return view('admin.passenger-manifest', [
                'manifests' => self::manifestRecords(),
            ]);
        } elseif ($moduleName === 'cargo') {
            return view('admin.cargo', [
                'cargos' => self::cargoRecords(),
            ]);
        } elseif ($moduleName === 'notifications') {
            return view('panel.notifications');
        }

        abort(404);
    }

    // ---------- LANTSA & ROUTES ACTIONS ----------

    public function lantsaStore(Request $request)
    {
        $formData = $request->validate([
            'lantsa' => 'required|string|max:100',
            'operator' => 'required|string|max:100',
            'type' => 'required|in:Passenger & Cargo,Passenger Only,Cargo Only',
            'route' => 'required|string|max:100',
            'seats' => 'required|integer|min:0|max:200',
            'port' => 'nullable|string|max:100',
        ]);

        $nextVesselNumber = Lantsa::count() + 10;
        do {
            $vesselCode = 'LR-'.$nextVesselNumber++;
        } while (Lantsa::where('code', $vesselCode)->exists());

        $portName = 'Surigao City Port';
        if (isset($formData['port']) && $formData['port'] !== '') {
            $portName = $formData['port'];
        }

        $seatCount = (int) $formData['seats'];
        if ($formData['type'] === 'Cargo Only') {
            $seatCount = 0;
        }

        $cargoLimit = '60 items';
        if ($formData['type'] === 'Passenger Only') {
            $cargoLimit = '0 items';
        }

        Lantsa::create([
            'code' => $vesselCode,
            'lantsa' => $formData['lantsa'],
            'operator' => $formData['operator'],
            'type' => $formData['type'],
            'route' => $formData['route'],
            'port' => $portName,
            'seats' => $seatCount,
            'cargo_limit' => $cargoLimit,
            'fare' => self::PASSENGER_FARE,
            'status' => 'Active',
        ]);

        $this->recordAudit('Lantsa & Routes', 'Registered vessel '.$formData['lantsa'], $vesselCode.' ('.$formData['route'].')');

        return redirect()->route('admin.module', 'lantsa-routes')
            ->with('status', $formData['lantsa'].' ('.$formData['type'].') was registered and assigned to '.$formData['route'].'.');
    }

    public function lantsaStatus(Request $request, string $vesselCode)
    {
        $formData = $request->validate(['status' => 'required|in:Active,Suspended']);

        $updated = false;
        $vessel = Lantsa::where('code', $vesselCode)->first();
        if ($vessel) {
            $vessel->status = $formData['status'];
            $vessel->save();
            $updated = true;
        } elseif (strlen($vesselCode) >= 3 && substr($vesselCode, 0, 3) === 'LR-') {
            $requestCode = substr($vesselCode, 3);
            $updated = RouteRequest::where('code', $requestCode)->update([
                'operator_status' => $formData['status'],
            ]) > 0;
        }

        if (! $updated) {
            return redirect()->route('admin.module', 'lantsa-routes')
                ->withErrors(['lantsa' => 'Vessel record '.$vesselCode.' could not be found.']);
        }

        return redirect()->route('admin.module', 'lantsa-routes')
            ->with('status', 'Vessel operating status updated to '.$formData['status'].'.');
    }

    public function lantsaDelete(string $vesselCode)
    {
        Lantsa::where('code', $vesselCode)->delete();
        if (strlen($vesselCode) >= 3 && substr($vesselCode, 0, 3) === 'LR-') {
            RouteRequest::where('code', substr($vesselCode, 3))->delete();
        }

        return redirect()->route('admin.module', 'lantsa-routes')
            ->with('status', 'Vessel '.$vesselCode.' removed from directory.');
    }

    // ---------- TRIP SCHEDULE ACTIONS ----------

    public function tripStore(Request $request)
    {
        $formData = $request->validate([
            'lantsa' => 'required|string',
            'route' => 'required|string',
            'departure' => ['required', 'string', 'max:30', 'regex:/^(0?[1-9]|1[0-2]):[0-5]\d\s?(AM|PM)$/i'],
            'status' => 'required|in:Scheduled,Boarding,On Going',
        ], [
            'departure.regex' => 'Departure time must be in valid format (e.g. 08:30 AM).',
        ]);

        $lantsaParts = explode('|', $formData['lantsa']);
        $vesselName = $lantsaParts[0];
        $operatorName = 'Operator';
        if (isset($lantsaParts[1]) && $lantsaParts[1] !== '') {
            $operatorName = $lantsaParts[1];
        }
        $seatCapacityText = '40';
        if (isset($lantsaParts[2])) {
            $seatCapacityText = $lantsaParts[2];
        }

        $routeParts = explode('|', $formData['route']);
        $routeName = $routeParts[0];
        $portName = 'Surigao City Port';
        if (isset($routeParts[1])) {
            $portName = $routeParts[1];
        }

        $vesselRecord = collect(self::lantsaRecords())->firstWhere('lantsa', $vesselName);
        if ($vesselRecord && in_array($vesselRecord['status'] ?? '', ['Suspended', 'Not Available'], true)) {
            return redirect()->route('admin.module', 'trip-schedule')
                ->withErrors(['lantsa' => $vesselName.' is currently '.$vesselRecord['status'].' and cannot be scheduled.'])
                ->withInput();
        }

        $nextTripNumber = Trip::count() + 200;
        do {
            $tripCode = 'TS-'.$nextTripNumber++;
        } while (Trip::where('code', $tripCode)->exists());

        $seatCapacity = max(0, (int) $seatCapacityText);
        $seatsLeftLabel = $seatCapacity === 0 ? 'Cargo Only' : $seatCapacity.' left';
        $opStatus = ($seatCapacity === 0 && $formData['status'] !== 'On Going') ? 'Cargo Only' : $formData['status'];

        Trip::create([
            'code' => $tripCode,
            'departure' => $formData['departure'],
            'arrival' => self::estimateArrivalTime($formData['departure']),
            'date' => date('M d, Y'),
            'route' => $routeName,
            'port' => $portName,
            'lantsa' => $vesselName,
            'operator' => $operatorName,
            'capacity' => $seatCapacity,
            'reserved' => 0,
            'seats_left' => $seatsLeftLabel,
            'cargo_count' => 0,
            'status' => $formData['status'],
            'op_status' => $opStatus,
        ]);

        $this->recordAudit('Trip Schedule', 'Scheduled new crossing', $tripCode.' ('.$vesselName.' · '.$routeName.')');

        return redirect()->route('admin.module', 'trip-schedule')
            ->with('status', 'New crossing scheduled for '.$vesselName.' on '.$routeName.' at '.$formData['departure'].'.');
    }

    public function tripStatus(Request $request, string $tripCode)
    {
        $formData = $request->validate([
            'status' => 'required|in:Available,Almost Full,Full,Cargo Only,Scheduled,Boarding,On Going,Completed,Cancelled,Not Available',
        ]);

        $trip = Trip::where('code', $tripCode)->first();
        if (! $trip) {
            return redirect()->route('admin.module', 'trip-schedule')
                ->withErrors(['trip' => 'Trip '.$tripCode.' could not be found.']);
        }

        $remainingSeats = (int) $trip->capacity - (int) $trip->reserved;
        if ($remainingSeats < 0) {
            $remainingSeats = 0;
        }
        $trip->status = $formData['status'];
        $trip->op_status = $formData['status'];
        if ($formData['status'] === 'Not Available') {
            $trip->seats_left = 'Not Available';
        } elseif ((int) $trip->capacity === 0) {
            $trip->seats_left = 'Cargo Only';
        } elseif ($remainingSeats === 0) {
            $trip->seats_left = 'Full';
        } else {
            $trip->seats_left = $remainingSeats.' left';
        }
        $trip->save();

        self::releaseManifestsForClosedTrip($trip);

        return redirect()->route('admin.module', 'trip-schedule')
            ->with('status', 'Trip '.$tripCode.' status updated to '.$formData['status'].'.');
    }

    public function tripsExport()
    {
        $csvRows = [['Trip ID', 'Departure', 'Route', 'Port', 'Lantsa', 'Operator', 'Reserved', 'Capacity', 'Seats Left', 'Status']];
        foreach (self::tripScheduleRecords() as $trip) {
            $csvRows[] = [$trip['id'], $trip['departure'], $trip['route'], $trip['port'], $trip['lantsa'], $trip['operator'], $trip['reserved'], $trip['capacity'], $trip['seats_left'], $trip['status']];
        }

        return $this->csvDownload('sursea-trip-schedules.csv', $csvRows);
    }

    // ---------- PASSENGER MANIFEST & QR SCANNER ACTIONS ----------

    public function manifestStore(Request $request)
    {
        $request->merge([
            'contact' => self::normalizePhoneNumber($request->input('contact')),
        ]);

        $formData = $request->validate([
            'name' => 'required|string|max:100',
            'contact' => ['required', 'string', 'max:20', 'regex:'.self::PH_PHONE_REGEX],
            'route' => 'required|string|max:100',
            'lantsa' => 'required|string|max:100',
            'passengers' => 'required|integer|min:1|max:20',
            'status' => 'required|in:Checked in,Reserved,Waiting',
        ], self::phPhoneMessages(['contact']));

        $referenceCode = self::generateReferenceCode(Manifest::class, self::PASSENGER_TICKET_PREFIX);
        $passengerCount = (int) $formData['passengers'];
        $manifestError = null;

        DB::transaction(function () use ($formData, $referenceCode, $passengerCount, &$manifestError) {
            $trip = self::findTripForRecord(null, $formData['lantsa'], $formData['route']);
            $tripCode = null;
            $tripDeparture = '12:00 PM';
            $tripDate = date('d-m-Y');

            if ($trip !== null) {
                $trip = Trip::where('id', $trip->id)->lockForUpdate()->first();
                if ($trip) {
                    if (in_array($trip->status, self::CLOSED_TRIP_STATUSES, true) || in_array($trip->op_status, self::CLOSED_TRIP_STATUSES, true)) {
                        $manifestError = 'Cannot add passenger because trip '.$trip->code.' is '.$trip->status.'.';

                        return;
                    }
                    if ((int) $trip->capacity === 0) {
                        $manifestError = 'Cannot add passenger manifest onto Cargo Only trip '.$trip->code.'.';

                        return;
                    }
                    if ($formData['status'] !== 'Waiting') {
                        $remainingSeats = max(0, (int) $trip->capacity - (int) $trip->reserved);
                        if ($remainingSeats < $passengerCount) {
                            $manifestError = 'Not enough available seats on '.$trip->code.' ('.$remainingSeats.' left, '.$passengerCount.' requested).';

                            return;
                        }
                    }
                    $tripCode = $trip->code;
                    $tripDeparture = $trip->departure;
                    $tripDate = $trip->date;
                }
            }

            $manifest = Manifest::create([
                'ref' => $referenceCode,
                'trip_code' => $tripCode,
                'name' => $formData['name'],
                'contact' => $formData['contact'],
                'route' => $formData['route'],
                'departure' => $tripDeparture,
                'date' => $tripDate,
                'lantsa' => $formData['lantsa'],
                'passengers' => $passengerCount,
                'cargo_qty' => 0,
                'cargo_desc' => 'None',
                'total' => $passengerCount * self::PASSENGER_FARE,
                'is_waitlist' => $formData['status'] === 'Waiting',
                'active_for_user' => true,
                'status' => $formData['status'],
            ]);

            if (self::manifestOccupiesSeats($manifest) && $trip) {
                self::adjustTripReservedSeats($trip, $passengerCount);
            }
        });

        if ($manifestError !== null) {
            return redirect()->route('admin.module', 'passenger-manifest')
                ->withErrors(['manifest' => $manifestError])
                ->withInput();
        }

        return redirect()->route('admin.module', 'passenger-manifest')
            ->with('status', 'Passenger '.$formData['name'].' added to manifest (Reference: '.$referenceCode.').');
    }

    public function manifestLookup(Request $request)
    {
        $ref = trim((string) $request->query('ref', ''));

        if ($ref === '') {
            return response()->json([
                'found' => false,
                'ref' => $ref,
                'message' => 'Enter or scan a valid reference code.',
            ]);
        }

        $cargo = Cargo::whereRaw('LOWER(ref) = ?', [strtolower($ref)])->first();
        if ($cargo) {
            return response()->json([
                'found' => true,
                'kind' => 'cargo',
                'ref' => $cargo->ref,
                'category' => 'Cargo Delivery Ticket',
                'holder' => $cargo->sender.' → '.$cargo->receiver.' ('.$cargo->qty.' items)',
                'route' => $cargo->route.' · '.$cargo->lantsa,
                'status' => $cargo->status,
                'lantsa' => $cargo->lantsa,
            ]);
        }

        $manifest = Manifest::whereRaw('LOWER(ref) = ?', [strtolower($ref)])->first();
        if ($manifest) {
            $isWaitlist = ($manifest->is_waitlist || $manifest->status === 'Waiting');

            return response()->json([
                'found' => true,
                'kind' => $isWaitlist ? 'waitlist' : 'passenger',
                'ref' => $manifest->ref,
                'category' => $isWaitlist ? 'Waiting List Ticket' : 'Passenger Ticket',
                'holder' => $manifest->name.' ('.$manifest->passengers.' pax · '.$manifest->cargo_qty.' cargo)',
                'route' => $manifest->route.' · '.$manifest->lantsa,
                'status' => $manifest->status,
                'lantsa' => $manifest->lantsa,
            ]);
        }

        return response()->json([
            'found' => false,
            'ref' => $ref,
            'message' => 'Ticket '.$ref.' was not found across active port records.',
        ]);
    }

    public function manifestVerify(Request $request)
    {
        $formData = $request->validate([
            'ref' => 'required|string|max:40',
            'ticket_type' => 'nullable|in:auto,passenger,waitlist,cargo',
            'simulated' => 'nullable|in:0,1',
            'sim_name' => 'nullable|string|max:100',
            'sim_receiver' => 'nullable|string|max:100',
            'sim_route' => 'nullable|string|max:120',
            'sim_passengers' => 'nullable|integer|min:1|max:20',
            'sim_cargo_qty' => 'nullable|integer|min:0|max:99',
            'sim_items' => 'nullable|string|max:150',
        ]);
        $referenceCode = trim($formData['ref']);
        $ticketType = 'passenger';
        if (isset($formData['ticket_type']) && $formData['ticket_type'] !== '') {
            $ticketType = $formData['ticket_type'];
        }

        // 1. Check Cargo tickets
        $cargo = Cargo::whereRaw('LOWER(ref) = ?', [strtolower($referenceCode)])->first();
        if ($cargo) {
            if (in_array($cargo->status, ['Cancelled', 'Failed', 'Delivered'], true)) {
                return redirect()->route('admin.module', 'passenger-manifest')
                    ->withErrors(['ref' => 'Cargo '.$cargo->ref.' is already '.$cargo->status.' and cannot be checked in.']);
            }
            $cargoTrip = self::findTripForRecord($cargo->trip_code, $cargo->lantsa, $cargo->route, $cargo->departure);
            if ($cargoTrip && (in_array($cargoTrip->status, self::CLOSED_TRIP_STATUSES, true) || in_array($cargoTrip->op_status, self::CLOSED_TRIP_STATUSES, true))) {
                return redirect()->route('admin.module', 'passenger-manifest')
                    ->withErrors(['ref' => 'Cannot check in cargo '.$cargo->ref.' because the trip is '.$cargoTrip->status.'.']);
            }

            $cargo->status = 'In transit';
            $cargo->save();

            PassengerTransaction::where('ref', $cargo->ref)
                ->update(['status' => 'In transit']);

            return redirect()->route('admin.module', 'passenger-manifest')
                ->with('status', 'QR Ticket Verified [CARGO]: Tracking '.$cargo->ref.' ('.$cargo->items.', '.$cargo->qty.' items on '.$cargo->lantsa.') verified and marked In transit.');
        }

        // 2. Check Passenger & Waitlist tickets
        $manifest = Manifest::whereRaw('LOWER(ref) = ?', [strtolower($referenceCode)])->first();
        if ($manifest) {
            $verifyError = null;
            $wasWaitlist = ($manifest->status === 'Waiting' || $manifest->is_waitlist || $ticketType === 'waitlist');

            DB::transaction(function () use ($manifest, &$verifyError) {
                $lockedManifest = Manifest::where('id', $manifest->id)->lockForUpdate()->first();
                if (! $lockedManifest || $lockedManifest->status === 'Cancelled') {
                    $verifyError = 'Ticket '.$manifest->ref.' was cancelled and cannot be checked in.';

                    return;
                }

                $previouslyOccupiedSeats = self::manifestOccupiesSeats($lockedManifest);
                $trip = self::findTripForRecord($lockedManifest->trip_code, $lockedManifest->lantsa, $lockedManifest->route, $lockedManifest->departure);
                if ($trip) {
                    $trip = Trip::where('id', $trip->id)->lockForUpdate()->first();
                    $blockedStatuses = $previouslyOccupiedSeats
                        ? ['Completed', 'Cancelled', 'Not Available']
                        : self::CLOSED_TRIP_STATUSES;
                    if ($trip && (in_array($trip->status, $blockedStatuses, true) || in_array($trip->op_status, $blockedStatuses, true))) {
                        $verifyError = 'Cannot check in '.$lockedManifest->ref.' because the trip is '.$trip->status.'.';

                        return;
                    }
                }
                if (! $previouslyOccupiedSeats && $trip) {
                    if ((int) $trip->capacity === 0) {
                        $verifyError = 'Cannot check in passenger ticket '.$lockedManifest->ref.' onto a Cargo Only trip.';

                        return;
                    }
                    $remainingSeats = max(0, (int) $trip->capacity - (int) $trip->reserved);
                    if ($remainingSeats < (int) $lockedManifest->passengers) {
                        $verifyError = 'Not enough available seats to check in waiting list ticket '.$lockedManifest->ref.'.';

                        return;
                    }
                    self::adjustTripReservedSeats($trip, (int) $lockedManifest->passengers);
                }

                $lockedManifest->status = 'Checked in';
                $lockedManifest->save();

                PassengerTransaction::where('ref', $lockedManifest->ref)
                    ->update(['status' => 'Checked in']);
            });

            if ($verifyError !== null) {
                return redirect()->route('admin.module', 'passenger-manifest')
                    ->withErrors(['ref' => $verifyError]);
            }

            $manifest->refresh();
            $ticketLabel = 'PASSENGER';
            if ($wasWaitlist) {
                $ticketLabel = 'WAITLIST PASSENGER';
            }

            return redirect()->route('admin.module', 'passenger-manifest')
                ->with('status', 'QR Ticket Verified ['.$ticketLabel.'] '.$manifest->ref.': '.$manifest->name.' ('.$manifest->passengers.' pax) is now Checked in for '.$manifest->lantsa.'.');
        }

        // 3. Support Quick Simulate QR scan when no matching DB ticket exists yet
        $simulatedFlag = '0';
        if (isset($formData['simulated'])) {
            $simulatedFlag = $formData['simulated'];
        }
        $isSimulated = ($simulatedFlag === '1')
            || in_array($referenceCode, ['0000-00003', '0000-00005', '0000-00111'], true);

        if ($isSimulated) {
            $tripSchedules = self::tripScheduleRecords();
            $firstTrip = null;
            if (isset($tripSchedules[0])) {
                $firstTrip = $tripSchedules[0];
            }

            $simRoute = '';
            if (isset($formData['sim_route'])) {
                $simRoute = trim((string) $formData['sim_route']);
            }
            if ($simRoute === '') {
                if ($firstTrip !== null && isset($firstTrip['route'])) {
                    $simRoute = $firstTrip['route'];
                } else {
                    $simRoute = 'Surigao City → Dinagat';
                }
            }

            $simVessel = 'MV Isla Norte';
            if ($firstTrip !== null && isset($firstTrip['lantsa'])) {
                $simVessel = $firstTrip['lantsa'];
            }

            $trip = self::findTripForRecord(null, $simVessel, $simRoute);
            if ($trip && (in_array($trip->status, self::CLOSED_TRIP_STATUSES, true) || in_array($trip->op_status, self::CLOSED_TRIP_STATUSES, true))) {
                return redirect()->route('admin.module', 'passenger-manifest')
                    ->withErrors(['ref' => 'Cannot run simulated QR scan because trip '.$trip->code.' is '.$trip->status.'.']);
            }
            $tripCode = null;
            $tripDeparture = '12:00 PM';
            $tripDate = date('d-m-Y');
            if ($trip !== null) {
                $tripCode = $trip->code;
                $tripDeparture = $trip->departure;
                $tripDate = $trip->date;
            }

            if ($ticketType === 'cargo' || $referenceCode === '0000-00111') {
                $cargoQty = 9;
                if (isset($formData['sim_cargo_qty'])) {
                    $cargoQty = (int) $formData['sim_cargo_qty'];
                }
                if ($cargoQty < 1) {
                    $cargoQty = 1;
                }

                $senderName = 'Robert Zabala';
                if (isset($formData['sim_name']) && trim((string) $formData['sim_name']) !== '') {
                    $senderName = trim((string) $formData['sim_name']);
                }

                $receiverName = 'Earl Fermillan';
                if (isset($formData['sim_receiver']) && trim((string) $formData['sim_receiver']) !== '') {
                    $receiverName = trim((string) $formData['sim_receiver']);
                }

                $itemsDesc = 'Cargo Package ('.$cargoQty.')';
                if (isset($formData['sim_items']) && trim((string) $formData['sim_items']) !== '') {
                    $itemsDesc = trim((string) $formData['sim_items']);
                }

                $createdCargo = Cargo::create([
                    'ref' => $referenceCode,
                    'trip_code' => $tripCode,
                    'sender' => $senderName,
                    'sender_contact' => '09171234567',
                    'receiver' => $receiverName,
                    'receiver_contact' => '09187654321',
                    'items' => $itemsDesc,
                    'qty' => $cargoQty,
                    'route' => $simRoute,
                    'departure' => $tripDeparture,
                    'lantsa' => $simVessel,
                    'fee' => $cargoQty * self::CARGO_FEE,
                    'status' => 'In transit',
                ]);
                self::adjustTripCargoCount($trip, $cargoQty);

                return redirect()->route('admin.module', 'cargo')
                    ->with('status', 'Simulated QR Ticket Verified [CARGO]: Tracking '.$createdCargo->ref.' added and marked In transit.');
            }

            $isWaitlistSim = ($ticketType === 'waitlist' || $referenceCode === '0000-00005');
            if (isset($formData['sim_passengers'])) {
                $paxCount = (int) $formData['sim_passengers'];
            } elseif ($isWaitlistSim) {
                $paxCount = 2;
            } else {
                $paxCount = 3;
            }
            if ($paxCount < 1) {
                $paxCount = 1;
            }

            if (isset($formData['sim_cargo_qty'])) {
                $cargoQty = (int) $formData['sim_cargo_qty'];
            } elseif ($isWaitlistSim) {
                $cargoQty = 0;
            } else {
                $cargoQty = 2;
            }
            if ($cargoQty < 0) {
                $cargoQty = 0;
            }

            if (isset($formData['sim_name']) && trim((string) $formData['sim_name']) !== '') {
                $paxName = trim((string) $formData['sim_name']);
            } elseif ($isWaitlistSim) {
                $paxName = 'Pedro Lim';
            } else {
                $paxName = 'Juan Reyes';
            }

            $cargoDesc = 'None';
            if ($cargoQty > 0) {
                $cargoDesc = $cargoQty.' item(s)';
            }

            if ($trip && (int) $trip->capacity === 0) {
                return redirect()->route('admin.module', 'passenger-manifest')
                    ->withErrors(['ref' => 'Trip '.$trip->code.' is Cargo Only and cannot accept passenger QR check-ins.']);
            }

            $createdManifest = Manifest::create([
                'ref' => $referenceCode,
                'trip_code' => $tripCode,
                'name' => $paxName,
                'contact' => '09171234567',
                'route' => $simRoute,
                'departure' => $tripDeparture,
                'date' => $tripDate,
                'lantsa' => $simVessel,
                'passengers' => $paxCount,
                'cargo_qty' => $cargoQty,
                'cargo_desc' => $cargoDesc,
                'total' => ($paxCount * self::PASSENGER_FARE) + ($cargoQty * self::CARGO_FEE),
                'is_waitlist' => $isWaitlistSim,
                'active_for_user' => true,
                'status' => 'Checked in',
            ]);
            self::adjustTripReservedSeats($trip, $paxCount);

            $ticketLabel = 'PASSENGER';
            if ($isWaitlistSim) {
                $ticketLabel = 'WAITLIST PASSENGER';
            }

            return redirect()->route('admin.module', 'passenger-manifest')
                ->with('status', 'Simulated QR Ticket Verified ['.$ticketLabel.'] '.$createdManifest->ref.': '.$createdManifest->name.' added and marked Checked in.');
        }

        return redirect()->route('admin.module', 'passenger-manifest')
            ->with('status', 'QR Ticket / Reference "'.$referenceCode.'" was not found in Passenger, Waiting List, or Cargo records.');
    }

    public function manifestStatus(Request $request, string $referenceCode)
    {
        $formData = $request->validate(['status' => 'required|in:Checked in,Reserved,Waiting,Moved to seat']);

        $manifest = Manifest::where('ref', $referenceCode)->first();
        if (! $manifest) {
            return redirect()->route('admin.module', 'passenger-manifest')
                ->withErrors(['manifest' => 'Manifest entry '.$referenceCode.' could not be found.']);
        }

        $statusError = null;
        DB::transaction(function () use ($manifest, $formData, $referenceCode, &$statusError) {
            $lockedManifest = Manifest::where('id', $manifest->id)->lockForUpdate()->first();
            if (! $lockedManifest || $lockedManifest->status === 'Cancelled') {
                $statusError = 'Cancelled reservation '.$referenceCode.' cannot be changed back to '.$formData['status'].'.';

                return;
            }

            $previouslyOccupiedSeats = self::manifestOccupiesSeats($lockedManifest);
            $newStatus = $formData['status'];
            $nowOccupiesSeats = ! in_array($newStatus, ['Waiting', 'Cancelled'], true)
                && (! $lockedManifest->is_waitlist || in_array($newStatus, ['Moved to seat', 'Checked in', 'Reserved'], true));

            $trip = self::findTripForRecord($lockedManifest->trip_code, $lockedManifest->lantsa, $lockedManifest->route, $lockedManifest->departure);
            if ($trip) {
                $trip = Trip::where('id', $trip->id)->lockForUpdate()->first();
            }

            $blockedStatuses = $previouslyOccupiedSeats
                ? ['Completed', 'Cancelled', 'Not Available']
                : self::CLOSED_TRIP_STATUSES;
            if ($trip && (in_array($trip->status, $blockedStatuses, true) || in_array($trip->op_status, $blockedStatuses, true)) && $nowOccupiesSeats) {
                $statusError = 'Cannot update manifest status because the trip is '.$trip->status.'.';

                return;
            }

            if (! $previouslyOccupiedSeats && $nowOccupiesSeats && $trip) {
                if ((int) $trip->capacity === 0) {
                    $statusError = 'Cannot assign passenger seats onto Cargo Only trip '.$trip->code.'.';

                    return;
                }
                $remainingSeats = max(0, (int) $trip->capacity - (int) $trip->reserved);
                if ($remainingSeats < (int) $lockedManifest->passengers) {
                    $statusError = 'Not enough available seats on this trip ('.$remainingSeats.' left, '.$lockedManifest->passengers.' needed).';

                    return;
                }
            }

            $lockedManifest->status = $newStatus;
            if ($newStatus === 'Waiting') {
                $lockedManifest->is_waitlist = true;
            } elseif (! in_array($newStatus, ['Waiting', 'Moved to seat'], true)) {
                $lockedManifest->is_waitlist = false;
            }
            $lockedManifest->save();

            if ($previouslyOccupiedSeats !== $nowOccupiesSeats) {
                $seatDelta = -((int) $lockedManifest->passengers);
                if ($nowOccupiesSeats) {
                    $seatDelta = (int) $lockedManifest->passengers;
                }
                self::adjustTripReservedSeats($trip, $seatDelta);
            }

            PassengerTransaction::where('ref', $referenceCode)
                ->update(['status' => $newStatus]);
        });

        if ($statusError !== null) {
            return redirect()->route('admin.module', 'passenger-manifest')
                ->withErrors(['status' => $statusError]);
        }

        return redirect()->route('admin.module', 'passenger-manifest')
            ->with('status', 'Reservation '.$referenceCode.' updated to "'.$formData['status'].'".');
    }

    public function manifestDelete(string $referenceCode)
    {
        $manifest = Manifest::where('ref', $referenceCode)->first();
        if (! $manifest) {
            return redirect()->route('admin.module', 'passenger-manifest')
                ->withErrors(['manifest' => 'Manifest entry '.$referenceCode.' could not be found.']);
        }

        if (self::manifestOccupiesSeats($manifest)) {
            $trip = self::findTripForRecord($manifest->trip_code, $manifest->lantsa, $manifest->route, $manifest->departure);
            self::adjustTripReservedSeats($trip, -((int) $manifest->passengers));
        }
        $manifest->delete();

        PassengerTransaction::where('ref', $referenceCode)
            ->update(['status' => 'Cancelled']);

        return redirect()->route('admin.module', 'passenger-manifest')
            ->with('status', 'Manifest entry '.$referenceCode.' deleted.');
    }

    public function manifestExport()
    {
        $csvRows = [['Reference Code', 'Passenger Name', 'Contact', 'Route', 'Departure', 'Lantsa', 'Passengers', 'Cargo', 'Total Paid', 'Status']];
        foreach (self::manifestRecords() as $manifest) {
            $csvRows[] = [$manifest['ref'], $manifest['name'], $manifest['contact'], $manifest['route'], $manifest['departure'], $manifest['lantsa'], $manifest['passengers'], $manifest['cargo_desc'] ?? 'None', $manifest['total'], $manifest['status']];
        }

        return $this->csvDownload('sursea-passenger-manifest.csv', $csvRows);
    }

    // ---------- CARGO ACTIONS ----------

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
            'lantsa' => 'required|string|max:100',
            'route' => 'required|string|max:100',
            'cargo_name' => 'nullable|array|max:20',
            'cargo_name.*' => 'nullable|string|max:80',
            'cargo_qty' => 'nullable|array|max:20',
            'cargo_qty.*' => 'nullable|integer|min:1|max:99',
            'items' => 'nullable|string|max:255',
            'qty' => 'nullable|integer|min:1|max:9999',
        ], self::phPhoneMessages(['sender_contact', 'receiver_contact']));

        $parsedItems = [];
        $totalQuantity = 0;
        $cargoNames = [];
        if (isset($formData['cargo_name']) && is_array($formData['cargo_name'])) {
            $cargoNames = $formData['cargo_name'];
        }
        foreach ($cargoNames as $index => $cargoName) {
            $cargoName = trim((string) $cargoName);
            if ($cargoName === '') {
                continue;
            }
            $cargoQuantity = 1;
            if (isset($formData['cargo_qty'][$index])) {
                $cargoQuantity = (int) $formData['cargo_qty'][$index];
            }
            if ($cargoQuantity < 1) {
                $cargoQuantity = 1;
            }
            $parsedItems[] = $cargoName.' ('.$cargoQuantity.')';
            $totalQuantity += $cargoQuantity;
        }

        if (empty($parsedItems)) {
            $itemsDescription = 'General Cargo';
            if (isset($formData['items']) && $formData['items'] !== '') {
                $itemsDescription = $formData['items'];
            }
            $totalQuantity = 1;
            if (isset($formData['qty'])) {
                $totalQuantity = (int) $formData['qty'];
            }
            if ($totalQuantity < 1) {
                $totalQuantity = 1;
            }
        } else {
            $itemsDescription = implode(', ', $parsedItems);
        }

        if (strlen($itemsDescription) > 255) {
            return redirect()->route('admin.module', 'cargo')
                ->withErrors(['cargo_name' => 'Combined cargo description exceeds the 255-character limit.'])
                ->withInput();
        }

        $referenceCode = self::generateReferenceCode(Cargo::class, self::CARGO_TICKET_PREFIX);
        $trip = self::findTripForRecord(null, $formData['lantsa'], $formData['route']);
        if ($trip && (in_array($trip->status, self::CLOSED_TRIP_STATUSES, true) || in_array($trip->op_status, self::CLOSED_TRIP_STATUSES, true))) {
            return redirect()->route('admin.module', 'cargo')
                ->withErrors(['cargo' => 'The selected trip is '.$trip->status.' and cannot accept new cargo.'])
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
            'trip_code' => $tripCode,
            'sender' => $formData['sender'],
            'sender_contact' => $formData['sender_contact'],
            'receiver' => $formData['receiver'],
            'receiver_contact' => $formData['receiver_contact'],
            'items' => $itemsDescription,
            'qty' => $totalQuantity,
            'route' => $formData['route'],
            'departure' => $tripDeparture,
            'lantsa' => $formData['lantsa'],
            'fee' => $totalQuantity * self::CARGO_FEE,
            'status' => 'Pending',
        ]);

        self::adjustTripCargoCount($trip, $totalQuantity);

        return redirect()->route('admin.module', 'cargo')
            ->with('status', 'Cargo delivery '.$referenceCode.' ('.$itemsDescription.') registered for '.$formData['lantsa'].'.');
    }

    public function cargoStatus(Request $request, string $referenceCode)
    {
        $formData = $request->validate(['status' => 'required|in:Pending,In transit,Delivered,Failed']);

        $cargo = Cargo::where('ref', $referenceCode)->first();
        if (! $cargo) {
            return redirect()->route('admin.module', 'cargo')
                ->withErrors(['cargo' => 'Cargo '.$referenceCode.' could not be found.']);
        }
        if ($cargo->status === 'Cancelled') {
            return redirect()->route('admin.module', 'cargo')
                ->withErrors(['cargo' => 'Cancelled cargo '.$referenceCode.' cannot be updated.']);
        }

        $oldActive = ! in_array($cargo->status, ['Cancelled', 'Failed'], true);
        $newActive = ! in_array($formData['status'], ['Cancelled', 'Failed'], true);

        $cargo->status = $formData['status'];
        $cargo->save();

        if ($oldActive !== $newActive) {
            $trip = self::findTripForRecord($cargo->trip_code, $cargo->lantsa, $cargo->route, $cargo->departure);
            $cargoDelta = -((int) $cargo->qty);
            if ($newActive) {
                $cargoDelta = (int) $cargo->qty;
            }
            self::adjustTripCargoCount($trip, $cargoDelta);
        }

        PassengerTransaction::where('ref', $referenceCode)
            ->update(['status' => $formData['status']]);

        return redirect()->route('admin.module', 'cargo')
            ->with('status', 'Cargo '.$referenceCode.' status updated to "'.$formData['status'].'".');
    }

    public function cargoDelete(string $referenceCode)
    {
        $cargo = Cargo::where('ref', $referenceCode)->first();
        if (! $cargo) {
            return redirect()->route('admin.module', 'cargo')
                ->withErrors(['cargo' => 'Cargo '.$referenceCode.' could not be found.']);
        }

        if (! in_array($cargo->status, ['Cancelled', 'Failed'], true)) {
            $trip = self::findTripForRecord($cargo->trip_code, $cargo->lantsa, $cargo->route, $cargo->departure);
            self::adjustTripCargoCount($trip, -((int) $cargo->qty));
        }
        $cargo->delete();

        PassengerTransaction::where('ref', $referenceCode)
            ->update(['status' => 'Cancelled']);

        return redirect()->route('admin.module', 'cargo')
            ->with('status', 'Cargo process '.$referenceCode.' deleted.');
    }

    public function cargoExport()
    {
        $csvRows = [['Tracking ID', 'Sender', 'Sender Contact', 'Receiver', 'Receiver Contact', 'Items', 'Qty', 'Route', 'Lantsa', 'Status']];
        foreach (self::cargoRecords() as $cargo) {
            $csvRows[] = [$cargo['ref'], $cargo['sender'], $cargo['sender_contact'], $cargo['receiver'], $cargo['receiver_contact'], $cargo['items'], $cargo['qty'], $cargo['route'], $cargo['lantsa'], $cargo['status']];
        }

        return $this->csvDownload('sursea-cargo-deliveries.csv', $csvRows);
    }

    // ---------------------------------------------------------------
    // HELPERS
    // ---------------------------------------------------------------

    private function findOperatorByApplicationId(string $applicationId): ?User
    {
        $operatorUser = User::where('role', 'operator')
            ->where('app_id', $applicationId)
            ->first();

        if ($operatorUser !== null) {
            return $operatorUser;
        }

        $parsedOperatorId = $this->extractOperatorIdFromApplicationId($applicationId);
        if ($parsedOperatorId !== null) {
            return User::where('role', 'operator')
                ->where('id', $parsedOperatorId)
                ->whereNull('app_id')
                ->first();
        }

        return null;
    }

    private function extractOperatorIdFromApplicationId(string $applicationId): ?int
    {
        $parts = explode('-', $applicationId);
        if (count($parts) !== 3 || $parts[0] !== 'OP' || strlen($parts[1]) !== 4 || strlen($parts[2]) === 0) {
            return null;
        }

        for ($i = 0; $i < 4; $i++) {
            $ch = $parts[1][$i];
            if ($ch < '0' || $ch > '9') {
                return null;
            }
        }

        $idLength = strlen($parts[2]);
        for ($i = 0; $i < $idLength; $i++) {
            $ch = $parts[2][$i];
            if ($ch < '0' || $ch > '9') {
                return null;
            }
        }

        return (int) $parts[2];
    }

    private function recordAudit(string $moduleName, string $actionText, string $targetReference): void
    {
        $existingLogs = session('admin_audit_log', []);
        $updatedLogs = [
            [
                'time' => date('M d, Y h:i A'),
                'module' => $moduleName,
                'action' => $actionText,
                'target' => $targetReference,
            ],
        ];

        $count = 1;
        foreach ($existingLogs as $entry) {
            if ($count >= 50) {
                break;
            }
            $updatedLogs[] = $entry;
            $count++;
        }

        session(['admin_audit_log' => $updatedLogs]);
    }
}
