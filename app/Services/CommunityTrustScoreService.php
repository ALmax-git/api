<?php

namespace App\Services;

use App\Models\KycApplication;
use App\Models\User;

class CommunityTrustScoreService
{
    /**
     * Recalculate the transparent Co Dev trust progress for a member.
     *
     * @return array{score: int, breakdown: array<int, array{key: string, label: string, points: int, max_points: int, complete: bool}>}
     */
    public function refresh(User $user, ?KycApplication $application = null): array
    {
        $result = $this->calculate($user, $application);
        $meta = is_array($user->meta) ? $user->meta : [];
        $meta['community_trust'] = [
            ...$result,
            'calculated_at' => now()->toIso8601String(),
        ];

        $user->forceFill(['meta' => $meta])->save();

        return $result;
    }

    /**
     * Calculate the score without persisting it.
     *
     * @return array{score: int, breakdown: array<int, array{key: string, label: string, points: int, max_points: int, complete: bool}>}
     */
    public function calculate(User $user, ?KycApplication $application = null): array
    {
        $meta = is_array($user->meta) ? $user->meta : [];
        $profile = is_array($meta['co_dev_profile'] ?? null) ? $meta['co_dev_profile'] : [];
        $profileFields = [
            filled($user->bio),
            filled($profile['location'] ?? null),
            filled($user->occupation),
            ! empty($profile['interests'] ?? []),
            ! empty($profile['skills'] ?? []),
            filled($profile['current_project'] ?? null),
            array_key_exists('years_experience', $profile) && $profile['years_experience'] !== null,
            filled($profile['goals'] ?? null),
            filled($profile['mentorship_preference'] ?? null),
            filled($profile['portfolio_url'] ?? null),
        ];
        $profilePoints = (int) round(35 * (count(array_filter($profileFields)) / count($profileFields)));
        $application ??= $user->kycApplications()->latest('id')->first();
        $documentSubmitted = $application !== null && filled($application->document_front_path);
        $selfieSubmitted = $application !== null && filled($application->face_capture_path);
        $faceReviewRequired = ! in_array((int) $user->getKey(), [1, 2], true);
        $emailVerified = filled($user->email_verified_at);
        $phonePresent = filled($user->phone_number);
        $documentVerified = $application !== null && filled($application->identity_document_verified_at);
        $faceVerified = $application !== null && filled($application->in_person_face_verified_at);

        $breakdown = [
            $this->item('profile', 'Community profile', $profilePoints, 35, $profilePoints === 35),
            $this->item('email', 'Email verified', $emailVerified ? 10 : 0, 10, $emailVerified),
            $this->item('phone', 'Phone added', $phonePresent ? 5 : 0, 5, $phonePresent),
            $this->item('documents', 'Identity documents submitted', ($documentSubmitted ? 10 : 0) + ($faceReviewRequired && $selfieSubmitted ? 5 : 0), $faceReviewRequired ? 15 : 10, $documentSubmitted && (! $faceReviewRequired || $selfieSubmitted)),
            $this->item('document_review', 'Identity document reviewed in person', $documentVerified ? 15 : 0, 15, $documentVerified),
            $this->item(
                'face_review',
                $faceReviewRequired ? 'Face confirmed at a Co Dev office' : 'Face verification exempt for system admins',
                $faceReviewRequired && $faceVerified ? 20 : 0,
                $faceReviewRequired ? 20 : 0,
                ! $faceReviewRequired || $faceVerified,
            ),
        ];

        $maximumPoints = array_sum(array_column($breakdown, 'max_points'));
        $earnedPoints = array_sum(array_column($breakdown, 'points'));

        return [
            'score' => $maximumPoints > 0 ? min(100, (int) round(100 * $earnedPoints / $maximumPoints)) : 0,
            'breakdown' => $breakdown,
        ];
    }

    /** @return array{key: string, label: string, points: int, max_points: int, complete: bool} */
    private function item(string $key, string $label, int $points, int $maxPoints, bool $complete): array
    {
        return [
            'key' => $key,
            'label' => $label,
            'points' => $points,
            'max_points' => $maxPoints,
            'complete' => $complete,
        ];
    }
}
