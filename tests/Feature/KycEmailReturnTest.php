<?php

namespace Tests\Feature;

use App\Http\Controllers\Api\V1\OsKycController;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\URL;
use Illuminate\View\View;
use Tests\TestCase;

class KycEmailReturnTest extends TestCase
{
    public function test_verified_email_returns_to_an_allowed_core_x_kyc_page(): void
    {
        config()->set('services.corex_kyc_return_origins', ['https://app.almaxcloud.com']);
        $user = $this->verifiedUser();
        $response = $this->verifyEmail($user, 'https://app.almaxcloud.com/kyc?email_verified=1');

        $this->assertInstanceOf(RedirectResponse::class, $response);
        $this->assertSame(302, $response->getStatusCode());
        $this->assertSame('https://app.almaxcloud.com/kyc?email_verified=1', $response->getTargetUrl());
    }

    public function test_email_verification_does_not_redirect_to_an_untrusted_origin(): void
    {
        config()->set('services.corex_kyc_return_origins', ['https://app.almaxcloud.com']);
        $user = $this->verifiedUser();
        $response = $this->verifyEmail($user, 'https://attacker.example/kyc?email_verified=1');

        $this->assertInstanceOf(View::class, $response);
        $this->assertSame('kyc.email-verified', $response->name());
    }

    private function verifiedUser(): User
    {
        $user = new User;
        $user->forceFill([
            'email' => 'member@example.test',
            'email_verified_at' => now(),
        ]);

        return $user;
    }

    private function verifyEmail(User $user, string $returnTo): View|RedirectResponse
    {
        $verificationUrl = URL::temporarySignedRoute(
            'api.v1.os.kyc.email.verify',
            now()->addHour(),
            [
                'user' => 1,
                'hash' => sha1((string) $user->email),
                'return_to' => $returnTo,
            ],
            absolute: false,
        );
        $request = Request::create($verificationUrl);
        $route = new class(sha1((string) $user->email))
        {
            public function __construct(private readonly string $hash) {}

            public function parameter(string $name, mixed $default = null): mixed
            {
                return $name === 'hash' ? $this->hash : $default;
            }
        };
        $request->setRouteResolver(static fn () => $route);

        return (new OsKycController)->verifyEmail($request, $user);
    }
}
