<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\ChangePasswordRequest;
use App\Http\Requests\Auth\LoginRequest;
use App\Http\Requests\Auth\RegisterRequest;
use App\Http\Requests\Auth\UpdateProfileRequest;
use App\Services\AuthService;
use App\Services\WaitlistService;
use Illuminate\Http\Request;

class AuthController extends Controller
{
    public function __construct(
        private readonly AuthService $authService,
        private readonly WaitlistService $waitlistService,
    ) {}

    /**
     * Public registration joins the waitlist only: no user, household
     * or token is created until a platform admin approves.
     */
    public function register(RegisterRequest $request)
    {
        return response()->json($this->waitlistService->join($request->validated()), 202);
    }

    public function login(LoginRequest $request)
    {
        $payload = $this->authService->login((string) $request->username, (string) $request->password);

        return response()->json($payload);
    }

    public function forgotPassword(Request $request) { $d=$request->validate(['email'=>'required|email|max:255']); return response()->json($this->authService->forgotPassword($d['email'])); }
    public function resetPassword(Request $request) { $d=$request->validate(['email'=>'required|email|max:255','token'=>'required|string','password'=>'required|string|min:12|confirmed']); return response()->json($this->authService->resetPassword($d['email'],$d['token'],$d['password'])); }
    public function logout(Request $request)
    {
        $this->authService->logout($request->user());

        return response()->json([
            'message' => 'Sikeres kijelentkezés.',
        ]);
    }

    public function me(Request $request)
    {
        return response()->json($this->authService->me($request->user()));
    }

    public function update(UpdateProfileRequest $request)
    {
        return response()->json($this->authService->updateProfile($request->user(), $request));
    }

    public function changePassword(ChangePasswordRequest $request)
    {
        return response()->json($this->authService->changePassword($request->user(), (string) $request->current_password, (string) $request->password));
    }
}
