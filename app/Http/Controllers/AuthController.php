<?php

namespace App\Http\Controllers;

use App\Http\Requests\LoginRequest;
use App\Http\Requests\RegisterRequest;
use App\Models\OperatorDocument;
use App\Models\PasswordResetToken;
use App\Models\Setting;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Throwable;

/**
 * Handles session and Sanctum-token authentication, role-aware login gating,
 * passenger/operator registration (including PDF compliance uploads), and logout.
 */
class AuthController extends Controller
{
    /**
     * Render the login form, redirecting already-authenticated users to their portal.
     */
    public function showLogin(Request $request)
    {
        if ($request->session()->has('user')) {
            $loggedInUser = self::currentUser();
            if ($loggedInUser && $loggedInUser->hasRoleAbility($loggedInUser->role)) {
                return redirect(self::homeFor($loggedInUser->role));
            }
            self::clearPortalSession($request);
        }

        return view('auth.login', [
            'supportContact' => Setting::where('key', 'support_contact')->value('value') ?: 'support@sursea.example',
        ]);
    }

    public function login(LoginRequest $request)
    {
        $credentials = $request->validated();

        $account = self::findAccount($credentials['username'], $credentials['password']);

        if (! $account) {
            return back()
                ->withErrors(['username' => 'Wrong username/email or password.'])
                ->withInput($request->only('username', 'role'));
        }

        // The login form has Passenger and Operator tabs; Admin can sign in from the same form.
        if ($account['role'] !== 'admin' && $account['role'] !== $credentials['role']) {
            return back()
                ->withErrors(['username' => 'This is a '.$account['role'].' account. Please choose the '.ucfirst($account['role']).' tab.'])
                ->withInput($request->only('username', 'role'));
        }

        if ($account['role'] === 'operator') {
            $applicationStatus = 'Pending';
            if (isset($account['application_status']) && $account['application_status'] !== '') {
                $applicationStatus = $account['application_status'];
            } elseif (! empty($account['approved'])) {
                $applicationStatus = 'Approved';
            }

            if ($applicationStatus === 'Rejected') {
                $errorMessage = 'Your operator account application has been rejected by the administrator.';
                if (! empty($account['decision_note'])) {
                    $errorMessage .= ' Reason: '.$account['decision_note'];
                }

                return back()
                    ->withErrors(['username' => $errorMessage])
                    ->with('resubmit_prompt', [
                        'username' => $account['username'],
                        'status' => $applicationStatus,
                        'note' => $account['decision_note'] ?? '',
                    ])
                    ->withInput($request->only('username', 'role'));
            }

            if ($applicationStatus === 'Needs info') {
                $errorMessage = 'Your operator application requires additional information before approval.';
                if (! empty($account['decision_note'])) {
                    $errorMessage .= ' Note: '.$account['decision_note'];
                }

                return back()
                    ->withErrors(['username' => $errorMessage])
                    ->with('resubmit_prompt', [
                        'username' => $account['username'],
                        'status' => $applicationStatus,
                        'note' => $account['decision_note'] ?? '',
                    ])
                    ->withInput($request->only('username', 'role'));
            }

            if (empty($account['approved'])) {
                return back()
                    ->withErrors(['username' => 'Your operator account is still waiting for admin approval.'])
                    ->withInput($request->only('username', 'role'));
            }
        }

        $user = null;
        if (isset($account['id'])) {
            $user = User::find($account['id']);
        }
        if ($user) {
            $user->tokens()->delete();
            $issuedToken = $user->createToken('sursea-'.$user->role, $user->sanctumAbilities());
            $user->withAccessToken($issuedToken->accessToken);
            $account = self::userToArray($user);
            $account['sanctum_token'] = $issuedToken->plainTextToken;
            $account['sanctum_token_id'] = $issuedToken->accessToken->id;
            $account['sanctum_abilities'] = $user->sanctumAbilities();
        }

        self::clearPortalSession($request);
        $request->session()->regenerate();
        $request->session()->put('user', $account);

        return redirect()->intended(self::homeFor($account['role']));
    }

    public function showRegister(Request $request)
    {
        if ($request->session()->has('user')) {
            $loggedInUser = self::currentUser();
            if ($loggedInUser && $loggedInUser->hasRoleAbility($loggedInUser->role)) {
                return redirect(self::homeFor($loggedInUser->role));
            }
            self::clearPortalSession($request);
        }

        return view('auth.register');
    }

    public function register(RegisterRequest $request)
    {
        $formData = $request->validated();

        $duplicateErrors = [];
        $usernameTaken = User::whereRaw('LOWER(username) = ?', [strtolower($formData['username'])])->exists();
        if ($usernameTaken) {
            $duplicateErrors['username'] = 'That username is already taken. Please choose another one.';
        }

        $emailTaken = User::whereRaw('LOWER(email) = ?', [strtolower($formData['email'])])->exists();
        if ($emailTaken) {
            $duplicateErrors['email'] = 'That email address is already registered. Please log in or use a different email.';
        }

        if (self::contactExists($formData['contact'])) {
            $duplicateErrors['contact'] = 'That contact number is already registered to another account. Please use a different mobile number.';
        }

        if ($formData['role'] === 'operator' && ! empty($formData['lantsa'])) {
            $vesselTaken = User::where('role', 'operator')
                ->whereRaw('LOWER(lantsa) = ?', [strtolower($formData['lantsa'])])
                ->exists();
            if ($vesselTaken) {
                $duplicateErrors['lantsa'] = 'That vessel / lantsa name is already registered to another operator.';
            }
        }

        if (count($duplicateErrors) > 0) {
            return back()
                ->withErrors($duplicateErrors)
                ->withInput($request->except('password', 'password_confirmation'));
        }

        $isOperator = ($formData['role'] === 'operator');
        $savedDocumentPaths = [];

        try {
            DB::beginTransaction();

            $applicationId = null;
            if ($isOperator) {
                $nextOperatorNumber = User::where('role', 'operator')->count() + 1;
                do {
                    $applicationId = sprintf('OP-2026-%03d', $nextOperatorNumber++);
                } while (User::where('app_id', $applicationId)->exists());
            }

            $businessValue = null;
            $lantsaValue = null;
            $applicationStatus = 'Approved';
            if ($isOperator) {
                $businessValue = $formData['business'];
                $lantsaValue = $formData['lantsa'];
                $applicationStatus = 'Pending';
            }

            $newUser = User::create([
                'username' => $formData['username'],
                'name' => $formData['username'],
                'email' => $formData['email'],
                'password' => Hash::make($formData['password']),
                'role' => $formData['role'],
                'contact' => $formData['contact'],
                'address' => 'Surigao City, Surigao del Norte',
                'business' => $businessValue,
                'lantsa' => $lantsaValue,
                'service' => 'Passenger & Cargo',
                'seats' => 40,
                'route' => 'Pending route assignment',
                'app_id' => $applicationId,
                'approved' => ! $isOperator,
                'application_status' => $applicationStatus,
            ]);

            if ($isOperator) {
                $rawDocuments = (array) $request->file('documents', []);
                $uploadedFiles = [];
                foreach ($rawDocuments as $requirementKey => $rawFile) {
                    if ($rawFile) {
                        $uploadedFiles[$requirementKey] = $rawFile;
                    }
                }

                if (! empty($uploadedFiles)) {
                    $this->storeOperatorDocuments($newUser, (string) $applicationId, $uploadedFiles, $savedDocumentPaths, false);
                }

                DB::commit();

                return redirect()
                    ->route('login', ['role' => 'operator'])
                    ->with('status', 'Application sent. An administrator must approve your operator account before you can log in.');
            }

            $issuedToken = $newUser->createToken('sursea-'.$newUser->role, $newUser->sanctumAbilities());
            $newUser->withAccessToken($issuedToken->accessToken);

            $accountSessionData = self::userToArray($newUser);
            $accountSessionData['sanctum_token'] = $issuedToken->plainTextToken;
            $accountSessionData['sanctum_token_id'] = $issuedToken->accessToken->id;
            $accountSessionData['sanctum_abilities'] = $newUser->sanctumAbilities();

            DB::commit();
        } catch (Throwable $exception) {
            DB::rollBack();

            foreach ($savedDocumentPaths as $savedPath) {
                Storage::disk('local')->delete($savedPath);
            }

            return back()
                ->withErrors(['register' => 'Registration could not be completed right now. Please check your details and try again.'])
                ->withInput($request->except('password', 'password_confirmation'));
        }

        $request->session()->regenerate();
        $request->session()->put('user', $accountSessionData);

        return redirect()
            ->route('home')
            ->with('status', 'Welcome to SURSEA, '.$accountSessionData['name'].'! Your account was created.');
    }

    public function logout(Request $request)
    {
        $user = self::currentUser();
        if (! $user && $request->session()->has('user.id')) {
            $user = User::find($request->session()->get('user.id'));
        }
        if ($user !== null) {
            $user->tokens()->delete();
        }

        self::clearPortalSession($request);
        $request->session()->regenerate();

        return redirect()->route('home');
    }

    public function showResubmitDocuments(Request $request)
    {
        return view('auth.resubmit-documents', [
            'prefillUsername' => trim((string) $request->query('username', '')),
            'resubmitPrompt' => session('resubmit_prompt'),
        ]);
    }

    public function resubmitDocuments(Request $request)
    {
        $request->merge([
            'username' => trim((string) $request->input('username')),
        ]);

        $formData = $request->validate([
            'username' => ['required', 'string', 'max:100'],
            'password' => ['required', 'string'],
            'documents' => ['required', 'array'],
            'documents.business_permit' => ['nullable', 'file', 'mimes:pdf', 'max:5120'],
            'documents.government_id' => ['nullable', 'file', 'mimes:pdf', 'max:5120'],
            'documents.vessel_registration' => ['nullable', 'file', 'mimes:pdf', 'max:5120'],
        ], [
            'username.required' => 'Please enter your registered operator username or email.',
            'password.required' => 'Please enter your password to verify your identity.',
            'documents.required' => 'Please upload at least one corrected PDF document to resubmit.',
            'documents.*.mimes' => 'Each uploaded requirement document must be a valid PDF file.',
            'documents.*.max' => 'Each PDF requirement document must not exceed 5 MB.',
        ]);

        $account = self::findAccount($formData['username'], $formData['password']);
        if (! $account || $account['role'] !== 'operator') {
            return back()
                ->withErrors(['username' => 'Invalid operator credentials. Enter the registered operator username/email and password.'])
                ->withInput($request->only('username'));
        }

        $operator = User::with('documents')->find($account['id']);
        if (! $operator) {
            return back()
                ->withErrors(['username' => 'Operator account could not be found.'])
                ->withInput($request->only('username'));
        }

        if ($operator->approved && $operator->application_status === 'Approved') {
            return back()
                ->withErrors(['username' => 'Your operator account is already approved. Please log in normally.'])
                ->withInput($request->only('username'));
        }

        $rawDocuments = (array) $request->file('documents', []);
        $uploadedFiles = [];
        foreach ($rawDocuments as $requirementKey => $rawFile) {
            if ($rawFile && isset(self::OPERATOR_DOCUMENT_REQUIREMENTS[$requirementKey])) {
                $uploadedFiles[$requirementKey] = $rawFile;
            }
        }

        if (empty($uploadedFiles)) {
            return back()
                ->withErrors(['documents' => 'Please upload at least one corrected PDF document to resubmit.'])
                ->withInput($request->only('username'));
        }

        // Ensure all 3 required documents are present after applying the resubmitted files.
        $missingDocErrors = [];
        foreach (self::OPERATOR_DOCUMENT_REQUIREMENTS as $reqKey => $reqLabel) {
            if (isset($uploadedFiles[$reqKey])) {
                continue;
            }
            $alreadyOnFile = $operator->documents->contains(function (OperatorDocument $doc) use ($reqKey, $reqLabel): bool {
                return strcasecmp(trim((string) $doc->name), $reqLabel) === 0
                    || str_starts_with(strtolower((string) $doc->filename), $reqKey.'-');
            });
            if (! $alreadyOnFile) {
                $missingDocErrors['documents.'.$reqKey] = $reqLabel.' (PDF) is still missing from your application. Please upload it.';
            }
        }

        if (! empty($missingDocErrors)) {
            return back()
                ->withErrors($missingDocErrors)
                ->withInput($request->only('username'));
        }

        $applicationId = $operator->app_id ?: sprintf('OP-2026-%03d', $operator->id);
        $savedDocumentPaths = [];

        try {
            DB::beginTransaction();

            $this->storeOperatorDocuments($operator, $applicationId, $uploadedFiles, $savedDocumentPaths, true);

            $operator->app_id = $applicationId;
            $operator->application_status = 'Pending';
            $operator->approved = false;
            $operator->decision_note = null;
            $operator->save();

            DB::commit();
        } catch (Throwable $exception) {
            DB::rollBack();

            foreach ($savedDocumentPaths as $savedPath) {
                Storage::disk('local')->delete($savedPath);
            }

            return back()
                ->withErrors(['documents' => 'Could not save resubmitted documents right now. Please try again.'])
                ->withInput($request->only('username'));
        }

        return redirect()
            ->route('login', ['role' => 'operator'])
            ->with('status', 'Updated PDF requirements submitted for application '.$applicationId.'. An administrator will re-review your documents.');
    }

    /**
     * Store uploaded operator PDF requirement documents (optionally replacing matching existing files).
     *
     * @param  array<string, \Illuminate\Http\UploadedFile>  $uploadedFiles
     * @param  array<int, string>  $savedDocumentPaths
     */
    private function storeOperatorDocuments(User $operator, string $applicationId, array $uploadedFiles, array &$savedDocumentPaths, bool $replaceExisting): void
    {
        $relativeFolder = 'operator-documents/'.$applicationId;
        $fileCounter = 1;

        foreach ($uploadedFiles as $requirementKey => $uploadedFile) {
            $originalFileName = $uploadedFile->getClientOriginalName();
            $requirementLabel = self::OPERATOR_DOCUMENT_REQUIREMENTS[$requirementKey] ?? null;

            if ($requirementLabel) {
                $documentDisplayName = $requirementLabel;
                $prefix = $requirementKey;
            } else {
                $documentDisplayName = $originalFileName;
                $prefix = (string) $fileCounter;
            }

            $fileSizeInBytes = (int) $uploadedFile->getSize();
            if ($fileSizeInBytes >= 1048576) {
                $formattedFileSize = number_format($fileSizeInBytes / 1048576, 2).' MB';
            } else {
                $sizeInKb = max(1, (int) round($fileSizeInBytes / 1024));
                $formattedFileSize = $sizeInKb.' KB';
            }

            $sanitizedOriginalName = preg_replace('/[^A-Za-z0-9._-]/', '_', $originalFileName) ?? 'document.pdf';
            $safeFileName = $prefix.'-'.$sanitizedOriginalName;
            if (strlen($safeFileName) < 4 || strtolower(substr($safeFileName, -4)) !== '.pdf') {
                $safeFileName .= '.pdf';
            }
            $fileCounter++;

            $storedRelativePath = Storage::disk('local')->putFileAs($relativeFolder, $uploadedFile, $safeFileName);
            if (! $storedRelativePath) {
                throw new \RuntimeException('Failed to store uploaded operator document.');
            }
            $savedDocumentPaths[] = $storedRelativePath;

            if ($replaceExisting && $requirementLabel) {
                $existingDoc = OperatorDocument::where('user_id', $operator->id)
                    ->where(function ($query) use ($requirementKey, $requirementLabel): void {
                        $query->where('name', $requirementLabel)
                            ->orWhere('filename', 'like', $requirementKey.'-%');
                    })
                    ->first();

                if ($existingDoc) {
                    $oldPath = (string) $existingDoc->path;
                    $existingDoc->update([
                        'app_id' => $applicationId,
                        'name' => $documentDisplayName,
                        'filename' => $safeFileName,
                        'path' => $storedRelativePath,
                        'size' => $formattedFileSize,
                        'type' => 'PDF',
                    ]);
                    if ($oldPath !== '' && $oldPath !== $storedRelativePath && Storage::disk('local')->exists($oldPath)) {
                        Storage::disk('local')->delete($oldPath);
                    }

                    continue;
                }
            }

            OperatorDocument::create([
                'user_id' => $operator->id,
                'app_id' => $applicationId,
                'name' => $documentDisplayName,
                'filename' => $safeFileName,
                'path' => $storedRelativePath,
                'size' => $formattedFileSize,
                'type' => 'PDF',
            ]);
        }
    }

    public function showForgotPassword(Request $request)
    {
        if ($request->session()->has('user')) {
            $loggedInUser = self::currentUser();
            if ($loggedInUser && $loggedInUser->hasRoleAbility($loggedInUser->role)) {
                return redirect(self::homeFor($loggedInUser->role));
            }
            self::clearPortalSession($request);
        }

        return view('auth.forgot-password', [
            'supportContact' => Setting::where('key', 'support_contact')->value('value') ?: 'support@sursea.example',
        ]);
    }

    public function sendResetLink(Request $request)
    {
        $request->merge([
            'username' => trim((string) $request->input('username')),
            'email' => trim((string) $request->input('email')),
            'contact' => self::normalizePhoneNumber($request->input('contact')),
        ]);

        $formData = $request->validate([
            'username' => ['required', 'string', 'max:100'],
            'email' => ['required', 'email', 'max:100'],
            'contact' => ['required', 'string', 'max:20', 'regex:'.self::PH_PHONE_REGEX],
        ], array_merge(self::phPhoneMessages(['contact']), [
            'username.required' => 'Please enter your registered username.',
            'email.required' => 'Please enter your registered email address.',
        ]));

        $user = User::whereRaw('LOWER(email) = ?', [strtolower($formData['email'])])
            ->whereRaw('LOWER(username) = ?', [strtolower($formData['username'])])
            ->first();

        if (! $user || $user->role === 'admin') {
            return back()
                ->withErrors(['recovery' => 'We could not verify an account matching that username, email, and mobile number.'])
                ->withInput($request->only('username', 'email', 'contact', '_form'));
        }

        $storedContact = self::canonicalizePhoneNumber((string) $user->contact);
        $enteredContact = self::canonicalizePhoneNumber((string) $formData['contact']);

        if ($storedContact === '') {
            return back()
                ->withErrors(['recovery' => 'This account has no registered mobile number on file. Please ask an administrator to reset your password.'])
                ->withInput($request->only('username', 'email', 'contact', '_form'));
        }

        if ($storedContact !== $enteredContact) {
            return back()
                ->withErrors(['recovery' => 'We could not verify an account matching that username, email, and mobile number.'])
                ->withInput($request->only('username', 'email', 'contact', '_form'));
        }

        $plainToken = Str::random(64);
        $normalizedEmail = strtolower(trim((string) $user->email));

        PasswordResetToken::updateOrCreate(
            ['email' => $normalizedEmail],
            ['token' => Hash::make($plainToken), 'created_at' => now()]
        );

        $resetUrl = route('password.reset', ['token' => $plainToken, 'email' => $user->email]);
        try {
            Mail::raw(
                "Hello {$user->name},\n\nUse the link below to reset your SURSEA account password (expires in 60 minutes):\n{$resetUrl}\n\nIf you did not request this, you can safely ignore this message.",
                function ($message) use ($user): void {
                    $message->to($user->email)->subject('SURSEA Password Reset Link');
                }
            );
        } catch (Throwable $exception) {
            // Continue so local environments without SMTP can still complete verified recovery.
        }

        return redirect()
            ->route('password.reset', ['token' => $plainToken, 'email' => $user->email])
            ->with('status', 'Account verified! Please enter your new password below.');
    }

    public function showResetPassword(Request $request, string $token)
    {
        $email = trim((string) $request->query('email', ''));
        $record = $this->findValidResetToken($email, $token);

        if (! $record) {
            return redirect()
                ->route('password.request')
                ->withErrors(['recovery' => 'This password reset link is invalid or has expired. Please verify your account again.']);
        }

        return view('auth.reset-password', [
            'token' => $token,
            'email' => $email,
        ]);
    }

    public function resetPassword(Request $request)
    {
        $request->merge([
            'email' => trim((string) $request->input('email')),
        ]);

        $formData = $request->validate([
            'token' => ['required', 'string'],
            'email' => ['required', 'email', 'max:100'],
            'password' => ['required', 'string', 'min:6', 'confirmed'],
        ]);

        $normalizedEmail = strtolower($formData['email']);
        $record = $this->findValidResetToken($normalizedEmail, $formData['token'], true);

        if (! $record) {
            return redirect()
                ->route('password.request')
                ->withErrors(['recovery' => 'This password reset link is invalid or has expired. Please verify your account again.']);
        }

        $user = User::whereRaw('LOWER(email) = ?', [$normalizedEmail])
            ->whereIn('role', ['passenger', 'operator'])
            ->first();

        if (! $user) {
            $record->delete();

            return redirect()
                ->route('password.request')
                ->withErrors(['recovery' => 'No eligible Passenger or Operator account could be found for that email address.']);
        }

        $user->password = Hash::make($formData['password']);
        $user->save();
        $user->tokens()->delete();
        $record->delete();

        $loginRole = $user->role === 'operator' ? 'operator' : 'passenger';

        return redirect()
            ->route('login', ['role' => $loginRole])
            ->with('status', 'Your password has been reset. You can now log in with your new password.');
    }

    private function findValidResetToken(string $email, string $plainToken, bool $deleteIfExpired = false): ?PasswordResetToken
    {
        $normalizedEmail = strtolower(trim($email));
        if ($normalizedEmail === '' || trim($plainToken) === '') {
            return null;
        }

        $record = PasswordResetToken::where('email', $normalizedEmail)->first();
        if (! $record || ! Hash::check($plainToken, (string) $record->token)) {
            return null;
        }

        $expireMinutes = max(1, (int) config('auth.passwords.users.expire', 60));
        if (! $record->created_at || $record->created_at->copy()->addMinutes($expireMinutes)->isPast()) {
            if ($deleteIfExpired) {
                $record->delete();
            }

            return null;
        }

        return $record;
    }
}
