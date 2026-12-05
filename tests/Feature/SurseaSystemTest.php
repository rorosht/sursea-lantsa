<?php

namespace Tests\Feature;

use App\Http\Controllers\Controller;
use App\Models\Cargo;
use App\Models\Lantsa;
use App\Models\Manifest;
use App\Models\PassengerTransaction;
use App\Models\RouteRequest;
use App\Models\Trip;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\PersonalAccessToken;
use Tests\TestCase;

/**
 * End-to-end checks for the whole SURSEA system:
 *  - every page loads for the right role
 *  - the main workflows (register, approve, book, check-in) work
 *  - known security holes stay closed
 */
class SurseaSystemTest extends TestCase
{
    use RefreshDatabase;

    protected bool $seed = true;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
    }

    // ---------------------------------------------------------------
    // Helpers
    // ---------------------------------------------------------------

    private function sessionFor(User $user): array
    {
        return ['user' => Controller::userToArray($user)];
    }

    private function admin(): User
    {
        return User::where('username', 'admin')->firstOrFail();
    }

    private function makePassenger(string $username = 'juan'): User
    {
        return User::create([
            'username' => $username,
            'name' => ucfirst($username),
            'email' => $username.'@example.com',
            'password' => 'secret123',
            'role' => 'passenger',
            'contact' => '09170000000',
            'approved' => true,
            'application_status' => 'Approved',
        ]);
    }

    private function makeOperator(string $username, string $vesselName): User
    {
        return User::create([
            'username' => $username,
            'name' => ucfirst($username),
            'email' => $username.'@example.com',
            'password' => 'secret123',
            'role' => 'operator',
            'business' => ucfirst($username).' Shipping',
            'lantsa' => $vesselName,
            'app_id' => 'OP-2026-'.str_pad((string) (User::count() + 1), 3, '0', STR_PAD_LEFT),
            'approved' => true,
            'application_status' => 'Approved',
        ]);
    }

    private function makeTrip(string $code, string $vesselName, int $capacity = 40, string $status = 'Available'): Trip
    {
        return Trip::create([
            'code' => $code,
            'departure' => '08:00 AM',
            'date' => date('M d, Y'),
            'route' => 'Surigao City → Dinagat',
            'lantsa' => $vesselName,
            'operator' => 'Test Shipping',
            'capacity' => $capacity,
            'reserved' => 0,
            'seats_left' => $capacity.' left',
            'status' => $status,
            'op_status' => $status,
        ]);
    }

    // ---------------------------------------------------------------
    // 1. Pages load
    // ---------------------------------------------------------------

    public function test_public_pages_load(): void
    {
        foreach (['/', '/schedules', '/routes', '/login', '/register', '/up'] as $url) {
            $this->get($url)->assertOk();
        }
    }

    public function test_every_admin_page_loads(): void
    {
        $operator = $this->makeOperator('pedro', 'MV Pedro');
        $this->makeTrip('TS-300', 'MV Pedro');

        $adminPages = [
            '/admin/dashboard', '/admin/approvals', '/admin/approvals/'.$operator->app_id,
            '/admin/approvals/'.$operator->app_id.'/files', '/admin/operators', '/admin/operators/export',
            '/admin/reports', '/admin/reports/export', '/admin/settings', '/admin/profile',
            '/admin/lantsa-routes', '/admin/trip-schedule', '/admin/trip-schedule/export',
            '/admin/passenger-manifest', '/admin/passenger-manifest/export',
            '/admin/cargo', '/admin/cargo/export', '/admin/notifications',
        ];

        foreach ($adminPages as $url) {
            $this->withSession($this->sessionFor($this->admin()))->get($url)->assertOk();
        }
    }

    public function test_every_operator_page_loads(): void
    {
        $operator = $this->makeOperator('pedro', 'MV Pedro');
        $this->makeTrip('TS-300', 'MV Pedro');

        $operatorPages = [
            '/operator/dashboard', '/operator/vessel-routes', '/operator/trip-schedule', '/operator/waiting-list',
            '/operator/check-in', '/operator/manifest', '/operator/cargo', '/operator/reports',
            '/operator/notifications', '/operator/profile', '/operator/manifest/export', '/operator/reports/export',
        ];

        foreach ($operatorPages as $url) {
            $this->withSession($this->sessionFor($operator))->get($url)->assertOk();
        }
    }

    public function test_every_passenger_page_loads(): void
    {
        $passenger = $this->makePassenger();
        $this->makeTrip('TS-300', 'MV Pedro');

        $passengerPages = [
            '/waiting-list', '/notifications', '/profile',
            '/reserve/TS-300', '/waitlist/TS-300', '/cargo/TS-300',
        ];

        foreach ($passengerPages as $url) {
            $this->withSession($this->sessionFor($passenger))->get($url)->assertOk();
        }
    }

    public function test_role_middleware_protects_each_portal(): void
    {
        $this->get('/admin/dashboard')->assertRedirect('/login');
        $this->get('/operator/dashboard')->assertRedirect('/login');
        $this->get('/profile')->assertRedirect('/login');

        $passenger = $this->makePassenger();
        $this->withSession($this->sessionFor($passenger))->get('/admin/dashboard')->assertRedirect('/');
        $this->withSession($this->sessionFor($passenger))->get('/operator/dashboard')->assertRedirect('/');
    }

    // ---------------------------------------------------------------
    // 2. Authentication & registration
    // ---------------------------------------------------------------

    public function test_admin_can_log_in_with_the_seeded_account(): void
    {
        $this->post('/login', ['role' => 'passenger', 'username' => 'admin', 'password' => 'password'])
            ->assertRedirect('/admin/dashboard')
            ->assertSessionHas('user.role', 'admin');
    }

    public function test_wrong_password_is_rejected(): void
    {
        $this->post('/login', ['role' => 'passenger', 'username' => 'admin', 'password' => 'wrong'])
            ->assertSessionHasErrors('username')
            ->assertSessionMissing('user');
    }

    public function test_passenger_can_register_and_is_logged_in(): void
    {
        $this->post('/register', [
            'role' => 'passenger', 'username' => 'maria', 'email' => 'maria@example.com',
            'password' => 'secret123', 'password_confirmation' => 'secret123', 'contact' => '09171234567',
        ])->assertRedirect('/')->assertSessionHas('user.username', 'maria');

        $this->assertDatabaseHas('users', ['username' => 'maria', 'role' => 'passenger']);
    }

    public function test_operator_application_flow_upload_approve_and_login(): void
    {
        $this->post('/register', [
            'role' => 'operator', 'username' => 'captain', 'email' => 'captain@example.com',
            'password' => 'secret123', 'password_confirmation' => 'secret123', 'contact' => '09171234567',
            'business' => 'Captain Lines', 'lantsa' => 'MV Captain',
            'documents' => [
                'business_permit' => UploadedFile::fake()->create('business-permit.pdf', 1200, 'application/pdf'),
                'government_id' => UploadedFile::fake()->create('gov-id.pdf', 800, 'application/pdf'),
                'vessel_registration' => UploadedFile::fake()->create('vessel-registration.pdf', 1600, 'application/pdf'),
            ],
        ])->assertRedirect();

        $operator = User::where('username', 'captain')->firstOrFail();
        $this->assertCount(3, $operator->documents);
        $this->assertSame('Business permit', $operator->documents->first()->name);
        Storage::disk('local')->assertExists($operator->documents->first()->path);

        // Pending operators cannot log in yet.
        $this->post('/login', ['role' => 'operator', 'username' => 'captain', 'password' => 'secret123'])
            ->assertSessionHasErrors('username')->assertSessionMissing('user');

        // The admin can open the uploaded PDF and approve the application.
        $this->withSession($this->sessionFor($this->admin()))
            ->get('/admin/approvals/'.$operator->app_id.'/file-stream/0')->assertOk();
        $this->withSession($this->sessionFor($this->admin()))
            ->post('/admin/approvals/'.$operator->app_id, ['decision' => 'Approved'])->assertRedirect();

        $this->post('/login', ['role' => 'operator', 'username' => 'captain', 'password' => 'secret123'])
            ->assertRedirect('/operator/dashboard');
    }

    public function test_rejected_operator_sees_the_rejection_message(): void
    {
        $operator = $this->makeOperator('pedro', 'MV Pedro');
        $operator->update(['approved' => false, 'application_status' => 'Rejected', 'decision_note' => 'Expired permit']);

        $response = $this->post('/login', ['role' => 'operator', 'username' => 'pedro', 'password' => 'secret123']);

        $response->assertSessionHasErrors(['username' => 'Your operator account application has been rejected by the administrator. Reason: Expired permit']);
    }

    // ---------------------------------------------------------------
    // 3. Booking workflow
    // ---------------------------------------------------------------

    public function test_passenger_books_a_seat_and_operator_checks_them_in(): void
    {
        $passenger = $this->makePassenger();
        $operator = $this->makeOperator('pedro', 'MV Pedro');
        $this->makeTrip('TS-300', 'MV Pedro', 10);

        $this->withSession($this->sessionFor($passenger))
            ->post('/reserve/TS-300', ['name' => 'Juan', 'contact' => '09171234567', 'passengers' => 3])
            ->assertRedirect('/schedules');

        $manifest = Manifest::firstOrFail();
        $this->assertSame(3, $manifest->passengers);
        $this->assertSame(3, Trip::where('code', 'TS-300')->value('reserved'));

        $this->withSession($this->sessionFor($operator))
            ->post('/operator/check-in/verify', ['ref' => $manifest->ref])->assertRedirect();

        $this->assertSame('Checked in', $manifest->fresh()->status);
    }

    // ---------------------------------------------------------------
    // 4. Bugs & security holes found during review
    // ---------------------------------------------------------------

    public function test_old_default_admin_password_stops_working_after_it_is_changed(): void
    {
        $this->admin()->update(['password' => Hash::make('NewStrongPass1')]);

        $this->post('/login', ['role' => 'passenger', 'username' => 'admin', 'password' => 'password'])
            ->assertSessionMissing('user');
    }

    public function test_changing_password_requires_the_correct_current_password(): void
    {
        $passenger = $this->makePassenger();

        $this->withSession($this->sessionFor($passenger))->post('/profile/password', [
            'current_password' => 'not-my-password',
            'new_password' => 'hacked123', 'new_password_confirmation' => 'hacked123',
        ]);

        $this->assertTrue(Hash::check('secret123', $passenger->fresh()->password));
    }

    public function test_admin_password_change_requires_the_correct_current_password(): void
    {
        $this->withSession($this->sessionFor($this->admin()))->post('/admin/settings/password', [
            'current_password' => 'not-my-password',
            'new_password' => 'hacked123', 'new_password_confirmation' => 'hacked123',
        ]);

        $this->assertTrue(Hash::check('password', $this->admin()->fresh()->password));
    }

    public function test_passenger_cannot_delete_another_passengers_transaction(): void
    {
        $victim = $this->makePassenger('victim');
        $attacker = $this->makePassenger('attacker');
        PassengerTransaction::create([
            'tx_code' => 'TX-1', 'user_id' => $victim->id, 'username' => 'victim', 'ref' => 'REF-1',
            'category' => 'Seat Reservation', 'route' => 'A → B', 'date' => 'Today', 'lantsa' => 'MV',
        ]);

        $this->withSession($this->sessionFor($attacker))->post('/profile/transactions/REF-1/delete');

        $this->assertDatabaseHas('passenger_transactions', ['ref' => 'REF-1']);
    }

    public function test_operator_cannot_change_or_delete_another_operators_trip(): void
    {
        $this->makeOperator('owner', 'MV Owner');
        $intruder = $this->makeOperator('intruder', 'MV Intruder');
        $this->makeTrip('TS-300', 'MV Owner');

        $this->withSession($this->sessionFor($intruder))->post('/operator/trip-schedule/TS-300/status', ['status' => 'Completed']);
        $this->withSession($this->sessionFor($intruder))->post('/operator/trip-schedule/TS-300/delete');

        $this->assertDatabaseHas('trips', ['code' => 'TS-300', 'status' => 'Available']);
    }

    public function test_operator_cannot_check_in_another_vessels_ticket(): void
    {
        $intruder = $this->makeOperator('intruder', 'MV Intruder');
        Manifest::create([
            'ref' => 'PS-ABC123', 'name' => 'Juan', 'contact' => '0917', 'route' => 'A → B',
            'date' => 'Today', 'lantsa' => 'MV Owner', 'status' => 'Reserved',
        ]);

        $this->withSession($this->sessionFor($intruder))->post('/operator/check-in/verify', ['ref' => 'PS-ABC123']);

        $this->assertDatabaseHas('manifests', ['ref' => 'PS-ABC123', 'status' => 'Reserved']);
    }

    public function test_cargo_and_passenger_reference_codes_never_collide(): void
    {
        $passenger = $this->makePassenger();
        $this->makeTrip('TS-300', 'MV Pedro');
        Manifest::create([
            'ref' => '0000-00111', 'name' => 'Old booking', 'contact' => '0917', 'route' => 'A → B',
            'date' => 'Today', 'lantsa' => 'MV Pedro', 'status' => 'Reserved',
        ]);

        $this->withSession($this->sessionFor($passenger))->post('/cargo/TS-300', [
            'sender_name' => 'Juan', 'sender_contact' => '09171234567', 'receiver_name' => 'Ana', 'receiver_contact' => '09181234567',
            'cargo_name' => ['Rice'], 'cargo_qty' => [2],
        ]);

        $cargoReference = Cargo::firstOrFail()->ref;
        $this->assertFalse(Manifest::where('ref', $cargoReference)->exists(), 'Cargo reused a passenger ticket reference.');
    }

    public function test_cannot_book_a_cancelled_or_completed_trip(): void
    {
        $passenger = $this->makePassenger();
        $this->makeTrip('TS-300', 'MV Pedro', 40, 'Cancelled');

        $this->withSession($this->sessionFor($passenger))
            ->post('/reserve/TS-300', ['name' => 'Juan', 'contact' => '09171234567', 'passengers' => 1]);

        $this->assertSame(0, Manifest::count());
    }

    public function test_operator_upload_rejects_non_pdf_files(): void
    {
        $this->post('/register', [
            'role' => 'operator', 'username' => 'captain', 'email' => 'captain@example.com',
            'password' => 'secret123', 'password_confirmation' => 'secret123', 'contact' => '09171234567',
            'business' => 'Captain Lines', 'lantsa' => 'MV Captain',
            'documents' => [UploadedFile::fake()->create('shell.php', 5, 'application/x-php')],
        ])->assertSessionHasErrors('documents.0');

        $this->assertDatabaseMissing('users', ['username' => 'captain']);
    }

    public function test_profile_update_with_a_taken_username_shows_an_error_instead_of_crashing(): void
    {
        $this->makePassenger('taken');
        $passenger = $this->makePassenger('juan');

        $this->withSession($this->sessionFor($passenger))->post('/profile', [
            'name' => 'Juan', 'username' => 'taken', 'email' => 'juan@example.com', 'contact' => '09171234567',
        ])->assertSessionHasErrors('username');
    }

    public function test_login_is_rate_limited_after_repeated_failures(): void
    {
        for ($attempt = 1; $attempt <= 5; $attempt++) {
            $this->post('/login', ['role' => 'passenger', 'username' => 'admin', 'password' => 'wrong-'.$attempt]);
        }

        $this->post('/login', ['role' => 'passenger', 'username' => 'admin', 'password' => 'password'])
            ->assertSessionMissing('user');
    }

    public function test_operator_requested_route_appears_in_trip_schedule_dropdown_when_approved(): void
    {
        $operator = $this->makeOperator('pedro', 'MV Pedro');

        // 1. Operator requests a new route
        $this->withSession($this->sessionFor($operator))->post('/operator/vessel-routes/request', [
            'route' => 'Surigao City → Basilisa',
            'port' => 'Basilisa Port',
            'fare' => '₱180',
            'cargo_fee' => '₱30 / item',
            'type' => 'Passenger & Cargo',
        ])->assertRedirect();

        // While still Pending, it is not shown in the Add Trip Schedule dropdown
        $this->withSession($this->sessionFor($operator))
            ->get('/operator/trip-schedule')
            ->assertDontSee('Surigao City → Basilisa (Basilisa Port)');

        // 2. Admin approves the route request
        $requestCode = \App\Models\RouteRequest::firstOrFail()->code;
        $this->withSession($this->sessionFor($this->admin()))
            ->post('/admin/route-requests/'.$requestCode.'/decide', ['decision' => 'Approved'])
            ->assertRedirect();

        // 3. Once approved, the route appears in the Add Trip Schedule dropdown and can be scheduled
        $this->withSession($this->sessionFor($operator))
            ->get('/operator/trip-schedule')
            ->assertSee('Surigao City → Basilisa (Basilisa Port)');

        $this->withSession($this->sessionFor($operator))->post('/operator/trip-schedule', [
            'route' => 'Surigao City → Basilisa|Basilisa Port',
            'departure' => '09:00 AM',
            'capacity' => 45,
            'status' => 'Available',
        ])->assertRedirect('/operator/trip-schedule');

        $this->assertDatabaseHas('trips', [
            'lantsa' => 'MV Pedro',
            'route' => 'Surigao City → Basilisa',
            'port' => 'Basilisa Port',
        ]);
    }

    public function test_passenger_waiting_list_lifecycle_works_end_to_end(): void
    {
        $operator = $this->makeOperator('pedro', 'MV Pedro');
        $passenger = $this->makePassenger('juan');
        $trip = $this->makeTrip('TS-300', 'MV Pedro');
        $trip->update(['capacity' => 40, 'reserved' => 40, 'seats_left' => 'Full', 'status' => 'Full', 'op_status' => 'Full']);

        // 1. Passenger joins the waiting list
        $this->withSession($this->sessionFor($passenger))->post('/waitlist/TS-300', [
            'name' => 'Juan Dela Cruz',
            'contact' => '09171234567',
            'passengers' => 2,
        ])->assertRedirect('/waiting-list');

        $manifest = Manifest::where('username', 'juan')->where('is_waitlist', true)->firstOrFail();
        $this->assertSame('Waiting', $manifest->status);

        // 2. Passenger visits /waiting-list and sees the active waiting list banner with real capacity & ticket
        $this->withSession($this->sessionFor($passenger))
            ->get('/waiting-list')
            ->assertOk()
            ->assertSee('40/40')
            ->assertSee('On Going')
            ->assertSee($manifest->ref);

        // 3. Operator promotes the passenger from the waiting list to a confirmed seat
        $trip->update(['reserved' => 38, 'seats_left' => '2 left', 'status' => 'Almost Full', 'op_status' => 'Almost Full']);
        $this->withSession($this->sessionFor($operator))
            ->post('/operator/waiting-list/'.$manifest->ref.'/promote')
            ->assertRedirect('/operator/waiting-list');

        $this->assertSame('Moved to seat', $manifest->fresh()->status);
        $this->assertSame('Moved to seat', PassengerTransaction::where('ref', $manifest->ref)->value('status'));
        $this->assertSame(40, $trip->fresh()->reserved);

        // 4. Passenger sees updated status and notification
        $this->withSession($this->sessionFor($passenger))
            ->get('/notifications')
            ->assertOk()
            ->assertSee('Seat confirmed from waiting list');

        // 5. Passenger can leave/clear the waiting list banner
        $this->withSession($this->sessionFor($passenger))
            ->post('/waitlist-cancel')
            ->assertRedirect('/waiting-list');

        $this->assertFalse((bool) $manifest->fresh()->active_for_user);
    }

    public function test_passenger_with_reserved_seat_or_cargo_cannot_join_waiting_list(): void
    {
        $this->makeOperator('pedro', 'MV Pedro');
        $this->makeTrip('TS-300', 'MV Pedro', 10);

        // Case 1: Passenger with an active seat reservation cannot join the waiting list
        $seatPassenger = $this->makePassenger('seat_buyer');
        $this->withSession($this->sessionFor($seatPassenger))
            ->post('/reserve/TS-300', ['name' => 'Seat Buyer', 'contact' => '09171111111', 'passengers' => 1])
            ->assertRedirect('/schedules');

        $this->withSession($this->sessionFor($seatPassenger))
            ->get('/waitlist/TS-300')
            ->assertRedirect('/waiting-list')
            ->assertSessionHasErrors('waitlist');

        $this->withSession($this->sessionFor($seatPassenger))
            ->post('/waitlist/TS-300', ['name' => 'Seat Buyer', 'contact' => '09171111111', 'passengers' => 1])
            ->assertRedirect('/waiting-list')
            ->assertSessionHasErrors('waitlist');

        $this->assertDatabaseMissing('manifests', ['username' => 'seat_buyer', 'is_waitlist' => true]);

        // Case 2: Passenger with an active cargo reservation cannot join the waiting list
        $cargoPassenger = $this->makePassenger('cargo_sender');
        $this->withSession($this->sessionFor($cargoPassenger))
            ->post('/cargo/TS-300', [
                'sender_name' => 'Cargo Sender',
                'sender_contact' => '09172222222',
                'receiver_name' => 'Cargo Receiver',
                'receiver_contact' => '09173333333',
                'cargo_name' => ['Rice Sack'],
                'cargo_qty' => [2],
            ])
            ->assertRedirect('/schedules');

        $this->withSession($this->sessionFor($cargoPassenger))
            ->get('/waitlist/TS-300')
            ->assertRedirect('/waiting-list')
            ->assertSessionHasErrors('waitlist');

        $this->withSession($this->sessionFor($cargoPassenger))
            ->post('/waitlist/TS-300', ['name' => 'Cargo Sender', 'contact' => '09172222222', 'passengers' => 1])
            ->assertRedirect('/waiting-list')
            ->assertSessionHasErrors('waitlist');

        $this->assertDatabaseMissing('manifests', ['username' => 'cargo_sender', 'is_waitlist' => true]);
    }

    // ---------------------------------------------------------------
    // 5. Sanctum role authorization & special admin protection
    // ---------------------------------------------------------------

    public function test_login_issues_role_scoped_sanctum_tokens_and_logout_revokes_them(): void
    {
        $passenger = $this->makePassenger('sanctum_pax');
        $operator = $this->makeOperator('sanctum_op', 'MV Sanctum');
        $admin = $this->admin();

        // Passenger login
        $paxResponse = $this->post('/login', [
            'role' => 'passenger',
            'username' => 'sanctum_pax',
            'password' => 'secret123',
        ]);
        $paxResponse->assertRedirect('/')
            ->assertSessionHas('user.role', 'passenger');
        $paxSessionToken = session('user.sanctum_token');
        $this->assertNotEmpty($paxSessionToken);

        $paxTokenRecord = PersonalAccessToken::findToken($paxSessionToken);
        $this->assertNotNull($paxTokenRecord);
        $this->assertSame($passenger->id, (int) $paxTokenRecord->tokenable_id);
        $this->assertTrue($paxTokenRecord->can('role:passenger'));
        $this->assertFalse($paxTokenRecord->can('role:operator'));
        $this->assertFalse($paxTokenRecord->can('role:admin'));

        $this->post('/logout')->assertRedirect('/');
        $this->assertSame(0, $passenger->tokens()->count());
        $this->assertNull(PersonalAccessToken::findToken($paxSessionToken));

        // Operator login
        $opResponse = $this->post('/login', [
            'role' => 'operator',
            'username' => 'sanctum_op',
            'password' => 'secret123',
        ]);
        $opResponse->assertRedirect('/operator/dashboard')
            ->assertSessionHas('user.role', 'operator');
        $opSessionToken = session('user.sanctum_token');
        $this->assertNotEmpty($opSessionToken);

        $opTokenRecord = PersonalAccessToken::findToken($opSessionToken);
        $this->assertNotNull($opTokenRecord);
        $this->assertSame($operator->id, (int) $opTokenRecord->tokenable_id);
        $this->assertTrue($opTokenRecord->can('role:operator'));
        $this->assertFalse($opTokenRecord->can('role:admin'));

        $this->post('/logout')->assertRedirect('/');
        $this->assertSame(0, $operator->tokens()->count());

        // Special Admin login
        $adminResponse = $this->post('/login', [
            'role' => 'passenger',
            'username' => 'admin',
            'password' => 'password',
        ]);
        $adminResponse->assertRedirect('/admin/dashboard')
            ->assertSessionHas('user.role', 'admin');
        $adminSessionToken = session('user.sanctum_token');
        $this->assertNotEmpty($adminSessionToken);

        $adminTokenRecord = PersonalAccessToken::findToken($adminSessionToken);
        $this->assertNotNull($adminTokenRecord);
        $this->assertSame($admin->id, (int) $adminTokenRecord->tokenable_id);
        $this->assertTrue($admin->isSpecialAdmin());
        $this->assertTrue($adminTokenRecord->can('role:admin'));
        $this->assertTrue($adminTokenRecord->can('special:admin'));

        $this->post('/logout')->assertRedirect('/');
        $this->assertSame(0, $admin->tokens()->count());
    }

    public function test_bearer_tokens_authenticate_via_sanctum_and_enforce_role_abilities(): void
    {
        $passenger = $this->makePassenger('bearer_pax');
        $admin = $this->admin();

        $passengerToken = $passenger->createToken('sursea-passenger', $passenger->sanctumAbilities())->plainTextToken;
        $adminToken = $admin->createToken('sursea-admin', $admin->sanctumAbilities())->plainTextToken;

        // Passenger Bearer token can access passenger routes
        $this->withToken($passengerToken)
            ->get('/profile')
            ->assertOk();

        // Passenger Bearer token is blocked from admin and operator portals
        $this->flushSession();
        $this->withToken($passengerToken)
            ->get('/admin/dashboard')
            ->assertRedirect('/');

        $this->flushSession();
        $this->withToken($passengerToken)
            ->get('/operator/dashboard')
            ->assertRedirect('/');

        // Admin Bearer token can access admin dashboard
        $this->flushSession();
        $this->withToken($adminToken)
            ->get('/admin/dashboard')
            ->assertOk();

        // Revoked or invalid Bearer token is rejected
        $this->flushSession();
        $admin->tokens()->delete();
        $this->withToken($adminToken)
            ->getJson('/admin/dashboard')
            ->assertStatus(401);
    }

    public function test_special_admin_cannot_be_deleted_and_duplicate_account_creation_returns_validation_errors(): void
    {
        $admin = $this->admin();

        // Special Admin account cannot be deleted
        $this->withSession($this->sessionFor($admin))
            ->post('/admin/settings/account/ACC-'.$admin->id.'/delete')
            ->assertRedirect('/admin/settings')
            ->assertSessionHasErrors('account');

        $this->assertDatabaseHas('users', ['id' => $admin->id, 'username' => 'admin']);

        // Duplicate account creation returns validation errors
        $this->makePassenger('existing_user');
        $this->withSession($this->sessionFor($admin))
            ->post('/admin/settings/account', [
                'name' => 'existing_user',
                'email' => 'existing_user@example.com',
                'role' => 'Passenger',
                'password' => 'secret123',
            ])
            ->assertRedirect('/admin/settings')
            ->assertSessionHasErrors('email');

        $this->assertSame(1, User::where('username', 'existing_user')->count());
    }

    // ---------------------------------------------------------------
    // 6. CRUD & counter synchronization fixes
    // ---------------------------------------------------------------

    public function test_passenger_seat_cancellation_restores_trip_reserved_and_cancels_records(): void
    {
        $passenger = $this->makePassenger('cancel_pax');
        $trip = $this->makeTrip('TS-310', 'MV Cancel', 20);

        $this->withSession($this->sessionFor($passenger))
            ->post('/reserve/TS-310', ['name' => 'Cancel Pax', 'contact' => '09171234567', 'passengers' => 4])
            ->assertRedirect('/schedules');

        $manifest = Manifest::where('username', 'cancel_pax')->firstOrFail();
        $this->assertSame(4, $trip->fresh()->reserved);
        $this->assertSame('16 left', $trip->fresh()->seats_left);

        $this->withSession($this->sessionFor($passenger))
            ->post('/reserve-cancel')
            ->assertRedirect('/schedules');

        $this->assertSame(0, $trip->fresh()->reserved);
        $this->assertSame('20 left', $trip->fresh()->seats_left);
        $this->assertSame('Cancelled', $manifest->fresh()->status);
        $this->assertFalse((bool) $manifest->fresh()->active_for_user);
        $this->assertSame('Cancelled', PassengerTransaction::where('ref', $manifest->ref)->value('status'));
    }

    public function test_passenger_cargo_booking_is_rejected_on_cancelled_and_completed_trips(): void
    {
        $passenger = $this->makePassenger('cargo_closed_pax');
        $this->makeTrip('TS-311', 'MV Closed', 30, 'Cancelled');
        $this->makeTrip('TS-312', 'MV Closed', 30, 'Completed');

        foreach (['TS-311', 'TS-312'] as $code) {
            $this->withSession($this->sessionFor($passenger))
                ->get('/cargo/'.$code)
                ->assertRedirect('/schedules')
                ->assertSessionHasErrors('trip');

            $this->withSession($this->sessionFor($passenger))
                ->post('/cargo/'.$code, [
                    'sender_name' => 'Juan',
                    'sender_contact' => '09171234567',
                    'receiver_name' => 'Ana',
                    'receiver_contact' => '09181234567',
                    'cargo_name' => ['Box'],
                    'cargo_qty' => [2],
                ])
                ->assertRedirect('/schedules')
                ->assertSessionHasErrors('trip');
        }

        $this->assertSame(0, Cargo::count());
    }

    public function test_passenger_username_change_cascades_to_manifest_and_transactions(): void
    {
        $passenger = $this->makePassenger('old_juan');
        $this->makeTrip('TS-313', 'MV Cascade', 25);

        $this->withSession($this->sessionFor($passenger))
            ->post('/reserve/TS-313', ['name' => 'Juan', 'contact' => '09171234567', 'passengers' => 2])
            ->assertRedirect('/schedules');

        $manifest = Manifest::where('username', 'old_juan')->firstOrFail();

        $this->withSession($this->sessionFor($passenger))
            ->post('/profile', [
                'name' => 'Juan Renamed',
                'username' => 'new_juan',
                'email' => 'old_juan@example.com',
                'contact' => '09170000000',
            ])
            ->assertRedirect('/profile?tab=settings');

        $this->assertSame('new_juan', $manifest->fresh()->username);
        $this->assertSame('new_juan', PassengerTransaction::where('ref', $manifest->ref)->value('username'));

        // Tickets remain visible in the passenger's profile
        $this->withSession($this->sessionFor($passenger->fresh()))
            ->get('/profile')
            ->assertOk()
            ->assertSee($manifest->ref);
    }

    public function test_passenger_password_update_rejects_empty_new_password(): void
    {
        $passenger = $this->makePassenger('pwd_pax');

        $this->withSession($this->sessionFor($passenger))
            ->post('/profile/password', [
                'current_password' => 'secret123',
                'new_password' => '',
                'new_password_confirmation' => '',
            ])
            ->assertSessionHasErrors('new_password');

        $this->assertTrue(Hash::check('secret123', $passenger->fresh()->password));
    }

    public function test_operator_vessel_rename_cascades_across_all_related_tables(): void
    {
        $operator = $this->makeOperator('rename_op', 'MV Old Name');
        $trip = $this->makeTrip('TS-314', 'MV Old Name', 30);

        $manifest = Manifest::create([
            'ref' => 'PS-RENAME1', 'trip_code' => $trip->code, 'name' => 'Juan', 'contact' => '0917',
            'route' => 'Surigao City → Dinagat', 'date' => 'Today', 'lantsa' => 'MV Old Name', 'status' => 'Reserved',
        ]);
        $cargo = Cargo::create([
            'ref' => 'CG-RENAME1', 'trip_code' => $trip->code, 'sender' => 'Juan', 'sender_contact' => '0917',
            'receiver' => 'Ana', 'receiver_contact' => '0918', 'items' => 'Rice (2)', 'qty' => 2,
            'route' => 'Surigao City → Dinagat', 'lantsa' => 'MV Old Name', 'fee' => 50, 'status' => 'Pending',
        ]);
        $routeReq = RouteRequest::create([
            'code' => 'RR-2026-90', 'user_id' => $operator->id, 'business' => 'Rename_op Shipping',
            'operator' => 'Rename_op', 'lantsa' => 'MV Old Name', 'route' => 'Surigao City → Dinagat',
            'port' => 'Dinagat Port', 'fare' => '₱150', 'cargo_fee' => '₱25 / item',
            'type' => 'Passenger & Cargo', 'seats' => 30, 'status' => 'Approved', 'operator_status' => 'Active',
        ]);
        $lantsa = Lantsa::create([
            'code' => 'LR-90', 'lantsa' => 'MV Old Name', 'operator' => 'Rename_op Shipping',
            'type' => 'Passenger & Cargo', 'route' => 'Surigao City → Dinagat', 'port' => 'Dinagat Port',
            'seats' => 30, 'cargo_limit' => '60 items', 'fare' => 150, 'status' => 'Active',
        ]);

        $this->withSession($this->sessionFor($operator))
            ->post('/operator/profile', [
                'business' => 'New Shipping Co',
                'lantsa' => 'MV New Name',
                'service' => 'Passenger & Cargo',
                'seats' => 35,
                'email' => $operator->email,
                'contact' => '09179999999',
                'address' => 'Surigao City Port',
            ])
            ->assertRedirect('/operator/profile');

        $this->assertSame('MV New Name', $operator->fresh()->lantsa);
        $this->assertSame('MV New Name', $trip->fresh()->lantsa);
        $this->assertSame('New Shipping Co', $trip->fresh()->operator);
        $this->assertSame('MV New Name', $manifest->fresh()->lantsa);
        $this->assertSame('MV New Name', $cargo->fresh()->lantsa);
        $this->assertSame('MV New Name', $routeReq->fresh()->lantsa);
        $this->assertSame('MV New Name', $lantsa->fresh()->lantsa);
    }

    public function test_operator_can_update_and_delete_both_lantsa_and_route_request_routes(): void
    {
        $operator = $this->makeOperator('route_op', 'MV RouteOp');

        $lantsa = Lantsa::create([
            'code' => 'LR-95', 'lantsa' => 'MV RouteOp', 'operator' => 'Route_op Shipping',
            'type' => 'Passenger & Cargo', 'route' => 'Surigao City → Dinagat', 'port' => 'Dinagat Port',
            'seats' => 40, 'cargo_limit' => '60 items', 'fare' => 150, 'status' => 'Active',
        ]);
        $routeRequest = RouteRequest::create([
            'code' => 'RR-2026-95', 'user_id' => $operator->id, 'business' => 'Route_op Shipping',
            'operator' => 'Route_op', 'lantsa' => 'MV RouteOp', 'route' => 'Surigao City → Basilisa',
            'port' => 'Basilisa Port', 'fare' => '₱180', 'cargo_fee' => '₱30 / item',
            'type' => 'Passenger & Cargo', 'seats' => 40, 'status' => 'Approved', 'operator_status' => 'Active',
        ]);

        // Update LR-... route
        $this->withSession($this->sessionFor($operator))
            ->post('/operator/vessel-routes/update', [
                'id' => 'LR-95',
                'route' => 'Surigao City → San Jose',
                'port' => 'San Jose Port',
                'fare' => '₱200',
                'cargo_fee' => '₱35 / item',
                'type' => 'Passenger Only',
                'status' => 'Not Available',
            ])
            ->assertRedirect('/operator/vessel-routes');

        $this->assertSame('Surigao City → San Jose', $lantsa->fresh()->route);
        $this->assertSame(200, (int) $lantsa->fresh()->fare);
        $this->assertSame('Not Available', $lantsa->fresh()->status);

        // Update RR-... route
        $this->withSession($this->sessionFor($operator))
            ->post('/operator/vessel-routes/update', [
                'id' => 'RR-2026-95',
                'route' => 'Surigao City → Cagdianao',
                'port' => 'Cagdianao Port',
                'fare' => '₱220',
                'cargo_fee' => '₱40 / item',
                'type' => 'Passenger & Cargo',
                'status' => 'Active',
            ])
            ->assertRedirect('/operator/vessel-routes');

        $this->assertSame('Surigao City → Cagdianao', $routeRequest->fresh()->route);
        $this->assertSame('₱220', $routeRequest->fresh()->fare);

        // Delete LR-... and RR-... routes
        $this->withSession($this->sessionFor($operator))
            ->post('/operator/vessel-routes/LR-95/delete')
            ->assertRedirect('/operator/vessel-routes');
        $this->assertDatabaseMissing('lantsas', ['code' => 'LR-95']);

        $this->withSession($this->sessionFor($operator))
            ->post('/operator/vessel-routes/RR-2026-95/delete')
            ->assertRedirect('/operator/vessel-routes');
        $this->assertSame('Deleted', $routeRequest->fresh()->operator_status);
    }

    public function test_operator_and_admin_checkin_manifest_and_cargo_actions_sync_transactions_and_trip_counters(): void
    {
        $operator = $this->makeOperator('sync_op', 'MV Sync');
        $passenger = $this->makePassenger('sync_pax');
        $cargoPassenger = $this->makePassenger('sync_cargo_pax');
        $admin = $this->admin();
        $trip = $this->makeTrip('TS-315', 'MV Sync', 20);

        // 1. Passengers book seat (3 pax) and cargo (4 qty) separately (1 booking at a time per passenger)
        $this->withSession($this->sessionFor($passenger))
            ->post('/reserve/TS-315', ['name' => 'Sync Pax', 'contact' => '09171234567', 'passengers' => 3])
            ->assertRedirect('/schedules');

        $this->flushSession();
        $this->withSession($this->sessionFor($cargoPassenger))
            ->post('/cargo/TS-315', [
                'sender_name' => 'Sync Pax', 'sender_contact' => '09171234567',
                'receiver_name' => 'Ana', 'receiver_contact' => '09181234567',
                'cargo_name' => ['Sacks'], 'cargo_qty' => [4],
            ])
            ->assertRedirect('/schedules');

        $manifest = Manifest::where('trip_code', 'TS-315')->firstOrFail();
        $cargo = Cargo::where('trip_code', 'TS-315')->firstOrFail();

        $this->assertSame(3, $trip->fresh()->reserved);
        $this->assertSame(4, $trip->fresh()->cargo_count);

        // 2. Operator verifies check-in -> PassengerTransaction syncs to Checked in
        $this->withSession($this->sessionFor($operator))
            ->post('/operator/check-in/verify', ['ref' => $manifest->ref])
            ->assertRedirect('/operator/check-in');
        $this->assertSame('Checked in', PassengerTransaction::where('ref', $manifest->ref)->value('status'));

        // 3. Operator deletes check-in -> Trip.reserved restored & PassengerTransaction cancelled
        $this->withSession($this->sessionFor($operator))
            ->post('/operator/check-in/'.$manifest->ref.'/delete')
            ->assertRedirect('/operator/check-in');
        $this->assertSame(0, $trip->fresh()->reserved);
        $this->assertSame('Cancelled', PassengerTransaction::where('ref', $manifest->ref)->value('status'));

        // 4. Operator marks cargo Failed -> Trip.cargo_count decremented & PassengerTransaction synced
        $this->withSession($this->sessionFor($operator))
            ->post('/operator/cargo/'.$cargo->ref.'/status', ['status' => 'Failed'])
            ->assertRedirect('/operator/cargo');
        $this->assertSame(0, $trip->fresh()->cargo_count);
        $this->assertSame('Failed', PassengerTransaction::where('ref', $cargo->ref)->value('status'));

        // 5. Operator updates cargo back to In transit with qty 5 -> Trip.cargo_count becomes 5
        $this->withSession($this->sessionFor($operator))
            ->post('/operator/cargo/update', [
                'ref' => $cargo->ref,
                'sender' => 'Sync Pax',
                'sender_contact' => '09171234567',
                'receiver' => 'Ana',
                'receiver_contact' => '09181234567',
                'items' => 'Sacks (5)',
                'qty' => 5,
                'fee' => 125,
                'status' => 'In transit',
            ])
            ->assertRedirect('/operator/cargo');
        $this->assertSame(5, $trip->fresh()->cargo_count);
        $this->assertSame('In transit', PassengerTransaction::where('ref', $cargo->ref)->value('status'));

        // 6. Operator deletes cargo -> Trip.cargo_count becomes 0 & PassengerTransaction Cancelled
        $this->withSession($this->sessionFor($operator))
            ->post('/operator/cargo/'.$cargo->ref.'/delete')
            ->assertRedirect('/operator/cargo');
        $this->assertSame(0, $trip->fresh()->cargo_count);
        $this->assertSame('Cancelled', PassengerTransaction::where('ref', $cargo->ref)->value('status'));

        // 7. Admin manifest & cargo sync checks
        $this->flushSession();
        $this->withSession($this->sessionFor($passenger))
            ->post('/reserve/TS-315', ['name' => 'Admin Sync Pax', 'contact' => '09171234567', 'passengers' => 2])
            ->assertRedirect('/schedules');
        $this->flushSession();
        $this->withSession($this->sessionFor($cargoPassenger))
            ->post('/cargo/TS-315', [
                'sender_name' => 'Admin Sync Pax', 'sender_contact' => '09171234567',
                'receiver_name' => 'Ana', 'receiver_contact' => '09181234567',
                'cargo_name' => ['Crates'], 'cargo_qty' => [3],
            ])
            ->assertRedirect('/schedules');

        $adminManifest = Manifest::where('trip_code', 'TS-315')->firstOrFail();
        $adminCargo = Cargo::where('trip_code', 'TS-315')->firstOrFail();

        $this->assertSame(2, $trip->fresh()->reserved);
        $this->assertSame(3, $trip->fresh()->cargo_count);

        // Admin verifies manifest -> syncs PassengerTransaction
        $this->withSession($this->sessionFor($admin))
            ->post('/admin/passenger-manifest/verify', ['ref' => $adminManifest->ref])
            ->assertRedirect('/admin/passenger-manifest');
        $this->assertSame('Checked in', PassengerTransaction::where('ref', $adminManifest->ref)->value('status'));

        // Admin switches manifest status to Waiting -> releases 2 seats & syncs transaction
        $this->withSession($this->sessionFor($admin))
            ->post('/admin/passenger-manifest/'.$adminManifest->ref.'/status', ['status' => 'Waiting'])
            ->assertRedirect('/admin/passenger-manifest');
        $this->assertSame(0, $trip->fresh()->reserved);
        $this->assertSame('Waiting', PassengerTransaction::where('ref', $adminManifest->ref)->value('status'));

        // Admin switches manifest status back to Reserved -> re-occupies 2 seats, then deletes -> restores to 0
        $this->withSession($this->sessionFor($admin))
            ->post('/admin/passenger-manifest/'.$adminManifest->ref.'/status', ['status' => 'Reserved'])
            ->assertRedirect('/admin/passenger-manifest');
        $this->assertSame(2, $trip->fresh()->reserved);

        $this->withSession($this->sessionFor($admin))
            ->post('/admin/passenger-manifest/'.$adminManifest->ref.'/delete')
            ->assertRedirect('/admin/passenger-manifest');
        $this->assertSame(0, $trip->fresh()->reserved);
        $this->assertSame('Cancelled', PassengerTransaction::where('ref', $adminManifest->ref)->value('status'));

        // Admin marks cargo Failed -> decrements cargo_count & syncs transaction; then back to In transit and delete
        $this->withSession($this->sessionFor($admin))
            ->post('/admin/cargo/'.$adminCargo->ref.'/status', ['status' => 'Failed'])
            ->assertRedirect('/admin/cargo');
        $this->assertSame(0, $trip->fresh()->cargo_count);
        $this->assertSame('Failed', PassengerTransaction::where('ref', $adminCargo->ref)->value('status'));

        $this->withSession($this->sessionFor($admin))
            ->post('/admin/cargo/'.$adminCargo->ref.'/status', ['status' => 'In transit'])
            ->assertRedirect('/admin/cargo');
        $this->assertSame(3, $trip->fresh()->cargo_count);

        $this->withSession($this->sessionFor($admin))
            ->post('/admin/cargo/'.$adminCargo->ref.'/delete')
            ->assertRedirect('/admin/cargo');
        $this->assertSame(0, $trip->fresh()->cargo_count);
        $this->assertSame('Cancelled', PassengerTransaction::where('ref', $adminCargo->ref)->value('status'));
    }

    // ---------------------------------------------------------------
    // 7. Separated CSS & JS asset loading per layout & role
    // ---------------------------------------------------------------

    public function test_separated_css_and_js_assets_load_for_each_layout_and_role(): void
    {
        // Auth pages: /login and /register
        foreach (['/login', '/register'] as $authUrl) {
            $this->get($authUrl)
                ->assertOk()
                ->assertSee('css/base.css', false)
                ->assertSee('css/auth.css', false)
                ->assertSee('js/common.js', false)
                ->assertSee('js/auth.js', false)
                ->assertDontSee('css/admin.css', false)
                ->assertDontSee('css/operator.css', false);
        }

        // Passenger pages: / and /schedules
        foreach (['/', '/schedules'] as $passengerUrl) {
            $this->get($passengerUrl)
                ->assertOk()
                ->assertSee('css/base.css', false)
                ->assertSee('css/passenger.css', false)
                ->assertSee('js/common.js', false)
                ->assertSee('js/passenger.js', false)
                ->assertDontSee('css/admin.css', false)
                ->assertDontSee('css/operator.css', false);
        }

        // Operator portal: /operator/dashboard
        $operator = $this->makeOperator('asset_op', 'MV Asset');
        $this->withSession($this->sessionFor($operator))
            ->get('/operator/dashboard')
            ->assertOk()
            ->assertSee('css/base.css', false)
            ->assertSee('css/panel.css', false)
            ->assertSee('css/operator.css', false)
            ->assertSee('js/common.js', false)
            ->assertSee('js/panel.js', false)
            ->assertSee('js/operator.js', false)
            ->assertDontSee('css/admin.css', false)
            ->assertDontSee('js/admin.js', false);

        // Admin portal: /admin/dashboard
        $this->withSession($this->sessionFor($this->admin()))
            ->get('/admin/dashboard')
            ->assertOk()
            ->assertSee('css/base.css', false)
            ->assertSee('css/panel.css', false)
            ->assertSee('css/admin.css', false)
            ->assertSee('js/common.js', false)
            ->assertSee('js/panel.js', false)
            ->assertSee('js/admin.js', false)
            ->assertDontSee('css/operator.css', false)
            ->assertDontSee('js/operator.js', false);
    }

    public function test_passenger_can_only_hold_one_booking_at_a_time_between_seat_and_cargo(): void
    {
        $this->makeOperator('pedro', 'MV Pedro');
        $this->makeTrip('TS-300', 'MV Pedro', 10);

        // Passenger 1 books a seat -> blocked from also booking cargo until seat is cancelled
        $seatFirst = $this->makePassenger('seat_first');
        $this->withSession($this->sessionFor($seatFirst))
            ->post('/reserve/TS-300', ['name' => 'Seat First', 'contact' => '09171111111', 'passengers' => 1])
            ->assertRedirect('/schedules');

        $this->withSession($this->sessionFor($seatFirst))
            ->get('/cargo/TS-300')
            ->assertRedirect('/schedules')
            ->assertSessionHasErrors('booking');

        $this->withSession($this->sessionFor($seatFirst))
            ->post('/cargo/TS-300', [
                'sender_name' => 'Seat First',
                'sender_contact' => '09171111111',
                'receiver_name' => 'Receiver',
                'receiver_contact' => '09172222222',
                'cargo_name' => ['Box'],
                'cargo_qty' => [1],
            ])
            ->assertRedirect('/schedules')
            ->assertSessionHasErrors('booking');

        $this->assertDatabaseMissing('cargos', ['sender' => 'Seat First']);

        // Passenger 2 books cargo -> blocked from also booking a seat
        $this->flushSession();
        $cargoFirst = $this->makePassenger('cargo_first');
        $this->withSession($this->sessionFor($cargoFirst))
            ->post('/cargo/TS-300', [
                'sender_name' => 'Cargo First',
                'sender_contact' => '09173333333',
                'receiver_name' => 'Receiver',
                'receiver_contact' => '09174444444',
                'cargo_name' => ['Sack'],
                'cargo_qty' => [2],
            ])
            ->assertRedirect('/schedules');

        $this->withSession($this->sessionFor($cargoFirst))
            ->get('/reserve/TS-300')
            ->assertRedirect('/schedules')
            ->assertSessionHasErrors('booking');

        $this->withSession($this->sessionFor($cargoFirst))
            ->post('/reserve/TS-300', ['name' => 'Cargo First', 'contact' => '09173333333', 'passengers' => 1])
            ->assertRedirect('/schedules')
            ->assertSessionHasErrors('booking');

        $this->assertDatabaseMissing('manifests', ['username' => 'cargo_first']);
    }

    public function test_schedules_and_waiting_list_pages_include_site_footer(): void
    {
        $passenger = $this->makePassenger('footer_user');

        $this->get('/schedules')
            ->assertOk()
            ->assertSee('class="site-footer"', false);

        $this->withSession($this->sessionFor($passenger))
            ->get('/waiting-list')
            ->assertOk()
            ->assertSee('class="site-footer"', false);
    }

    public function test_operator_route_request_separates_origin_destination_and_passenger_shows_real_destination(): void
    {
        $operator = $this->makeOperator('route_op', 'MV Siargao');

        // Separate origin & destination fields in operator route request
        $this->withSession($this->sessionFor($operator))
            ->post('/operator/vessel-routes/request', [
                'origin' => 'Surigao City',
                'destination' => 'Siargao',
                'port' => 'Dapa Port',
                'fare' => '₱250',
                'cargo_fee' => '₱40 / item',
                'type' => 'Passenger & Cargo',
            ])
            ->assertRedirect('/operator/vessel-routes');

        $this->assertDatabaseHas('route_requests', [
            'lantsa' => 'MV Siargao',
            'route' => 'Surigao City → Siargao',
        ]);

        // Even trips stored with non-arrow separators ("-" or "to") parse their real destination instead of defaulting to Dinagat
        Trip::create([
            'code' => 'TS-401',
            'departure' => '08:00 AM',
            'arrival' => '10:00 AM',
            'date' => 'Today',
            'route' => 'Surigao City - Basilisa',
            'port' => 'Basilisa Port',
            'lantsa' => 'MV Siargao',
            'operator' => 'Siargao Lines',
            'capacity' => 30,
            'reserved' => 0,
            'seats_left' => '30 left',
            'cargo_count' => 0,
            'status' => 'Available',
            'op_status' => 'Available',
        ]);

        $trips = Controller::trips();
        $this->assertSame('Surigao City', $trips['TS-401']['from']);
        $this->assertSame('Basilisa', $trips['TS-401']['to']);

        $this->get('/schedules')
            ->assertOk()
            ->assertSee('Surigao City → Basilisa');
    }

    public function test_operator_quick_simulate_qr_scan_adds_ticket_to_list(): void
    {
        $operator = $this->makeOperator('sim_op', 'MV Sim');
        $this->makeTrip('TS-500', 'MV Sim', 20);

        // Quick simulate Passenger QR -> added to operator check-in / manifest list
        $this->withSession($this->sessionFor($operator))
            ->post('/operator/check-in/verify', [
                'ref' => '0000-00003',
                'ticket_type' => 'passenger',
                'simulated' => '1',
                'sim_name' => 'Juan Reyes',
                'sim_route' => 'Surigao City → Dinagat',
                'sim_passengers' => 3,
                'sim_cargo_qty' => 2,
            ])
            ->assertRedirect('/operator/check-in');

        $this->assertDatabaseHas('manifests', [
            'ref' => '0000-00003',
            'lantsa' => 'MV Sim',
            'name' => 'Juan Reyes',
            'status' => 'Checked in',
        ]);

        // Quick simulate Cargo QR -> added to operator cargo list
        $this->withSession($this->sessionFor($operator))
            ->post('/operator/check-in/verify', [
                'ref' => '0000-00111',
                'ticket_type' => 'cargo',
                'simulated' => '1',
                'sim_name' => 'Robert Zabala',
                'sim_receiver' => 'Earl Fermillan',
                'sim_route' => 'Surigao City → Dinagat',
                'sim_cargo_qty' => 9,
                'sim_items' => 'Box of Goods (9)',
            ])
            ->assertRedirect('/operator/cargo');

        $this->assertDatabaseHas('cargos', [
            'ref' => '0000-00111',
            'lantsa' => 'MV Sim',
            'status' => 'In transit',
        ]);
    }

    public function test_registration_reports_specific_duplicate_username_and_email_errors(): void
    {
        $this->makePassenger('existing_user');

        // Duplicate username (case-insensitive) -> error specifically on username, old input kept without password
        $this->from('/register')
            ->post('/register', [
                'role' => 'passenger',
                'username' => 'EXISTING_USER',
                'email' => 'fresh_email@example.com',
                'password' => 'secret123',
                'password_confirmation' => 'secret123',
                'contact' => '09171234567',
            ])
            ->assertRedirect('/register')
            ->assertSessionHasErrors('username')
            ->assertSessionDoesntHaveErrors('email')
            ->assertSessionHasInput('username', 'EXISTING_USER')
            ->assertSessionMissing('_old_input.password');

        // Duplicate email -> error specifically on email
        $this->from('/register')
            ->post('/register', [
                'role' => 'passenger',
                'username' => 'brand_new_user',
                'email' => 'EXISTING_USER@example.com',
                'password' => 'secret123',
                'password_confirmation' => 'secret123',
                'contact' => '09171234567',
            ])
            ->assertRedirect('/register')
            ->assertSessionHasErrors('email')
            ->assertSessionDoesntHaveErrors('username');
    }

    public function test_registration_validates_invalid_fields_and_operator_requirements(): void
    {
        // Invalid passenger fields
        $this->from('/register')
            ->post('/register', [
                'role' => 'passenger',
                'username' => 'ab',
                'email' => 'not-an-email',
                'password' => '123',
                'password_confirmation' => '456',
                'contact' => 'invalid-phone',
            ])
            ->assertRedirect('/register')
            ->assertSessionHasErrors(['username', 'email', 'password', 'contact']);

        // Missing operator business & lantsa fields and non-PH contact number
        $this->from('/register')
            ->post('/register', [
                'role' => 'operator',
                'username' => 'new_operator',
                'email' => 'new_operator@example.com',
                'password' => 'secret123',
                'password_confirmation' => 'secret123',
                'contact' => '+14155552671',
                'business' => '   ',
                'lantsa' => '',
            ])
            ->assertRedirect('/register')
            ->assertSessionHasErrors(['business', 'lantsa', 'contact']);

        // Valid +639XXXXXXXXX Philippine mobile number passes registration
        $this->post('/register', [
            'role' => 'passenger',
            'username' => 'ph_mobile_pax',
            'email' => 'ph_mobile_pax@example.com',
            'password' => 'secret123',
            'password_confirmation' => 'secret123',
            'contact' => '+639171234567',
        ])->assertRedirect('/');

        $this->assertDatabaseHas('users', ['username' => 'ph_mobile_pax', 'contact' => '+639171234567']);
    }

    public function test_approving_and_deleting_second_operator_application_targets_exact_operator(): void
    {
        $admin = $this->admin(); // id = 1

        // Register Operator #1 -> id = 2, app_id = OP-2026-001
        $this->post('/register', [
            'role' => 'operator',
            'username' => 'op_one',
            'email' => 'op_one@example.com',
            'password' => 'secret123',
            'password_confirmation' => 'secret123',
            'contact' => '09171111111',
            'business' => 'SURGAT',
            'lantsa' => 'ZABALA-LANTSA',
        ])->assertRedirect();

        // Register Operator #2 -> id = 3, app_id = OP-2026-002 (numeric suffix 2 collided with op_one's DB id 2!)
        $this->post('/register', [
            'role' => 'operator',
            'username' => 'op_two',
            'email' => 'op_two@example.com',
            'password' => 'secret123',
            'password_confirmation' => 'secret123',
            'contact' => '09172222222',
            'business' => 'QWerty',
            'lantsa' => 'EARL-LANTSA',
        ])->assertRedirect();

        $op1 = User::where('username', 'op_one')->firstOrFail();
        $op2 = User::where('username', 'op_two')->firstOrFail();
        $this->assertSame('OP-2026-001', $op1->app_id);
        $this->assertSame('OP-2026-002', $op2->app_id);

        // Approve OP-2026-002 -> must approve op_two ONLY, leaving op_one Pending
        $this->withSession($this->sessionFor($admin))
            ->post('/admin/approvals/OP-2026-002', ['decision' => 'Approved'])
            ->assertRedirect();

        $this->assertSame('Approved', $op2->fresh()->application_status);
        $this->assertTrue((bool) $op2->fresh()->approved);
        $this->assertSame('Pending', $op1->fresh()->application_status);
        $this->assertFalse((bool) $op1->fresh()->approved);

        // Delete OP-2026-002 -> must delete op_two ONLY, leaving op_one intact
        $this->withSession($this->sessionFor($admin))
            ->post('/admin/approvals/OP-2026-002/delete')
            ->assertRedirect('/admin/approvals');

        $this->assertDatabaseMissing('users', ['app_id' => 'OP-2026-002']);
        $this->assertDatabaseHas('users', ['app_id' => 'OP-2026-001', 'application_status' => 'Pending']);
    }

    public function test_admin_suspending_approved_route_vessel_and_operator_views_stay_in_sync(): void
    {
        $admin = $this->admin();
        $operator = $this->makeOperator('zabala_op', 'ZABALA-LANTSA');

        RouteRequest::create([
            'code' => 'RR-2026-01',
            'user_id' => $operator->id,
            'business' => $operator->business,
            'operator' => $operator->name,
            'lantsa' => 'ZABALA-LANTSA',
            'route' => 'Surigao City → Dinagat',
            'port' => 'Surigao City Port',
            'fare' => '150',
            'cargo_fee' => '25 / item',
            'type' => 'Passenger & Cargo',
            'seats' => 40,
            'status' => 'Approved',
            'operator_status' => 'Active',
        ]);

        // Admin cargo & reports show actual operator vessel, not hardcoded MV Isla Norte
        $this->withSession($this->sessionFor($admin))
            ->get('/admin/cargo')
            ->assertOk()
            ->assertSee('ZABALA-LANTSA');

        $this->withSession($this->sessionFor($operator))
            ->get('/operator/reports')
            ->assertOk()
            ->assertSee('ZABALA-LANTSA')
            ->assertDontSee('MV Isla Norte')
            ->assertDontSee('Example data');

        // Suspend LR-RR-2026-01 -> lantsaRecords reflects Suspended status
        $this->withSession($this->sessionFor($admin))
            ->post('/admin/lantsa-routes/LR-RR-2026-01/status', ['status' => 'Suspended'])
            ->assertRedirect('/admin/lantsa-routes');

        $vesselRecord = null;
        foreach (\App\Http\Controllers\Controller::lantsaRecords() as $record) {
            if ($record['id'] === 'LR-RR-2026-01') {
                $vesselRecord = $record;
                break;
            }
        }
        $this->assertNotNull($vesselRecord);
        $this->assertSame('Suspended', $vesselRecord['status']);
    }

    // ---------------------------------------------------------------
    // 8. Regression tests for the 15 systematic-debugging fixes
    // ---------------------------------------------------------------

    public function test_eloquent_migrations_create_all_required_tables(): void
    {
        $this->assertFalse(file_exists(database_path('sursea.sql')));

        foreach ([
            'users',
            'operator_documents',
            'route_requests',
            'lantsas',
            'trips',
            'manifests',
            'cargos',
            'passenger_transactions',
            'settings',
            'personal_access_tokens',
            'cache',
            'cache_locks',
            'sessions',
            'jobs',
            'password_reset_tokens',
        ] as $table) {
            $this->assertTrue(Schema::hasTable($table), "Missing table {$table}");
        }
    }

    public function test_duplicate_vessel_name_is_rejected_on_operator_register_and_profile_rename(): void
    {
        $this->makeOperator('op_alpha', 'MV Unique');
        $opBeta = $this->makeOperator('op_beta', 'MV Beta');

        $this->from('/register')
            ->post('/register', [
                'role' => 'operator',
                'username' => 'op_gamma',
                'email' => 'op_gamma@example.com',
                'password' => 'secret123',
                'password_confirmation' => 'secret123',
                'contact' => '09171234567',
                'business' => 'Gamma Lines',
                'lantsa' => 'mv unique',
            ])
            ->assertRedirect('/register')
            ->assertSessionHasErrors('lantsa');

        $this->withSession($this->sessionFor($opBeta))
            ->from('/operator/profile')
            ->post('/operator/profile', [
                'business' => 'Beta Lines',
                'lantsa' => 'mv unique',
                'service' => 'Passenger & Cargo',
                'seats' => 40,
                'email' => $opBeta->email,
                'contact' => '09179999999',
                'address' => 'Surigao City',
            ])
            ->assertRedirect('/operator/profile')
            ->assertSessionHasErrors('lantsa');

        $this->assertSame('MV Beta', $opBeta->fresh()->lantsa);
    }

    public function test_completed_or_cancelled_trip_clears_active_booking_lock_and_shows_cancel_buttons(): void
    {
        $operator = $this->makeOperator('trip_close_op', 'MV Close');
        $passenger = $this->makePassenger('repeat_pax');
        $trip1 = $this->makeTrip('TS-601', 'MV Close', 10);
        $this->makeTrip('TS-602', 'MV Close', 10);

        $this->withSession($this->sessionFor($passenger))
            ->post('/reserve/TS-601', ['name' => 'Repeat Pax', 'contact' => '09171234567', 'passengers' => 2])
            ->assertRedirect('/schedules');

        // Active reservation banner has a Cancel button
        $this->withSession($this->sessionFor($passenger))
            ->get('/schedules')
            ->assertOk()
            ->assertSee('action="'.route('seat.cancel').'"', false);

        // Operator marks TS-601 Completed -> passenger can now book TS-602
        $this->withSession($this->sessionFor($operator))
            ->post('/operator/trip-schedule/TS-601/status', ['status' => 'Completed'])
            ->assertRedirect('/operator/trip-schedule');

        $this->assertFalse((bool) Manifest::where('trip_code', 'TS-601')->value('active_for_user'));

        $this->withSession($this->sessionFor($passenger))
            ->post('/reserve/TS-602', ['name' => 'Repeat Pax', 'contact' => '09171234567', 'passengers' => 1])
            ->assertRedirect('/schedules');

        $this->assertDatabaseHas('manifests', ['trip_code' => 'TS-602', 'username' => 'repeat_pax', 'status' => 'Reserved']);
    }

    public function test_waitlist_promote_and_qr_checkin_reject_overbooking_double_count_and_cancelled_tickets(): void
    {
        $operator = $this->makeOperator('guard_op', 'MV Guard');
        $admin = $this->admin();
        $trip = $this->makeTrip('TS-603', 'MV Guard', 2);
        $trip->update(['reserved' => 2, 'seats_left' => 'Full', 'status' => 'Full', 'op_status' => 'Full']);

        $waiting = Manifest::create([
            'ref' => '1000-00901', 'trip_code' => 'TS-603', 'name' => 'Wait Pax', 'contact' => '0917',
            'route' => 'Surigao City → Dinagat', 'date' => 'Today', 'lantsa' => 'MV Guard',
            'passengers' => 2, 'is_waitlist' => true, 'active_for_user' => true, 'status' => 'Waiting',
        ]);
        $alreadyReserved = Manifest::create([
            'ref' => '1000-00902', 'trip_code' => 'TS-603', 'name' => 'Res Pax', 'contact' => '0917',
            'route' => 'Surigao City → Dinagat', 'date' => 'Today', 'lantsa' => 'MV Guard',
            'passengers' => 2, 'is_waitlist' => false, 'active_for_user' => true, 'status' => 'Reserved',
        ]);
        $cancelled = Manifest::create([
            'ref' => '1000-00903', 'trip_code' => 'TS-603', 'name' => 'Can Pax', 'contact' => '0917',
            'route' => 'Surigao City → Dinagat', 'date' => 'Today', 'lantsa' => 'MV Guard',
            'passengers' => 1, 'is_waitlist' => false, 'active_for_user' => false, 'status' => 'Cancelled',
        ]);

        // Full trip cannot promote waiting passenger
        $this->withSession($this->sessionFor($operator))
            ->post('/operator/waiting-list/1000-00901/promote')
            ->assertRedirect('/operator/waiting-list')
            ->assertSessionHasErrors('waitlist');
        $this->assertSame('Waiting', $waiting->fresh()->status);

        // Reserved manifest cannot be promoted via waitlistPromote (prevents double counting)
        $trip->update(['reserved' => 0, 'seats_left' => '2 left', 'status' => 'Available', 'op_status' => 'Available']);
        $this->withSession($this->sessionFor($operator))
            ->post('/operator/waiting-list/1000-00902/promote')
            ->assertRedirect('/operator/waiting-list')
            ->assertSessionHasErrors('waitlist');
        $this->assertSame(0, $trip->fresh()->reserved);
        $this->assertSame('Reserved', $alreadyReserved->fresh()->status);

        // Cancelled manifest cannot be checked in by operator or admin
        $this->withSession($this->sessionFor($operator))
            ->post('/operator/check-in/verify', ['ref' => '1000-00903'])
            ->assertRedirect('/operator/check-in')
            ->assertSessionHasErrors('ref');
        $this->assertSame('Cancelled', $cancelled->fresh()->status);

        $this->withSession($this->sessionFor($admin))
            ->post('/admin/passenger-manifest/verify', ['ref' => '1000-00903'])
            ->assertRedirect('/admin/passenger-manifest')
            ->assertSessionHasErrors('ref');
        $this->assertSame('Cancelled', $cancelled->fresh()->status);
    }

    public function test_suspended_route_cannot_be_scheduled_or_reactivated_by_operator(): void
    {
        $admin = $this->admin();
        $operator = $this->makeOperator('susp_op', 'MV Susp');

        RouteRequest::create([
            'code' => 'RR-2026-77', 'user_id' => $operator->id, 'business' => $operator->business,
            'operator' => $operator->name, 'lantsa' => 'MV Susp', 'route' => 'Surigao City → Libjo',
            'port' => 'Libjo Port', 'fare' => '200', 'cargo_fee' => '25 / item',
            'type' => 'Passenger & Cargo', 'seats' => 40, 'status' => 'Approved', 'operator_status' => 'Active',
        ]);

        // Admin suspends LR-RR-2026-77
        $this->withSession($this->sessionFor($admin))
            ->post('/admin/lantsa-routes/LR-RR-2026-77/status', ['status' => 'Suspended'])
            ->assertRedirect('/admin/lantsa-routes');

        // Operator cannot schedule a trip on the suspended route
        $this->withSession($this->sessionFor($operator))
            ->post('/operator/trip-schedule', [
                'route' => 'Surigao City → Libjo|Libjo Port',
                'departure' => '08:00 AM',
                'capacity' => 40,
                'status' => 'Available',
            ])
            ->assertRedirect('/operator/trip-schedule')
            ->assertSessionHasErrors('route');
        $this->assertSame(0, Trip::count());

        // Operator cannot self-reactivate the suspended route via routeUpdate
        $this->withSession($this->sessionFor($operator))
            ->post('/operator/vessel-routes/update', [
                'id' => 'RR-2026-77',
                'origin' => 'Surigao City',
                'destination' => 'Libjo',
                'port' => 'Libjo Port',
                'fare' => '200',
                'cargo_fee' => '25 / item',
                'type' => 'Passenger & Cargo',
                'status' => 'Active',
            ])
            ->assertRedirect('/operator/vessel-routes')
            ->assertSessionHasErrors('route');
        $this->assertSame('Suspended', RouteRequest::where('code', 'RR-2026-77')->value('operator_status'));
    }

    public function test_panel_and_passenger_profile_render_validation_errors_visibly(): void
    {
        $admin = $this->admin();
        $this->makePassenger('dup_pax');

        // Duplicate account error must appear in error-box and NOT as a green status banner
        $response = $this->withSession($this->sessionFor($admin))
            ->followingRedirects()
            ->post('/admin/settings/account', [
                'name' => 'dup_pax',
                'email' => 'dup_pax@example.com',
                'role' => 'Passenger',
                'password' => 'secret123',
            ]);
        $response->assertOk()
            ->assertSee('class="alert error-box"', false)
            ->assertSee('An account with that username or email already exists.')
            ->assertDontSee('<div class="alert success">An account with that username or email already exists.</div>', false);

        // Passenger profile renders validation errors visibly
        $pax = $this->makePassenger('err_pax');
        $this->withSession($this->sessionFor($pax))
            ->followingRedirects()
            ->from('/profile')
            ->post('/profile/password', [
                'current_password' => 'wrong-pwd',
                'password' => 'newpass123',
                'password_confirmation' => 'newpass123',
            ])
            ->assertOk()
            ->assertSee('Your current password is incorrect.');
    }

    public function test_deleting_delivered_or_in_transit_cargo_transaction_preserves_cargo_ledger(): void
    {
        $operator = $this->makeOperator('ledger_op', 'MV Ledger');
        $passenger = $this->makePassenger('ledger_pax');
        $trip = $this->makeTrip('TS-604', 'MV Ledger', 20);

        $this->withSession($this->sessionFor($passenger))
            ->post('/cargo/TS-604', [
                'sender_name' => 'Ledger Pax', 'sender_contact' => '09171234567',
                'receiver_name' => 'Ana', 'receiver_contact' => '09181234567',
                'cargo_name' => ['Rice'], 'cargo_qty' => [3],
            ])
            ->assertRedirect('/schedules');

        $cargo = Cargo::firstOrFail();

        // Operator marks it Delivered
        $this->withSession($this->sessionFor($operator))
            ->post('/operator/cargo/'.$cargo->ref.'/status', ['status' => 'Delivered'])
            ->assertRedirect('/operator/cargo');

        // Passenger removes transaction from personal history
        $this->withSession($this->sessionFor($passenger))
            ->post('/profile/transactions/'.$cargo->ref.'/delete')
            ->assertRedirect('/profile');

        $this->assertDatabaseMissing('passenger_transactions', ['ref' => $cargo->ref]);
        $this->assertDatabaseHas('cargos', ['ref' => $cargo->ref, 'status' => 'Delivered']);
        $this->assertSame(3, $trip->fresh()->cargo_count);
    }

    public function test_closed_and_cargo_only_trips_are_handled_correctly_on_schedules_and_seat_form(): void
    {
        $passenger = $this->makePassenger('sched_pax');
        $this->makeTrip('TS-605', 'MV Closed', 30, 'Cancelled');
        Trip::create([
            'code' => 'TS-606', 'departure' => '10:00 AM', 'date' => date('M d, Y'),
            'route' => 'Surigao City → Dinagat', 'lantsa' => 'MV CargoOnly', 'operator' => 'Cargo Co',
            'capacity' => 0, 'reserved' => 0, 'seats_left' => 'Cargo Only', 'status' => 'Available', 'op_status' => 'Cargo Only',
        ]);
        Trip::create([
            'code' => 'TS-607', 'departure' => '11:00 AM', 'date' => date('M d, Y'),
            'route' => 'Surigao City → Dinagat', 'lantsa' => 'MV SeatsLeft', 'operator' => 'Pax Co',
            'capacity' => 40, 'reserved' => 12, 'seats_left' => '28 left', 'status' => 'Available', 'op_status' => 'Available',
        ]);

        // seatForm rejects Cancelled trips
        $this->withSession($this->sessionFor($passenger))
            ->get('/reserve/TS-605')
            ->assertRedirect('/schedules')
            ->assertSessionHasErrors('trip');

        // seatForm redirects Cargo Only trips to cargo.form
        $this->withSession($this->sessionFor($passenger))
            ->get('/reserve/TS-606')
            ->assertRedirect('/cargo/TS-606');

        // /schedules shows remaining seats ("28 / 40 seats left"), Cargo Only, and Booking Closed
        $this->get('/schedules')
            ->assertOk()
            ->assertSee('28 / 40 seats left')
            ->assertSee('Cargo only')
            ->assertSee('Booking Closed (Cancelled)');
    }

    public function test_reports_revenue_and_completion_percentage_match_actual_records(): void
    {
        $operator = $this->makeOperator('rep_op', 'MV Report');
        $admin = $this->admin();
        $trip1 = $this->makeTrip('TS-608', 'MV Report', 20, 'Completed');
        $this->makeTrip('TS-609', 'MV Report', 20, 'Available');

        // Manifest with 2 pax (300) + 1 accompanying cargo (25) = 325 total
        Manifest::create([
            'ref' => '1000-00950', 'trip_code' => 'TS-608', 'name' => 'Pax A', 'contact' => '0917',
            'route' => 'Surigao City → Dinagat', 'date' => 'Today', 'lantsa' => 'MV Report',
            'passengers' => 2, 'cargo_qty' => 1, 'cargo_desc' => 'Bag (1)', 'total' => 325, 'status' => 'Checked in',
        ]);
        // Cargo with custom fee 200 (not 2 * 25 = 50) + Failed cargo (should be excluded)
        Cargo::create([
            'ref' => '2000-00950', 'trip_code' => 'TS-608', 'sender' => 'S', 'sender_contact' => '0917',
            'receiver' => 'R', 'receiver_contact' => '0918', 'items' => 'Crate (2)', 'qty' => 2,
            'route' => 'Surigao City → Dinagat', 'lantsa' => 'MV Report', 'fee' => 200, 'status' => 'Delivered',
        ]);
        Cargo::create([
            'ref' => '2000-00951', 'trip_code' => 'TS-608', 'sender' => 'S2', 'sender_contact' => '0917',
            'receiver' => 'R2', 'receiver_contact' => '0918', 'items' => 'Failed (5)', 'qty' => 5,
            'route' => 'Surigao City → Dinagat', 'lantsa' => 'MV Report', 'fee' => 125, 'status' => 'Failed',
        ]);

        $breakdown = Controller::operatorTripRevenueBreakdown('MV Report');
        $this->assertSame(325, $breakdown['passenger_revenue']);
        $this->assertSame(200, $breakdown['cargo_revenue']);
        $this->assertSame(525, $breakdown['gross_revenue']);
        $this->assertSame(2, $breakdown['total_cargo_items']);

        // Admin reports: 1 of 2 trips completed = 50%, not 100%; failed cargo excluded (2 items, not 7)
        $daily = Controller::dailyReport();
        $this->assertSame('2', $daily['Cargo registered']);

        $this->withSession($this->sessionFor($admin))
            ->get('/admin/reports')
            ->assertOk()
            ->assertSee('50% completed (1 of 2)');
    }

    public function test_route_board_displays_real_origin_and_notifications_do_not_mute_future_alerts(): void
    {
        $passenger = $this->makePassenger('notif_pax');
        $trip = Trip::create([
            'code' => 'TS-610', 'departure' => '01:00 PM', 'date' => date('M d, Y'),
            'route' => 'Dinagat → Surigao City', 'lantsa' => 'MV Return', 'operator' => 'Return Co',
            'capacity' => 20, 'reserved' => 0, 'seats_left' => '20 left', 'status' => 'Available', 'op_status' => 'Available',
        ]);

        // Public route board displays Dinagat as origin, not hardcoded Surigao Port
        $this->get('/routes')
            ->assertOk()
            ->assertSee('Dinagat')
            ->assertDontSee('Surigao Port');

        // Mark all as read while 0 notifications exist -> must NOT mute future reservations or cargo alerts
        $this->withSession($this->sessionFor($passenger))
            ->post('/notifications/read-all')
            ->assertRedirect('/notifications');

        $this->withSession($this->sessionFor($passenger))
            ->post('/cargo/'.$trip->code, [
                'sender_name' => 'Notif Pax', 'sender_contact' => '09171234567',
                'receiver_name' => 'Bob', 'receiver_contact' => '09181234567',
                'cargo_name' => ['Parcel'], 'cargo_qty' => [1],
            ])
            ->assertRedirect('/schedules');

        $notifications = Controller::passengerNotifications();
        $this->assertNotEmpty($notifications);
        $this->assertSame('Cargo', $notifications[0]['type']);
        $this->assertSame('Unread', $notifications[0]['status']);
    }

    public function test_json_role_mismatch_returns_403_secondary_admin_edits_self_and_arrival_is_estimated(): void
    {
        $passenger = $this->makePassenger('json_pax');
        $paxToken = $passenger->createToken('sursea-passenger', $passenger->sanctumAbilities())->plainTextToken;

        $this->withToken($paxToken)
            ->getJson('/admin/dashboard')
            ->assertStatus(403);

        // Secondary admin via Bearer token updates their OWN profile, not primary admin
        $secondaryAdmin = User::create([
            'username' => 'sec_admin', 'name' => 'Secondary Admin', 'email' => 'sec_admin@example.com',
            'password' => 'secret123', 'role' => 'admin', 'approved' => true, 'application_status' => 'Approved',
        ]);
        $secToken = $secondaryAdmin->createToken('sursea-admin', $secondaryAdmin->sanctumAbilities())->plainTextToken;

        $this->flushSession();
        $this->withToken($secToken)
            ->post('/admin/profile', [
                'name' => 'Updated Secondary',
                'title' => 'Port Officer',
                'email' => 'sec_admin@example.com',
                'contact' => '09175551234',
                'department' => 'Port Ops',
                'office' => 'Terminal 2',
            ])
            ->assertRedirect('/admin/profile');

        $this->assertSame('Updated Secondary', $secondaryAdmin->fresh()->name);
        $this->assertSame('Administrator', $this->admin()->fresh()->name);

        // Arrival time estimation (+90 mins)
        $this->assertSame('06:00 PM', Controller::estimateArrivalTime('04:30 PM'));
    }

    public function test_operator_status_changes_dynamically_across_schedules_waitlist_routes_and_ticket_modal(): void
    {
        $operator = $this->makeOperator('dyn_op', 'MV Dynamic');
        $passenger = $this->makePassenger('dyn_pax');
        $waitPax = $this->makePassenger('dyn_wait');

        $trip = $this->makeTrip('TS-701', 'MV Dynamic', 2);
        $this->makeTrip('TS-702', 'MV Dynamic', 10);

        // Seat passenger books all 2 seats -> trip becomes Full
        $this->withSession($this->sessionFor($passenger))
            ->post('/reserve/TS-701', ['name' => 'Dyn Pax', 'contact' => '09171234567', 'passengers' => 2])
            ->assertRedirect('/schedules');

        $this->assertSame('Full', $trip->fresh()->status);

        // Waitlist passenger joins TS-701
        $this->flushSession();
        $this->withSession($this->sessionFor($waitPax))
            ->post('/waitlist/TS-701', ['name' => 'Dyn Wait', 'contact' => '09181234567', 'passengers' => 1])
            ->assertRedirect('/waiting-list');

        // Operator changes TS-701 to Boarding -> must NOT be overwritten back to Full
        $this->flushSession();
        $this->withSession($this->sessionFor($operator))
            ->post('/operator/trip-schedule/TS-701/status', ['status' => 'Boarding'])
            ->assertRedirect('/operator/trip-schedule');

        $this->withSession($this->sessionFor($passenger))
            ->get('/schedules')
            ->assertOk()
            ->assertSee('Boarding');

        $this->flushSession();
        $this->withSession($this->sessionFor($waitPax))
            ->get('/waiting-list')
            ->assertOk()
            ->assertSee('Boarding')
            ->assertSee('>Cancel<', false)
            ->assertDontSee('Leave Waitlist');

        $this->get('/routes')
            ->assertOk()
            ->assertSee('Boarding');

        // Operator changes TS-701 to On Going -> reflects everywhere
        $this->flushSession();
        $this->withSession($this->sessionFor($operator))
            ->post('/operator/trip-schedule/TS-701/status', ['status' => 'On Going'])
            ->assertRedirect('/operator/trip-schedule');

        $this->flushSession();
        $this->withSession($this->sessionFor($waitPax))
            ->get('/waiting-list')
            ->assertOk()
            ->assertSee('On Going');

        // Operator updates manifest check-in -> ticket modal reflects Checked in
        $manifest = Manifest::where('trip_code', 'TS-701')->where('is_waitlist', false)->firstOrFail();
        $this->flushSession();
        $this->withSession($this->sessionFor($operator))
            ->post('/operator/check-in/verify', ['ref' => $manifest->ref])
            ->assertRedirect('/operator/check-in');

        $this->flushSession();
        $this->withSession($this->sessionFor($passenger))
            ->get('/schedules')
            ->assertOk()
            ->assertSee('Checked in');
    }

    public function test_reserving_seat_waitlist_or_cargo_dynamically_opens_ticket_popup_and_supports_cargo_cancel(): void
    {
        $this->makeOperator('pop_op', 'MV Popup');
        $seatPax = $this->makePassenger('pop_seat');
        $waitPax = $this->makePassenger('pop_wait');
        $cargoPax = $this->makePassenger('pop_cargo');

        $this->makeTrip('TS-703', 'MV Popup', 10);
        $fullTrip = $this->makeTrip('TS-704', 'MV Popup', 2);
        $fullTrip->update(['reserved' => 2, 'seats_left' => 'Full', 'status' => 'Full', 'op_status' => 'Full']);

        // 1. Reserving a seat redirects to /schedules and pops up the ticket modal dynamically
        $resSeat = $this->withSession($this->sessionFor($seatPax))
            ->followingRedirects()
            ->post('/reserve/TS-703', ['name' => 'Popup Seat', 'contact' => '+63 917 555 0100', 'passengers' => 1]);
        $resSeat->assertOk()
            ->assertSee('class="modal open"', false)
            ->assertSee('Popup Seat');

        // 2. Joining waiting list redirects to /waiting-list and pops up the ticket modal dynamically
        $this->flushSession();
        $resWait = $this->withSession($this->sessionFor($waitPax))
            ->followingRedirects()
            ->post('/waitlist/TS-704', ['name' => 'Popup Wait', 'contact' => '0917-123-4567', 'passengers' => 1]);
        $resWait->assertOk()
            ->assertSee('class="modal open"', false)
            ->assertSee('Popup Wait')
            ->assertSee('>Cancel<', false)
            ->assertDontSee('Leave Waitlist');

        // 3. Reserving cargo redirects to /schedules, pops up the cargo ticket modal, shows Cargo banner, and can cancel
        $this->flushSession();
        $resCargo = $this->withSession($this->sessionFor($cargoPax))
            ->followingRedirects()
            ->post('/cargo/TS-703', [
                'sender_name' => 'Popup Cargo',
                'sender_contact' => '+639171234567',
                'receiver_name' => 'Receiver',
                'receiver_contact' => '09181234567',
                'cargo_name' => ['Rice'],
                'cargo_qty' => [2],
            ]);
        $resCargo->assertOk()
            ->assertSee('class="modal open"', false)
            ->assertSee('Popup Cargo')
            ->assertSee('action="'.route('cargo.cancel').'"', false);

        $this->withSession($this->sessionFor($cargoPax))
            ->post('/cargo-cancel')
            ->assertRedirect('/schedules');

        $this->assertDatabaseMissing('cargos', ['sender' => 'Popup Cargo']);
        $this->assertDatabaseHas('passenger_transactions', ['type' => 'cargo', 'status' => 'Cancelled']);
        $this->assertSame(0, Trip::where('code', 'TS-703')->value('cargo_count'));
    }

    public function test_notifications_are_functional_and_persist_read_state(): void
    {
        $operator = $this->makeOperator('notif_op', 'MV Notif');
        $passenger = $this->makePassenger('notif_pax2');
        $this->makeTrip('TS-705', 'MV Notif', 10);

        // Passenger reserves seat -> operator gets unread Reservation notification
        $this->withSession($this->sessionFor($passenger))
            ->post('/reserve/TS-705', ['name' => 'Notif User', 'contact' => '09171234567', 'passengers' => 1])
            ->assertRedirect('/schedules');

        $this->flushSession();
        $this->withSession($this->sessionFor($operator))
            ->get('/operator/notifications')
            ->assertOk()
            ->assertSee('Reservation')
            ->assertSee('Unread');

        $this->withSession($this->sessionFor($operator))->get('/operator/notifications');
        $opNotifs = Controller::operatorNotifications();
        $this->assertNotEmpty($opNotifs);
        $firstOpId = $opNotifs[0]['id'];

        // Operator marks notification read with next redirect -> persists across sessions
        $this->withSession($this->sessionFor($operator))
            ->post('/operator/notifications/'.$firstOpId.'/read', ['next' => url('/operator/check-in')])
            ->assertRedirect(url('/operator/check-in'));

        $this->assertContains($firstOpId, $operator->fresh()->preferences['notif_read'] ?? []);

        // Operator changes trip status -> passenger receives Trip notification and persists read state
        $this->withSession($this->sessionFor($operator))
            ->post('/operator/trip-schedule/TS-705/status', ['status' => 'Boarding'])
            ->assertRedirect('/operator/trip-schedule');

        $this->flushSession();
        $paxNotifs = $this->withSession($this->sessionFor($passenger))
            ->get('/notifications')
            ->assertOk()
            ->assertSee('Trip TS-705 is now Boarding')
            ->viewData('notifications');

        $tripNotif = collect($paxNotifs)->firstWhere('id', 'PN-TRIP-TS-705-boarding');
        $this->assertNotNull($tripNotif);
        $this->assertSame('Unread', $tripNotif['status']);

        $this->withSession($this->sessionFor($passenger))
            ->post('/notifications/'.$tripNotif['id'].'/read', ['next' => url('/schedules')])
            ->assertRedirect(url('/schedules'));

        $this->assertContains($tripNotif['id'], $passenger->fresh()->preferences['notif_read'] ?? []);
    }

    public function test_input_validation_enforces_philippine_mobile_numbers_and_field_errors(): void
    {
        $operator = $this->makeOperator('val_op', 'MV Valid');
        $passenger = $this->makePassenger('val_pax');
        $admin = $this->admin();
        $this->makeTrip('TS-706', 'MV Valid', 10);
        $fullTrip = $this->makeTrip('TS-707', 'MV Valid', 2);
        $fullTrip->update(['reserved' => 2, 'seats_left' => 'Full', 'status' => 'Full', 'op_status' => 'Full']);

        // Reject non-PH phone formats across passenger endpoints
        $this->withSession($this->sessionFor($passenger))
            ->post('/reserve/TS-706', ['name' => 'Juan', 'contact' => '12345', 'passengers' => 1])
            ->assertSessionHasErrors('contact');

        $this->withSession($this->sessionFor($passenger))
            ->post('/waitlist/TS-707', ['name' => 'Juan', 'contact' => '08171234567', 'passengers' => 1])
            ->assertSessionHasErrors('contact');

        $this->withSession($this->sessionFor($passenger))
            ->post('/cargo/TS-706', [
                'sender_name' => 'Juan', 'sender_contact' => '0917',
                'receiver_name' => 'Ana', 'receiver_contact' => '+14155550100',
                'cargo_name' => ['Box'], 'cargo_qty' => [1],
            ])
            ->assertSessionHasErrors(['sender_contact', 'receiver_contact']);

        $this->withSession($this->sessionFor($passenger))
            ->post('/profile', [
                'name' => 'Juan',
                'username' => 'val_pax',
                'email' => 'val_pax@example.com',
                'contact' => '0917',
                'emergency_contact' => '99999',
            ])
            ->assertSessionHasErrors(['contact', 'emergency_contact']);

        // Accept valid PH mobile formats (+63, +63 spaced, dashed 09xx) and normalize
        $this->withSession($this->sessionFor($passenger))
            ->post('/profile', [
                'name' => 'Juan Valid',
                'username' => 'val_pax',
                'email' => 'val_pax@example.com',
                'contact' => '+63 917 555 0100',
                'emergency_contact' => '0918-234-5678',
            ])
            ->assertRedirect('/profile?tab=settings')
            ->assertSessionHasNoErrors();
        $this->assertSame('+639175550100', $passenger->fresh()->contact);

        // Operator cargo & profile & trip time validation
        $this->flushSession();
        $this->withSession($this->sessionFor($operator))
            ->post('/operator/cargo', [
                'trip_code' => 'TS-706',
                'sender' => 'Sender',
                'sender_contact' => '1234',
                'receiver' => 'Receiver',
                'receiver_contact' => '0281234567',
                'items' => 'Box',
                'qty' => 1,
                'fee' => 25,
                'status' => 'Pending',
            ])
            ->assertSessionHasErrors(['sender_contact', 'receiver_contact']);

        $this->withSession($this->sessionFor($operator))
            ->post('/operator/trip-schedule', [
                'departure' => '25:99 XX',
                'date' => 'Today',
                'route' => 'Surigao City → Dinagat',
                'capacity' => 20,
                'status' => 'Available',
            ])
            ->assertSessionHasErrors('departure');

        // Admin manifest, cargo, and trip time validation
        $this->flushSession();
        $this->withSession($this->sessionFor($admin))
            ->post('/admin/passenger-manifest', [
                'trip_code' => 'TS-706',
                'name' => 'Bad Phone Pax',
                'contact' => '0917',
                'passengers' => 1,
                'status' => 'Reserved',
            ])
            ->assertSessionHasErrors('contact');

        $this->withSession($this->sessionFor($admin))
            ->post('/admin/cargo', [
                'trip_code' => 'TS-706',
                'sender' => 'Bad Sender',
                'sender_contact' => '0917',
                'receiver' => 'Bad Receiver',
                'receiver_contact' => '0918',
                'items' => 'Parcel',
                'qty' => 1,
                'fee' => 25,
                'status' => 'Pending',
            ])
            ->assertSessionHasErrors(['sender_contact', 'receiver_contact']);
    }

    public function test_operator_can_edit_cargo_with_added_items_and_changes_sync_to_tickets(): void
    {
        $operator = $this->makeOperator('cargo_edit_op', 'MV CargoEdit');
        $passenger = $this->makePassenger('cargo_edit_pax');
        $trip = $this->makeTrip('TS-801', 'MV CargoEdit', 20);

        $this->withSession($this->sessionFor($passenger))
            ->post('/cargo/TS-801', [
                'sender_name' => 'Edit Sender',
                'sender_contact' => '09171234567',
                'receiver_name' => 'Edit Receiver',
                'receiver_contact' => '09181234567',
                'cargo_name' => ['Rice Sack'],
                'cargo_qty' => [2],
            ])
            ->assertRedirect('/schedules');

        $cargo = Cargo::where('trip_code', 'TS-801')->firstOrFail();
        $this->assertSame(2, $trip->fresh()->cargo_count);

        // Operator edits cargo via multi-item arrays (adds second item), updates fee & status
        $this->flushSession();
        $this->withSession($this->sessionFor($operator))
            ->post('/operator/cargo/update', [
                'ref' => $cargo->ref,
                'sender' => 'Edit Sender Updated',
                'sender_contact' => '09171234567',
                'receiver' => 'Edit Receiver Updated',
                'receiver_contact' => '09181234567',
                'cargo_name' => ['Rice Sack', 'Plastic Crate'],
                'cargo_qty' => [2, 3],
                'fee' => 200,
                'status' => 'In transit',
            ])
            ->assertRedirect('/operator/cargo');

        $cargo->refresh();
        $this->assertSame('Rice Sack (2), Plastic Crate (3)', $cargo->items);
        $this->assertSame(5, $cargo->qty);
        $this->assertSame(200, $cargo->fee);
        $this->assertSame('In transit', $cargo->status);
        $this->assertSame(5, $trip->fresh()->cargo_count);

        $this->assertDatabaseHas('passenger_transactions', [
            'ref' => $cargo->ref,
            'items' => 'Rice Sack (2), Plastic Crate (3)',
            'qty' => 5,
            'cargo_qty' => 5,
            'total' => 200,
            'status' => 'In transit',
        ]);

        // Operator cargo page ticket button has synced items, qty, fee, and status
        $this->withSession($this->sessionFor($operator))
            ->get('/operator/cargo')
            ->assertOk()
            ->assertSee('data-items="Rice Sack (2), Plastic Crate (3)"', false)
            ->assertSee('data-fee="₱200"', false)
            ->assertSee('data-status="In transit"', false)
            ->assertSee('class="cargo-actions"', false);

        // Passenger /schedules active cargo ticket & /profile transaction reflect edited items, total, and status
        $this->flushSession();
        $this->withSession($this->sessionFor($passenger))
            ->get('/schedules')
            ->assertOk()
            ->assertSee('Rice Sack (2), Plastic Crate (3)')
            ->assertSee('₱200')
            ->assertSee('In transit');

        $this->withSession($this->sessionFor($passenger))
            ->get('/profile?tab=transactions')
            ->assertOk()
            ->assertSee('Rice Sack (2), Plastic Crate (3)')
            ->assertSee('₱200')
            ->assertSee('data-status="In transit"', false);
    }

    public function test_cargo_list_actions_and_passenger_manifest_cargo_chips_render_cleanly(): void
    {
        $operator = $this->makeOperator('ui_op', 'MV CleanUI');
        $admin = $this->admin();
        $passenger = $this->makePassenger('ui_pax');
        $trip = $this->makeTrip('TS-802', 'MV CleanUI', 20);

        $this->withSession($this->sessionFor($passenger))
            ->post('/reserve/TS-802', [
                'name' => 'UI Passenger',
                'contact' => '09171234567',
                'passengers' => 1,
                'cargo_name' => ['LongCommercialCrateIdentifier123456789'],
                'cargo_qty' => [1],
            ])
            ->assertRedirect('/schedules');

        $cargo = Cargo::create([
            'ref' => '2000-00802',
            'trip_code' => $trip->code,
            'sender' => 'Sender',
            'sender_contact' => '09171234567',
            'receiver' => 'Receiver',
            'receiver_contact' => '09181234567',
            'items' => 'Box (1), Sack (2)',
            'qty' => 3,
            'route' => $trip->route,
            'departure' => $trip->departure,
            'lantsa' => $trip->lantsa,
            'fee' => 75,
            'status' => 'Pending',
        ]);

        // Operator manifest renders cargo with .cargo-item-chip (not .badge blue) & status with data-status-badge
        $this->flushSession();
        $this->withSession($this->sessionFor($operator))
            ->get('/operator/manifest')
            ->assertOk()
            ->assertSee('class="cargo-item-chip"', false)
            ->assertSee('LongCommercialCrateIdentifier123456789 (1)')
            ->assertDontSee('<span class="badge blue">LongCommercialCrateIdentifier123456789', false)
            ->assertSee('data-status-badge', false);

        // Admin manifest also renders cargo with .cargo-item-chip (not .badge blue)
        $this->flushSession();
        $this->withSession($this->sessionFor($admin))
            ->get('/admin/passenger-manifest')
            ->assertOk()
            ->assertSee('class="cargo-item-chip"', false)
            ->assertSee('LongCommercialCrateIdentifier123456789 (1)')
            ->assertDontSee('<span class="badge blue">LongCommercialCrateIdentifier123456789', false);

        // Operator & Admin cargo pages render 2-row .cargo-actions
        $this->flushSession();
        $this->withSession($this->sessionFor($operator))
            ->get('/operator/cargo')
            ->assertOk()
            ->assertSee('class="cargo-actions"', false)
            ->assertSee('class="cargo-actions-row"', false);

        $this->flushSession();
        $this->withSession($this->sessionFor($admin))
            ->get('/admin/cargo')
            ->assertOk()
            ->assertSee('class="cargo-actions"', false)
            ->assertSee($cargo->ref);
    }

    public function test_notifications_fixes_for_passenger_operator_and_admin(): void
    {
        $operator = $this->makeOperator('nfix_op', 'MV NotifFix');
        $passengerA = $this->makePassenger('nfix_pax_a');
        $passengerB = $this->makePassenger('nfix_pax_b');
        $admin = $this->admin();
        $trip = $this->makeTrip('TS-803', 'MV NotifFix', 10);

        // 1. Guest sees NO bell-dot unread indicator
        $this->get('/schedules')
            ->assertOk()
            ->assertDontSee('class="bell-dot"', false);

        // 2. Passenger A books seat; then books cargo after seat completes; verify NO duplicate PN-TRIP notifications
        $this->withSession($this->sessionFor($passengerA))
            ->post('/reserve/TS-803', ['name' => 'Pax A', 'contact' => '09171234567', 'passengers' => 1])
            ->assertRedirect('/schedules');

        // Operator marks TS-803 Boarding
        $this->flushSession();
        $this->withSession($this->sessionFor($operator))
            ->post('/operator/trip-schedule/TS-803/status', ['status' => 'Boarding'])
            ->assertRedirect('/operator/trip-schedule');

        // Operator deletes passenger A check-in -> Passenger A still receives Cancelled notification via transaction history!
        $manifestA = Manifest::where('trip_code', 'TS-803')->firstOrFail();
        $this->withSession($this->sessionFor($operator))
            ->post('/operator/check-in/'.$manifestA->ref.'/delete')
            ->assertRedirect('/operator/check-in');

        $this->flushSession();
        $paxANotifs = $this->withSession($this->sessionFor($passengerA))
            ->get('/notifications')
            ->assertOk()
            ->assertSee('Reservation '.$manifestA->ref.' cancelled')
            ->viewData('notifications');
        $this->assertNotEmpty(collect($paxANotifs)->firstWhere('id', 'PN-TX-CANCEL-'.$manifestA->ref));

        // Passenger A books cargo on TS-803; operator edits items/fee -> fresh unread PN-CG notification & unique trip notifs
        $this->withSession($this->sessionFor($passengerA))
            ->post('/cargo/TS-803', [
                'sender_name' => 'Pax A',
                'sender_contact' => '09171234567',
                'receiver_name' => 'Rec B',
                'receiver_contact' => '09181234567',
                'cargo_name' => ['Box'],
                'cargo_qty' => [1],
            ])
            ->assertRedirect('/schedules');

        $cargoA = Cargo::where('trip_code', 'TS-803')->firstOrFail();
        $initialPaxANotifs = Controller::passengerNotifications();
        $initialCargoNotif = collect($initialPaxANotifs)->firstWhere('type', 'Cargo');
        $this->assertNotNull($initialCargoNotif);

        // Mark initial cargo notification read via bell-menu POST action (supports relative next too)
        $this->withSession($this->sessionFor($passengerA))
            ->post('/notifications/'.$initialCargoNotif['id'].'/read', ['next' => '/schedules'])
            ->assertRedirect('/schedules');

        // Also check bell dropdown uses form POST on unread items for another unread item or create edit
        $this->flushSession();
        $this->withSession($this->sessionFor($operator))
            ->post('/operator/cargo/update', [
                'ref' => $cargoA->ref,
                'sender' => 'Pax A',
                'sender_contact' => '09171234567',
                'receiver' => 'Rec B',
                'receiver_contact' => '09181234567',
                'cargo_name' => ['Box', 'Extra Parcel'],
                'cargo_qty' => [1, 2],
                'fee' => 150,
                'status' => 'Pending',
            ])
            ->assertRedirect('/operator/cargo');

        $this->flushSession();
        $afterEditNotifs = $this->withSession($this->sessionFor($passengerA))
            ->get('/notifications')
            ->assertOk()
            ->assertSee('Extra Parcel (2)')
            ->assertSee('₱150')
            ->viewData('notifications');
        $updatedCargoNotif = collect($afterEditNotifs)->first(fn ($n) => str_starts_with($n['id'], 'PN-CG-'.$cargoA->ref));
        $this->assertNotNull($updatedCargoNotif);
        $this->assertNotSame($initialCargoNotif['id'], $updatedCargoNotif['id']);
        $this->assertSame('Unread', $updatedCargoNotif['status']);

        // Bell dropdown renders POST read form for unread notifications & clickable notification cards
        $this->withSession($this->sessionFor($passengerA))
            ->get('/schedules')
            ->assertOk()
            ->assertSee('class="notif-drop-form"', false);

        $this->withSession($this->sessionFor($passengerA))
            ->get('/notifications')
            ->assertOk()
            ->assertSee('clickable-notif-card', false)
            ->assertSee('data-href=', false)
            ->assertSee('class="notif-read-nav-form"', false);

        // Clicking active cargo notification redirects to /schedules?ticket=1 and opens the ticket modal
        $this->withSession($this->sessionFor($passengerA))
            ->followingRedirects()
            ->post('/notifications/'.$updatedCargoNotif['id'].'/read', ['next' => $updatedCargoNotif['url']])
            ->assertOk()
            ->assertSee('class="modal open"', false)
            ->assertSee($cargoA->ref);

        // Assert NO duplicate PN-TRIP notification IDs
        $ids = array_column($afterEditNotifs, 'id');
        $this->assertSameSize($ids, array_unique($ids));

        // 3. Per-user session read isolation: Passenger A marking a shared ID doesn't affect Passenger B in same session
        Controller::markNotificationsRead('passenger_notif_read', ['PN-TEST-SHARED']);
        $this->withSession(['user' => $this->sessionFor($passengerB)['user']]);
        $this->assertNotContains('PN-TEST-SHARED', Controller::readNotificationIds('passenger_notif_read'));

        // 4. Operator safeNotificationRedirect accepts 127.0.0.1 vs localhost & blocks external open redirects
        $this->flushSession();
        $this->withSession($this->sessionFor($operator))
            ->post('/operator/notifications/ON-TEST-HOST/read', ['next' => 'http://127.0.0.1:8000/operator/check-in'])
            ->assertRedirect('/operator/check-in');

        $this->withSession($this->sessionFor($operator))
            ->post('/operator/notifications/ON-TEST-EVIL/read', ['next' => 'https://evil.example/phish'])
            ->assertRedirect('/operator/notifications');

        // 5. Admin gets Failed cargo alerts + unread badge in admin sidebar menu
        $this->flushSession();
        $this->withSession($this->sessionFor($operator))
            ->post('/operator/cargo/'.$cargoA->ref.'/status', ['status' => 'Failed'])
            ->assertRedirect('/operator/cargo');

        $this->flushSession();
        $adminResponse = $this->withSession($this->sessionFor($admin))
            ->get('/admin/notifications')
            ->assertOk()
            ->assertSee($cargoA->ref)
            ->assertSee('Failed')
            ->assertSee('class="count"', false);

        $adminMenuNotif = collect(Controller::menu('admin')[0]['items'])->firstWhere('label', 'Notifications');
        $this->assertGreaterThanOrEqual(1, (int) ($adminMenuNotif['badge'] ?? 0));
    }

    public function test_cargo_ref_never_reused_and_deleted_user_history_isolated_from_new_user(): void
    {
        $admin = $this->admin();
        $operator = $this->makeOperator('iso_op', 'MV Isolation');
        $paxA = $this->makePassenger('reuse_user');
        $paxB = $this->makePassenger('other_user');
        $this->makeTrip('TS-901', 'MV Isolation', 20);

        // Passenger A creates a cargo reservation
        $this->withSession($this->sessionFor($paxA))
            ->post('/cargo/TS-901', [
                'sender_name' => 'Reuse User',
                'sender_contact' => '09171112222',
                'receiver_name' => 'Receiver One',
                'receiver_contact' => '09181112222',
                'cargo_name' => ['Box'],
                'cargo_qty' => [1],
            ])
            ->assertRedirect('/schedules');

        $firstCargo = Cargo::where('trip_code', 'TS-901')->firstOrFail();
        $firstRef = $firstCargo->ref;

        // Operator deletes first cargo; Passenger B books a new cargo -> must NOT reuse deleted ref
        $this->flushSession();
        $this->withSession($this->sessionFor($operator))
            ->post('/operator/cargo/'.$firstRef.'/delete')
            ->assertRedirect('/operator/cargo');

        $this->flushSession();
        $this->withSession($this->sessionFor($paxB))
            ->post('/cargo/TS-901', [
                'sender_name' => 'Other User',
                'sender_contact' => '09173334444',
                'receiver_name' => 'Receiver Two',
                'receiver_contact' => '09183334444',
                'cargo_name' => ['Sack'],
                'cargo_qty' => [2],
            ])
            ->assertRedirect('/schedules');

        $secondCargo = Cargo::where('trip_code', 'TS-901')->firstOrFail();
        $this->assertNotSame($firstRef, $secondCargo->ref);

        // Passenger A books a seat, then Admin deletes Passenger A -> username anonymized on history
        $this->flushSession();
        $this->withSession($this->sessionFor($paxA))
            ->post('/reserve/TS-901', [
                'name' => 'Reuse User',
                'contact' => '09171112222',
                'passengers' => 1,
            ])
            ->assertRedirect('/schedules');

        $oldManifest = Manifest::where('user_id', $paxA->id)->firstOrFail();
        $this->assertSame('reuse_user', $oldManifest->username);

        $this->flushSession();
        $this->withSession($this->sessionFor($admin))
            ->post('/admin/settings/account/ACC-'.str_pad((string) $paxA->id, 3, '0', STR_PAD_LEFT).'/delete')
            ->assertRedirect('/admin/settings');

        $oldManifest->refresh();
        $this->assertNull($oldManifest->username);
        $this->assertSame(0, PassengerTransaction::where('username', 'reuse_user')->count());

        // New user registers with the same username -> must NOT inherit deleted user's tickets
        $newSameUser = $this->makePassenger('reuse_user');
        $this->flushSession();
        $this->withSession($this->sessionFor($newSameUser))
            ->get('/schedules')
            ->assertOk()
            ->assertDontSee($oldManifest->ref);
    }

    public function test_operator_vessel_uniqueness_and_no_shared_unassigned_vessel_hijack(): void
    {
        $admin = $this->admin();

        // Admin creates two operator accounts -> unique placeholder vessel names
        $this->withSession($this->sessionFor($admin))
            ->post('/admin/settings/account', [
                'name' => 'Alpha Ops',
                'email' => 'alpha.ops@example.com',
                'role' => 'Operator',
                'password' => 'secret123',
            ])
            ->assertRedirect('/admin/settings');

        $this->withSession($this->sessionFor($admin))
            ->post('/admin/settings/account', [
                'name' => 'Beta Ops',
                'email' => 'beta.ops@example.com',
                'role' => 'Operator',
                'password' => 'secret123',
            ])
            ->assertRedirect('/admin/settings');

        $alpha = User::where('email', 'alpha.ops@example.com')->firstOrFail();
        $beta = User::where('email', 'beta.ops@example.com')->firstOrFail();
        $this->assertNotSame($alpha->lantsa, $beta->lantsa);

        // Operator A cannot hijack Operator B's vessel via profile save
        $opA = $this->makeOperator('hijack_a', 'MV Vessel A');
        $this->makeOperator('hijack_b', 'MV Vessel B');

        $this->flushSession();
        $this->withSession($this->sessionFor($opA))
            ->post('/operator/profile', [
                'business' => 'Alpha Marine',
                'lantsa' => 'MV Vessel B',
                'service' => 'Passenger & Cargo',
                'seats' => 40,
                'email' => $opA->email,
                'contact' => '09171234567',
                'address' => 'Surigao City',
            ])
            ->assertSessionHasErrors('lantsa');

        $opA->refresh();
        $this->assertSame('MV Vessel A', $opA->lantsa);

        // Empty lantsa fails closed in operatorStats / operatorLiveTrips
        $blankOp = $this->makeOperator('blank_op', '');
        $this->flushSession();
        $this->withSession($this->sessionFor($blankOp));
        $this->assertSame('0', Controller::operatorStats()[0][1]);
        $this->assertSame([], Controller::operatorLiveTrips());
    }

    public function test_trip_deletion_and_cancellation_release_manifests_cargos_and_revenue_correctly(): void
    {
        $operator = $this->makeOperator('rel_op', 'MV Release');
        $pax = $this->makePassenger('rel_pax');
        $paxCargo = $this->makePassenger('rel_cargo_pax');

        $trip1 = $this->makeTrip('TS-910', 'MV Release', 20);
        $trip2 = $this->makeTrip('TS-911', 'MV Release', 20);
        $trip2->update(['departure' => '01:00 PM']);

        // Book seat and cargo on TS-910
        $this->withSession($this->sessionFor($pax))
            ->post('/reserve/TS-910', [
                'name' => 'Release Pax',
                'contact' => '09170001111',
                'passengers' => 2,
            ])
            ->assertRedirect('/schedules');

        $this->flushSession();
        $this->withSession($this->sessionFor($paxCargo))
            ->post('/cargo/TS-910', [
                'sender_name' => 'Cargo Sender',
                'sender_contact' => '09170002222',
                'receiver_name' => 'Cargo Receiver',
                'receiver_contact' => '09180002222',
                'cargo_name' => ['Crate'],
                'cargo_qty' => [2],
            ])
            ->assertRedirect('/schedules');

        $manifest = Manifest::where('trip_code', 'TS-910')->firstOrFail();
        $cargo = Cargo::where('trip_code', 'TS-910')->firstOrFail();

        // Cancel TS-910 -> zeroes unboarded reserved seats, cancels pending cargo & unboarded manifest, surfaces Cancelled notification
        $this->flushSession();
        $this->withSession($this->sessionFor($operator))
            ->post('/operator/trip-schedule/TS-910/status', ['status' => 'Cancelled'])
            ->assertRedirect('/operator/trip-schedule');

        $trip1->refresh();
        $manifest->refresh();
        $cargo->refresh();
        $this->assertSame(0, (int) $trip1->reserved);
        $this->assertSame('Cancelled', $manifest->status);
        $this->assertSame('Cancelled', $cargo->status);

        // Revenue breakdown must NOT fabricate fallback revenue for Cancelled trip
        $breakdown = Controller::operatorTripRevenueBreakdown('MV Release');
        $row910 = collect($breakdown['trip_rows'])->firstWhere('code', 'TS-910');
        $this->assertNotNull($row910);
        $this->assertSame(0, $row910['gross_revenue']);

        // Passenger sees Trip TS-910 is now Cancelled alert even though manifest was auto-cancelled
        $this->flushSession();
        $this->withSession($this->sessionFor($pax))
            ->get('/notifications')
            ->assertOk()
            ->assertSee('Trip TS-910 is now Cancelled');

        // Book on TS-911, then operator deletes TS-911 -> releases booking & findTripForRecord strictly returns null
        $this->flushSession();
        $this->withSession($this->sessionFor($pax))
            ->post('/reserve/TS-911', [
                'name' => 'Release Pax',
                'contact' => '09170001111',
                'passengers' => 1,
            ])
            ->assertRedirect('/schedules');

        $m911 = Manifest::where('trip_code', 'TS-911')->firstOrFail();

        $this->flushSession();
        $this->withSession($this->sessionFor($operator))
            ->post('/operator/trip-schedule/TS-911/delete')
            ->assertRedirect('/operator/trip-schedule');

        $m911->refresh();
        $this->assertSame('Cancelled', $m911->status);
        $this->assertFalse((bool) $m911->active_for_user);
        $this->assertNull(Controller::findTripForRecord('TS-911', 'MV Release', 'Surigao City → Dinagat', '01:00 PM'));
    }

    public function test_cargo_only_trips_decimal_fares_multi_item_cargo_and_checked_in_guards(): void
    {
        $admin = $this->admin();
        $operator = $this->makeOperator('co_op', 'MV CargoOnly');
        $pax = $this->makePassenger('co_pax');

        // Approved Cargo Only route with decimal fare string
        Lantsa::create([
            'code' => 'L-920',
            'lantsa' => 'MV CargoOnly',
            'operator' => $operator->business,
            'type' => 'Cargo Only',
            'route' => 'Surigao City → Basilisa',
            'port' => 'Surigao City Port',
            'seats' => 0,
            'fare' => 150,
            'status' => 'Active',
        ]);

        // Operator schedules a Cargo Only trip (capacity 0, status Cargo Only)
        $this->withSession($this->sessionFor($operator))
            ->post('/operator/trip-schedule', [
                'route' => 'Surigao City → Basilisa|Surigao City Port',
                'departure' => '09:30 AM',
                'capacity' => 0,
                'status' => 'Cargo Only',
            ])
            ->assertRedirect('/operator/trip-schedule');

        $cargoTrip = Trip::where('lantsa', 'MV CargoOnly')->firstOrFail();
        $this->assertSame(0, (int) $cargoTrip->capacity);
        $this->assertSame('Cargo Only', $cargoTrip->seats_left);

        // Passenger schedules?passengers=2 excludes Cargo Only trip; seat booking is rejected
        $this->flushSession();
        $this->withSession($this->sessionFor($pax))
            ->get('/schedules?passengers=2')
            ->assertOk()
            ->assertDontSee('MV CargoOnly');

        $this->withSession($this->sessionFor($pax))
            ->post('/reserve/'.$cargoTrip->code, [
                'name' => 'Co Pax',
                'contact' => '09171234567',
                'passengers' => 1,
            ])
            ->assertRedirect('/cargo/'.$cargoTrip->code)
            ->assertSessionHas('notice');
        $this->assertSame(0, Manifest::where('trip_code', $cargoTrip->code)->count());

        // Operator records cargo with explicit fee = 0 and edits with total qty > 99
        $this->flushSession();
        $this->withSession($this->sessionFor($operator))
            ->post('/operator/cargo', [
                'sender' => 'Zero Fee Sender',
                'sender_contact' => '09171234567',
                'receiver' => 'Zero Fee Receiver',
                'receiver_contact' => '09181234567',
                'route' => 'Surigao City → Basilisa',
                'fee' => 0,
                'cargo_name' => ['Relief Box'],
                'cargo_qty' => [4],
            ])
            ->assertRedirect('/operator/cargo');

        $zeroCargo = Cargo::where('sender', 'Zero Fee Sender')->firstOrFail();
        $this->assertSame(0, (int) $zeroCargo->fee);

        $this->withSession($this->sessionFor($operator))
            ->post('/operator/cargo/update', [
                'ref' => $zeroCargo->ref,
                'sender' => 'Zero Fee Sender',
                'sender_contact' => '09171234567',
                'receiver' => 'Zero Fee Receiver',
                'receiver_contact' => '09181234567',
                'cargo_name' => ['Relief Box', 'Rice Sack'],
                'cargo_qty' => [60, 60],
                'fee' => 0,
                'status' => 'Pending',
            ])
            ->assertRedirect('/operator/cargo');

        $zeroCargo->refresh();
        $this->assertSame(120, (int) $zeroCargo->qty);

        // Decimal fare parsing in route request/update: '₱150.00' -> 150 (not 15000)
        $lantsaRoute = Lantsa::where('lantsa', 'MV CargoOnly')->firstOrFail();
        $this->withSession($this->sessionFor($operator))
            ->post('/operator/vessel-routes/update', [
                'id' => $lantsaRoute->code,
                'origin' => 'Surigao City',
                'destination' => 'Basilisa',
                'port' => 'Surigao City Port',
                'type' => 'Cargo Only',
                'fare' => '₱150.00',
                'cargo_fee' => '₱25.00',
                'status' => 'Active',
            ])
            ->assertRedirect('/operator/vessel-routes');

        $lantsaRoute->refresh();
        $this->assertSame(150, (int) $lantsaRoute->fare);

        // Checked-in passenger cannot cancel; demoting to Waiting sets is_waitlist=true; Completed trip blocks check-in
        $paxTrip = $this->makeTrip('TS-920', 'MV CargoOnly', 10);
        $this->flushSession();
        $this->withSession($this->sessionFor($pax))
            ->post('/reserve/TS-920', [
                'name' => 'Co Pax',
                'contact' => '09171234567',
                'passengers' => 2,
            ])
            ->assertRedirect('/schedules');

        $m = Manifest::where('trip_code', 'TS-920')->firstOrFail();

        $this->flushSession();
        $this->withSession($this->sessionFor($admin))
            ->post('/admin/passenger-manifest/'.$m->ref.'/status', ['status' => 'Checked in'])
            ->assertRedirect('/admin/passenger-manifest');

        $this->flushSession();
        $this->withSession($this->sessionFor($pax))
            ->post('/reserve-cancel')
            ->assertRedirect('/schedules')
            ->assertSessionHasErrors();
        $this->assertSame('Checked in', $m->fresh()->status);

        $this->flushSession();
        $this->withSession($this->sessionFor($admin))
            ->post('/admin/passenger-manifest/'.$m->ref.'/status', ['status' => 'Waiting'])
            ->assertRedirect('/admin/passenger-manifest');

        $m->refresh();
        $this->assertTrue((bool) $m->is_waitlist);
        $this->assertSame('Waiting', $m->status);

        // Completed trip blocks checking in waiting manifest
        $paxTrip->update(['status' => 'Completed', 'op_status' => 'Completed']);
        $this->flushSession();
        $this->withSession($this->sessionFor($operator))
            ->post('/operator/check-in/verify', ['ref' => $m->ref])
            ->assertRedirect('/operator/check-in')
            ->assertSessionHasErrors('ref');

        // Saving operator preferences preserves notif_read in preferences JSON
        $operator->update(['preferences' => ['notif_read' => ['ON-KEEP-1']]]);
        $this->flushSession();
        $this->withSession($this->sessionFor($operator))
            ->post('/operator/profile/preferences', ['auto_waitlist_promote' => '1'])
            ->assertRedirect('/operator/profile');

        $operator->refresh();
        $this->assertContains('ON-KEEP-1', $operator->preferences['notif_read'] ?? []);
    }

    public function test_phase4_ui_regressions_operators_badge_cargo_notice_and_waitlist_checked_in_banner(): void
    {
        $admin = $this->admin();
        $operator = $this->makeOperator('ui_op', 'MV UI Vessel');
        $pax = $this->makePassenger('ui_pax');
        $trip = $this->makeTrip('TS-930', 'MV UI Vessel', 2);
        $trip->update(['reserved' => 2, 'seats_left' => 'Full', 'status' => 'Full', 'op_status' => 'Full']);

        // 1. /admin/operators renders data-status-badge and omits dead Approved option
        $this->withSession($this->sessionFor($admin))
            ->get('/admin/operators')
            ->assertOk()
            ->assertSee('data-status-badge', false)
            ->assertDontSee('<option value="Approved">Approved</option>', false);

        // 2. /admin/approvals/{id}/files directs Admin to Complete Verification Checklist instead of unguarded Approve submit
        $pendingOp = User::create([
            'username' => 'pend_ui_op',
            'name' => 'Pending UI Operator',
            'email' => 'pend.ui@example.com',
            'password' => 'secret123',
            'role' => 'operator',
            'business' => 'Pending UI Lines',
            'lantsa' => 'MV Pending UI',
            'app_id' => 'OP-2026-930',
            'approved' => false,
            'application_status' => 'Pending',
        ]);
        $this->withSession($this->sessionFor($admin))
            ->get('/admin/approvals/OP-2026-930/files')
            ->assertOk()
            ->assertSee('Complete Verification Checklist')
            ->assertDontSee('value="Approved"', false);

        // 3. /cargo/{trip} displays session('notice') alert
        $this->flushSession();
        $this->withSession(array_merge($this->sessionFor($pax), ['notice' => 'Cargo-only crossing notice.']))
            ->get('/cargo/TS-930')
            ->assertOk()
            ->assertSee('Cargo-only crossing notice.');

        // 4. /waiting-list displays Checked in status and hides Cancel button once checked in
        Manifest::create([
            'ref' => '1000-09930',
            'user_id' => $pax->id,
            'username' => $pax->username,
            'trip_code' => 'TS-930',
            'name' => 'UI Pax',
            'contact' => '09171234567',
            'route' => 'Surigao City → Dinagat',
            'lantsa' => 'MV UI Vessel',
            'departure' => '08:00 AM',
            'date' => date('M d, Y'),
            'passengers' => 1,
            'cargo_qty' => 0,
            'cargo_desc' => 'None',
            'total' => 150,
            'status' => 'Checked in',
            'is_waitlist' => true,
            'active_for_user' => true,
        ]);

        $this->flushSession();
        $this->withSession($this->sessionFor($pax))
            ->get('/waiting-list')
            ->assertOk()
            ->assertSee('Checked in')
            ->assertDontSee('Cancel your waiting list entry?');
    }

    public function test_qr_lookup_endpoints_and_real_qr_scripts_rendered(): void
    {
        $admin = $this->admin();
        $opA = $this->makeOperator('qrl_opa', 'MV QR Alpha');
        $this->makeOperator('qrl_opb', 'MV QR Beta');
        $pax = $this->makePassenger('qrl_pax');

        Manifest::create([
            'ref' => '1000-09951',
            'user_id' => $pax->id,
            'username' => $pax->username,
            'trip_code' => null,
            'name' => 'Alpha Seat',
            'contact' => '09171234567',
            'route' => 'Surigao City → Dinagat',
            'lantsa' => 'MV QR Alpha',
            'departure' => '08:00 AM',
            'date' => date('M d, Y'),
            'passengers' => 2,
            'cargo_qty' => 1,
            'cargo_desc' => 'Box (1)',
            'total' => 325,
            'status' => 'Reserved',
            'is_waitlist' => false,
            'active_for_user' => true,
        ]);

        Manifest::create([
            'ref' => '1000-09952',
            'user_id' => $pax->id,
            'username' => $pax->username,
            'trip_code' => null,
            'name' => 'Alpha Waiter',
            'contact' => '09171234568',
            'route' => 'Surigao City → Dinagat',
            'lantsa' => 'MV QR Alpha',
            'departure' => '09:00 AM',
            'date' => date('M d, Y'),
            'passengers' => 1,
            'cargo_qty' => 0,
            'cargo_desc' => 'None',
            'total' => 150,
            'status' => 'Waiting',
            'is_waitlist' => true,
            'active_for_user' => true,
        ]);

        Cargo::create([
            'ref' => '2000-09953',
            'user_id' => $pax->id,
            'trip_code' => null,
            'sender' => 'Alpha Sender',
            'sender_contact' => '09171111111',
            'receiver' => 'Alpha Receiver',
            'receiver_contact' => '09182222222',
            'items' => 'Sack (3)',
            'qty' => 3,
            'route' => 'Surigao City → Dinagat',
            'departure' => '08:00 AM',
            'lantsa' => 'MV QR Alpha',
            'fee' => 75,
            'status' => 'Pending',
        ]);

        Cargo::create([
            'ref' => '2000-09954',
            'user_id' => $pax->id,
            'trip_code' => null,
            'sender' => 'Beta Sender',
            'sender_contact' => '09173333333',
            'receiver' => 'Beta Receiver',
            'receiver_contact' => '09184444444',
            'items' => 'Crate (2)',
            'qty' => 2,
            'route' => 'Surigao City → Dinagat',
            'departure' => '10:00 AM',
            'lantsa' => 'MV QR Beta',
            'fee' => 50,
            'status' => 'Pending',
        ]);

        // 1. Operator lookup returns passenger, waitlist, and cargo for own vessel, and rejects other vessel's ticket
        $this->withSession($this->sessionFor($opA))
            ->getJson('/operator/check-in/lookup?ref=1000-09951')
            ->assertOk()
            ->assertJson(['found' => true, 'kind' => 'passenger', 'ref' => '1000-09951', 'status' => 'Reserved']);

        $this->withSession($this->sessionFor($opA))
            ->getJson('/operator/check-in/lookup?ref=1000-09952')
            ->assertOk()
            ->assertJson(['found' => true, 'kind' => 'waitlist', 'ref' => '1000-09952', 'status' => 'Waiting']);

        $this->withSession($this->sessionFor($opA))
            ->getJson('/operator/check-in/lookup?ref=2000-09953')
            ->assertOk()
            ->assertJson(['found' => true, 'kind' => 'cargo', 'ref' => '2000-09953', 'status' => 'Pending']);

        $this->withSession($this->sessionFor($opA))
            ->getJson('/operator/check-in/lookup?ref=2000-09954')
            ->assertOk()
            ->assertJson(['found' => false, 'ref' => '2000-09954']);

        // 2. Non-operator cannot access operator lookup
        $this->flushSession();
        $this->withSession($this->sessionFor($pax))
            ->get('/operator/check-in/lookup?ref=1000-09951')
            ->assertRedirect('/');

        // 3. Admin lookup finds across vessels and returns found=false for unknown codes
        $this->flushSession();
        $this->withSession($this->sessionFor($admin))
            ->getJson('/admin/passenger-manifest/lookup?ref=2000-09954')
            ->assertOk()
            ->assertJson(['found' => true, 'kind' => 'cargo', 'ref' => '2000-09954', 'lantsa' => 'MV QR Beta']);

        $this->withSession($this->sessionFor($admin))
            ->getJson('/admin/passenger-manifest/lookup?ref=9999-99999')
            ->assertOk()
            ->assertJson(['found' => false, 'ref' => '9999-99999']);

        // 4. Views include vendored real QR scripts and scanner data-lookup-url
        $this->flushSession();
        $this->withSession($this->sessionFor($opA))
            ->get('/operator/check-in')
            ->assertOk()
            ->assertSee('js/vendor/qrcode.js', false)
            ->assertSee('js/vendor/jsQR.js', false)
            ->assertSee('data-lookup-url="http://localhost:8000/operator/check-in/lookup"', false);

        $this->flushSession();
        $this->withSession($this->sessionFor($admin))
            ->get('/admin/passenger-manifest')
            ->assertOk()
            ->assertSee('js/vendor/qrcode.js', false)
            ->assertSee('js/vendor/jsQR.js', false)
            ->assertSee('data-lookup-url="http://localhost:8000/admin/passenger-manifest/lookup"', false);

        $this->flushSession();
        $this->withSession($this->sessionFor($pax))
            ->get('/schedules')
            ->assertOk()
            ->assertSee('js/vendor/qrcode.js', false);
    }

    public function test_code_review_critical_and_important_fixes(): void
    {
        $admin = $this->admin();
        $this->makeOperator('full_op', 'MV Secret Vessel');
        $blankOp = $this->makeOperator('empty_op', '');
        $pax = $this->makePassenger('cr_pax');
        $otherPax = $this->makePassenger('cr_other');

        $secretTrip = $this->makeTrip('TS-940', 'MV Secret Vessel', 2);
        $secretTrip->update(['reserved' => 2, 'seats_left' => 'Full', 'status' => 'Full', 'op_status' => 'Full']);

        Manifest::create([
            'ref' => '1000-09940',
            'user_id' => $otherPax->id,
            'username' => $otherPax->username,
            'trip_code' => 'TS-940',
            'name' => 'Secret Passenger',
            'contact' => '09179998888',
            'route' => 'Surigao City → Dinagat',
            'lantsa' => 'MV Secret Vessel',
            'departure' => '08:00 AM',
            'date' => date('M d, Y'),
            'passengers' => 2,
            'cargo_qty' => 0,
            'cargo_desc' => 'None',
            'total' => 300,
            'status' => 'Reserved',
            'is_waitlist' => false,
            'active_for_user' => true,
        ]);

        Cargo::create([
            'ref' => '2000-09941',
            'user_id' => $otherPax->id,
            'trip_code' => 'TS-940',
            'sender' => 'Secret Sender',
            'sender_contact' => '09171110000',
            'receiver' => 'Secret Receiver',
            'receiver_contact' => '09181110000',
            'items' => 'Secret Box (1)',
            'qty' => 1,
            'route' => 'Surigao City → Dinagat',
            'departure' => '08:00 AM',
            'lantsa' => 'MV Secret Vessel',
            'fee' => 25,
            'status' => 'Pending',
        ]);

        // 1. Critical: empty-lantsa operator fails closed across all modules and CSV exports
        $this->withSession($this->sessionFor($blankOp))
            ->get('/operator/trip-schedule')
            ->assertOk()
            ->assertDontSee('TS-940');

        $this->withSession($this->sessionFor($blankOp))
            ->get('/operator/manifest')
            ->assertOk()
            ->assertDontSee('Secret Passenger');

        $this->withSession($this->sessionFor($blankOp))
            ->get('/operator/cargo')
            ->assertOk()
            ->assertDontSee('Secret Sender');

        $this->withSession($this->sessionFor($blankOp))
            ->get('/operator/waiting-list')
            ->assertOk()
            ->assertDontSee('Secret Passenger');

        $this->withSession($this->sessionFor($blankOp))
            ->get('/operator/check-in')
            ->assertOk()
            ->assertDontSee('Secret Passenger');

        $this->withSession($this->sessionFor($blankOp))
            ->get('/operator/reports')
            ->assertOk()
            ->assertDontSee('TS-940');

        $manifestCsv = $this->withSession($this->sessionFor($blankOp))
            ->get('/operator/manifest/export')
            ->assertOk()
            ->streamedContent();
        $this->assertStringNotContainsString('Secret Passenger', $manifestCsv);

        $reportsCsv = $this->withSession($this->sessionFor($blankOp))
            ->get('/operator/reports/export')
            ->assertOk()
            ->streamedContent();
        $this->assertStringNotContainsString('TS-940', $reportsCsv);

        // 2. Critical: Admin schedules a Cargo Only crossing on mixed vessel -> capacity = 0, status = Cargo Only
        $this->flushSession();
        $this->withSession($this->sessionFor($admin))
            ->post('/admin/trip-schedule', [
                'lantsa' => 'MV Isla Norte|Isla Norte Shipping|40',
                'route' => 'Surigao City → Dinagat|Surigao City Port',
                'departure' => '03:30 PM',
                'status' => 'Cargo Only',
            ])
            ->assertRedirect('/admin/trip-schedule')
            ->assertSessionHasNoErrors();

        $adminCargoTrip = Trip::where('departure', '03:30 PM')->where('lantsa', 'MV Isla Norte')->firstOrFail();
        $this->assertSame(0, (int) $adminCargoTrip->capacity);
        $this->assertSame('Cargo Only', $adminCargoTrip->status);

        // 3. Important: reservationDelete target=waitlist returns error when checked in (not green success)
        Manifest::create([
            'ref' => '1000-09942',
            'user_id' => $pax->id,
            'username' => $pax->username,
            'trip_code' => 'TS-940',
            'name' => 'CR Waitlist',
            'contact' => '09171234567',
            'route' => 'Surigao City → Dinagat',
            'lantsa' => 'MV Secret Vessel',
            'departure' => '08:00 AM',
            'date' => date('M d, Y'),
            'passengers' => 1,
            'cargo_qty' => 0,
            'cargo_desc' => 'None',
            'total' => 150,
            'status' => 'Checked in',
            'is_waitlist' => true,
            'active_for_user' => true,
        ]);

        $this->flushSession();
        $this->withSession($this->sessionFor($pax))
            ->post('/reservation/delete', ['target' => 'waitlist'])
            ->assertRedirect('/waiting-list')
            ->assertSessionHasErrors('waitlist');

        // 4. Important: Pending cargo on Completed trip is released so passenger can book a new crossing,
        // while In transit cargo stays intact
        $opComp = $this->makeOperator('comp_op', 'MV Complete');
        $compTrip = $this->makeTrip('TS-945', 'MV Complete', 20);
        $nextTrip = $this->makeTrip('TS-946', 'MV Complete', 20);
        $nextTrip->update(['departure' => '05:00 PM']);

        $cargoPax = $this->makePassenger('comp_cargo_pax');
        $this->flushSession();
        $this->withSession($this->sessionFor($cargoPax))
            ->post('/cargo/TS-945', [
                'sender_name' => 'Comp Sender',
                'sender_contact' => '09171112222',
                'receiver_name' => 'Comp Receiver',
                'receiver_contact' => '09181112222',
                'cargo_name' => ['Sack'],
                'cargo_qty' => [1],
            ])
            ->assertRedirect('/schedules');

        $pendingCompCargo = Cargo::where('trip_code', 'TS-945')->firstOrFail();

        Cargo::create([
            'ref' => '2000-09945',
            'user_id' => $otherPax->id,
            'trip_code' => 'TS-945',
            'sender' => 'Transit Sender',
            'sender_contact' => '09170009999',
            'receiver' => 'Transit Receiver',
            'receiver_contact' => '09180009999',
            'items' => 'Drum (1)',
            'qty' => 1,
            'route' => 'Surigao City → Dinagat',
            'departure' => '08:00 AM',
            'lantsa' => 'MV Complete',
            'fee' => 25,
            'status' => 'In transit',
        ]);

        $this->flushSession();
        $this->withSession($this->sessionFor($opComp))
            ->post('/operator/trip-schedule/TS-945/status', ['status' => 'Completed'])
            ->assertRedirect('/operator/trip-schedule');

        $this->assertSame('Cancelled', $pendingCompCargo->fresh()->status);
        $this->assertSame('In transit', Cargo::where('ref', '2000-09945')->firstOrFail()->status);

        // Passenger is NOT locked out of TS-946 now
        $this->flushSession();
        $this->withSession($this->sessionFor($cargoPax))
            ->post('/reserve/TS-946', [
                'name' => 'Comp Sender',
                'contact' => '09171112222',
                'passengers' => 1,
            ])
            ->assertRedirect('/schedules')
            ->assertSessionHasNoErrors();

        // 5. Important: Simulated QR check-in rejects full trip & unknown QR returns validation error
        $this->flushSession();
        $this->withSession($this->sessionFor($admin))
            ->post('/admin/passenger-manifest/verify', [
                'ref' => '0000-00003',
                'simulated' => '1',
                'sim_passengers' => 3,
                'sim_route' => 'Surigao City → Dinagat',
            ])
            ->assertRedirect('/admin/passenger-manifest');
        // Now test directly on full MV Secret Vessel via Operator simulate + unknown ref
        $secretOp = User::where('username', 'full_op')->firstOrFail();
        $this->flushSession();
        $this->withSession($this->sessionFor($secretOp))
            ->post('/operator/check-in/verify', [
                'ref' => '0000-00003',
                'simulated' => '1',
                'sim_passengers' => 2,
                'sim_route' => 'Surigao City → Dinagat',
            ])
            ->assertRedirect('/operator/check-in')
            ->assertSessionHasErrors('ref');

        $this->withSession($this->sessionFor($secretOp))
            ->post('/operator/check-in/verify', [
                'ref' => '1000-88888',
                'simulated' => '0',
            ])
            ->assertRedirect('/operator/check-in')
            ->assertSessionHasErrors('ref');

        $this->flushSession();
        $this->withSession($this->sessionFor($admin))
            ->post('/admin/passenger-manifest/verify', [
                'ref' => '1000-88888',
                'simulated' => '0',
            ])
            ->assertRedirect('/admin/passenger-manifest')
            ->assertSessionHasErrors('ref');

        // 6. Important: Cancelled cargo rejects cargoAmount; tripUpdate blocks capacity < booked; spaced Admin user can save profile
        $this->flushSession();
        $this->withSession($this->sessionFor($opComp))
            ->post('/operator/cargo/amount', [
                'ref' => $pendingCompCargo->ref,
                'fee' => 500,
            ])
            ->assertRedirect('/operator/cargo')
            ->assertSessionHasErrors('cargo');

        $bookedTrip = $this->makeTrip('TS-950', 'MV Complete', 10);
        Manifest::create([
            'ref' => '1000-09950',
            'user_id' => $otherPax->id,
            'username' => $otherPax->username,
            'trip_code' => 'TS-950',
            'name' => 'Booked Group',
            'contact' => '09171234567',
            'route' => 'Surigao City → Dinagat',
            'lantsa' => 'MV Complete',
            'departure' => '08:00 AM',
            'date' => date('M d, Y'),
            'passengers' => 4,
            'cargo_qty' => 0,
            'cargo_desc' => 'None',
            'total' => 600,
            'status' => 'Reserved',
            'is_waitlist' => false,
            'active_for_user' => true,
        ]);

        $this->withSession($this->sessionFor($opComp))
            ->post('/operator/trip-schedule/update', [
                'id' => 'TS-950',
                'route' => 'Surigao City → Dinagat',
                'port' => 'Surigao City Port',
                'departure' => '08:00 AM',
                'capacity' => 0,
                'reserved' => 0,
                'status' => 'Cargo Only',
            ])
            ->assertRedirect('/operator/trip-schedule')
            ->assertSessionHasErrors('capacity');

        // Admin creates a passenger with a space in full name -> sanitized username lets passenger save profile
        $this->flushSession();
        $this->withSession($this->sessionFor($admin))
            ->post('/admin/settings/account', [
                'name' => 'Port Officer Santos',
                'email' => 'santos.pax@example.com',
                'role' => 'Passenger',
                'password' => 'secret123',
            ])
            ->assertRedirect('/admin/settings')
            ->assertSessionHasNoErrors();

        $createdPax = User::where('email', 'santos.pax@example.com')->firstOrFail();
        $this->assertMatchesRegularExpression('/^[A-Za-z0-9._-]+$/', $createdPax->username);

        $this->flushSession();
        $this->withSession($this->sessionFor($createdPax))
            ->post('/profile', [
                'name' => 'Port Officer Santos',
                'username' => $createdPax->username,
                'email' => 'santos.pax@example.com',
                'contact' => '09171234567',
                'address' => 'Surigao City',
            ])
            ->assertRedirect('/profile?tab=settings')
            ->assertSessionHasNoErrors();
    }

    public function test_daily_weekly_monthly_reports_csv_format_separated_accounts_and_auto_removed_approved_routes(): void
    {
        $admin = $this->admin();
        $operator = $this->makeOperator('ops_rep', 'MV OpsRep');
        $this->makePassenger('pax_sep');

        // 1. Account management separates Operator, Passenger, and Administrator accounts
        $this->withSession($this->sessionFor($admin))
            ->get('/admin/settings?tab=accounts')
            ->assertOk()
            ->assertSee('Operator accounts')
            ->assertSee('Passenger accounts')
            ->assertSee('Administrator accounts');

        // 2. Approving an operator route request with decimal fare parses 160.00 -> 160 (not 16000) and auto-removes from requested routes
        $this->withSession($this->sessionFor($operator))
            ->post('/operator/vessel-routes/request', [
                'origin' => 'Surigao City',
                'destination' => 'Nonoc Island',
                'port' => 'Nonoc Port',
                'fare' => '₱160.00',
                'cargo_fee' => '₱30 / item',
                'type' => 'Passenger & Cargo',
            ])
            ->assertRedirect('/operator/vessel-routes');

        $req = RouteRequest::where('lantsa', 'MV OpsRep')->firstOrFail();

        $this->withSession($this->sessionFor($admin))
            ->post('/admin/route-requests/'.$req->code.'/decide', ['decision' => 'Approved'])
            ->assertRedirect();

        $this->assertDatabaseMissing('route_requests', ['code' => $req->code]);
        $this->assertDatabaseHas('lantsas', [
            'code' => 'LR-'.$req->code,
            'lantsa' => 'MV OpsRep',
            'route' => 'Surigao City → Nonoc Island',
            'fare' => 160,
        ]);

        // 3. Daily, Weekly, and Monthly operations reports & revenue for Admin and Operator + clean UTF-8 BOM CSV
        $trip = $this->makeTrip('TS-990', 'MV OpsRep', 40, 'Completed');
        Manifest::create([
            'ref' => '1000-09901', 'trip_code' => $trip->code, 'name' => 'Ana', 'contact' => '09171234567',
            'route' => 'Surigao -> Dinagat', 'date' => date('M d, Y'), 'lantsa' => 'MV OpsRep',
            'passengers' => 2, 'cargo_qty' => 0, 'cargo_desc' => 'None', 'total' => 300, 'status' => 'Checked in',
        ]);
        Cargo::create([
            'ref' => '2000-09901', 'trip_code' => $trip->code, 'sender' => 'Ana', 'sender_contact' => '09171234567',
            'receiver' => 'Ben', 'receiver_contact' => '09181234567', 'items' => 'Box (2)', 'qty' => 2,
            'route' => 'Surigao -> Dinagat', 'lantsa' => 'MV OpsRep', 'fee' => 50, 'status' => 'Delivered',
        ]);

        foreach (['daily', 'weekly', 'monthly'] as $period) {
            $this->withSession($this->sessionFor($admin))
                ->get('/admin/reports?period='.$period)
                ->assertOk()
                ->assertSee('₱350');

            $this->withSession($this->sessionFor($operator))
                ->get('/operator/reports?period='.$period)
                ->assertOk()
                ->assertSee('₱350');
        }

        // Operator CSV starts with UTF-8 BOM, separates Passengers & Seat Capacity (no "2 / 40" Excel date bug), and has normalized arrow
        $opCsv = $this->withSession($this->sessionFor($operator))
            ->get('/operator/reports/export?period=monthly')
            ->assertOk()
            ->streamedContent();

        $this->assertStringStartsWith("\xEF\xBB\xBF", $opCsv);
        $this->assertStringContainsString('Seat Capacity', $opCsv);
        $this->assertStringContainsString('Surigao City → Dinagat', $opCsv);
        $this->assertStringContainsString('350.00', $opCsv);

        // Admin CSV starts with UTF-8 BOM and includes Operator & Route revenue sections
        $adminCsv = $this->withSession($this->sessionFor($admin))
            ->get('/admin/reports/export?period=weekly')
            ->assertOk()
            ->streamedContent();

        $this->assertStringStartsWith("\xEF\xBB\xBF", $adminCsv);
        $this->assertStringContainsString('OPERATOR OPERATIONS & REVENUE', $adminCsv);
        $this->assertStringContainsString('ROUTE ACTIVITY & REVENUE', $adminCsv);
        $this->assertStringContainsString('350.00', $adminCsv);
    }

    public function test_arrival_time_seat_layout_assignment_qr_empty_state_and_trip_filters(): void
    {
        $admin = $this->admin();
        $operator = $this->makeOperator('seat_op', 'MV SeatOp');
        $passenger = $this->makePassenger('seat_pax');

        Lantsa::create([
            'code' => 'LR-888', 'lantsa' => 'MV SeatOp', 'operator' => 'Seat_op Shipping',
            'type' => 'Passenger & Cargo', 'route' => 'Surigao City → Dinagat', 'port' => 'Dinagat Port',
            'seats' => 40, 'cargo_limit' => '50 items', 'fare' => 150, 'status' => 'Active',
        ]);

        // 1. Operator adds trip with custom arrival time (not hardcoded 12:00 PM)
        $this->withSession($this->sessionFor($operator))
            ->post('/operator/trip-schedule', [
                'route' => 'Surigao City → Dinagat|Dinagat Port',
                'departure' => '02:30 PM',
                'arrival' => '04:15 PM',
                'capacity' => 40,
                'status' => 'Available',
            ])
            ->assertRedirect('/operator/trip-schedule');

        $trip = Trip::where('lantsa', 'MV SeatOp')->firstOrFail();
        $this->assertSame('04:15 PM', $trip->arrival);

        // 2. Operator updates trip arrival time
        $this->withSession($this->sessionFor($operator))
            ->post('/operator/trip-schedule/update', [
                'id' => $trip->code,
                'route' => 'Surigao City → Dinagat',
                'port' => 'Dinagat Port',
                'departure' => '02:30 PM',
                'arrival' => '04:45 PM',
                'capacity' => 40,
                'reserved' => 0,
                'status' => 'Available',
            ])
            ->assertRedirect('/operator/trip-schedule');

        $this->assertSame('04:45 PM', $trip->fresh()->arrival);

        // 3. Operator adjusts Lantsa Left/Right seat rows & columns -> updates capacity and seat grid
        $this->withSession($this->sessionFor($operator))
            ->post('/operator/trip-schedule/'.$trip->code.'/seat-layout', [
                'left_rows' => 4,
                'left_cols' => 3,
                'right_rows' => 4,
                'right_cols' => 3,
            ])
            ->assertRedirect('/operator/trip-schedule?trip='.$trip->code);

        $trip->refresh();
        $this->assertSame(24, (int) $trip->capacity);
        $this->assertCount(24, $trip->seatGrid()['all']);

        // 4. Seat assignment + duplicate seat rejection + position numbers + QR empty state
        $manifest = Manifest::create([
            'ref' => '1000-09950', 'user_id' => $passenger->id, 'username' => $passenger->username,
            'trip_code' => $trip->code, 'name' => 'Seat Pax', 'contact' => '09171234567',
            'route' => 'Surigao City → Dinagat', 'departure' => '02:30 PM', 'date' => date('M d, Y'),
            'lantsa' => 'MV SeatOp', 'passengers' => 1, 'cargo_qty' => 0, 'cargo_desc' => 'None',
            'total' => 150, 'is_waitlist' => true, 'active_for_user' => true, 'status' => 'Waiting',
        ]);
        $manifest2 = Manifest::create([
            'ref' => '1000-09951', 'trip_code' => $trip->code, 'name' => 'Second Pax', 'contact' => '09181234567',
            'route' => 'Surigao City → Dinagat', 'departure' => '02:30 PM', 'date' => date('M d, Y'),
            'lantsa' => 'MV SeatOp', 'passengers' => 1, 'cargo_qty' => 0, 'cargo_desc' => 'None',
            'total' => 150, 'is_waitlist' => false, 'active_for_user' => true, 'status' => 'Reserved',
        ]);

        // Assign L1 to first passenger
        $this->withSession($this->sessionFor($operator))
            ->post('/operator/seat-assign', ['ref' => $manifest->ref, 'seat_number' => 'L1'])
            ->assertRedirect();
        $this->assertSame('L1', $manifest->fresh()->seat_number);

        // Duplicate L1 on same trip is rejected, and non-existent seat Z99 is rejected
        $this->withSession($this->sessionFor($operator))
            ->post('/operator/seat-assign', ['ref' => $manifest2->ref, 'seat_number' => 'L1'])
            ->assertSessionHasErrors('seat_number');

        $this->withSession($this->sessionFor($operator))
            ->post('/operator/seat-assign', ['ref' => $manifest2->ref, 'seat_number' => 'Z99'])
            ->assertSessionHasErrors('seat_number');

        // Layout exceeding 200 seats is rejected
        $this->withSession($this->sessionFor($operator))
            ->post('/operator/trip-schedule/'.$trip->code.'/seat-layout', [
                'left_rows' => 20, 'left_cols' => 6, 'right_rows' => 20, 'right_cols' => 6,
            ])
            ->assertSessionHasErrors('seat_layout');

        // QR verify rejects comma-separated seat conflict (L1, L2 when L1 is already taken)
        $this->withSession($this->sessionFor($operator))
            ->post('/operator/check-in/verify', [
                'ref' => $manifest2->ref,
                'ticket_type' => 'passenger',
                'seat_number' => 'L1, L2',
            ])
            ->assertSessionHasErrors('ref');

        // Multi-trip filter excludes records belonging to a different trip
        $otherTrip = $this->makeTrip('TS-999', 'MV SeatOp', 20, 'Available');
        Manifest::create([
            'ref' => '1000-09999', 'trip_code' => $otherTrip->code, 'name' => 'Other Trip Pax', 'contact' => '09191234567',
            'route' => 'Surigao City → Dinagat', 'departure' => '08:00 AM', 'date' => date('M d, Y'),
            'lantsa' => 'MV SeatOp', 'passengers' => 1, 'cargo_qty' => 0, 'cargo_desc' => 'None',
            'total' => 150, 'is_waitlist' => false, 'active_for_user' => true, 'status' => 'Reserved',
        ]);

        // QR scanner starts clean with no dummy scanned ticket; check-in & waiting list show position #1 and trip filter excludes other trips
        $this->withSession($this->sessionFor($operator))
            ->get('/operator/check-in?trip='.$trip->code)
            ->assertOk()
            ->assertSee('No ticket scanned yet')
            ->assertSee('#1')
            ->assertSee('L1')
            ->assertSee('Showing 2 reservations');

        // QR lookup returns seat_number and available_seats; QR verify assigns chosen seat on check-in
        $this->withSession($this->sessionFor($operator))
            ->getJson('/operator/check-in/lookup?ref='.$manifest2->ref)
            ->assertOk()
            ->assertJsonPath('found', true)
            ->assertJsonFragment(['L2']);

        $this->withSession($this->sessionFor($operator))
            ->post('/operator/check-in/verify', [
                'ref' => $manifest2->ref,
                'ticket_type' => 'passenger',
                'seat_number' => 'L2',
            ])
            ->assertRedirect('/operator/check-in');

        $this->assertSame('Checked in', $manifest2->fresh()->status);
        $this->assertSame('L2', $manifest2->fresh()->seat_number);

        // Waiting list banner shows Cancel button for waiting passenger
        $this->withSession($this->sessionFor($passenger))
            ->get('/waiting-list')
            ->assertOk()
            ->assertSee('>Cancel<', false)
            ->assertSee('04:45 PM');

        // Admin manifest & cargo trip schedule filters work cleanly
        $this->withSession($this->sessionFor($admin))
            ->get('/admin/passenger-manifest?trip='.$trip->code)
            ->assertOk()
            ->assertSee('Seat Pax');

        $this->withSession($this->sessionFor($admin))
            ->get('/admin/cargo?trip='.$trip->code)
            ->assertOk();
    }
}
