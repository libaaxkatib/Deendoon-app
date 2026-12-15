<?php

namespace App\Http\Controllers;

use App\Enums\AuditAction;
use App\Exceptions\InvalidGoogleTokenException;
use App\Http\Requests\ChangePasswordRequest;
use App\Http\Requests\CloseAccountRequest;
use App\Http\Requests\ForgotPasswordRequest;
use App\Http\Requests\GoogleLoginRequest;
use App\Http\Requests\GoogleRegisterRequest;
use App\Http\Requests\LoginRequest;
use App\Http\Requests\RegisterRequest;
use App\Http\Requests\ResetPasswordRequest;
use App\Http\Resources\UserResource;
use App\Models\Tenant;
use App\Models\User;
use App\Services\AccountClosureService;
use App\Services\AuditLogService;
use App\Services\CustomerReadOnlyService;
use App\Services\GoogleIdTokenVerifier;
use App\Services\MessageTemplateService;
use App\Services\PasswordResetService;
use App\Services\ReferenceDataService;
use App\Services\SecurityEventLogger;
use App\Services\SubscriptionService;
use App\Traits\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Hash;

/**
 * Phase 14 — Production Readiness: login()/logout() now write the
 * `login`/`logout` audit_log rows 08_Security_and_RBAC.md §13 already
 * describes as covered ("the approved event catalog... already includes
 * both authentication events") — both values existed in the CHECK
 * constraint and AuditAction enum since Module 1/10, but nothing wrote
 * them (flagged as a known gap in docs/Domain_Events.md since Module 10).
 * No new action type, column, or business rule — only closing an
 * already-approved, already-flagged gap.
 *
 * Sprint 1.1 — Password Recovery (FR-004): forgotPassword()/resetPassword()
 * delegate entirely to PasswordResetService; see that class's docblock
 * for the security properties (hashing, expiry, single-use, enumeration
 * safety). Both responses are deliberately generic/identical regardless
 * of whether the submitted email exists.
 */
class AuthController extends Controller
{
    use ApiResponse;

    public function __construct(
        private readonly AuditLogService $auditLog,
        private readonly PasswordResetService $passwordReset,
        private readonly SecurityEventLogger $securityLog,
        private readonly MessageTemplateService $messageTemplates,
        private readonly SubscriptionService $subscriptions,
        private readonly CustomerReadOnlyService $customerReadOnly,
        private readonly ReferenceDataService $referenceData,
        private readonly AccountClosureService $accountClosure,
        private readonly GoogleIdTokenVerifier $googleTokenVerifier,
    ) {}

    /**
     * Version 1 authentication model (RBAC Architecture Amendment,
     * Product Owner Decision, 2026-07-30): registration creates a new
     * Tenant and its single Business Owner account (role `admin`)
     * together — the only account-creation path for the Customer Mobile
     * App. Wrapped in a transaction since it writes several related rows
     * (default message templates, automatic Trial provisioning — Phase
     * 3.5 — plus the tenant and user themselves).
     */
    public function register(RegisterRequest $request): JsonResponse
    {
        $user = DB::transaction(function () use ($request) {
            $tenant = Tenant::create([
                'business_name' => $request->validated('business_name'),
            ]);

            // Backend Completion Audit (Phase 1): provision the approved
            // default reminder templates (all 18, in both channels: 36 rows)
            // for every new tenant, closing the gap where only tenants
            // seeded before this fix had them. This is the path every new
            // tenant takes, in production too; it does not depend on the
            // seeder, which is skipped in production.
            $this->messageTemplates->provisionDefaults($tenant);

            // Professional Collection Reference Data fix: provision the
            // approved default Reason for Transfer / Requested Service
            // options for every new tenant — same rationale as message
            // templates above (Reference Data is otherwise
            // Business-Owner-configured with no default, so a brand new
            // tenant's Professional Collection submission form would
            // otherwise show two empty option lists).
            $this->referenceData->provisionDefaults($tenant);

            $user = new User([
                'name' => $request->validated('name'),
                'email' => $request->validated('email'),
                'phone' => $request->validated('phone'),
                'password' => $request->validated('password'),
            ]);
            $user->tenant_id = $tenant->id;
            $user->save();
            $user->assignRole('admin');

            // Backend Completion Roadmap (Phase 3.5): every new tenant
            // automatically starts on the Trial plan — the Free Plan
            // fallback is only for tenants that genuinely have no
            // subscription record, not the normal path for a new one.
            // $user must exist first (Phase 4.5: provisionTrial() now
            // requires an actor to audit against).
            $this->subscriptions->provisionTrial($tenant, $user);

            // Backend Completion Roadmap (Phase 4.1): every subscription
            // change must trigger recalculation — a no-op here (0
            // customers yet) but keeps the rule uniformly true rather
            // than special-cased for "brand new tenant."
            $this->customerReadOnly->recalculate($tenant, $user);

            $this->auditLog->record(AuditAction::Created, 'user', (string) $user->id, $user);

            return $user->fresh();
        });

        $token = $user->createToken('auth_token')->plainTextToken;

        return $this->successResponse([
            'user' => new UserResource($user),
            'token' => $token,
        ], 'Registration successful', 201);
    }

    public function login(LoginRequest $request): JsonResponse
    {
        $user = User::where('email', $request->validated('email'))->first();

        // Mobile Fix #22: a Google-only account (no password ever set) has
        // a null `password` column — Hash::check() requires a string, so
        // this must short-circuit before it rather than let a Google-only
        // user's email hit Hash::check(..., null). Same generic response
        // and security-log entry as any other failed password attempt —
        // does not reveal that the account exists via Google only.
        if (! $user || $user->password === null || ! Hash::check($request->validated('password'), $user->password)) {
            $this->securityLog->loginFailed($request->validated('email'), $request->ip());

            return $this->errorResponse('User or password is incorrect.', null, 401);
        }

        $token = $user->createToken('auth_token')->plainTextToken;

        $this->auditLog->record(AuditAction::Login, 'user', (string) $user->id, $user);

        return $this->successResponse([
            'user' => new UserResource($user),
            'token' => $token,
        ], 'Login successful');
    }

    public function logout(Request $request): JsonResponse
    {
        $user = $request->user();
        $user->currentAccessToken()->delete();

        $this->auditLog->record(AuditAction::Logout, 'user', (string) $user->id, $user);

        return $this->successResponse(null, 'Logout successful');
    }

    /**
     * Sprint 1 — Backend Foundation (Backend v2.1). Rotates the caller's
     * current Sanctum token for a new one, letting a client stay signed in
     * past the sliding idle window (EnsureTokenIsNotIdle) without asking
     * the user to re-enter credentials. Deliberately reuses the exact
     * token-issuance mechanism and response shape already used by
     * login()/register() (a plain-text token plus the UserResource) rather
     * than introducing a distinct refresh-token type or renaming those
     * endpoints' existing `token` field — Sanctum has no separate
     * refresh-token concept, and this project's approved authentication
     * model is a single bearer token, not an access/refresh pair.
     */
    public function refresh(Request $request): JsonResponse
    {
        $user = $request->user();

        $request->user()->currentAccessToken()->delete();

        $token = $user->createToken('auth_token')->plainTextToken;

        return $this->successResponse([
            'user' => new UserResource($user),
            'token' => $token,
        ], 'Token refreshed successfully');
    }

    /**
     * FR-006 — Role Resolution. Version 1 authentication model (RBAC
     * Architecture Amendment, Product Owner Decision, 2026-07-30): exactly
     * two account types exist, so this returns a single resolved role
     * (`admin` for the Business Owner, `deendoon_platform_administrator`
     * for the Platform Administrator) — no permission array, no
     * multi-role support, per that decision's explicit instruction.
     */
    public function me(Request $request): JsonResponse
    {
        $user = $request->user();

        return $this->successResponse([
            'id' => $user->id,
            'name' => $user->name,
            'email' => $user->email,
            'role' => $user->roles()->value('name'),
        ]);
    }

    /**
     * FR-004. Always returns the same response whether or not the email
     * belongs to an account — PasswordResetService silently no-ops for an
     * unknown (or deactivated/archived) email rather than signaling that
     * back to the caller.
     */
    public function forgotPassword(ForgotPasswordRequest $request): JsonResponse
    {
        $this->passwordReset->requestReset($request->validated('email'));

        return $this->successResponse(
            null,
            'If an account with that email exists, a password reset link has been sent.',
        );
    }

    /**
     * FR-004. A single generic failure message covers every rejection
     * reason (no token on file, expired, wrong token, unknown email) —
     * distinguishing them in the response would itself leak information
     * an attacker could use to enumerate accounts or probe tokens.
     */
    public function resetPassword(ResetPasswordRequest $request): JsonResponse
    {
        $success = $this->passwordReset->reset(
            $request->validated('email'),
            $request->validated('token'),
            $request->validated('password'),
        );

        if (! $success) {
            return $this->errorResponse('This password reset token is invalid or has expired.', null, 422);
        }

        return $this->successResponse(null, 'Password reset successfully');
    }

    /**
     * FR-005 — Change Password. The authenticated counterpart to
     * forgotPassword()/resetPassword() (FR-004): proves ownership via the
     * caller's current password instead of a mailed token. Delegates to
     * PasswordResetService for the actual verify/hash/revoke/audit steps,
     * exactly as resetPassword() does.
     */
    public function changePassword(ChangePasswordRequest $request): JsonResponse
    {
        $success = $this->passwordReset->changePassword(
            $request->user(),
            $request->validated('current_password'),
            $request->validated('password'),
        );

        if (! $success) {
            return $this->errorResponse('The current password is incorrect.', null, 422);
        }

        return $this->successResponse(null, 'Password changed successfully');
    }

    /**
     * Mobile Play Store Readiness (Fix #3, Part B) — self-service "Close
     * Account". Business-Owner-only (`admin-only`, the same Gate
     * `AdminSettingsController` already uses) — the Deendoon Platform
     * Administrator must never be able to archive the one Platform
     * Administrator account this way. There is no target-user parameter
     * on this route at all (`$request->user()` only), so this can
     * structurally never affect another user or tenant.
     */
    public function closeAccount(CloseAccountRequest $request): JsonResponse
    {
        Gate::authorize('admin-only');

        $success = $this->accountClosure->close($request->user(), $request->validated('password'));

        if (! $success) {
            return $this->errorResponse('The current password is incorrect.', null, 422);
        }

        return $this->successResponse(null, 'Account closed successfully');
    }

    /**
     * Mobile Fix #22 — Google Login, existing-identity path. The token is
     * verified entirely server-side ({@see GoogleIdTokenVerifier}) — never
     * trusts a client-supplied email/name as identity. Three outcomes:
     *
     * 1. `google_id` already matches a user — log them in exactly like
     *    login(), just skipping the password check (Google already proved
     *    identity).
     * 2. No `google_id` match, but the verified email belongs to an
     *    existing password account — refuse (409), deliberately WITHOUT
     *    authenticating or silently attaching the Google identity. Emails
     *    are a global-unique column here, not tenant-scoped, so this is a
     *    real, expected case, not an edge case — auto-linking on email
     *    match alone would let anyone controlling a Google account with a
     *    matching email take over an existing Deendoon account.
     * 3. No match at all — this is a genuinely new signup, but creating
     *    the required Tenant needs a `business_name` a Google identity
     *    never supplies. Returns the verified (never client-supplied)
     *    email/name so the app can collect a business name and complete
     *    registration via googleRegister() — not an error, `success: true`.
     */
    public function googleLogin(GoogleLoginRequest $request): JsonResponse
    {
        try {
            $identity = $this->googleTokenVerifier->verify($request->validated('id_token'));
        } catch (InvalidGoogleTokenException) {
            return $this->errorResponse('Invalid or expired Google credential.', null, 401);
        }

        $user = User::where('google_id', $identity['sub'])->first();

        if ($user) {
            $token = $user->createToken('auth_token')->plainTextToken;

            $this->auditLog->record(AuditAction::Login, 'user', (string) $user->id, $user);

            return $this->successResponse([
                'user' => new UserResource($user),
                'token' => $token,
            ], 'Login successful');
        }

        if (User::where('email', $identity['email'])->exists()) {
            return $this->errorResponse(
                'An account with this email already exists. Log in with your password to continue, then link your Google account from Settings.',
                null,
                409,
            );
        }

        return $this->successResponse([
            'registration_required' => true,
            'google' => [
                'email' => $identity['email'],
                'name' => $identity['name'],
            ],
        ], 'No account found for this Google identity. Complete registration to continue.');
    }

    /**
     * Mobile Fix #22 — Google Login, new-account path. Reached only after
     * googleLogin() returned `registration_required` — the mobile app
     * collects `business_name` (the same one field RegisterRequest already
     * requires) and re-submits the SAME id_token here. Re-verifying it
     * (rather than trusting a prior verification result) means this
     * endpoint never depends on any unverified client-supplied identity
     * claim, even though it's a second round trip.
     *
     * Reuses the exact Tenant + Business Owner creation transaction
     * register() already runs — the only differences are the credential
     * source (`google_id` instead of a hashed `password`) and that `name`
     * comes from the verified Google identity, not a form field.
     */
    public function googleRegister(GoogleRegisterRequest $request): JsonResponse
    {
        try {
            $identity = $this->googleTokenVerifier->verify($request->validated('id_token'));
        } catch (InvalidGoogleTokenException) {
            return $this->errorResponse('Invalid or expired Google credential.', null, 401);
        }

        if (User::where('google_id', $identity['sub'])->exists() || User::where('email', $identity['email'])->exists()) {
            return $this->errorResponse('An account for this Google identity already exists.', null, 409);
        }

        $user = DB::transaction(function () use ($request, $identity) {
            $tenant = Tenant::create([
                'business_name' => $request->validated('business_name'),
            ]);

            $this->messageTemplates->provisionDefaults($tenant);
            $this->referenceData->provisionDefaults($tenant);

            $user = new User([
                'name' => $identity['name'] ?? $identity['email'],
                'email' => $identity['email'],
                'phone' => $request->validated('phone'),
                'google_id' => $identity['sub'],
            ]);
            $user->tenant_id = $tenant->id;
            $user->save();
            $user->assignRole('admin');

            $this->subscriptions->provisionTrial($tenant, $user);
            $this->customerReadOnly->recalculate($tenant, $user);

            $this->auditLog->record(AuditAction::Created, 'user', (string) $user->id, $user);

            return $user->fresh();
        });

        $token = $user->createToken('auth_token')->plainTextToken;

        return $this->successResponse([
            'user' => new UserResource($user),
            'token' => $token,
        ], 'Registration successful', 201);
    }
}
