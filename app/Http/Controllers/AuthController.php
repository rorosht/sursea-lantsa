<?php

namespace App\Http\Controllers;

use App\Http\Requests\LoginRequest;
use App\Http\Requests\RegisterRequest;
use App\Models\OperatorDocument;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;

class AuthController extends Controller
{
    public function showLogin(Request $request)
    {
        if ($request->session()->has('user')) {
            $loggedInUser = $request->session()->get('user');
            return redirect(self::homeFor($loggedInUser['role']));
        }

        return view('auth.login');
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
            $applicationStatus = $account['application_status'] ?? (! empty($account['approved']) ? 'Approved' : 'Pending');

            if ($applicationStatus === 'Rejected') {
                $errorMessage = 'Your operator account application has been rejected by the administrator.';
                if (! empty($account['decision_note'])) {
                    $errorMessage .= ' Reason: '.$account['decision_note'];
                }

                return back()
                    ->withErrors(['username' => $errorMessage])
                    ->withInput($request->only('username', 'role'));
            }

            if ($applicationStatus === 'Needs info') {
                $errorMessage = 'Your operator application requires additional information before approval.';
                if (! empty($account['decision_note'])) {
                    $errorMessage .= ' Note: '.$account['decision_note'];
                }

                return back()
                    ->withErrors(['username' => $errorMessage])
                    ->withInput($request->only('username', 'role'));
            }

            if (empty($account['approved'])) {
                return back()
                    ->withErrors(['username' => 'Your operator account is still waiting for admin approval.'])
                    ->withInput($request->only('username', 'role'));
            }
        }

        $user = isset($account['id']) ? User::find($account['id']) : null;
        if ($user) {
            $user->tokens()->delete();
            $issuedToken = $user->createToken('sursea-'.$user->role, $user->sanctumAbilities());
            $user->withAccessToken($issuedToken->accessToken);
            $account = self::userToArray($user);
            $account['sanctum_token'] = $issuedToken->plainTextToken;
            $account['sanctum_token_id'] = $issuedToken->accessToken->id;
            $account['sanctum_abilities'] = $user->sanctumAbilities();
        }

        $request->session()->regenerate();
        $request->session()->put('user', $account);

        return redirect()->intended(self::homeFor($account['role']));
    }

    public function showRegister(Request $request)
    {
        if ($request->session()->has('user')) {
            $loggedInUser = $request->session()->get('user');
            return redirect(self::homeFor($loggedInUser['role']));
        }

        return view('auth.register');
    }

    public function register(RegisterRequest $request)
    {
        $formData = $request->validated();

        if (self::accountExists($formData['username'], $formData['email'])) {
            return back()
                ->withErrors(['username' => 'That username or email is already used.'])
                ->withInput($request->except('password', 'password_confirmation'));
        }

        $isOperator = ($formData['role'] === 'operator');
        $applicationId = null;

        if ($isOperator) {
            $nextOperatorNumber = User::where('role', 'operator')->count() + 1;
            do {
                $applicationId = sprintf('OP-2026-%03d', $nextOperatorNumber++);
            } while (User::where('app_id', $applicationId)->exists());
        }

        $newUser = User::create([
            'username' => $formData['username'],
            'name' => $formData['username'],
            'email' => $formData['email'],
            'password' => Hash::make($formData['password']),
            'role' => $formData['role'],
            'contact' => $formData['contact'],
            'address' => 'Surigao City, Surigao del Norte',
            'business' => $isOperator ? $formData['business'] : null,
            'lantsa' => $isOperator ? $formData['lantsa'] : null,
            'service' => 'Passenger & Cargo',
            'seats' => 40,
            'route' => 'Pending route assignment',
            'app_id' => $applicationId,
            'approved' => ! $isOperator,
            'application_status' => $isOperator ? 'Pending' : 'Approved',
        ]);

        if ($isOperator) {
            $uploadedFiles = array_filter((array) $request->file('documents', []));
            if (! empty($uploadedFiles)) {
                $relativeFolder = 'operator-documents/'.$applicationId;
                $fileCounter = 1;

                foreach ($uploadedFiles as $requirementKey => $uploadedFile) {
                    $originalFileName = $uploadedFile->getClientOriginalName();
                    $requirementLabel = self::OPERATOR_DOCUMENT_REQUIREMENTS[$requirementKey] ?? null;
                    $documentDisplayName = $requirementLabel ?: $originalFileName;

                    $fileSizeInBytes = (int) $uploadedFile->getSize();
                    $formattedFileSize = $fileSizeInBytes >= 1048576
                        ? number_format($fileSizeInBytes / 1048576, 2).' MB'
                        : max(1, (int) round($fileSizeInBytes / 1024)).' KB';

                    $prefix = $requirementLabel ? $requirementKey : (string) $fileCounter;
                    $safeFileName = $prefix.'-'.preg_replace('/[^A-Za-z0-9._-]/', '_', $originalFileName);
                    if (! str_ends_with(strtolower($safeFileName), '.pdf')) {
                        $safeFileName .= '.pdf';
                    }
                    $fileCounter++;

                    $storedRelativePath = Storage::disk('local')->putFileAs($relativeFolder, $uploadedFile, $safeFileName);

                    OperatorDocument::create([
                        'user_id' => $newUser->id,
                        'app_id' => $applicationId,
                        'name' => $documentDisplayName,
                        'filename' => $safeFileName,
                        'path' => $storedRelativePath ?: ($relativeFolder.'/'.$safeFileName),
                        'size' => $formattedFileSize,
                        'type' => 'PDF',
                    ]);
                }
            }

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
        $user?->tokens()->delete();

        $request->session()->forget('user');
        $request->session()->regenerate();

        return redirect()->route('home');
    }
}
