<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\UserStatus;
use App\Http\Controllers\Controller;
use App\Models\CircleMembership;
use App\Models\KycApplication;
use App\Models\User;
use App\Notifications\CircleMembershipActivatedNotification;
use App\Notifications\CoDevReviewStatusNotification;
use App\Notifications\CoreXUserStatusNotification;
use App\Notifications\KycEmailVerificationNotification;
use App\Services\CommunityTrustScoreService;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

class OsKycController extends Controller
{
    private const int PageSize = 20;

    public function show(Request $request): JsonResponse
    {
        $user = $this->authenticatedUser($request);
        $latest = $user->kycApplications()->latest('id')->first();
        $manualApproval = data_get($user->meta, 'co_dev_kyc_manual', []);
        $manualApproval = is_array($manualApproval) ? $manualApproval : [];
        $hasManualApproval = ($manualApproval['status'] ?? null) === KycApplication::Approved;
        $canSubmit = ! $hasManualApproval && ($latest === null || $latest->status === KycApplication::Rejected);
        $emailVerified = filled($user->email_verified_at);
        $phonePresent = filled($user->phone_number);
        $communityProfile = data_get($user->meta, 'co_dev_profile', []);
        if (is_array($communityProfile)) {
            $communityProfile['bio'] = $user->bio;
            $communityProfile['occupation'] = $user->occupation;
            $communityProfile['visibility'] = $user->visibility ?: 'private';
        }
        $isSystemAdmin = in_array((int) $user->getAuthIdentifier(), [1, 2], true);
        $preKyc = data_get($user->meta, 'co_dev_pre_kyc', ['status' => 'not_requested']);
        $trust = app(CommunityTrustScoreService::class)->calculate($user, $latest);

        return response()->json([
            'data' => [
                'requirements' => [
                    'email_verified' => $emailVerified,
                    'phone_present' => $phonePresent,
                    'phone_verified' => $user->phone_verified_at !== null,
                    'can_submit' => $canSubmit && $emailVerified && $phonePresent,
                    'can_request_pre_approval' => ! $isSystemAdmin
                        && $emailVerified
                        && $phonePresent
                        && filled($user->bio)
                        && (filled(data_get($communityProfile, 'interests.0')) || filled(data_get($communityProfile, 'skills.0')))
                        && ! in_array(data_get($preKyc, 'status'), ['pending', 'approved'], true),
                ],
                'community_profile' => is_array($communityProfile) ? $communityProfile : [],
                'pre_kyc' => is_array($preKyc) ? $preKyc : ['status' => 'not_requested'],
                'trust' => $trust,
                'capabilities' => [
                    'system_admin' => $isSystemAdmin,
                    'face_verification_required' => ! $isSystemAdmin,
                ],
                'application' => $hasManualApproval
                    ? $this->serializeManualApproval($user, $manualApproval)
                    : ($latest ? $this->serializeApplicant($latest) : null),
            ],
        ]);
    }

    public function updateCommunityProfile(Request $request): JsonResponse
    {
        $user = $this->authenticatedUser($request);
        $validated = $request->validate([
            'phone_number' => [
                'sometimes',
                'nullable',
                'string',
                'max:32',
                Rule::unique('users', 'phone_number')->ignore($user->getKey()),
            ],
            'bio' => ['sometimes', 'nullable', 'string', 'max:1500'],
            'location' => ['sometimes', 'nullable', 'string', 'max:160'],
            'interests' => ['sometimes', 'array', 'max:12'],
            'interests.*' => ['required', 'string', 'min:2', 'max:80', 'distinct'],
            'skills' => ['sometimes', 'array', 'max:20'],
            'skills.*' => ['required', 'string', 'min:2', 'max:80', 'distinct'],
            'current_project' => ['sometimes', 'nullable', 'string', 'max:500'],
            'years_experience' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:60'],
            'goals' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'mentorship_preference' => ['sometimes', 'nullable', Rule::in(['seeking', 'offering', 'both', 'not_now'])],
            'portfolio_url' => ['sometimes', 'nullable', 'url', 'max:2048'],
            'occupation' => ['sometimes', 'nullable', 'string', 'max:160'],
            'visibility' => ['sometimes', Rule::in(['public', 'private', 'protected'])],
        ]);

        $hasPhoneNumberUpdate = array_key_exists('phone_number', $validated);
        $phoneNumber = $hasPhoneNumberUpdate && filled($validated['phone_number'])
            ? trim($validated['phone_number'])
            : null;
        unset($validated['phone_number']);

        $meta = is_array($user->meta) ? $user->meta : [];
        $profile = is_array($meta['co_dev_profile'] ?? null) ? $meta['co_dev_profile'] : [];
        $profile = array_replace($profile, $validated);

        foreach (['location', 'current_project', 'goals', 'portfolio_url', 'occupation'] as $field) {
            if (array_key_exists($field, $profile) && is_string($profile[$field])) {
                $profile[$field] = trim($profile[$field]);
            }
        }

        foreach (['interests', 'skills'] as $field) {
            if (array_key_exists($field, $profile)) {
                $profile[$field] = array_values(array_unique(array_map(
                    static fn (string $value): string => trim($value),
                    $profile[$field],
                )));
            }
        }

        $meta['co_dev_profile'] = $profile;
        $userUpdates = ['meta' => $meta];
        if (array_key_exists('occupation', $validated)) {
            $userUpdates['occupation'] = $profile['occupation'] ?: null;
        }
        if (array_key_exists('visibility', $validated)) {
            $userUpdates['visibility'] = $validated['visibility'];
        }
        if ($hasPhoneNumberUpdate) {
            $userUpdates['phone_number'] = $phoneNumber;
            if ($phoneNumber !== $user->phone_number) {
                $userUpdates['phone_verified_at'] = null;
            }
        }
        if (array_key_exists('bio', $validated)) {
            $userUpdates['bio'] = trim((string) $validated['bio']);
            $profile['bio'] = $userUpdates['bio'];
        }
        $user->forceFill($userUpdates)->save();
        $trust = app(CommunityTrustScoreService::class)->refresh($user);

        return response()->json([
            'message' => 'Your Co Dev member profile was saved.',
            'data' => [
                'community_profile' => $profile,
                'trust' => $trust,
                'phone_number' => $user->phone_number,
                'phone_verified' => $user->phone_verified_at !== null,
            ],
        ]);
    }

    public function requestCommunityPreApproval(Request $request): JsonResponse
    {
        $user = $this->authenticatedUser($request);
        abort_if(in_array((int) $user->getKey(), [1, 2], true), 422, 'System administrators do not need community pre-approval.');
        abort_unless($user->status?->value === UserStatus::ACTIVE->value, 403, 'Only active accounts can request community pre-approval.');
        abort_unless(filled($user->email_verified_at), 422, 'Verify your email before requesting community pre-approval.');
        abort_if(blank($user->phone_number), 422, 'Add a phone number before requesting community pre-approval.');

        $profile = data_get($user->meta, 'co_dev_profile', []);
        abort_if(blank($user->bio), 422, 'Add a short introduction to your Co Dev profile first.');
        abort_if(
            ! filled(data_get($profile, 'interests.0')) && ! filled(data_get($profile, 'skills.0')),
            422,
            'Add at least one interest or skill to your Co Dev profile first.',
        );

        $current = data_get($user->meta, 'co_dev_pre_kyc', []);
        abort_if(data_get($current, 'status') === 'approved', 409, 'Your community pre-approval is already approved.');
        abort_if(data_get($current, 'status') === 'pending', 409, 'Your community pre-approval is already awaiting review.');

        $meta = is_array($user->meta) ? $user->meta : [];
        $meta['co_dev_pre_kyc'] = [
            'status' => 'pending',
            'requested_at' => now()->toIso8601String(),
            'reviewed_at' => null,
            'reviewed_by_id' => null,
            'review_note' => null,
        ];
        $user->forceFill(['meta' => $meta])->save();

        return response()->json([
            'message' => 'Your community profile is queued for pre-approval review.',
            'data' => ['pre_kyc' => $meta['co_dev_pre_kyc']],
        ], 202);
    }

    public function store(Request $request): JsonResponse
    {
        $user = $this->authenticatedUser($request);
        $isSystemAdmin = in_array((int) $user->getKey(), [1, 2], true);

        abort_if(
            data_get($user->meta, 'co_dev_kyc_manual.status') === KycApplication::Approved,
            409,
            'Your identity review is already approved by a Core X administrator.',
        );

        abort_unless(filled($user->email_verified_at), 403, 'Verify your email before applying for KYC review.');
        abort_if(blank($user->phone_number), 422, 'Add a phone number to your account before applying for KYC review.');

        $validated = $request->validate([
            'legal_name' => ['required', 'string', 'min:2', 'max:255'],
            'date_of_birth' => ['required', 'date_format:Y-m-d', 'before:today'],
            'address' => ['required', 'string', 'max:2000'],
            'document_type' => ['required', Rule::in(['national_id', 'nin_slip', 'passport', 'drivers_license', 'voters_card'])],
            'document_number' => ['required', 'string', 'min:3', 'max:128'],
            'document_front' => ['required', 'file', 'mimes:jpg,jpeg,png,webp,pdf', 'max:5120'],
            'document_back' => ['nullable', 'file', 'mimes:jpg,jpeg,png,webp,pdf', 'max:5120'],
            'face_capture' => [$isSystemAdmin ? 'nullable' : 'required', 'image', 'mimes:jpg,jpeg,png,webp', 'max:5120'],
            'location_latitude' => ['required', 'numeric', 'between:-90,90'],
            'location_longitude' => ['required', 'numeric', 'between:-180,180'],
            'location_accuracy_meters' => ['required', 'numeric', 'between:0,100000'],
            'biometric_consent' => [$isSystemAdmin ? 'sometimes' : 'required', 'accepted'],
            'location_consent' => ['required', 'accepted'],
        ]);

        $disk = Storage::disk('local');
        $frontPath = null;
        $backPath = null;
        $facePath = null;
        try {
            $frontPath = $this->storeEncryptedDocument($request->file('document_front'), $user);
            if ($request->hasFile('document_back')) {
                $backPath = $this->storeEncryptedDocument($request->file('document_back'), $user);
            }
            if (! $isSystemAdmin && $request->hasFile('face_capture')) {
                $facePath = $this->storeEncryptedDocument($request->file('face_capture'), $user);
            }

            $application = DB::transaction(function () use ($user, $validated, $frontPath, $backPath, $facePath, $isSystemAdmin): KycApplication {
                $lockedUser = User::query()->lockForUpdate()->findOrFail($user->getKey());
                $latest = $lockedUser->kycApplications()->latest('id')->first();

                if ($latest && in_array($latest->status, [KycApplication::Pending, KycApplication::UnderReview, KycApplication::Approved], true)) {
                    throw ValidationException::withMessages([
                        'application' => ['You already have an active or approved KYC application.'],
                    ]);
                }

                return $lockedUser->kycApplications()->create([
                    'legal_name' => trim($validated['legal_name']),
                    'date_of_birth' => $validated['date_of_birth'],
                    'address' => trim($validated['address']),
                    'document_type' => $validated['document_type'],
                    'document_number' => trim($validated['document_number']),
                    'document_front_path' => $frontPath,
                    'document_back_path' => $backPath,
                    'face_capture_path' => $facePath,
                    'location_latitude' => (string) $validated['location_latitude'],
                    'location_longitude' => (string) $validated['location_longitude'],
                    'location_accuracy_meters' => (string) $validated['location_accuracy_meters'],
                    'location_captured_at' => now(),
                    'biometric_consent_at' => $isSystemAdmin ? null : now(),
                    'location_consent_at' => now(),
                    'status' => KycApplication::Pending,
                ]);
            });
        } catch (Throwable $exception) {
            $disk->delete(array_filter([$frontPath, $backPath, $facePath]));
            throw $exception;
        }

        return response()->json([
            'message' => 'KYC application submitted for Core X admin review.',
            'data' => [
                'application' => $this->serializeApplicant($application),
                'trust' => app(CommunityTrustScoreService::class)->refresh($user, $application),
            ],
        ], 201);
    }

    public function sendEmailVerification(Request $request): JsonResponse
    {
        $user = $this->authenticatedUser($request);
        if (filled($user->email_verified_at)) {
            return response()->json([
                'message' => 'Your email address is already verified.',
            ]);
        }

        $validated = $request->validate([
            'return_url' => ['sometimes', 'nullable', 'string', 'url', 'max:2048'],
        ]);
        $returnTo = $this->resolveKycReturnUrl($validated['return_url'] ?? null);
        $routeParameters = [
            'user' => $user->getKey(),
            'hash' => sha1((string) $user->email),
        ];
        if ($returnTo !== null) {
            $routeParameters['return_to'] = $returnTo;
        }

        $relativeVerificationUrl = URL::temporarySignedRoute(
            'api.v1.os.kyc.email.verify',
            now()->addHour(),
            $routeParameters,
            absolute: false,
        );
        $verificationUrl = $request->getSchemeAndHttpHost().$relativeVerificationUrl;

        $user->notify(new KycEmailVerificationNotification($verificationUrl, (string) $user->name));

        return response()->json([
            'message' => 'A verification link was sent to your account email address.',
        ]);
    }

    public function verifyEmail(Request $request, User $user): View|RedirectResponse
    {
        abort_unless(hash_equals(sha1((string) $user->email), (string) $request->route('hash')), 403);

        if (blank($user->email_verified_at)) {
            $user->forceFill(['email_verified_at' => now()])->save();
            app(CommunityTrustScoreService::class)->refresh($user);
        }

        $returnTo = $this->resolveKycReturnUrl($request->query('return_to'));
        if ($returnTo !== null) {
            return redirect()->to($returnTo);
        }

        return view('kyc.email-verified');
    }

    public function adminIndex(Request $request): JsonResponse
    {
        $this->authorizeCoreXAdmin($request);
        $validated = $request->validate([
            'status' => ['nullable', Rule::in([
                KycApplication::Pending,
                KycApplication::UnderReview,
                KycApplication::Approved,
                KycApplication::Rejected,
            ])],
            'search' => ['nullable', 'string', 'max:100'],
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $query = KycApplication::query()->with('user:id,name,email,phone_number,meta,bio');

        if (filled($validated['status'] ?? null)) {
            $query->where('status', $validated['status']);
        }

        if (filled($validated['search'] ?? null)) {
            $search = trim($validated['search']);
            $query->whereHas('user', function (Builder $userQuery) use ($search): void {
                $userQuery->where('name', 'like', "%{$search}%")
                    ->orWhere('email', 'like', "%{$search}%")
                    ->orWhere('phone_number', 'like', "%{$search}%");
            });
        }

        $applications = $query
            ->orderByRaw("CASE status WHEN 'pending' THEN 0 WHEN 'under_review' THEN 1 ELSE 2 END")
            ->orderByDesc('id')
            ->paginate($validated['per_page'] ?? self::PageSize);

        return response()->json([
            'data' => [
                'applications' => $applications->getCollection()
                    ->map(fn (KycApplication $application): array => $this->serializeForReview($application))
                    ->values(),
                'pagination' => $this->paginationData($applications),
            ],
        ]);
    }

    public function manualReviewUsers(Request $request): JsonResponse
    {
        $this->authorizeCoreXAdmin($request);
        $validated = $request->validate([
            'search' => ['nullable', 'string', 'max:100'],
            'view' => ['nullable', Rule::in(['eligible', 'approved'])],
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $view = $validated['view'] ?? 'eligible';
        $query = User::query()->whereNotIn('id', [1, 2]);
        if ($view === 'approved') {
            $query->where('meta->co_dev_kyc_manual->status', KycApplication::Approved);
        } else {
            $query->whereDoesntHave('kycApplications', fn (Builder $applicationQuery) => $applicationQuery
                ->whereIn('status', [KycApplication::Pending, KycApplication::UnderReview, KycApplication::Approved]))
                ->where(function (Builder $userQuery): void {
                    $userQuery->whereNull('meta->co_dev_kyc_manual->status')
                        ->orWhere('meta->co_dev_kyc_manual->status', '!=', KycApplication::Approved);
                });
        }

        if (filled($validated['search'] ?? null)) {
            $search = trim($validated['search']);
            $query->where(function (Builder $userQuery) use ($search): void {
                $userQuery->where('name', 'like', "%{$search}%")
                    ->orWhere('email', 'like', "%{$search}%")
                    ->orWhere('phone_number', 'like', "%{$search}%");
            });
        }

        $users = $query->orderByDesc('id')->paginate($validated['per_page'] ?? self::PageSize);

        return response()->json([
            'data' => [
                'users' => $users->getCollection()->map(function (User $user) use ($view): array {
                    $latestApplication = $user->kycApplications()->latest('id')->first();
                    $status = $user->status instanceof UserStatus ? $user->status->value : (string) $user->status;

                    return [
                        'id' => (int) $user->getKey(),
                        'uuid' => make_uuid((int) $user->getKey(), 'user'),
                        'name' => $user->name,
                        'email' => $user->email,
                        'phone_number' => $user->phone_number,
                        'email_verified' => filled($user->email_verified_at),
                        'account_status' => $status,
                        'kyc_application_status' => $latestApplication?->status,
                        'kyc_review_note' => $latestApplication?->review_note,
                        'manual_review_note' => data_get($user->meta, 'co_dev_kyc_manual.review_note'),
                        'manual_approval' => data_get($user->meta, 'co_dev_kyc_manual'),
                        'can_activate_account' => $view === 'eligible'
                            && filled($user->email_verified_at)
                            && in_array($status, [UserStatus::INACTIVE->value, UserStatus::PENDING_VERIFICATION->value], true),
                    ];
                })->values(),
                'pagination' => $this->paginationData($users),
            ],
        ]);
    }

    public function resolveManualReviewUser(Request $request): JsonResponse
    {
        $this->authorizeCoreXAdmin($request);
        $validated = $request->validate([
            'uuid' => ['required', 'string', 'max:100'],
        ]);
        $user = $this->resolveManualKycUser($validated['uuid']);
        $latestApplication = $user->kycApplications()->latest('id')->first();
        $hasReviewApplication = $user->kycApplications()
            ->whereIn('status', [KycApplication::Pending, KycApplication::UnderReview])
            ->exists();
        $hasApprovedApplication = $user->kycApplications()->where('status', KycApplication::Approved)->exists();
        $hasManualApproval = data_get($user->meta, 'co_dev_kyc_manual.status') === KycApplication::Approved;
        $status = $user->status instanceof UserStatus ? $user->status->value : (string) $user->status;
        $statusCanActivate = in_array($status, [UserStatus::ACTIVE->value, UserStatus::INACTIVE->value, UserStatus::PENDING_VERIFICATION->value], true);
        $blockedReason = match (true) {
            $hasReviewApplication => 'This user already has a KYC application awaiting review.',
            $hasApprovedApplication => 'This user already has an approved KYC application.',
            $hasManualApproval => 'This user already has a manual KYC approval.',
            ! $statusCanActivate => 'This account status cannot be activated through manual KYC approval.',
            default => null,
        };

        return response()->json([
            'data' => [
                'user' => [
                    'id' => (int) $user->getKey(),
                    'uuid' => make_uuid((int) $user->getKey(), 'user'),
                    'name' => $user->name,
                    'email' => $user->email,
                    'phone_number' => $user->phone_number,
                    'email_verified' => filled($user->email_verified_at),
                    'account_status' => $status,
                    'kyc_application_status' => $latestApplication?->status,
                    'can_approve' => $blockedReason === null,
                    'blocked_reason' => $blockedReason,
                ],
            ],
        ]);
    }

    public function approveUserManually(Request $request, string $identifier): JsonResponse
    {
        $this->authorizeCoreXAdmin($request);
        $user = $this->resolveManualKycUser($identifier);
        $validated = $request->validate([
            'review_note' => ['sometimes', 'nullable', 'string', 'max:2000'],
        ]);
        $reviewNote = trim((string) ($validated['review_note'] ?? ''));
        if ($reviewNote === '') {
            $reviewNote = 'Manual KYC approval by a Core X administrator using the user UUID.';
        }

        [$updatedUser, $activatedInvitationIds, $accountStatusChanged] = DB::transaction(function () use ($user, $request, $reviewNote): array {
            $lockedUser = User::query()->lockForUpdate()->findOrFail($user->getKey());
            abort_if(
                $lockedUser->kycApplications()
                    ->whereIn('status', [KycApplication::Pending, KycApplication::UnderReview])
                    ->exists(),
                409,
                'This user already has an application in review. Approve or reject that application instead.',
            );
            abort_if(
                $lockedUser->kycApplications()->where('status', KycApplication::Approved)->exists(),
                409,
                'This user already has an approved KYC application.',
            );
            abort_if(data_get($lockedUser->meta, 'co_dev_kyc_manual.status') === KycApplication::Approved, 409, 'This user already has a manual KYC approval.');

            $currentStatus = $lockedUser->status instanceof UserStatus
                ? $lockedUser->status->value
                : (string) $lockedUser->status;
            abort_unless(
                in_array($currentStatus, [UserStatus::ACTIVE->value, UserStatus::INACTIVE->value, UserStatus::PENDING_VERIFICATION->value], true),
                422,
                'A suspended, banned, rejected, or deactivated account cannot be activated through KYC review.',
            );

            $reviewedAt = now();
            $reviewerId = (int) $request->user()->getAuthIdentifier();
            $meta = is_array($lockedUser->meta) ? $lockedUser->meta : [];
            $manualHistory = is_array($meta['co_dev_kyc_manual_history'] ?? null)
                ? $meta['co_dev_kyc_manual_history']
                : [];
            $statusAfter = $currentStatus !== UserStatus::ACTIVE->value
                ? UserStatus::ACTIVE->value
                : $currentStatus;
            $accountStatusChanged = $statusAfter !== $currentStatus;
            $reviewRecord = [
                'status' => KycApplication::Approved,
                'method' => 'admin_override',
                'review_note' => $reviewNote,
                'reviewed_by_id' => $reviewerId,
                'reviewed_at' => $reviewedAt->toIso8601String(),
                'account_status_before' => $currentStatus,
                'account_status_after' => $statusAfter,
                'email_verification_overridden' => blank($lockedUser->email_verified_at),
            ];
            $manualHistory[] = $reviewRecord;
            $meta['co_dev_kyc_manual'] = $reviewRecord;
            $meta['co_dev_kyc_manual_history'] = array_slice($manualHistory, -50);

            if ($accountStatusChanged) {
                $statusHistory = is_array($meta['corex_admin_status_history'] ?? null)
                    ? $meta['corex_admin_status_history']
                    : [];
                $statusHistory[] = [
                    'status' => $statusAfter,
                    'reason' => 'Account activated during manual Co Dev identity review.',
                    'changed_by_id' => $reviewerId,
                    'changed_at' => $reviewedAt->toIso8601String(),
                ];
                $meta['corex_admin_status_history'] = array_slice($statusHistory, -50);
            }

            $lockedUser->forceFill(['meta' => $meta, 'status' => $statusAfter])->save();
            $activatedInvitationIds = [];
            if ($statusAfter === UserStatus::ACTIVE->value) {
                $invitations = CircleMembership::query()
                    ->where('user_id', $lockedUser->getKey())
                    ->where('status', CircleMembership::Invited)
                    ->whereHas('circle', fn (Builder $circleQuery) => $circleQuery->where('status', 'active'))
                    ->lockForUpdate()
                    ->get();
                foreach ($invitations as $invitation) {
                    $invitation->forceFill([
                        'status' => CircleMembership::Active,
                        'reviewed_by_id' => $reviewerId,
                        'reviewed_at' => $reviewedAt,
                        'joined_at' => $reviewedAt,
                        'review_note' => null,
                    ])->save();
                    $activatedInvitationIds[] = (int) $invitation->getKey();
                }
            }

            return [$lockedUser, $activatedInvitationIds, $accountStatusChanged];
        }, attempts: 3);

        if (filled($updatedUser->email)) {
            try {
                $updatedUser->notify(new CoDevReviewStatusNotification('identity', KycApplication::Approved, true));
            } catch (Throwable $exception) {
                Log::warning('Manual Co Dev identity approval notification could not be sent.', [
                    'user_id' => $updatedUser->getKey(),
                    'exception' => $exception->getMessage(),
                ]);
            }

            if ($accountStatusChanged) {
                try {
                    $updatedUser->notify(new CoreXUserStatusNotification(
                        UserStatus::ACTIVE->value,
                        'Your account was activated during manual Co Dev identity review.',
                    ));
                } catch (Throwable $exception) {
                    Log::warning('Account activation notification after manual KYC approval could not be sent.', [
                        'user_id' => $updatedUser->getKey(),
                        'exception' => $exception->getMessage(),
                    ]);
                }
            }
        }

        return response()->json([
            'message' => 'Manual identity approval saved. An email notification was queued when the account has an email address.',
            'data' => [
                'user' => [
                    'id' => (int) $updatedUser->getKey(),
                    'uuid' => make_uuid((int) $updatedUser->getKey(), 'user'),
                    'name' => $updatedUser->name,
                    'email' => $updatedUser->email,
                    'account_status' => $updatedUser->status?->value ?? (string) $updatedUser->status,
                    'email_verified' => filled($updatedUser->email_verified_at),
                    'manual_approval' => data_get($updatedUser->meta, 'co_dev_kyc_manual'),
                ],
                'activated_circle_invitations' => count($activatedInvitationIds),
            ],
        ]);
    }

    public function review(Request $request, KycApplication $application): JsonResponse
    {
        $this->authorizeCoreXAdmin($request);
        $validated = $request->validate([
            'status' => ['required', Rule::in([KycApplication::UnderReview, KycApplication::Approved, KycApplication::Rejected])],
            'review_note' => ['nullable', 'string', 'max:2000', 'required_if:status,'.KycApplication::Rejected],
            'document_identity_confirmed' => ['sometimes', 'boolean'],
            'in_person_face_confirmed' => ['sometimes', 'boolean'],
        ]);

        [$updated, $statusChanged, $activatedCircleMembershipIds] = DB::transaction(function () use ($application, $validated, $request): array {
            $lockedApplication = KycApplication::query()->lockForUpdate()->findOrFail($application->getKey());

            abort_unless(in_array($lockedApplication->status, [KycApplication::Pending, KycApplication::UnderReview], true), 409, 'This KYC application has already been decided.');
            $previousStatus = $lockedApplication->status;

            $reviewerId = (int) $request->user()->getAuthIdentifier();
            if (array_key_exists('document_identity_confirmed', $validated)) {
                $lockedApplication->identity_document_verified_at = $validated['document_identity_confirmed'] ? now() : null;
                $lockedApplication->identity_document_verified_by_id = $validated['document_identity_confirmed'] ? $reviewerId : null;
            }
            if (array_key_exists('in_person_face_confirmed', $validated)) {
                $lockedApplication->in_person_face_verified_at = $validated['in_person_face_confirmed'] ? now() : null;
                $lockedApplication->in_person_face_verified_by_id = $validated['in_person_face_confirmed'] ? $reviewerId : null;
            }

            $applicantIsSystemAdmin = in_array((int) $lockedApplication->user_id, [1, 2], true);
            if ($validated['status'] === KycApplication::Approved
                && (! $lockedApplication->identity_document_verified_at
                    || (! $applicantIsSystemAdmin && ! $lockedApplication->in_person_face_verified_at))) {
                throw ValidationException::withMessages([
                    'status' => [$applicantIsSystemAdmin
                        ? 'Confirm the submitted identity document before approving this application.'
                        : 'Confirm the submitted identity document and the in-person face review before approving this application.'],
                ]);
            }

            $lockedApplication->status = $validated['status'];
            $lockedApplication->review_note = trim($validated['review_note'] ?? '') ?: null;
            $lockedApplication->reviewed_by_id = $request->user()->getAuthIdentifier();
            $lockedApplication->reviewed_at = in_array($validated['status'], [KycApplication::Approved, KycApplication::Rejected], true)
                ? now()
                : null;
            $lockedApplication->save();

            $activatedMembershipIds = [];
            if ($validated['status'] === KycApplication::Approved) {
                $applicant = User::query()->lockForUpdate()->findOrFail($lockedApplication->user_id);
                if ($applicant->status?->value === UserStatus::ACTIVE->value) {
                    $invitations = CircleMembership::query()
                        ->where('user_id', $applicant->getKey())
                        ->where('status', CircleMembership::Invited)
                        ->whereHas('circle', fn (Builder $query): Builder => $query->where('status', 'active'))
                        ->lockForUpdate()
                        ->get();
                    $activationTime = now();

                    foreach ($invitations as $invitation) {
                        $invitation->forceFill([
                            'status' => CircleMembership::Active,
                            'reviewed_by_id' => $reviewerId,
                            'reviewed_at' => $activationTime,
                            'joined_at' => $activationTime,
                            'review_note' => null,
                        ])->save();
                        $activatedMembershipIds[] = $invitation->getKey();
                    }
                }
            }

            return [
                $lockedApplication->load('user:id,name,email,phone_number,meta'),
                $previousStatus !== $lockedApplication->status,
                $activatedMembershipIds,
            ];
        });

        if ($updated->user) {
            app(CommunityTrustScoreService::class)->refresh($updated->user, $updated);
            if ($statusChanged && filled($updated->user->email)) {
                try {
                    $updated->user->notify(new CoDevReviewStatusNotification('identity', $updated->status));
                } catch (Throwable $exception) {
                    Log::warning('Co Dev identity review notification could not be sent.', [
                        'application_id' => $updated->getKey(),
                        'user_id' => $updated->user_id,
                        'exception' => $exception->getMessage(),
                    ]);
                }
            }
        }

        if ($activatedCircleMembershipIds !== []) {
            try {
                $activatedMemberships = CircleMembership::query()
                    ->whereKey($activatedCircleMembershipIds)
                    ->with([
                        'user:id,name,email',
                        'circle:id,name',
                        'circle.memberships' => fn (Relation $query) => $query
                            ->where('status', CircleMembership::Active)
                            ->where('role', CircleMembership::Lead)
                            ->with('user:id,name,email'),
                    ])
                    ->get();

                foreach ($activatedMemberships as $membership) {
                    $circleName = (string) $membership->circle?->name;
                    $memberName = (string) ($membership->user?->name ?: 'A Core X member');
                    if (filled($membership->user?->email)) {
                        try {
                            $membership->user->notify(new CircleMembershipActivatedNotification($circleName, $memberName));
                        } catch (Throwable $exception) {
                            Log::warning('Co Dev circle member notification could not be sent.', [
                                'membership_id' => $membership->getKey(),
                                'user_id' => $membership->user_id,
                                'exception' => $exception->getMessage(),
                            ]);
                        }
                    }

                    foreach ($membership->circle?->memberships ?? [] as $leadMembership) {
                        $lead = $leadMembership->user;
                        if (! $lead || (int) $lead->getKey() === (int) $membership->user_id || blank($lead->email)) {
                            continue;
                        }

                        try {
                            $lead->notify(new CircleMembershipActivatedNotification($circleName, $memberName, true));
                        } catch (Throwable $exception) {
                            Log::warning('Co Dev circle lead notification could not be sent.', [
                                'membership_id' => $membership->getKey(),
                                'user_id' => $lead->getKey(),
                                'exception' => $exception->getMessage(),
                            ]);
                        }
                    }
                }
            } catch (Throwable $exception) {
                Log::warning('Co Dev circle invitations were activated but notifications could not be prepared.', [
                    'application_id' => $updated->getKey(),
                    'user_id' => $updated->user_id,
                    'exception' => $exception->getMessage(),
                ]);
            }
        }

        return response()->json([
            'message' => 'KYC application review saved.',
            'data' => [
                'application' => $this->serializeForReview($updated),
                'activated_circle_invitations' => count($activatedCircleMembershipIds),
            ],
        ]);
    }

    public function downloadDocument(Request $request, KycApplication $application, string $side): StreamedResponse
    {
        $this->authorizeCoreXAdmin($request);
        abort_unless(in_array($side, ['front', 'back', 'face'], true), 404);

        $path = $side === 'front'
            ? $application->document_front_path
            : ($side === 'back'
                ? $application->document_back_path
                : $application->face_capture_path);

        abort_if(blank($path), 404, 'This application has no document for that side.');

        $disk = Storage::disk('local');
        abort_unless($disk->exists($path), 404, 'The private identity document is no longer available.');
        $encryptedContents = $disk->get($path);
        abort_unless(is_string($encryptedContents), 404, 'The private identity document is no longer available.');

        try {
            $contents = Crypt::decryptString($encryptedContents);
        } catch (DecryptException) {
            abort(404, 'The private identity document could not be opened.');
        }

        $extension = pathinfo($path, PATHINFO_EXTENSION);
        $mimeType = match ($extension) {
            'pdf' => 'application/pdf',
            'jpg', 'jpeg' => 'image/jpeg',
            'png' => 'image/png',
            'webp' => 'image/webp',
            default => 'application/octet-stream',
        };

        return response()->streamDownload(
            static function () use ($contents): void {
                echo $contents;
            },
            "kyc-application-{$application->getKey()}-{$side}.{$extension}",
            [
                'Cache-Control' => 'private, no-store',
                'Content-Length' => (string) strlen($contents),
                'Content-Type' => $mimeType,
                'X-Content-Type-Options' => 'nosniff',
            ],
        );
    }

    /** @return array<string, mixed> */
    private function serializeApplicant(KycApplication $application): array
    {
        return [
            'id' => $application->getKey(),
            'legal_name' => $application->legal_name,
            'date_of_birth' => (string) $application->date_of_birth,
            'address' => $application->address,
            'document_type' => $application->document_type,
            'document_number_masked' => $this->maskDocumentNumber($application->document_number),
            'face_capture_submitted' => filled($application->face_capture_path),
            'document_identity_verified_at' => $application->identity_document_verified_at?->toIso8601String(),
            'in_person_face_verified_at' => $application->in_person_face_verified_at?->toIso8601String(),
            'location_captured' => filled($application->location_latitude)
                && filled($application->location_longitude),
            'status' => $application->status,
            'review_note' => $application->review_note,
            'reviewed_at' => $application->reviewed_at?->toIso8601String(),
            'created_at' => $application->created_at?->toIso8601String(),
        ];
    }

    /** @param array<string, mixed> $manualApproval
     * @return array<string, mixed>
     */
    private function serializeManualApproval(User $user, array $manualApproval): array
    {
        return [
            'id' => null,
            'legal_name' => null,
            'date_of_birth' => null,
            'address' => null,
            'document_type' => null,
            'document_number_masked' => null,
            'face_capture_submitted' => false,
            'document_identity_verified_at' => null,
            'in_person_face_verified_at' => null,
            'location_captured' => false,
            'status' => KycApplication::Approved,
            'review_note' => $manualApproval['review_note'] ?? null,
            'reviewed_at' => $manualApproval['reviewed_at'] ?? null,
            'reviewed_by_id' => $manualApproval['reviewed_by_id'] ?? null,
            'manual_override' => true,
            'manual_override_method' => $manualApproval['method'] ?? 'admin_override',
            'user_name' => $user->name,
        ];
    }

    /** @return array<string, mixed> */
    private function serializeForReview(KycApplication $application): array
    {
        return [
            ...$this->serializeApplicant($application),
            'user' => $application->user ? [
                'id' => $application->user->getKey(),
                'face_verification_exempt' => in_array((int) $application->user->getKey(), [1, 2], true),
                'name' => $application->user->name,
                'email' => $application->user->email,
                'phone_number' => $application->user->phone_number,
                'community_profile' => data_get($application->user->meta, 'co_dev_profile', []),
                'trust_score' => $application->user->trust_score,
            ] : null,
            'has_document_front' => filled($application->document_front_path),
            'has_document_back' => filled($application->document_back_path),
            'has_face_capture' => filled($application->face_capture_path),
            'location' => filled($application->location_latitude)
                && filled($application->location_longitude)
                    ? [
                        'latitude' => $application->location_latitude,
                        'longitude' => $application->location_longitude,
                        'accuracy_meters' => (float) $application->location_accuracy_meters,
                        'captured_at' => $application->location_captured_at?->toIso8601String(),
                    ]
                    : null,
            'biometric_consent_at' => $application->biometric_consent_at?->toIso8601String(),
            'location_consent_at' => $application->location_consent_at?->toIso8601String(),
            'reviewed_by_id' => $application->reviewed_by_id,
            'identity_document_verified_by_id' => $application->identity_document_verified_by_id,
            'in_person_face_verified_by_id' => $application->in_person_face_verified_by_id,
        ];
    }

    private function maskDocumentNumber(?string $documentNumber): ?string
    {
        if (blank($documentNumber)) {
            return null;
        }

        return '•••• '.mb_substr($documentNumber, -4);
    }

    private function storeEncryptedDocument(UploadedFile $file, User $user): string
    {
        $temporaryPath = $file->getRealPath();
        abort_unless(is_string($temporaryPath) && is_readable($temporaryPath), 500, 'The identity document could not be read.');

        $contents = file_get_contents($temporaryPath);
        abort_unless(is_string($contents), 500, 'The identity document could not be read.');

        $extension = $file->guessExtension() ?: 'bin';
        $path = 'kyc/'.$user->getKey().'/'.Str::uuid().'.'.$extension;
        $encryptedContents = Crypt::encryptString($contents);

        abort_unless(Storage::disk('local')->put($path, $encryptedContents), 500, 'The identity document could not be stored securely.');

        return $path;
    }

    /** @return array{current_page: int, last_page: int, per_page: int, total: int} */
    private function paginationData(LengthAwarePaginator $paginator): array
    {
        return [
            'current_page' => $paginator->currentPage(),
            'last_page' => $paginator->lastPage(),
            'per_page' => $paginator->perPage(),
            'total' => $paginator->total(),
        ];
    }

    private function authenticatedUser(Request $request): User
    {
        $user = $request->user();
        abort_unless($user instanceof User, 401, 'You must sign in to manage KYC.');

        return $user;
    }

    private function authorizeCoreXAdmin(Request $request): void
    {
        abort_unless(in_array((int) $request->user()?->getAuthIdentifier(), [1, 2], true), 403, 'KYC review is restricted to the Core X administrators.');
    }

    private function resolveManualKycUser(string $identifier): User
    {
        $uuid = trim(ltrim(trim($identifier), '@'));
        abort_unless(preg_match('/^[a-fA-F0-9]{4,64}$/D', $uuid) === 1, 422, 'Enter a valid Core X user UUID such as @ac3d33.');

        $userId = get_id($uuid, 'user');
        abort_if($userId < 1, 404, 'No Core X account matches that UUID.');

        $user = User::query()->findOrFail($userId);
        abort_unless(
            hash_equals(strtolower(make_uuid((int) $user->getKey(), 'user')), strtolower($uuid)),
            404,
            'No Core X account matches that UUID.',
        );
        abort_if(in_array((int) $user->getKey(), [1, 2], true), 403, 'Core X administrator accounts are not eligible for manual KYC approval.');

        return $user;
    }

    private function resolveKycReturnUrl(?string $returnUrl): ?string
    {
        if (blank($returnUrl)) {
            return null;
        }

        $parts = parse_url($returnUrl);
        if (! is_array($parts)
            || ! isset($parts['scheme'], $parts['host'])
            || isset($parts['user'])
            || isset($parts['pass'])
            || ! in_array(strtolower($parts['scheme']), ['http', 'https'], true)) {
            return null;
        }

        $host = strtolower(trim($parts['host'], '[]'));
        if (str_contains($host, ':')) {
            $host = '['.$host.']';
        }

        $origin = strtolower($parts['scheme']).'://'.$host;
        if (isset($parts['port'])) {
            $origin .= ':'.$parts['port'];
        }

        $allowedOrigins = config('services.corex_kyc_return_origins', []);
        if (! is_array($allowedOrigins)) {
            return null;
        }

        $allowedOrigins = array_map(
            static fn (string $allowedOrigin): string => strtolower(rtrim(trim($allowedOrigin), '/')),
            $allowedOrigins,
        );
        if (! in_array($origin, $allowedOrigins, true)) {
            return null;
        }

        return $origin.'/kyc?email_verified=1';
    }
}
