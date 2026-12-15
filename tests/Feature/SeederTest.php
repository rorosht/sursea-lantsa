<?php

namespace Tests\Feature;

use App\Models\Cargo;
use App\Models\Lantsa;
use App\Models\Manifest;
use App\Models\PassengerTransaction;
use App\Models\RouteRequest;
use App\Models\Trip;
use App\Models\User;
use Database\Seeders\OperatorSeeder;
use Database\Seeders\PassengerSeeder;
use Database\Seeders\PassengerTransactionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SeederTest extends TestCase
{
    use RefreshDatabase;

    protected bool $seed = true;

    public function test_operator_passenger_and_transaction_seeders_are_idempotent_and_loggable(): void
    {
        $this->seed(OperatorSeeder::class);
        $this->seed(PassengerSeeder::class);
        $this->seed(PassengerTransactionsSeeder::class);

        $firstCounts = [
            'operators' => User::where('role', User::ROLE_OPERATOR)->count(),
            'passengers' => User::where('role', User::ROLE_PASSENGER)->count(),
            'lantsas' => Lantsa::count(),
            'route_requests' => RouteRequest::count(),
            'trips' => Trip::count(),
            'manifests' => Manifest::count(),
            'cargos' => Cargo::count(),
            'transactions' => PassengerTransaction::count(),
        ];

        $this->assertSame(4, $firstCounts['operators']);
        $this->assertSame(15, $firstCounts['passengers']);
        $this->assertSame(4, $firstCounts['lantsas']);
        $this->assertSame(2, $firstCounts['route_requests']);
        $this->assertSame(6, $firstCounts['trips']);
        $this->assertGreaterThan(0, $firstCounts['manifests']);
        $this->assertGreaterThan(0, $firstCounts['cargos']);
        $this->assertGreaterThan(0, $firstCounts['transactions']);

        // Running again must remain idempotent
        $this->seed(OperatorSeeder::class);
        $this->seed(PassengerSeeder::class);
        $this->seed(PassengerTransactionsSeeder::class);

        $this->assertSame($firstCounts['operators'], User::where('role', User::ROLE_OPERATOR)->count());
        $this->assertSame($firstCounts['passengers'], User::where('role', User::ROLE_PASSENGER)->count());
        $this->assertSame($firstCounts['lantsas'], Lantsa::count());
        $this->assertSame($firstCounts['route_requests'], RouteRequest::count());
        $this->assertSame($firstCounts['trips'], Trip::count());

        // Approved seeded operator can log in
        $this->post('/login', [
            'role' => 'operator',
            'username' => 'islanorte',
            'password' => 'password',
        ])->assertRedirect('/operator/dashboard')
            ->assertSessionHas('user.role', 'operator');

        $this->post('/logout');

        // Seeded passenger can log in
        $this->post('/login', [
            'role' => 'passenger',
            'username' => 'passenger1',
            'password' => 'password',
        ])->assertRedirect('/')
            ->assertSessionHas('user.role', 'passenger');
    }
}
