<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\KycApplication;
use App\Models\User;
use App\Notifications\KycEmailVerificationNotification;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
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
        $canSubmit = $latest === null || $latest->status === KycApplication::Rejected;
        $emailVerified = filled($user->email_verified_at);
        $phonePresent = filled($user->phone_number);

        return response()->json([
            'data' => [
                'requirements' => [
                    'email_verified' => $emailVerified,
                    'phone_present' => $phonePresent,
                    'can_submit' => $canSubmit && $emailVerified && $phonePresent,
                ],
                'application' => $latest ? $this->serializeApplicant($latest) : null,
            ],
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $user = $this->authenticatedUser($request);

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
            'face_capture' => ['required', 'image', 'mimes:jpg,jpeg,png,webp', 'max:5120'],
            'location_latitude' => ['required', 'numeric', 'between:-90,90'],
            'location_longitude' => ['required', 'numeric', 'between:-180,180'],
            'location_accuracy_meters' => ['required', 'numeric', 'between:0,100000'],
            'biometric_consent' => ['required', 'accepted'],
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
            $facePath = $this->storeEncryptedDocument($request->file('face_capture'), $user);

            $application = DB::transaction(function () use ($user, $validated, $frontPath, $backPath, $facePath): KycApplication {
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
                    'biometric_consent_at' => now(),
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
            'data' => ['application' => $this->serializeApplicant($application)],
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

        $relativeVerificationUrl = URL::temporarySignedRoute(
            'api.v1.os.kyc.email.verify',
            now()->addHour(),
            [
                'user' => $user->getKey(),
                'hash' => sha1((string) $user->email),
            ],
            absolute: false,
        );
        $verificationUrl = $request->getSchemeAndHttpHost().$relativeVerificationUrl;

        $user->notify(new KycEmailVerificationNotification($verificationUrl, (string) $user->name));

        return response()->json([
            'message' => 'A verification link was sent to your account email address.',
        ]);
    }

    public function verifyEmail(Request $request, User $user): View
    {
        abort_unless(hash_equals(sha1((string) $user->email), (string) $request->route('hash')), 403);

        if (blank($user->email_verified_at)) {
            $user->forceFill(['email_verified_at' => now()])->save();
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

        $query = KycApplication::query()->with('user:id,name,email,phone_number');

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

    public function review(Request $request, KycApplication $application): JsonResponse
    {
        $this->authorizeCoreXAdmin($request);
        $validated = $request->validate([
            'status' => ['required', Rule::in([KycApplication::UnderReview, KycApplication::Approved, KycApplication::Rejected])],
            'review_note' => ['nullable', 'string', 'max:2000', 'required_if:status,'.KycApplication::Rejected],
        ]);

        $updated = DB::transaction(function () use ($application, $validated, $request): KycApplication {
            $lockedApplication = KycApplication::query()->lockForUpdate()->findOrFail($application->getKey());

            abort_unless(in_array($lockedApplication->status, [KycApplication::Pending, KycApplication::UnderReview], true), 409, 'This KYC application has already been decided.');

            $lockedApplication->status = $validated['status'];
            $lockedApplication->review_note = trim($validated['review_note'] ?? '') ?: null;
            $lockedApplication->reviewed_by_id = $request->user()->getAuthIdentifier();
            $lockedApplication->reviewed_at = in_array($validated['status'], [KycApplication::Approved, KycApplication::Rejected], true)
                ? now()
                : null;
            $lockedApplication->save();

            return $lockedApplication->load('user:id,name,email,phone_number');
        });

        return response()->json([
            'message' => 'KYC application review saved.',
            'data' => ['application' => $this->serializeForReview($updated)],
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
            'location_captured' => filled($application->location_latitude)
                && filled($application->location_longitude),
            'status' => $application->status,
            'review_note' => $application->review_note,
            'reviewed_at' => $application->reviewed_at?->toIso8601String(),
            'created_at' => $application->created_at?->toIso8601String(),
        ];
    }

    /** @return array<string, mixed> */
    private function serializeForReview(KycApplication $application): array
    {
        return [
            ...$this->serializeApplicant($application),
            'user' => $application->user ? [
                'id' => $application->user->getKey(),
                'name' => $application->user->name,
                'email' => $application->user->email,
                'phone_number' => $application->user->phone_number,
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
        abort_unless((int) $request->user()?->getAuthIdentifier() === 1, 403, 'KYC review is restricted to the Core X administrator.');
    }
}
