<?php

namespace App\Http\Controllers;

use App\Exceptions\EasyEBillingVerificationRequiredException;
use App\Models\User;
use App\Services\EasyEBillingService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rules\Password;

class AuthController extends Controller
{
    /**
     * Public Registration (Disabled - Admin only)
     */
    public function register(Request $request)
    {
        return response()->json([
            'message' => 'Public registration is disabled. Only administrators can add new users.',
        ], 403);
    }

    /**
     * Authenticate user & issue token
     */
    public function login(Request $request)
    {
        $fields = $request->validate([
            'email' => 'required|string|email',
            'password' => 'required|string',
        ]);

        if (!Auth::attempt($fields)) {
            return response()->json([
                'message' => 'Invalid credentials provided.',
            ], 401);
        }

        $user = User::where('email', $fields['email'])->firstOrFail();
        $token = $user->createToken('auth_token')->plainTextToken;

        return response()->json([
            'message' => 'Login successful',
            'user' => $user,
            'token' => $token,
        ], 200);
    }

    /**
     * Revoke current token / Logout
     */
    public function logout(Request $request)
    {
        $request->user()->currentAccessToken()->delete();

        return response()->json([
            'message' => 'Logged out successfully',
        ], 200);
    }

    /**
     * Fetch current user details
     */
    public function me(Request $request)
    {
        return response()->json([
            'user' => $request->user(),
        ], 200);
    }

    /**
     * Update Profile Info (name, email)
     */
    public function updateProfile(Request $request)
    {
        $user = $request->user();

        $fields = $request->validate([
            'name' => 'required|string|max:255',
            'email' => 'required|string|email|max:255|unique:users,email,' . $user->id,
        ]);

        $user->update($fields);

        return response()->json([
            'message' => 'Profile updated successfully!',
            'user' => $user->fresh(),
        ], 200);
    }

    /**
     * Change Password
     */
    public function changePassword(Request $request)
    {
        $user = $request->user();

        $request->validate([
            'current_password' => 'required|string',
            'password' => ['required', 'confirmed', Password::defaults()],
        ]);

        if (!Hash::check($request->input('current_password'), $user->password)) {
            return response()->json([
                'message' => 'Current password does not match our records.',
            ], 422);
        }

        $user->update([
            'password' => Hash::make($request->input('password')),
        ]);

        return response()->json([
            'message' => 'Password changed successfully!',
        ], 200);
    }

    /**
     * List all users (Admin only)
     */
    public function getAllUsers(Request $request)
    {
        $user = $request->user();
        if (!$user->isAdmin()) {
            return response()->json(['message' => 'Unauthorized action.'], 403);
        }

        $users = User::select('id', 'name', 'email', 'role', 'created_at')
            ->withCount('processedFiles')
            ->orderBy('id', 'asc')
            ->get();

        return response()->json([
            'users' => $users,
        ], 200);
    }

    /**
     * Update a user's role (Admin only)
     */
    public function updateUserRole(Request $request, $id)
    {
        $user = $request->user();
        if (!$user->isAdmin()) {
            return response()->json(['message' => 'Unauthorized action.'], 403);
        }

        $request->validate([
            'role' => 'required|string|in:admin,user,authority',
        ]);

        $targetUser = User::findOrFail($id);

        $targetUser->update([
            'role' => $request->input('role'),
        ]);

        return response()->json([
            'message' => "Role for {$targetUser->name} updated to '{$targetUser->role}' successfully!",
            'user' => $targetUser,
        ], 200);
    }

    /**
     * Create a new user (Admin only)
     */
    public function createUser(Request $request)
    {
        $user = $request->user();
        if (!$user->isAdmin()) {
            return response()->json(['message' => 'Unauthorized action.'], 403);
        }

        $fields = $request->validate([
            'name' => 'required|string|max:255',
            'email' => 'required|string|email|max:255|unique:users,email',
            'password' => ['required', 'string', 'min:6'],
            'role' => 'required|string|in:admin,user,authority',
        ]);

        $newUser = User::create([
            'name' => trim($fields['name']),
            'email' => trim($fields['email']),
            'password' => Hash::make($fields['password']),
            'role' => $fields['role'] ?? 'user',
        ]);

        return response()->json([
            'message' => "User '{$newUser->name}' created successfully!",
            'user' => $newUser,
        ], 201);
    }

    /**
     * Delete a user (Admin only)
     */
    public function deleteUser(Request $request, $id)
    {
        $user = $request->user();
        if (!$user->isAdmin()) {
            return response()->json(['message' => 'Unauthorized action.'], 403);
        }

        if ((int)$id === (int)$user->id) {
            return response()->json(['message' => 'You cannot delete your own admin account.'], 422);
        }

        $targetUser = User::findOrFail($id);
        $targetUser->delete();

        return response()->json([
            'message' => "User '{$targetUser->name}' removed successfully!",
        ], 200);
    }

    /**
     * Build safe EasyEBilling configuration payload (never exposes raw password).
     */
    protected function buildEasyebillingConfigPayload(User $user, EasyEBillingService $billingService): array
    {
        $billingService->resetCredentialsOverride();
        $effectiveMeta = $billingService->getCredentialMeta();
        $defaultUrl = rtrim((string)config('services.easyebilling.url', 'https://catv.easyebilling.com'), '/');

        return [
            'profile' => [
                'url' => $user->easyebilling_url ?: $defaultUrl,
                'email' => $user->easyebilling_email ?? '',
                'has_password' => !empty($user->getDecryptedEasyebillingPassword()),
                'is_configured' => $user->hasEasyebillingCredentials(),
                'is_default' => (bool)$user->easyebilling_is_default,
            ],
            'effective' => [
                'url' => $effectiveMeta['url'] ?? $defaultUrl,
                'email' => $effectiveMeta['email'] ?? '',
                'source' => $effectiveMeta['source'] ?? 'env',
            ],
        ];
    }

    /**
     * Get the authenticated user's EasyEBilling profile integration settings.
     */
    public function getEasyebillingSettings(Request $request, EasyEBillingService $billingService)
    {
        $user = $request->user();

        return response()->json([
            'success' => true,
            'config' => $this->buildEasyebillingConfigPayload($user, $billingService),
        ], 200);
    }

    /**
     * Save & verify the authenticated user's EasyEBilling credentials permanently in DB.
     */
    public function updateEasyebillingSettings(Request $request, EasyEBillingService $billingService)
    {
        $user = $request->user();

        $fields = $request->validate([
            'url' => 'required|url|max:255',
            'email' => 'required|string|email|max:255',
            'password' => 'nullable|string|max:255',
            'use_as_default' => 'nullable|boolean',
        ]);

        $newPassword = $fields['password'] ?? null;
        $existingPassword = $user->getDecryptedEasyebillingPassword();

        if (empty($newPassword) && empty($existingPassword)) {
            return response()->json([
                'success' => false,
                'message' => 'EasyEBilling password is required when configuring credentials for the first time.',
            ], 422);
        }

        // Clear any existing cached session for old credentials before updating
        $billingService->resetCredentialsOverride();
        $billingService->clearSession(true);

        $user->easyebilling_url = rtrim(trim($fields['url']), '/');
        $user->easyebilling_email = trim($fields['email']);
        if (!empty($newPassword)) {
            $user->easyebilling_password = $newPassword;
        }

        if ($user->isAdmin() && $request->has('use_as_default')) {
            $useAsDefault = $request->boolean('use_as_default');
            if ($useAsDefault) {
                User::where('id', '!=', $user->id)->update(['easyebilling_is_default' => false]);
            }
            $user->easyebilling_is_default = $useAsDefault;
        }

        $user->save();
        $user = $user->fresh();

        // Update authenticated user instance and verify live login
        Auth::setUser($user);
        $billingService->resetCredentialsOverride();

        $verified = false;
        $verificationRequired = false;
        $verificationInfo = null;
        $verificationMessage = '';

        try {
            $billingService->login(true);
            $verified = true;
            $verificationMessage = 'Credentials saved and EasyEBilling login verified successfully!';
        } catch (EasyEBillingVerificationRequiredException $e) {
            $verified = false;
            $verificationRequired = true;
            $verificationInfo = $e->getVerificationInfo();
            $verificationMessage = 'Credentials saved! ' . $e->getMessage();
        } catch (\Throwable $e) {
            $verified = false;
            $verificationMessage = 'Credentials saved, but EasyEBilling login verification failed: ' . $e->getMessage();
        }

        return response()->json([
            'success' => true,
            'verified' => $verified,
            'verification_required' => $verificationRequired,
            'verification' => $verificationInfo,
            'message' => $verificationMessage,
            'config' => $this->buildEasyebillingConfigPayload($user, $billingService),
        ], 200);
    }

    /**
     * Test EasyEBilling credentials without persisting changes.
     */
    public function testEasyebillingSettings(Request $request, EasyEBillingService $billingService)
    {
        $user = $request->user();

        $fields = $request->validate([
            'url' => 'nullable|url|max:255',
            'email' => 'required|string|email|max:255',
            'password' => 'nullable|string|max:255',
        ]);

        $url = !empty($fields['url'])
            ? rtrim(trim($fields['url']), '/')
            : ($user->easyebilling_url ?: rtrim((string)config('services.easyebilling.url', 'https://catv.easyebilling.com'), '/'));
        $email = trim($fields['email']);
        $password = !empty($fields['password']) ? $fields['password'] : $user->getDecryptedEasyebillingPassword();

        if (empty($password)) {
            return response()->json([
                'success' => false,
                'message' => 'Please enter your EasyEBilling password to test the connection.',
            ], 422);
        }

        try {
            $billingService->withCredentials($url, $email, $password, 'test')->login(true);
            return response()->json([
                'success' => true,
                'verified' => true,
                'verification_required' => false,
                'message' => "Connection verified! Logged in to {$url} as {$email}.",
            ], 200);
        } catch (EasyEBillingVerificationRequiredException $e) {
            return response()->json([
                'success' => false,
                'verified' => false,
                'verification_required' => true,
                'verification' => $e->getVerificationInfo(),
                'message' => $e->getMessage(),
            ], 428);
        } catch (\Throwable $e) {
            return response()->json([
                'success' => false,
                'verified' => false,
                'verification_required' => false,
                'message' => $e->getMessage(),
            ], 422);
        } finally {
            $billingService->resetCredentialsOverride();
        }
    }

    /**
     * Check current EasyEBilling /account-security OTP verification state.
     */
    public function getEasyebillingVerificationStatus(Request $request, EasyEBillingService $billingService)
    {
        try {
            $state = $billingService->getAccountSecurityState();
            return response()->json(array_merge(['success' => true], $state), 200);
        } catch (EasyEBillingVerificationRequiredException $e) {
            return response()->json([
                'success' => true,
                'verified' => false,
                'verification_required' => true,
                'verification' => $e->getVerificationInfo(),
                'message' => $e->getMessage(),
            ], 200);
        } catch (\Throwable $e) {
            return response()->json([
                'success' => false,
                'verified' => false,
                'verification_required' => false,
                'message' => $e->getMessage(),
            ], 422);
        }
    }

    /**
     * Request EasyEBilling to send an OTP verification code (SMS / Email).
     */
    public function sendEasyebillingOtp(Request $request, EasyEBillingService $billingService)
    {
        $fields = $request->validate([
            'channel' => 'nullable|string|in:sms,email',
        ]);

        try {
            $res = $billingService->sendAccountSecurityOtp($fields['channel'] ?? 'sms');
            return response()->json($res, !empty($res['success']) ? 200 : 422);
        } catch (\Throwable $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], 422);
        }
    }

    /**
     * Submit OTP verification code to EasyEBilling and persist trusted-device cookies.
     */
    public function verifyEasyebillingOtp(Request $request, EasyEBillingService $billingService)
    {
        $fields = $request->validate([
            'code' => 'required|string|max:20',
            'trust_device' => 'nullable|boolean',
        ]);

        try {
            $res = $billingService->verifyAccountSecurityOtp(
                $fields['code'],
                $request->boolean('trust_device', true)
            );
            return response()->json($res, !empty($res['success']) ? 200 : 422);
        } catch (\Throwable $e) {
            return response()->json([
                'success' => false,
                'verified' => false,
                'message' => $e->getMessage(),
            ], 422);
        }
    }

    /**
     * Clear personal EasyEBilling credentials from the authenticated user's profile.
     */
    public function deleteEasyebillingSettings(Request $request, EasyEBillingService $billingService)
    {
        $user = $request->user();

        $billingService->resetCredentialsOverride();
        $billingService->clearSession(true);

        $user->easyebilling_url = null;
        $user->easyebilling_email = null;
        $user->easyebilling_password = null;
        $user->easyebilling_is_default = false;
        $user->save();

        $user = $user->fresh();
        Auth::setUser($user);

        return response()->json([
            'success' => true,
            'message' => 'Personal EasyEBilling credentials removed. Falling back to workspace default / .env.',
            'config' => $this->buildEasyebillingConfigPayload($user, $billingService),
        ], 200);
    }
}
