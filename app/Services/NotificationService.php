<?php

namespace App\Services;

use App\Http\Controllers\Controller;
use App\Models\Cargo;
use App\Models\Manifest;
use App\Models\PassengerTransaction;
use App\Models\RouteRequest;
use App\Models\User;
use Illuminate\Http\Request;

class NotificationService
{
    /**
     * Load read notification IDs from both user-scoped session and persisted user preferences.
     *
     * @return array<int, string>
     */
    public static function readNotificationIds(string $sessionKey): array
    {
        $user = Controller::currentUser();
        $scopedKey = $user ? ($sessionKey.'_u'.$user->id) : $sessionKey;

        $sessionIds = session($scopedKey, []);
        if (! is_array($sessionIds)) {
            $sessionIds = [];
        }

        $userIds = [];
        if ($user && is_array($user->preferences) && isset($user->preferences['notif_read']) && is_array($user->preferences['notif_read'])) {
            $userIds = $user->preferences['notif_read'];
        }

        return array_values(array_unique(array_merge($sessionIds, $userIds)));
    }

    /**
     * Persist one or more read notification IDs into both user-scoped session and user preferences.
     *
     * @param  array<int, string>  $ids
     */
    public static function markNotificationsRead(string $sessionKey, array $ids): void
    {
        $user = Controller::currentUser();
        $scopedKey = $user ? ($sessionKey.'_u'.$user->id) : $sessionKey;

        $merged = array_values(array_unique(array_merge(self::readNotificationIds($sessionKey), $ids)));
        if (count($merged) > 300) {
            $merged = array_slice($merged, -300);
        }

        session([$scopedKey => $merged]);

        if ($user) {
            $prefs = is_array($user->preferences) ? $user->preferences : [];
            $prefs['notif_read'] = $merged;
            $user->preferences = $prefs;
            $user->save();
        }
    }

    public static function safeRedirect(
        Request $request,
        string $fallbackRoute,
        array $fallbackParams = [],
        string $fallbackMessage = 'Notification marked as read.'
    ) {
        $nextUrl = trim((string) $request->input('next', ''));

        if ($nextUrl !== '' && ! str_starts_with($nextUrl, '//')) {
            $parts = parse_url($nextUrl);
            if (is_array($parts)) {
                $host = isset($parts['host']) ? strtolower($parts['host']) : '';
                $allowedHosts = array_filter(array_unique([
                    strtolower((string) $request->getHost()),
                    strtolower((string) parse_url(url('/'), PHP_URL_HOST)),
                    strtolower((string) parse_url((string) config('app.url'), PHP_URL_HOST)),
                ]));
                if (app()->environment('local', 'testing')) {
                    $allowedHosts = array_unique(array_merge($allowedHosts, ['localhost', '127.0.0.1']));
                }

                if ($host === '' || in_array($host, $allowedHosts, true)) {
                    $path = (string) ($parts['path'] ?? '/');
                    if ($path === '' || ! str_starts_with($path, '/')) {
                        $path = '/'.$path;
                    }
                    if (! str_starts_with($path, '//')) {
                        $target = $path
                            .(! empty($parts['query']) ? '?'.$parts['query'] : '')
                            .(! empty($parts['fragment']) ? '#'.$parts['fragment'] : '');

                        return redirect()->to($target);
                    }
                }
            }
        }

        return redirect()->route($fallbackRoute, $fallbackParams)
            ->with('status', $fallbackMessage);
    }

    public static function passengerNotifications(): array
    {
        $notifications = [];
        $seenIds = [];
        $push = function (array $item, int $sortTs) use (&$notifications, &$seenIds): void {
            if (isset($seenIds[$item['id']])) {
                return;
            }
            $seenIds[$item['id']] = true;
            $item['sort_ts'] = $sortTs;
            $notifications[] = $item;
        };

        $currentUser = session('user', []);
        if (! $currentUser || ($currentUser['role'] ?? '') !== 'passenger') {
            return [];
        }

        $userId = $currentUser['id'] ?? null;
        $username = strtolower(trim((string) ($currentUser['username'] ?? '')));
        if (! $userId && $username === '') {
            return [];
        }

        $manifests = Manifest::forPassenger($userId, $username)
            ->latest('updated_at')
            ->limit(15)
            ->get();

        $seenManifestRefs = [];
        foreach ($manifests as $manifest) {
            $seenManifestRefs[] = $manifest->ref;
            $statusSlug = strtolower(str_replace(' ', '-', (string) $manifest->status));
            [$origin, $destination] = TripLifecycleService::parseRouteEndpoints($manifest->route);
            $timeText = $manifest->updated_at ? $manifest->updated_at->diffForHumans() : 'Today';
            $manifestTs = $manifest->updated_at
                ? $manifest->updated_at->getTimestamp()
                : ($manifest->created_at ? $manifest->created_at->getTimestamp() : 0);

            $tripModel = TripLifecycleService::findTripForRecord($manifest->trip_code, $manifest->lantsa, $manifest->route, $manifest->departure);
            $tripEnded = $tripModel && in_array($tripModel->op_status ?: $tripModel->status, ['Completed', 'Cancelled'], true);

            if ($manifest->is_waitlist) {
                if ($manifest->status === 'Moved to seat') {
                    $title = 'Seat confirmed from waiting list ('.$manifest->ref.')';
                    $detail = 'A seat opened up on '.$manifest->lantsa.' ('.$origin.' → '.$destination.'). Your waitlist entry is now a confirmed seat.';
                } elseif ($manifest->status === 'Checked in') {
                    $title = 'Waitlist ticket '.$manifest->ref.' checked in';
                    $detail = 'You are checked in for '.$manifest->lantsa.' ('.$origin.' → '.$destination.', '.$manifest->departure.').';
                } elseif ($manifest->status === 'Cancelled') {
                    $title = 'Waiting list entry '.$manifest->ref.' cancelled';
                    $detail = 'Your waiting list entry on '.$manifest->lantsa.' ('.$origin.' → '.$destination.') was cancelled.';
                } else {
                    $queueQuery = Manifest::where('is_waitlist', true)
                        ->where('status', 'Waiting')
                        ->where('lantsa', $manifest->lantsa)
                        ->where('route', $manifest->route)
                        ->where('id', '<=', $manifest->id);
                    if ($manifest->trip_code) {
                        $queueQuery->where('trip_code', $manifest->trip_code);
                    }
                    $queuePosition = max(1, $queueQuery->count());
                    $title = 'Joined waiting list ('.$manifest->ref.')';
                    $detail = 'Queued (#'.$queuePosition.') for '.$origin.' → '.$destination.' on '.$manifest->lantsa.'.';
                }

                $isActiveWaitlist = $manifest->status !== 'Cancelled' && (bool) $manifest->active_for_user && ! $tripEnded;
                $push([
                    'id' => 'PN-WL-'.$manifest->ref.'-'.$statusSlug,
                    'time' => $timeText,
                    'title' => $title,
                    'detail' => $detail,
                    'type' => 'Waiting list',
                    'status' => 'Unread',
                    'url' => $isActiveWaitlist
                        ? url('/waiting-list?ticket=1')
                        : route('passenger.profile', ['tab' => 'transactions']),
                    'action_label' => $isActiveWaitlist ? 'View waitlist' : 'View history',
                ], $manifestTs);
            } else {
                if ($manifest->status === 'Checked in') {
                    $title = 'Reservation '.$manifest->ref.' checked in';
                    $detail = 'You are checked in and ready to board '.$manifest->lantsa.' ('.$origin.' → '.$destination.', '.$manifest->departure.').';
                } elseif ($manifest->status === 'Cancelled') {
                    $title = 'Reservation '.$manifest->ref.' cancelled';
                    $detail = 'Your seat reservation on '.$manifest->lantsa.' ('.$origin.' → '.$destination.') has been cancelled.';
                } else {
                    $title = 'Reservation '.$manifest->ref.' confirmed';
                    $detail = $manifest->passengers.' passenger(s) booked on '.$manifest->lantsa.' ('.$origin.' → '.$destination.', '.$manifest->departure.').';
                }

                $isActiveReservation = $manifest->status !== 'Cancelled' && (bool) $manifest->active_for_user && ! $tripEnded;
                $push([
                    'id' => 'PN-RES-'.$manifest->ref.'-'.$statusSlug,
                    'time' => $timeText,
                    'title' => $title,
                    'detail' => $detail,
                    'type' => 'Reservation',
                    'status' => 'Unread',
                    'url' => $isActiveReservation
                        ? url('/schedules?ticket=1')
                        : route('passenger.profile', ['tab' => 'transactions']),
                    'action_label' => $isActiveReservation ? 'View ticket' : 'View history',
                ], $manifestTs);
            }

            if ($tripModel) {
                $liveTripStatus = $tripModel->op_status ?: $tripModel->status;
                if (in_array($liveTripStatus, ['Boarding', 'On Going', 'Completed', 'Cancelled'], true)) {
                    $tripStatusSlug = strtolower(str_replace(' ', '-', (string) $liveTripStatus));
                    $tripTs = $tripModel->updated_at
                        ? $tripModel->updated_at->getTimestamp()
                        : ($tripModel->created_at ? $tripModel->created_at->getTimestamp() : $manifestTs);
                    $push([
                        'id' => 'PN-TRIP-'.$tripModel->code.'-'.$tripStatusSlug,
                        'time' => $tripModel->updated_at ? $tripModel->updated_at->diffForHumans() : 'Today',
                        'title' => 'Trip '.$tripModel->code.' is now '.$liveTripStatus,
                        'detail' => $tripModel->lantsa.' ('.$tripModel->route.' · '.$tripModel->departure.') status updated to '.$liveTripStatus.'.',
                        'type' => $manifest->is_waitlist ? 'Waiting list' : 'Reservation',
                        'status' => 'Unread',
                        'url' => $manifest->is_waitlist ? url('/waiting-list') : url('/schedules'),
                        'action_label' => 'View schedules',
                    ], $tripTs);
                }
            }
        }

        $cargoRefs = PassengerTransaction::where('type', 'cargo')
            ->forPassenger($userId, $username)
            ->pluck('ref')
            ->all();

        $cargos = Cargo::forPassenger($userId, $cargoRefs)
            ->latest('updated_at')
            ->limit(15)
            ->get();

        $seenCargoRefs = [];
        foreach ($cargos as $cargo) {
            $seenCargoRefs[] = $cargo->ref;
            $statusSlug = strtolower(str_replace(' ', '-', (string) $cargo->status));
            $cargoFee = (int) ($cargo->fee ?? ($cargo->qty * Controller::CARGO_FEE));
            $cargoFingerprint = substr(md5(($cargo->items ?? '').'|'.$cargo->qty.'|'.$cargoFee), 0, 6);
            $cargoTs = $cargo->updated_at
                ? $cargo->updated_at->getTimestamp()
                : ($cargo->created_at ? $cargo->created_at->getTimestamp() : 0);

            $push([
                'id' => 'PN-CG-'.$cargo->ref.'-'.$statusSlug.'-'.$cargoFingerprint,
                'time' => $cargo->updated_at ? $cargo->updated_at->diffForHumans() : 'Today',
                'title' => 'Cargo '.$cargo->ref.' ('.$cargo->status.')',
                'detail' => $cargo->items.' ('.$cargo->qty.' items · ₱'.number_format($cargoFee).') for '.$cargo->receiver.' on '.$cargo->lantsa.' ('.$cargo->route.').',
                'type' => 'Cargo',
                'status' => 'Unread',
                'url' => in_array($cargo->status, ['Pending', 'Checked in', 'In transit'], true)
                    ? url('/schedules?ticket=1')
                    : route('passenger.profile', ['tab' => 'transactions']),
                'action_label' => 'View cargo',
            ], $cargoTs);

            if (! in_array($cargo->status, ['Cancelled', 'Failed'], true)) {
                $tripModel = TripLifecycleService::findTripForRecord($cargo->trip_code, $cargo->lantsa, $cargo->route, $cargo->departure);
                if ($tripModel) {
                    $liveTripStatus = $tripModel->op_status ?: $tripModel->status;
                    if (in_array($liveTripStatus, ['Boarding', 'On Going', 'Completed', 'Cancelled'], true)) {
                        $tripStatusSlug = strtolower(str_replace(' ', '-', (string) $liveTripStatus));
                        $tripTs = $tripModel->updated_at
                            ? $tripModel->updated_at->getTimestamp()
                            : ($tripModel->created_at ? $tripModel->created_at->getTimestamp() : $cargoTs);
                        $push([
                            'id' => 'PN-TRIP-'.$tripModel->code.'-'.$tripStatusSlug,
                            'time' => $tripModel->updated_at ? $tripModel->updated_at->diffForHumans() : 'Today',
                            'title' => 'Trip '.$tripModel->code.' is now '.$liveTripStatus,
                            'detail' => $tripModel->lantsa.' ('.$tripModel->route.' · '.$tripModel->departure.') status updated to '.$liveTripStatus.'.',
                            'type' => 'Cargo',
                            'status' => 'Unread',
                            'url' => url('/schedules'),
                            'action_label' => 'View schedules',
                        ], $tripTs);
                    }
                }
            }
        }

        $cancelledTransactions = PassengerTransaction::where('status', 'Cancelled')
            ->forPassenger($userId, $username)
            ->latest('updated_at')
            ->limit(10)
            ->get();

        foreach ($cancelledTransactions as $tx) {
            if (in_array($tx->ref, $seenManifestRefs, true) || in_array($tx->ref, $seenCargoRefs, true)) {
                continue;
            }
            $txType = $tx->type === 'cargo'
                ? 'Cargo'
                : (str_contains(strtolower((string) $tx->category), 'waitlist') ? 'Waiting list' : 'Reservation');
            $txTs = $tx->updated_at
                ? $tx->updated_at->getTimestamp()
                : ($tx->created_at ? $tx->created_at->getTimestamp() : 0);

            $push([
                'id' => 'PN-TX-CANCEL-'.$tx->ref,
                'time' => $tx->updated_at ? $tx->updated_at->diffForHumans() : 'Today',
                'title' => ($txType === 'Cargo' ? 'Cargo ' : ($txType === 'Waiting list' ? 'Waiting list ' : 'Reservation ')).$tx->ref.' cancelled',
                'detail' => ($tx->route ? $tx->route.' on '.$tx->lantsa.'. ' : '').'This booking was cancelled or removed.',
                'type' => $txType,
                'status' => 'Unread',
                'url' => route('passenger.profile', ['tab' => 'transactions']),
                'action_label' => 'View history',
            ], $txTs);
        }

        return self::finalizeNotifications($notifications, 'passenger_notif_read');
    }

    public static function adminNotifications(): array
    {
        $notifications = [];
        $seenIds = [];
        $push = function (array $item, int $sortTs) use (&$notifications, &$seenIds): void {
            if (isset($seenIds[$item['id']])) {
                return;
            }
            $seenIds[$item['id']] = true;
            $item['sort_ts'] = $sortTs;
            $notifications[] = $item;
        };

        $pendingRouteRequests = RouteRequest::where('status', 'Pending')
            ->latest('updated_at')
            ->limit(15)
            ->get();
        foreach ($pendingRouteRequests as $routeRequest) {
            $ts = $routeRequest->updated_at
                ? $routeRequest->updated_at->getTimestamp()
                : ($routeRequest->created_at ? $routeRequest->created_at->getTimestamp() : 0);
            $push([
                'id' => 'AN-RR-'.$routeRequest->code,
                'received' => $routeRequest->created_at ? $routeRequest->created_at->diffForHumans() : 'Today',
                'notification' => ($routeRequest->business ?: 'Operator').' requested route approval: '.$routeRequest->route.'.',
                'type' => 'Route request',
                'status' => 'Unread',
                'url' => url('admin/lantsa-routes#routeRequestsSection'),
                'action_label' => 'Review request',
            ], $ts);
        }

        $pendingOperators = User::where('role', 'operator')
            ->whereIn('application_status', ['Pending', 'Needs info'])
            ->latest('updated_at')
            ->limit(15)
            ->get();
        foreach ($pendingOperators as $operator) {
            $applicationId = $operator->app_id ?: sprintf('OP-2026-%03d', $operator->id);
            $statusSlug = strtolower(str_replace(' ', '-', (string) $operator->application_status));
            $ts = $operator->updated_at
                ? $operator->updated_at->getTimestamp()
                : ($operator->created_at ? $operator->created_at->getTimestamp() : 0);
            $push([
                'id' => 'AN-APP-'.$applicationId.'-'.$statusSlug,
                'received' => $operator->updated_at ? $operator->updated_at->diffForHumans() : 'Today',
                'notification' => ($operator->business ?: 'Operator Business').' operator application ('.$applicationId.') is '.$operator->application_status.'.',
                'type' => 'Approval',
                'status' => 'Unread',
                'url' => url('admin/approvals/'.$applicationId),
                'action_label' => 'Review operator',
            ], $ts);
        }

        $failedCargos = Cargo::where('status', 'Failed')
            ->latest('updated_at')
            ->limit(10)
            ->get();
        foreach ($failedCargos as $cargo) {
            $ts = $cargo->updated_at
                ? $cargo->updated_at->getTimestamp()
                : ($cargo->created_at ? $cargo->created_at->getTimestamp() : 0);
            $push([
                'id' => 'AN-CG-FAIL-'.$cargo->ref,
                'received' => $cargo->updated_at ? $cargo->updated_at->diffForHumans() : 'Today',
                'notification' => 'Cargo '.$cargo->ref.' ('.$cargo->items.' on '.$cargo->lantsa.') marked Failed.',
                'type' => 'Cargo',
                'status' => 'Unread',
                'url' => url('admin/cargo'),
                'action_label' => 'Review cargo',
            ], $ts);
        }

        return self::finalizeNotifications($notifications, 'admin_notif_read');
    }

    public static function operatorNotifications(): array
    {
        $sessionUser = session('user', []);
        $vesselName = trim((string) ($sessionUser['lantsa'] ?? ''));
        $userId = $sessionUser['id'] ?? null;
        if ($vesselName === '' && ! $userId) {
            return [];
        }

        $notifications = [];
        $seenIds = [];
        $push = function (array $item, int $sortTs) use (&$notifications, &$seenIds): void {
            if (isset($seenIds[$item['id']])) {
                return;
            }
            $seenIds[$item['id']] = true;
            $item['sort_ts'] = $sortTs;
            $notifications[] = $item;
        };

        if ($vesselName !== '') {
            $reservedManifests = Manifest::where('status', 'Reserved')
                ->where('is_waitlist', false)
                ->forVessel($vesselName)
                ->latest('updated_at')
                ->limit(15)
                ->get();
            foreach ($reservedManifests as $manifest) {
                $ts = $manifest->updated_at
                    ? $manifest->updated_at->getTimestamp()
                    : ($manifest->created_at ? $manifest->created_at->getTimestamp() : 0);
                $push([
                    'id' => 'ON-RES-'.$manifest->ref,
                    'received' => $manifest->updated_at ? $manifest->updated_at->diffForHumans() : 'Today',
                    'notification' => 'New passenger booking: '.$manifest->name.' ('.$manifest->passengers.' pax, '.$manifest->route.').',
                    'type' => 'Reservation',
                    'status' => 'Unread',
                    'url' => url('operator/check-in'),
                    'action_label' => 'Open check-in',
                ], $ts);
            }

            $pendingCargos = Cargo::where('status', 'Pending')
                ->forVessel($vesselName)
                ->latest('updated_at')
                ->limit(15)
                ->get();
            foreach ($pendingCargos as $cargo) {
                $ts = $cargo->updated_at
                    ? $cargo->updated_at->getTimestamp()
                    : ($cargo->created_at ? $cargo->created_at->getTimestamp() : 0);
                $push([
                    'id' => 'ON-CG-'.$cargo->ref,
                    'received' => $cargo->updated_at ? $cargo->updated_at->diffForHumans() : 'Today',
                    'notification' => 'New cargo registered: '.$cargo->ref.' ('.$cargo->qty.' items for '.$cargo->lantsa.').',
                    'type' => 'Cargo',
                    'status' => 'Unread',
                    'url' => url('operator/cargo'),
                    'action_label' => 'Open cargo list',
                ], $ts);
            }

            $waitingManifests = Manifest::where('status', 'Waiting')
                ->forVessel($vesselName)
                ->latest('updated_at')
                ->limit(15)
                ->get();
            foreach ($waitingManifests as $waitlistItem) {
                $ts = $waitlistItem->updated_at
                    ? $waitlistItem->updated_at->getTimestamp()
                    : ($waitlistItem->created_at ? $waitlistItem->created_at->getTimestamp() : 0);
                $push([
                    'id' => 'ON-WL-'.$waitlistItem->ref,
                    'received' => $waitlistItem->updated_at ? $waitlistItem->updated_at->diffForHumans() : 'Today',
                    'notification' => $waitlistItem->name.' joined the waiting list for '.$waitlistItem->route.'.',
                    'type' => 'Waiting list',
                    'status' => 'Unread',
                    'url' => url('operator/waiting-list'),
                    'action_label' => 'Manage waitlist',
                ], $ts);
            }
        }

        if ($vesselName || $userId) {
            $routeRequests = RouteRequest::whereIn('status', ['Approved', 'Rejected'])
                ->where(function ($query) use ($vesselName, $userId) {
                    if ($vesselName) {
                        $query->where('lantsa', $vesselName);
                    }
                    if ($userId) {
                        $query->orWhere('user_id', $userId);
                    }
                })
                ->latest('updated_at')
                ->limit(10)
                ->get();

            foreach ($routeRequests as $routeRequest) {
                $statusSlug = strtolower((string) $routeRequest->status);
                $ts = $routeRequest->updated_at
                    ? $routeRequest->updated_at->getTimestamp()
                    : ($routeRequest->created_at ? $routeRequest->created_at->getTimestamp() : 0);
                $push([
                    'id' => 'ON-RR-'.$routeRequest->code.'-'.$statusSlug,
                    'received' => $routeRequest->updated_at ? $routeRequest->updated_at->diffForHumans() : 'Today',
                    'notification' => 'Route request '.$routeRequest->code.' ('.$routeRequest->route.') was '.$routeRequest->status.' by admin.',
                    'type' => 'Route request',
                    'status' => 'Unread',
                    'url' => url('operator/vessel-routes'),
                    'action_label' => 'View routes',
                ], $ts);
            }
        }

        return self::finalizeNotifications($notifications, 'operator_notif_read');
    }

    /**
     * @param  array<int, array<string, mixed>>  $notifications
     * @return array<int, array<string, mixed>>
     */
    private static function finalizeNotifications(array $notifications, string $sessionKey): array
    {
        usort($notifications, fn (array $a, array $b) => ($b['sort_ts'] ?? 0) <=> ($a['sort_ts'] ?? 0));

        $readIds = self::readNotificationIds($sessionKey);
        foreach ($notifications as &$notification) {
            unset($notification['sort_ts']);
            if (in_array($notification['id'], $readIds, true)) {
                $notification['status'] = 'Read';
            }
        }

        return $notifications;
    }
}
