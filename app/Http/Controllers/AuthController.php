<?php

namespace App\Http\Controllers;

use App\Http\Requests\LoginRequest;
use App\Http\Requests\RegisterRequest;
use App\Models\OperatorDocument;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Throwable;

class AuthController extends Controller
{
    public function showLogin(Request $request)
    {
        if ($request->session()->has('user')) {
            $loggedInUser = self::currentUser();
            if ($loggedInUser && $loggedInUser->hasRoleAbility($loggedInUser->role)) {
                return redirect(self::homeFor($loggedInUser->role));
            }
            self::clearPortalSession($request);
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
                    $relativeFolder = 'operator-documents/'.$applicationId;
                    $fileCounter = 1;

                    foreach ($uploadedFiles as $requirementKey => $uploadedFile) {
                        $originalFileName = $uploadedFile->getClientOriginalName();
                        $requirementLabel = null;
                        if (isset(self::OPERATOR_DOCUMENT_REQUIREMENTS[$requirementKey])) {
                            $requirementLabel = self::OPERATOR_DOCUMENT_REQUIREMENTS[$requirementKey];
                        }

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
                            $sizeInKb = (int) round($fileSizeInBytes / 1024);
                            if ($sizeInKb < 1) {
                                $sizeInKb = 1;
                            }
                            $formattedFileSize = $sizeInKb.' KB';
                        }

                        $sanitizedOriginalName = '';
                        $nameLength = strlen($originalFileName);
                        for ($i = 0; $i < $nameLength; $i++) {
                            $ch = $originalFileName[$i];
                            $isLetter = ($ch >= 'a' && $ch <= 'z') || ($ch >= 'A' && $ch <= 'Z');
                            $isDigit = ($ch >= '0' && $ch <= '9');
                            $isAllowedSymbol = ($ch === '.' || $ch === '_' || $ch === '-');
                            if ($isLetter || $isDigit || $isAllowedSymbol) {
                                $sanitizedOriginalName .= $ch;
                            } else {
                                $sanitizedOriginalName .= '_';
                            }
                        }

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

                        OperatorDocument::create([
                            'user_id' => $newUser->id,
                            'app_id' => $applicationId,
                            'name' => $documentDisplayName,
                            'filename' => $safeFileName,
                            'path' => $storedRelativePath,
                            'size' => $formattedFileSize,
                            'type' => 'PDF',
                        ]);
                    }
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
}
