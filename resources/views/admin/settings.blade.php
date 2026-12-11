@extends('layouts.panel')

@section('title', 'Workspace Settings & Account Management - SURSEA')
@section('crumb', 'Settings')

@section('content')
<div class="page-head">
    <div>
        <p class="eyebrow">ADMIN CONFIGURATION</p>
        <h1>Workspace Settings &amp; Accounts</h1>
        <p class="subtitle">Configure workspace information, manage user &amp; operator accounts, update passwords, and control system policies.</p>
    </div>
    <a href="{{ route('admin.profile') }}" class="btn btn-outline">Open Admin Profile</a>
</div>

<div class="stat-grid cols-3">
    <div class="stat-card">
        <p class="stat-label">Administrator</p>
        <p class="stat-number small">Full oversight</p>
        <p class="stat-note">Accounts, approvals, and network</p>
    </div>
    <div class="stat-card">
        <p class="stat-label">Operator</p>
        <p class="stat-number small">Own business only</p>
        <p class="stat-note">Trips, manifests, and cargo</p>
    </div>
    <div class="stat-card">
        <p class="stat-label">Passenger</p>
        <p class="stat-number small">Personal access</p>
        <p class="stat-note">Reservations and tickets</p>
    </div>
</div>

{{-- Module Tabs for Settings --}}
@php
    $activeTab = request('tab', session('active_tab', 'workspace'));
    $hasAccountErrors = $errors->has('name') || $errors->has('email') || $errors->has('password') || $errors->has('role') || old('_form') === 'admin_add_account' || old('_form') === 'admin_account_reset';
    $hasPasswordErrors = ! $hasAccountErrors && ($errors->has('current_password') || $errors->has('new_password') || old('_form') === 'admin_password');
    if ($hasAccountErrors) {
        $activeTab = 'accounts';
    } elseif ($hasPasswordErrors) {
        $activeTab = 'password';
    }
    if (!in_array($activeTab, ['workspace', 'accounts', 'password'], true)) {
        $activeTab = 'workspace';
    }
@endphp

<div class="panel-module-tabs" role="tablist">
    <button type="button" class="panel-tab @if($activeTab === 'workspace') active @endif" data-panel-tab="settings-tab-workspace">Workspace &amp; Policies</button>
    <button type="button" class="panel-tab @if($activeTab === 'accounts') active @endif" data-panel-tab="settings-tab-accounts">Account Management</button>
    <button type="button" class="panel-tab @if($activeTab === 'password') active @endif" data-panel-tab="settings-tab-password">Password &amp; Security</button>
</div>

{{-- Tab 1: Workspace & Policies --}}
<div class="panel-tab-pane @if($activeTab === 'workspace') active @endif" id="settings-tab-workspace">
    <form method="POST" action="{{ route('admin.settings.save') }}">
        @csrf
        <div class="settings-grid">
            <section class="box">
                <div class="box-head">
                    <h2>Workspace information</h2>
                    <button type="submit" class="btn btn-blue btn-sm">Save changes</button>
                </div>

                <div class="form-field">
                    <label for="workspace_name">Workspace name</label>
                    <input type="text" id="workspace_name" name="workspace_name" value="{{ old('workspace_name', $settings['workspace_name']) }}" required>
                </div>

                <div class="form-two">
                    <div class="form-field">
                        <label for="service_area">Service area</label>
                        <input type="text" id="service_area" name="service_area" value="{{ old('service_area', $settings['service_area']) }}" required>
                    </div>
                    <div class="form-field">
                        <label for="timezone">Timezone</label>
                        <input type="text" id="timezone" name="timezone" value="{{ old('timezone', $settings['timezone']) }}" required>
                    </div>
                </div>

                <div class="form-field">
                    <label for="support_contact">Support contact</label>
                    <input type="email" id="support_contact" name="support_contact" value="{{ old('support_contact', $settings['support_contact']) }}" required>
                </div>

                <p class="table-note">These details appear in administrative communications and digital tickets.</p>
            </section>

            <section class="box">
                <h2>Registration &amp; route policies</h2>
                <div class="policy-list">
                    <div class="policy">
                        <strong>Operator registration</strong>
                        <span>Admin approval required</span>
                    </div>
                    <div class="policy">
                        <strong>Required documents</strong>
                        <span>Permit, ID, vessel registration</span>
                    </div>
                    <div class="policy">
                        <strong>Passenger registration</strong>
                        <span>Self-service account creation</span>
                    </div>
                    <div class="policy">
                        <strong>Operator route requests</strong>
                        <span>Administrator review &amp; approval required</span>
                    </div>
                </div>
            </section>
        </div>
    </form>
</div>

{{-- Tab 2: Account Management --}}
<div class="panel-tab-pane @if($activeTab === 'accounts') active @endif" id="settings-tab-accounts">
    <section class="box">
        <div class="box-head">
            <div>
                <h2>Account management</h2>
                <p class="subtitle">Create or manage administrator, operator, and passenger portal accounts.</p>
            </div>
            <button type="button" class="btn btn-blue btn-sm" data-toggle-box="addAccountBox">
                @include('partials.icon', ['name' => 'plus']) Add account
            </button>
        </div>

        <div class="{{ $hasAccountErrors ? '' : 'hidden' }}" id="addAccountBox" style="margin-bottom: 20px; padding-bottom: 18px; border-bottom: 1px solid var(--line);">
            <form method="POST" action="{{ route('admin.settings.account.store') }}">
                @csrf
                <input type="hidden" name="_form" value="admin_add_account">
                <div class="form-two">
                    <div class="form-field">
                        <label for="acc_name">Full name / Business name</label>
                        <input type="text" id="acc_name" name="name" value="{{ old('name') }}" placeholder="e.g. Port Officer Santos" required>
                    </div>
                    <div class="form-field">
                        <label for="acc_email">Email address</label>
                        <input type="email" id="acc_email" name="email" value="{{ old('email') }}" placeholder="e.g. officer@sursea.example" required>
                    </div>
                </div>
                <div class="form-two">
                    <div class="form-field">
                        <label for="acc_role">Portal role</label>
                        <select id="acc_role" name="role" class="input-select" style="width: 100%;" required>
                            <option value="Admin" @selected(old('role') === 'Admin')>Admin</option>
                            <option value="Operator" @selected(old('role') === 'Operator')>Operator</option>
                            <option value="Passenger" @selected(old('role') === 'Passenger')>Passenger</option>
                        </select>
                    </div>
                    <div class="form-field">
                        <label for="acc_password">Temporary password</label>
                        <input type="password" id="acc_password" name="password" placeholder="At least 6 characters" minlength="6" required>
                    </div>
                </div>
                <button type="submit" class="btn btn-blue btn-sm">Create account</button>
            </form>
        </div>

        @foreach([
            ['title' => 'Operator accounts', 'subtitle' => 'Registered lantsa business accounts and portal access.', 'badge' => 'teal', 'items' => $operatorAccounts, 'empty' => 'No operator accounts found.'],
            ['title' => 'Passenger accounts', 'subtitle' => 'Self-service commuter accounts for seat and cargo bookings.', 'badge' => 'blue', 'items' => $passengerAccounts, 'empty' => 'No passenger accounts found.'],
            ['title' => 'Administrator accounts', 'subtitle' => 'Port authority and system administration accounts.', 'badge' => 'amber', 'items' => $adminAccounts, 'empty' => 'No administrator accounts found.'],
        ] as $group)
            <div class="account-group">
                <div class="account-group-head">
                    <div>
                        <h3>{{ $group['title'] }}</h3>
                        <p class="subtitle">{{ $group['subtitle'] }}</p>
                    </div>
                    <span class="badge {{ $group['badge'] }}">{{ count($group['items']) }} {{ count($group['items']) === 1 ? 'account' : 'accounts' }}</span>
                </div>

                <div class="table-wrap">
                    <table class="data">
                        <thead>
                            <tr>
                                <th>Account ID</th>
                                <th>Name</th>
                                <th>Email</th>
                                <th>Role</th>
                                <th>Status</th>
                                <th>Action</th>
                            </tr>
                        </thead>
                        <tbody>
                            @forelse($group['items'] as $acc)
                                <tr>
                                    <td class="nowrap"><strong>{{ $acc['id'] }}</strong></td>
                                    <td><strong>{{ $acc['name'] }}</strong></td>
                                    <td>{{ $acc['email'] }}</td>
                                    <td><span class="badge {{ $group['badge'] }}">{{ $acc['role'] }}</span></td>
                                    <td><span class="badge {{ \App\Http\Controllers\Controller::badge($acc['status']) }}">{{ $acc['status'] }}</span></td>
                                    <td class="nowrap">
                                        @if(empty($acc['is_special_admin']) && (int) ($acc['db_id'] ?? 0) !== (int) (session('user.id') ?? 0))
                                            <div style="display: inline-flex; gap: 6px; align-items: center; flex-wrap: wrap;">
                                                <button
                                                    type="button"
                                                    class="btn btn-outline btn-sm"
                                                    data-admin-reset-account
                                                    data-account-id="{{ $acc['id'] }}"
                                                    data-account-name="{{ $acc['name'] }}"
                                                    data-reset-url="{{ route('admin.settings.account.reset-password', $acc['id']) }}"
                                                >Reset Password</button>
                                                <form method="POST" action="{{ route('admin.settings.account.delete', $acc['id']) }}" onsubmit="return confirm('Remove this account?');">
                                                    @csrf
                                                    <button type="submit" class="btn btn-danger-outline btn-sm">
                                                        @include('partials.icon', ['name' => 'trash']) Delete
                                                    </button>
                                                </form>
                                            </div>
                                        @else
                                            <span class="muted">{{ ! empty($acc['is_special_admin']) ? 'Primary Admin' : 'Current User' }}</span>
                                        @endif
                                    </td>
                                </tr>
                            @empty
                                <tr>
                                    <td colspan="6" class="muted">{{ $group['empty'] }}</td>
                                </tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
            </div>
        @endforeach
    </section>
</div>

{{-- Tab 3: Password & Security --}}
<div class="panel-tab-pane @if($activeTab === 'password') active @endif" id="settings-tab-password">
    <div class="settings-grid">
        <section class="box">
            <h2>Change administrator password</h2>
            <p class="subtitle" style="margin-bottom: 18px;">Update your administrator login password and security credentials.</p>

            <form method="POST" action="{{ route('admin.settings.password') }}">
                @csrf
                <input type="hidden" name="_form" value="admin_password">
                <div class="form-field">
                    <label for="admin_current_password">Current password</label>
                    <input type="password" id="admin_current_password" name="current_password" class="@error('current_password') is-invalid @enderror" placeholder="Enter current password" required>
                    @error('current_password')<small class="field-error">{{ $message }}</small>@enderror
                </div>
                <div class="form-two">
                    <div class="form-field">
                        <label for="admin_new_password">New password</label>
                        <input type="password" id="admin_new_password" name="new_password" class="@error('new_password') is-invalid @enderror" placeholder="At least 6 characters" minlength="6" required>
                        @error('new_password')<small class="field-error">{{ $message }}</small>@enderror
                    </div>
                    <div class="form-field">
                        <label for="admin_new_password_confirmation">Confirm new password</label>
                        <input type="password" id="admin_new_password_confirmation" name="new_password_confirmation" placeholder="Confirm new password" minlength="6" required>
                    </div>
                </div>
                <button type="submit" class="btn btn-blue">Update password</button>
            </form>
        </section>

        <section class="box">
            <h2>Security &amp; session controls</h2>
            <div class="policy-list">
                <div class="policy">
                    <strong>Role-based access control</strong>
                    <span>Strict separation of Admin, Operator, and Passenger routes</span>
                </div>
                <div class="policy">
                    <strong>QR ticket verification</strong>
                    <span>Enabled on Admin Manifest &amp; Operator Check-in</span>
                </div>
                <div class="policy">
                    <strong>Audit logging</strong>
                    <span>All operator approvals &amp; route decisions are recorded</span>
                </div>
            </div>
        </section>
    </div>
</div>

<div class="modal" id="adminResetPasswordModal" role="dialog" aria-modal="true" aria-labelledby="adminResetPasswordTitle">
    <div class="modal-card" style="max-width: 460px; background: #fff; border-radius: 14px; padding: 24px 26px; position: relative; box-shadow: 0 20px 50px rgba(15, 41, 66, 0.25);">
        <button type="button" class="modal-close" data-close-modal aria-label="Close account password reset dialog" style="position: absolute; top: 14px; right: 14px; background: none; border: none; cursor: pointer;">
            @include('partials.icon', ['name' => 'x'])
        </button>
        <h2 id="adminResetPasswordTitle" style="margin: 0 0 6px; font-size: 1.15rem;">Reset Account Password</h2>
        <p class="subtitle" style="margin: 0 0 14px;">Set a new password for <strong id="adminResetAccountLabel">selected account</strong>. Their active sessions and Sanctum tokens will be signed out.</p>

        <form method="POST" action="" id="adminResetPasswordForm">
            @csrf
            <input type="hidden" name="_form" value="admin_account_reset">
            <div class="form-field">
                <label for="admin_reset_new_password">New temporary password</label>
                <input type="password" id="admin_reset_new_password" name="new_password" placeholder="At least 6 characters" minlength="6" required>
            </div>
            <div class="form-field">
                <label for="admin_reset_new_password_confirmation">Confirm new password</label>
                <input type="password" id="admin_reset_new_password_confirmation" name="new_password_confirmation" placeholder="Re-enter password" minlength="6" required>
            </div>
            <div style="display: flex; gap: 10px; justify-content: flex-end; margin-top: 14px;">
                <button type="button" class="btn btn-outline btn-sm" data-close-modal>Cancel</button>
                <button type="submit" class="btn btn-blue btn-sm">Reset Account Password</button>
            </div>
        </form>
    </div>
</div>
@endsection
