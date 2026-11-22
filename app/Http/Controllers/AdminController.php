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
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;

class AdminController extends Controller
{
    public function dashboard()
    {
        return view('admin.dashboard', [
            'pending' => self::pendingCount(),
            'applications' => array_slice(self::applications(), 0, 3),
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
        $application = $allApplications[$applicationId] ?? null;
        abort_if($application === null, 404);

        return view('admin.approval-review', [
            'app' => $application,
            'documents' => $application['documents'] ?? [],
        ]);
    }

    public function approvalFiles(Request $request, string $applicationId, int $fileIndex = 0)
    {
        $allApplications = self::applications();
        $application = $allApplications[$applicationId] ?? null;
        abort_if($application === null, 404);

        $documents = array_values($application['documents'] ?? []);
        if ($fileIndex < 0 || $fileIndex >= count($documents)) {
            $fileIndex = 0;
        }

        return view('admin.approval-file-view', [
            'app' => $application,
            'documents' => $documents,
            'activeIndex' => $fileIndex,
            'activeDoc' => $documents[$fileIndex] ?? null,
        ]);
    }

    public function approvalFileStream(Request $request, string $applicationId, int $fileIndex = 0)
    {
        $allApplications = self::applications();
        $application = $allApplications[$applicationId] ?? null;
        abort_if($application === null, 404);

        $documents = array_values($application['documents'] ?? []);
        $selectedDocument = $documents[$fileIndex] ?? null;
        abort_if($selectedDocument === null, 404);

        $relativePath = $selectedDocument['path'];
        if (Storage::disk('local')->exists($relativePath)) {
            $pdfContents = Storage::disk('local')->get($relativePath);
        } else {
            $fullFilePath = storage_path('app/'.$relativePath);
            abort_if(! is_file($fullFilePath), 404, 'Uploaded PDF file not found on disk.');
            $pdfContents = file_get_contents($fullFilePath);
        }

        $downloadFileName = $selectedDocument['name'] ?? $selectedDocument['filename'] ?? 'operator-document.pdf';
        if (! str_ends_with(strtolower($downloadFileName), '.pdf')) {
            $downloadFileName .= '.pdf';
        }

        $dispositionType = $request->boolean('download') ? 'attachment' : 'inline';

        return response($pdfContents, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => $dispositionType.'; filename="'.addslashes($downloadFileName).'"',
        ]);
    }

    public function approvalDecide(Request $request, string $applicationId)
    {
        $operatorUser = User::where('role', 'operator')
            ->where(function ($query) use ($applicationId) {
                $query->where('app_id', $applicationId);
                if (preg_match('/^OP-\d{4}-0*(\d+)$/', $applicationId, $matches)) {
                    $query->orWhere('id', (int) $matches[1]);
                }
            })
            ->firstOrFail();

        $formData = $request->validate([
            'decision' => 'required|in:Approved,Needs info,Rejected',
            'note' => 'nullable|string|max:500',
        ]);

        $operatorUser->application_status = $formData['decision'];
        $operatorUser->approved = ($formData['decision'] === 'Approved');
        if ($request->filled('note')) {
            $operatorUser->decision_note = $formData['note'];
        }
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
        $operatorUser = User::where('role', 'operator')
            ->where(function ($query) use ($applicationId) {
                $query->where('app_id', $applicationId);
                if (preg_match('/^OP-\d{4}-0*(\d+)$/', $applicationId, $matches)) {
                    $query->orWhere('id', (int) $matches[1]);
                }
            })
            ->first();

        if ($operatorUser) {
            foreach ($operatorUser->documents as $document) {
                if (Storage::disk('local')->exists($document->path)) {
                    Storage::disk('local')->delete($document->path);
                }
                $legacyFilePath = storage_path('app/'.$document->path);
                if (is_file($legacyFilePath)) {
                    @unlink($legacyFilePath);
                }
            }
            $operatorUser->tokens()->delete();
            $operatorUser->delete();
        }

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
        return view('admin.reports', [
            'routes' => self::routeActivity(),
            'report' => self::dailyReport(),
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
            'name' => 'required|string|max:100',
            'email' => 'required|email|max:100',
            'role' => 'required|in:Admin,Operator,Passenger',
            'password' => 'required|string|min:6',
        ]);

        if (self::accountExists($formData['name'], $formData['email'])) {
            return redirect()->route('admin.settings')
                ->withErrors(['email' => 'An account with that username or email already exists.'])
                ->with('status', 'An account with that username or email already exists.')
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

        User::create([
            'username' => $formData['name'],
            'name' => $formData['name'],
            'email' => $formData['email'],
            'password' => Hash::make($formData['password']),
            'role' => $roleName,
            'contact' => '',
            'business' => $roleName === 'operator' ? $formData['name'] : null,
            'lantsa' => $roleName === 'operator' ? 'Unassigned Vessel' : null,
            'app_id' => $applicationId,
            'approved' => true,
            'application_status' => 'Approved',
        ]);

        return redirect()->route('admin.settings')
            ->with('status', 'Account created for '.$formData['name'].' ('.$formData['role'].').');
    }

    public function accountDelete(string $accountCode)
    {
        $databaseId = (int) str_replace('ACC-', '', $accountCode);
        $user = User::with('documents')->find($databaseId);

        if (! $user) {
            return redirect()->route('admin.settings')
                ->withErrors(['account' => 'Account '.$accountCode.' could not be found.']);
        }

        $currentAdmin = self::currentUser();
        if ($user->isSpecialAdmin() || ($currentAdmin && (int) $currentAdmin->id === (int) $user->id)) {
            return redirect()->route('admin.settings')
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

        $user->tokens()->delete();
        $user->delete();

        $this->recordAudit('Settings', 'Deleted account', $accountCode.' ('.$user->username.')');

        return redirect()->route('admin.settings')
            ->with('status', 'Account '.$accountCode.' removed.');
    }

    public function passwordUpdate(Request $request)
    {
        $formData = $request->validate([
            'current_password' => 'required|string',
            'new_password' => 'required|string|min:6|confirmed',
        ]);

        $sessionUser = session('user', []);
        $adminUser = User::where('role', 'admin')
            ->where(function ($query) use ($sessionUser) {
                if (! empty($sessionUser['id'])) {
                    $query->where('id', $sessionUser['id']);
                } else {
                    $query->where('username', 'admin');
                }
            })
            ->first();

        if (! $adminUser || ! Hash::check($formData['current_password'], $adminUser->password)) {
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
        $formData = $request->validate([
            'name' => 'required|string|max:100',
            'title' => 'required|string|max:120',
            'email' => 'required|email|max:100',
            'contact' => 'required|string|max:30',
            'department' => 'required|string|max:120',
            'office' => 'required|string|max:150',
        ]);

        $sessionUser = session('user', []);
        $adminUser = User::where('role', 'admin')
            ->where(function ($query) use ($sessionUser) {
                if (! empty($sessionUser['id'])) {
                    $query->where('id', $sessionUser['id']);
                } else {
                    $query->where('username', 'admin');
                }
            })
            ->first();

        if ($adminUser) {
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

    public function notificationRead(string $notificationId)
    {
        $readIds = session('admin_notif_read', []);
        if (! in_array($notificationId, $readIds, true)) {
            $readIds[] = $notificationId;
        }
        session(['admin_notif_read' => $readIds]);

        return redirect()->route('admin.module', 'notifications')
            ->with('status', 'Notification marked as read.');
    }

    public function notificationsReadAll()
    {
        session(['admin_notif_all_read' => true]);

        return redirect()->route('admin.module', 'notifications')
            ->with('status', 'All notifications marked as read.');
    }

    // ---------------------------------------------------------------
    // MODULES: LANTSA & ROUTES, TRIP SCHEDULE, MANIFEST, CARGO, NOTIFICATIONS
    // ---------------------------------------------------------------

    public function module(string $moduleName)
    {
        return match ($moduleName) {
            'lantsa-routes' => view('admin.lantsa-routes', [
                'lantsas' => self::lantsaRecords(),
            ]),
            'trip-schedule' => view('admin.trip-schedule', [
                'trips' => self::tripScheduleRecords(),
                'lantsas' => self::lantsaRecords(),
            ]),
            'passenger-manifest' => view('admin.passenger-manifest', [
                'manifests' => self::manifestRecords(),
            ]),
            'cargo' => view('admin.cargo', [
                'cargos' => self::cargoRecords(),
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

        Lantsa::create([
            'code' => $vesselCode,
            'lantsa' => $formData['lantsa'],
            'operator' => $formData['operator'],
            'type' => $formData['type'],
            'route' => $formData['route'],
            'port' => $formData['port'] ?: 'Surigao City Port',
            'seats' => $formData['type'] === 'Cargo Only' ? 0 : (int) $formData['seats'],
            'cargo_limit' => $formData['type'] === 'Passenger Only' ? '0 items' : '60 items',
            'fare' => 150,
            'status' => 'Active',
        ]);

        $this->recordAudit('Lantsa & Routes', 'Registered vessel '.$formData['lantsa'], $vesselCode.' ('.$formData['route'].')');

        return redirect()->route('admin.module', 'lantsa-routes')
            ->with('status', $formData['lantsa'].' ('.$formData['type'].') was registered and assigned to '.$formData['route'].'.');
    }

    public function lantsaStatus(Request $request, string $vesselCode)
    {
        $formData = $request->validate(['status' => 'required|in:Active,Suspended']);

        $vessel = Lantsa::where('code', $vesselCode)->first();
        if ($vessel) {
            $vessel->status = $formData['status'];
            $vessel->save();
        } elseif (str_starts_with($vesselCode, 'LR-')) {
            $requestCode = substr($vesselCode, 3);
            RouteRequest::where('code', $requestCode)->update([
                'operator_status' => $formData['status'],
            ]);
        }

        return redirect()->route('admin.module', 'lantsa-routes')
            ->with('status', 'Vessel operating status updated to '.$formData['status'].'.');
    }

    public function lantsaDelete(string $vesselCode)
    {
        Lantsa::where('code', $vesselCode)->delete();
        if (str_starts_with($vesselCode, 'LR-')) {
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
            'departure' => 'required|string|max:30',
            'status' => 'required|in:Scheduled,Boarding,On Going',
        ]);

        [$vesselName, $operatorName, $seatCapacityText] = array_pad(explode('|', $formData['lantsa']), 3, '40');
        [$routeName, $portName] = array_pad(explode('|', $formData['route']), 2, 'Surigao City Port');

        $nextTripNumber = Trip::count() + 200;
        do {
            $tripCode = 'TS-'.$nextTripNumber++;
        } while (Trip::where('code', $tripCode)->exists());

        $seatCapacity = (int) $seatCapacityText;

        Trip::create([
            'code' => $tripCode,
            'departure' => $formData['departure'],
            'arrival' => '12:00 PM',
            'date' => date('M d, Y'),
            'route' => $routeName,
            'port' => $portName,
            'lantsa' => $vesselName,
            'operator' => $operatorName,
            'capacity' => $seatCapacity,
            'reserved' => 0,
            'seats_left' => $seatCapacity.' left',
            'cargo_count' => 0,
            'status' => $formData['status'],
            'op_status' => $formData['status'],
        ]);

        $this->recordAudit('Trip Schedule', 'Scheduled new crossing', $tripCode.' ('.$vesselName.' · '.$routeName.')');

        return redirect()->route('admin.module', 'trip-schedule')
            ->with('status', 'New crossing scheduled for '.$vesselName.' on '.$routeName.' at '.$formData['departure'].'.');
    }

    public function tripStatus(Request $request, string $tripCode)
    {
        $formData = $request->validate([
            'status' => 'required|in:Scheduled,Boarding,On Going,Completed,Cancelled',
        ]);

        $trip = Trip::where('code', $tripCode)->first();
        if ($trip) {
            $remainingSeats = max(0, (int) $trip->capacity - (int) $trip->reserved);
            $trip->status = $formData['status'];
            $trip->op_status = $formData['status'];
            $trip->seats_left = $remainingSeats === 0 ? 'Full' : $remainingSeats.' left';
            $trip->save();
        }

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
        $formData = $request->validate([
            'name' => 'required|string|max:100',
            'contact' => 'required|string|max:20',
            'route' => 'required|string|max:100',
            'lantsa' => 'required|string|max:100',
            'passengers' => 'required|integer|min:1|max:20',
            'status' => 'required|in:Checked in,Reserved,Waiting',
        ]);

        $referenceCode = self::generateReferenceCode(Manifest::class, self::PASSENGER_TICKET_PREFIX);
        $passengerCount = (int) $formData['passengers'];
        $trip = self::findTripForRecord(null, $formData['lantsa'], $formData['route']);

        $manifest = Manifest::create([
            'ref' => $referenceCode,
            'trip_code' => $trip?->code,
            'name' => $formData['name'],
            'contact' => $formData['contact'],
            'route' => $formData['route'],
            'departure' => $trip?->departure ?? '12:00 PM',
            'date' => $trip?->date ?? date('d-m-Y'),
            'lantsa' => $formData['lantsa'],
            'passengers' => $passengerCount,
            'cargo_qty' => 0,
            'cargo_desc' => 'None',
            'total' => $passengerCount * self::PASSENGER_FARE,
            'is_waitlist' => $formData['status'] === 'Waiting',
            'active_for_user' => true,
            'status' => $formData['status'],
        ]);

        if (self::manifestOccupiesSeats($manifest)) {
            self::adjustTripReservedSeats($trip, $passengerCount);
        }

        return redirect()->route('admin.module', 'passenger-manifest')
            ->with('status', 'Passenger '.$formData['name'].' added to manifest (Reference: '.$referenceCode.').');
    }

    public function manifestVerify(Request $request)
    {
        $formData = $request->validate([
            'ref' => 'required|string|max:40',
            'ticket_type' => 'nullable|in:auto,passenger,waitlist,cargo',
        ]);
        $referenceCode = trim($formData['ref']);
        $ticketType = $formData['ticket_type'] ?? 'passenger';

        // 1. Check Cargo tickets
        $cargo = Cargo::whereRaw('LOWER(ref) = ?', [strtolower($referenceCode)])->first();
        if ($cargo) {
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
            $wasWaitlist = ($manifest->status === 'Waiting' || $manifest->is_waitlist || $ticketType === 'waitlist');
            $previouslyOccupiedSeats = self::manifestOccupiesSeats($manifest);

            $manifest->status = 'Checked in';
            $manifest->save();

            PassengerTransaction::where('ref', $manifest->ref)
                ->update(['status' => 'Checked in']);

            if (! $previouslyOccupiedSeats) {
                $trip = self::findTripForRecord($manifest->trip_code, $manifest->lantsa, $manifest->route, $manifest->departure);
                self::adjustTripReservedSeats($trip, (int) $manifest->passengers);
            }

            $ticketLabel = $wasWaitlist ? 'WAITLIST PASSENGER' : 'PASSENGER';

            return redirect()->route('admin.module', 'passenger-manifest')
                ->with('status', 'QR Ticket Verified ['.$ticketLabel.'] '.$manifest->ref.': '.$manifest->name.' ('.$manifest->passengers.' pax) is now Checked in for '.$manifest->lantsa.'.');
        }

        return redirect()->route('admin.module', 'passenger-manifest')
            ->with('status', 'QR Ticket / Reference "'.$referenceCode.'" was not found in Passenger, Waiting List, or Cargo records.');
    }

    public function manifestStatus(Request $request, string $referenceCode)
    {
        $formData = $request->validate(['status' => 'required|in:Checked in,Reserved,Waiting,Moved to seat']);

        $manifest = Manifest::where('ref', $referenceCode)->first();
        if ($manifest) {
            $previouslyOccupiedSeats = self::manifestOccupiesSeats($manifest);
            $manifest->status = $formData['status'];
            $manifest->is_waitlist = in_array($formData['status'], ['Waiting', 'Moved to seat'], true) ? $manifest->is_waitlist : false;
            $manifest->save();

            $nowOccupiesSeats = self::manifestOccupiesSeats($manifest);
            if ($previouslyOccupiedSeats !== $nowOccupiesSeats) {
                $trip = self::findTripForRecord($manifest->trip_code, $manifest->lantsa, $manifest->route, $manifest->departure);
                self::adjustTripReservedSeats($trip, $nowOccupiesSeats ? (int) $manifest->passengers : -((int) $manifest->passengers));
            }

            PassengerTransaction::where('ref', $referenceCode)
                ->update(['status' => $formData['status']]);
        }

        return redirect()->route('admin.module', 'passenger-manifest')
            ->with('status', 'Reservation '.$referenceCode.' updated to "'.$formData['status'].'".');
    }

    public function manifestDelete(string $referenceCode)
    {
        $manifest = Manifest::where('ref', $referenceCode)->first();
        if ($manifest) {
            if (self::manifestOccupiesSeats($manifest)) {
                $trip = self::findTripForRecord($manifest->trip_code, $manifest->lantsa, $manifest->route, $manifest->departure);
                self::adjustTripReservedSeats($trip, -((int) $manifest->passengers));
            }
            $manifest->delete();

            PassengerTransaction::where('ref', $referenceCode)
                ->update(['status' => 'Cancelled']);
        }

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
        $formData = $request->validate([
            'sender' => 'required|string|max:100',
            'sender_contact' => 'required|string|max:20',
            'receiver' => 'required|string|max:100',
            'receiver_contact' => 'required|string|max:20',
            'lantsa' => 'required|string|max:100',
            'route' => 'required|string|max:100',
            'cargo_name' => 'nullable|array',
            'cargo_name.*' => 'nullable|string|max:80',
            'cargo_qty' => 'nullable|array',
            'cargo_qty.*' => 'nullable|integer|min:1|max:99',
            'items' => 'nullable|string|max:150',
            'qty' => 'nullable|integer|min:1|max:99',
        ]);

        $parsedItems = [];
        $totalQuantity = 0;
        foreach (($formData['cargo_name'] ?? []) as $index => $cargoName) {
            $cargoName = trim((string) $cargoName);
            if ($cargoName === '') {
                continue;
            }
            $cargoQuantity = max(1, (int) ($formData['cargo_qty'][$index] ?? 1));
            $parsedItems[] = $cargoName.' ('.$cargoQuantity.')';
            $totalQuantity += $cargoQuantity;
        }

        if (empty($parsedItems)) {
            $itemsDescription = $formData['items'] ?? 'General Cargo';
            $totalQuantity = max(1, (int) ($formData['qty'] ?? 1));
        } else {
            $itemsDescription = implode(', ', $parsedItems);
        }

        $referenceCode = self::generateReferenceCode(Cargo::class, self::CARGO_TICKET_PREFIX);
        $trip = self::findTripForRecord(null, $formData['lantsa'], $formData['route']);

        Cargo::create([
            'ref' => $referenceCode,
            'trip_code' => $trip?->code,
            'sender' => $formData['sender'],
            'sender_contact' => $formData['sender_contact'],
            'receiver' => $formData['receiver'],
            'receiver_contact' => $formData['receiver_contact'],
            'items' => $itemsDescription,
            'qty' => $totalQuantity,
            'route' => $formData['route'],
            'departure' => $trip?->departure ?? '12:00 PM',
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
        if ($cargo) {
            $oldActive = ! in_array($cargo->status, ['Cancelled', 'Failed'], true);
            $newActive = ! in_array($formData['status'], ['Cancelled', 'Failed'], true);

            $cargo->status = $formData['status'];
            $cargo->save();

            if ($oldActive !== $newActive) {
                $trip = self::findTripForRecord($cargo->trip_code, $cargo->lantsa, $cargo->route, $cargo->departure);
                self::adjustTripCargoCount($trip, $newActive ? (int) $cargo->qty : -((int) $cargo->qty));
            }

            PassengerTransaction::where('ref', $referenceCode)
                ->update(['status' => $formData['status']]);
        }

        return redirect()->route('admin.module', 'cargo')
            ->with('status', 'Cargo '.$referenceCode.' status updated to "'.$formData['status'].'".');
    }

    public function cargoDelete(string $referenceCode)
    {
        $cargo = Cargo::where('ref', $referenceCode)->first();
        if ($cargo) {
            if (! in_array($cargo->status, ['Cancelled', 'Failed'], true)) {
                $trip = self::findTripForRecord($cargo->trip_code, $cargo->lantsa, $cargo->route, $cargo->departure);
                self::adjustTripCargoCount($trip, -((int) $cargo->qty));
            }
            $cargo->delete();

            PassengerTransaction::where('ref', $referenceCode)
                ->update(['status' => 'Cancelled']);
        }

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

    private function recordAudit(string $moduleName, string $actionText, string $targetReference): void
    {
        $auditLogs = session('admin_audit_log', []);
        array_unshift($auditLogs, [
            'time' => date('M d, Y h:i A'),
            'module' => $moduleName,
            'action' => $actionText,
            'target' => $targetReference,
        ]);
        session(['admin_audit_log' => array_slice($auditLogs, 0, 50)]);
    }
}
