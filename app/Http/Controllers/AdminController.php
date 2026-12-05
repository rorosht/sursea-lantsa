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
use App\Services\CargoItemParser;
use App\Services\QrVerificationService;
use App\Services\TripLifecycleService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;

class AdminController extends Controller
{
    public function dashboard()
    {
        $allApplications = self::applications();
        $lantsas = self::lantsaRecords();

        return view('admin.dashboard', [
            'pending' => self::pendingCount(),
            'totalApplications' => count($allApplications),
            'applications' => array_slice($allApplications, 0, 3, true),
            'activeOperatorsCount' => collect(self::operatorRecords())->where('status', 'Active')->count(),
            'activeLantsasCount' => collect($lantsas)->where('status', 'Active')->count(),
            'tripsTodayCount' => count(self::tripScheduleRecords()),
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
            'routeRequests' => self::pendingRouteRequests(),
            'pendingRouteReqs' => self::pendingRouteRequestsCount(),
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

        self::deleteUserDocuments($operatorUser);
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
        $routeLabel = $routeRequest->route;

        if ($formData['decision'] === 'Approved') {
            self::promoteApprovedRouteRequest($routeRequest);
        } else {
            $routeRequest->status = 'Rejected';
            $routeRequest->save();
        }

        $this->recordAudit('Route Requests', 'Marked route request as '.$formData['decision'], $requestCode.' ('.$routeLabel.')');

        $message = $formData['decision'] === 'Approved'
            ? 'Operator route request '.$requestCode.' approved, added to Lantsa directory, and removed from pending requests.'
            : 'Operator route request '.$requestCode.' marked as Rejected.';

        return redirect()->back()->with('status', $message);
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
        $operators = self::operatorRecords();
        $csvRows = [['Business Name', 'Assigned Vessel', 'Primary Route', 'Status']];
        foreach ($operators as $operator) {
            $csvRows[] = [
                $operator['business'],
                $operator['vessel'],
                TripLifecycleService::normalizeRouteLabel($operator['route']),
                $operator['status'],
            ];
        }

        return $this->csvDownload('sursea-operators.csv', $csvRows, [
            'Report' => 'SURSEA Registered Operators Directory',
            'Generated' => date('M d, Y h:i A'),
            'Total Operators' => (string) count($operators),
        ]);
    }

    // ---------------------------------------------------------------
    // NETWORK REPORTS
    // ---------------------------------------------------------------

    public function reports(Request $request)
    {
        $period = self::normalizeReportPeriod($request->query('period', 'daily'));
        $vesselFilter = trim((string) $request->query('operator', ''));
        $reportData = self::adminOperationsReport($period, $vesselFilter !== '' ? $vesselFilter : null);

        return view('admin.reports', [
            'reportData' => $reportData,
            'period' => $period,
            'vesselFilter' => $vesselFilter,
        ]);
    }

    public function reportsExport(Request $request)
    {
        $period = self::normalizeReportPeriod($request->query('period', 'daily'));
        $vesselFilter = trim((string) $request->query('operator', ''));
        $data = self::adminOperationsReport($period, $vesselFilter !== '' ? $vesselFilter : null);

        $csvRows = [
            ['OPERATOR OPERATIONS & REVENUE'],
            ['Operator', 'Vessel', 'Total Trips', 'Completed Trips', 'Passengers', 'Passenger Revenue (PHP)', 'Cargo Items', 'Cargo Freight (PHP)', 'Total Gross Revenue (PHP)'],
        ];

        foreach ($data['operator_rows'] as $row) {
            $csvRows[] = [
                $row['operator'],
                $row['lantsa'],
                $row['total_trips'],
                $row['completed_trips'],
                $row['passengers'],
                number_format($row['passenger_revenue'], 2, '.', ''),
                $row['cargo_items'],
                number_format($row['cargo_revenue'], 2, '.', ''),
                number_format($row['gross_revenue'], 2, '.', ''),
            ];
        }

        $csvRows[] = [
            'TOTAL',
            count($data['operator_rows']).' Operator(s)',
            $data['total_trips'],
            $data['completed_trips'],
            $data['total_passengers'],
            number_format($data['passenger_revenue'], 2, '.', ''),
            $data['cargo_items'],
            number_format($data['cargo_revenue'], 2, '.', ''),
            number_format($data['gross_revenue'], 2, '.', ''),
        ];

        $csvRows[] = [];
        $csvRows[] = ['ROUTE ACTIVITY & REVENUE'];
        $csvRows[] = ['Route', 'Total Trips', 'Completed Trips', 'Passengers', 'Passenger Revenue (PHP)', 'Cargo Items', 'Cargo Freight (PHP)', 'Total Gross Revenue (PHP)'];

        foreach ($data['route_rows'] as $row) {
            $csvRows[] = [
                $row['route'],
                $row['total_trips'],
                $row['completed_trips'],
                $row['passengers'],
                number_format($row['passenger_revenue'], 2, '.', ''),
                $row['cargo_items'],
                number_format($row['cargo_revenue'], 2, '.', ''),
                number_format($row['gross_revenue'], 2, '.', ''),
            ];
        }

        $csvRows[] = [
            'TOTAL',
            $data['total_trips'],
            $data['completed_trips'],
            $data['total_passengers'],
            number_format($data['passenger_revenue'], 2, '.', ''),
            $data['cargo_items'],
            number_format($data['cargo_revenue'], 2, '.', ''),
            number_format($data['gross_revenue'], 2, '.', ''),
        ];

        $fileName = 'sursea-admin-'.$period.'-report.csv';

        return $this->csvDownload($fileName, $csvRows, [
            'Report' => 'SURSEA Admin Operations & Revenue Report',
            'Period' => $data['period_label'].' ('.$data['range_label'].')',
            'Scope' => $vesselFilter !== '' ? $vesselFilter : 'All Operators',
            'Completion Rate' => $data['completion_pct'].'% ('.$data['completed_trips'].' of '.$data['total_trips'].' trips)',
            'Generated' => date('M d, Y h:i A'),
        ]);
    }

    // ---------------------------------------------------------------
    // WORKSPACE SETTINGS, ACCOUNT MANAGEMENT & PROFILE
    // ---------------------------------------------------------------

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
            'username' => $generatedUsername,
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

    public function module(Request $request, string $moduleName)
    {
        if ($moduleName === 'lantsa-routes') {
            $lantsas = self::lantsaRecords();

            return view('admin.lantsa-routes', [
                'lantsas' => $lantsas,
                'activeLantsasCount' => collect($lantsas)->where('status', 'Active')->count(),
                'suspendedLantsasCount' => collect($lantsas)->where('status', 'Suspended')->count(),
                'routeRequests' => self::pendingRouteRequests(),
                'pendingRouteReqs' => self::pendingRouteRequestsCount(),
            ]);
        }

        $selectedTrip = trim((string) $request->query('trip', ''));
        $tripFilter = $selectedTrip !== '' ? $selectedTrip : null;

        return match ($moduleName) {
            'trip-schedule' => view('admin.trip-schedule', [
                'trips' => self::tripScheduleRecords(),
                'lantsas' => self::lantsaRecords(),
            ]),
            'passenger-manifest' => view('admin.passenger-manifest', [
                'manifests' => self::manifestRecords(null, $tripFilter),
                'tripSchedules' => self::tripScheduleRecords(),
                'selectedTrip' => $selectedTrip,
            ]),
            'cargo' => view('admin.cargo', [
                'cargos' => self::cargoRecords(null, $tripFilter),
                'tripSchedules' => self::tripScheduleRecords(),
                'selectedTrip' => $selectedTrip,
            ]),
            'notifications' => view('panel.notifications'),
            default => abort(404),
        };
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
            'arrival' => ['nullable', 'string', 'max:30', 'regex:/^(0?[1-9]|1[0-2]):[0-5]\d\s?(AM|PM)$/i'],
            'status' => 'required|in:Scheduled,Boarding,On Going,Cargo Only',
        ], [
            'departure.regex' => 'Departure time must be in valid format (e.g. 08:30 AM).',
            'arrival.regex' => 'Arrival time must be in valid format (e.g. 10:00 AM).',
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

        $seatCapacity = $formData['status'] === 'Cargo Only' ? 0 : max(0, (int) $seatCapacityText);
        if ($seatCapacity === 0) {
            $seatsLeftLabel = 'Cargo Only';
            $tripStatus = $formData['status'] === 'On Going' ? 'On Going' : 'Cargo Only';
            $opStatus = $tripStatus;
        } else {
            $seatsLeftLabel = $seatCapacity.' left';
            $tripStatus = $formData['status'];
            $opStatus = $tripStatus;
        }

        $arrivalTime = ! empty($formData['arrival'])
            ? strtoupper(trim((string) $formData['arrival']))
            : self::estimateArrivalTime($formData['departure']);

        Trip::create([
            'code' => $tripCode,
            'departure' => $formData['departure'],
            'arrival' => $arrivalTime,
            'date' => date('M d, Y'),
            'route' => $routeName,
            'port' => $portName,
            'lantsa' => $vesselName,
            'operator' => $operatorName,
            'capacity' => $seatCapacity,
            'reserved' => 0,
            'seats_left' => $seatsLeftLabel,
            'cargo_count' => 0,
            'status' => $tripStatus,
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
        $trips = self::tripScheduleRecords();
        $csvRows = [['Trip ID', 'Departure', 'Route', 'Port', 'Lantsa', 'Operator', 'Reserved Seats', 'Seat Capacity', 'Seats Left', 'Status']];
        foreach ($trips as $trip) {
            $csvRows[] = [
                $trip['id'],
                $trip['departure'],
                TripLifecycleService::normalizeRouteLabel($trip['route']),
                $trip['port'],
                $trip['lantsa'],
                $trip['operator'],
                $trip['reserved'],
                $trip['capacity'],
                $trip['seats_left'],
                $trip['status'],
            ];
        }

        return $this->csvDownload('sursea-trip-schedules.csv', $csvRows, [
            'Report' => 'SURSEA Trip Schedules',
            'Generated' => date('M d, Y h:i A'),
            'Total Trips' => (string) count($trips),
        ]);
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
        return response()->json(
            QrVerificationService::lookup((string) $request->query('ref', ''))
        );
    }

    public function manifestVerify(Request $request)
    {
        $formData = $request->validate([
            'ref' => 'required|string|max:40',
            'ticket_type' => 'nullable|in:auto,passenger,waitlist,cargo',
            'seat_number' => 'nullable|string|max:120',
            'simulated' => 'nullable|in:0,1',
            'sim_name' => 'nullable|string|max:100',
            'sim_receiver' => 'nullable|string|max:100',
            'sim_route' => 'nullable|string|max:120',
            'sim_passengers' => 'nullable|integer|min:1|max:20',
            'sim_cargo_qty' => 'nullable|integer|min:0|max:99',
            'sim_items' => 'nullable|string|max:150',
        ]);

        $result = QrVerificationService::verify($formData);
        $targetModule = $result['target'] === 'cargo' ? 'cargo' : 'passenger-manifest';

        if (! $result['ok']) {
            return redirect()->route('admin.module', $targetModule)
                ->withErrors(['ref' => $result['error']]);
        }

        return redirect()->route('admin.module', $targetModule)
            ->with('status', $result['status']);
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
        $manifests = self::manifestRecords();
        $csvRows = [['Reference Code', 'Passenger Name', 'Contact', 'Route', 'Departure', 'Lantsa', 'Passengers', 'Cargo', 'Total Paid (PHP)', 'Status']];
        foreach ($manifests as $manifest) {
            $csvRows[] = [
                $manifest['ref'],
                $manifest['name'],
                $manifest['contact'],
                TripLifecycleService::normalizeRouteLabel($manifest['route']),
                $manifest['departure'],
                $manifest['lantsa'],
                $manifest['passengers'],
                $manifest['cargo_desc'] ?? 'None',
                number_format((float) $manifest['total'], 2, '.', ''),
                $manifest['status'],
            ];
        }

        return $this->csvDownload('sursea-passenger-manifest.csv', $csvRows, [
            'Report' => 'SURSEA Passenger Manifest',
            'Generated' => date('M d, Y h:i A'),
            'Total Records' => (string) count($manifests),
        ]);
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

        $parsedCargo = CargoItemParser::parse($formData);
        if ($parsedCargo['error'] !== null) {
            return redirect()->route('admin.module', 'cargo')
                ->withErrors(['cargo_name' => $parsedCargo['error']])
                ->withInput();
        }
        $itemsDescription = $parsedCargo['items'];
        $totalQuantity = $parsedCargo['qty'];

        $referenceCode = self::generateReferenceCode(Cargo::class, self::CARGO_TICKET_PREFIX);
        $trip = TripLifecycleService::findOpenOrLatestTrip($formData['lantsa'], $formData['route']);
        if ($trip && $trip->isClosed()) {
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
        $cargos = self::cargoRecords();
        $csvRows = [['Tracking ID', 'Sender', 'Sender Contact', 'Receiver', 'Receiver Contact', 'Items', 'Qty', 'Route', 'Lantsa', 'Fee (PHP)', 'Status']];
        foreach ($cargos as $cargo) {
            $csvRows[] = [
                $cargo['ref'],
                $cargo['sender'],
                $cargo['sender_contact'],
                $cargo['receiver'],
                $cargo['receiver_contact'],
                $cargo['items'],
                $cargo['qty'],
                TripLifecycleService::normalizeRouteLabel($cargo['route']),
                $cargo['lantsa'],
                number_format((float) ($cargo['fee'] ?? ($cargo['qty'] * self::CARGO_FEE)), 2, '.', ''),
                $cargo['status'],
            ];
        }

        return $this->csvDownload('sursea-cargo-deliveries.csv', $csvRows, [
            'Report' => 'SURSEA Cargo Deliveries',
            'Generated' => date('M d, Y h:i A'),
            'Total Records' => (string) count($cargos),
        ]);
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
        return preg_match('/^OP-\d{4}-(\d+)$/', $applicationId, $matches) === 1
            ? (int) $matches[1]
            : null;
    }

    private function recordAudit(string $moduleName, string $actionText, string $targetReference): void
    {
        self::appendSessionLog('admin_audit_log', [
            'time' => date('M d, Y h:i A'),
            'module' => $moduleName,
            'action' => $actionText,
            'target' => $targetReference,
        ]);
    }
}
