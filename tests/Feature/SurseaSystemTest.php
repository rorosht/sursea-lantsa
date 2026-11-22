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
            'password' => 'secret123', 'password_confirmation' => 'secret123', 'contact' => '0917',
        ])->assertRedirect('/')->assertSessionHas('user.username', 'maria');

        $this->assertDatabaseHas('users', ['username' => 'maria', 'role' => 'passenger']);
    }

    public function test_operator_application_flow_upload_approve_and_login(): void
    {
        $this->post('/register', [
            'role' => 'operator', 'username' => 'captain', 'email' => 'captain@example.com',
            'password' => 'secret123', 'password_confirmation' => 'secret123', 'contact' => '0917',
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
            ->post('/reserve/TS-300', ['name' => 'Juan', 'contact' => '0917', 'passengers' => 3])
            ->assertRedirect('/reserve/TS-300');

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
            'sender_name' => 'Juan', 'sender_contact' => '0917', 'receiver_name' => 'Ana', 'receiver_contact' => '0918',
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
            ->post('/reserve/TS-300', ['name' => 'Juan', 'contact' => '0917', 'passengers' => 1]);

        $this->assertSame(0, Manifest::count());
    }

    public function test_operator_upload_rejects_non_pdf_files(): void
    {
        $this->post('/register', [
            'role' => 'operator', 'username' => 'captain', 'email' => 'captain@example.com',
            'password' => 'secret123', 'password_confirmation' => 'secret123', 'contact' => '0917',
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
            'name' => 'Juan', 'username' => 'taken', 'email' => 'juan@example.com', 'contact' => '0917',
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
        ])->assertRedirect('/waitlist/TS-300');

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
            ->assertRedirect('/reserve/TS-300');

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
            ->assertRedirect('/cargo/TS-300');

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
            ->assertRedirect('/reserve/TS-310');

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
                    'sender_contact' => '0917',
                    'receiver_name' => 'Ana',
                    'receiver_contact' => '0918',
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
            ->post('/reserve/TS-313', ['name' => 'Juan', 'contact' => '0917', 'passengers' => 2])
            ->assertRedirect('/reserve/TS-313');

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
            ->post('/reserve/TS-315', ['name' => 'Sync Pax', 'contact' => '0917', 'passengers' => 3])
            ->assertRedirect('/reserve/TS-315');

        $this->flushSession();
        $this->withSession($this->sessionFor($cargoPassenger))
            ->post('/cargo/TS-315', [
                'sender_name' => 'Sync Pax', 'sender_contact' => '0917',
                'receiver_name' => 'Ana', 'receiver_contact' => '0918',
                'cargo_name' => ['Sacks'], 'cargo_qty' => [4],
            ])
            ->assertRedirect('/cargo/TS-315');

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
                'sender_contact' => '0917',
                'receiver' => 'Ana',
                'receiver_contact' => '0918',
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
            ->post('/reserve/TS-315', ['name' => 'Admin Sync Pax', 'contact' => '0917', 'passengers' => 2])
            ->assertRedirect('/reserve/TS-315');
        $this->flushSession();
        $this->withSession($this->sessionFor($cargoPassenger))
            ->post('/cargo/TS-315', [
                'sender_name' => 'Admin Sync Pax', 'sender_contact' => '0917',
                'receiver_name' => 'Ana', 'receiver_contact' => '0918',
                'cargo_name' => ['Crates'], 'cargo_qty' => [3],
            ])
            ->assertRedirect('/cargo/TS-315');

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
            ->assertRedirect('/reserve/TS-300');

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
            ->assertRedirect('/cargo/TS-300');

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
}
