<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <title>Authorize {{ $client->name }} | Core-X</title>
    <style>
        :root { color-scheme: dark; font-family: Inter, ui-sans-serif, system-ui, sans-serif; background: #050914; color: #edf4ff; }
        * { box-sizing: border-box; }
        body { min-height: 100vh; margin: 0; display: grid; place-items: center; padding: 24px; background: radial-gradient(ellipse at 50% 0, #12334a 0, #050914 52%); }
        main { width: min(100%, 500px); padding: 32px; border: 1px solid #26364b; border-radius: 22px; background: #0b1220; box-shadow: 0 28px 90px #0008; }
        .brand { color: #48d7e8; font-size: 12px; font-weight: 800; letter-spacing: .12em; }
        h1 { margin: 17px 0 8px; font-size: 27px; letter-spacing: -.03em; }
        p { color: #9badc4; font-size: 14px; line-height: 1.6; }
        .account { display: flex; align-items: center; gap: 11px; margin: 22px 0; padding: 13px; border: 1px solid #24364a; border-radius: 13px; background: #080e19; }
        .avatar { width: 38px; height: 38px; display: grid; place-items: center; border-radius: 50%; color: #06202a; background: #48d7e8; font-weight: 800; }
        .account strong, .account span { display: block; }
        .account strong { font-size: 14px; }
        .account span { margin-top: 3px; color: #91a2b9; font-size: 12px; }
        ul { display: grid; gap: 10px; margin: 18px 0 24px; padding: 0; list-style: none; }
        li { display: flex; gap: 10px; color: #d2deed; font-size: 13px; line-height: 1.5; }
        li::before { content: '✓'; color: #48d7e8; font-weight: 800; }
        .actions { display: flex; gap: 11px; }
        .actions form { flex: 1; }
        button { width: 100%; padding: 13px; border: 1px solid #344760; border-radius: 11px; color: #d9e4f2; background: transparent; font: inherit; font-weight: 700; cursor: pointer; }
        .approve { border-color: #48d7e8; color: #06121a; background: #48d7e8; }
        button:hover { filter: brightness(1.12); }
        .fine { margin: 18px 0 0; color: #7588a2; font-size: 11px; }
        @media (max-width: 480px) { main { padding: 25px 21px; } }
    </style>
</head>
<body>
    <main>
        <div class="brand">CORE-X ACCOUNT</div>
        <h1>Connect {{ $client->name }}?</h1>
        <p>This app is requesting access to selected information from your Core-X account. Review each permission before continuing.</p>
        <div class="account">
            <div class="avatar" aria-hidden="true">{{ mb_strtoupper(mb_substr($user->name ?? 'X', 0, 1)) }}</div>
            <div><strong>{{ $user->name }}</strong><span>{{ $user->email }}</span></div>
        </div>
        <ul>
            @forelse ($scopes as $scope)
                <li>{{ $scope->description }}</li>
            @empty
                <li>Confirm your Core-X sign-in with this application.</li>
            @endforelse
        </ul>
        <div class="actions">
            <form method="post" action="{{ route('passport.authorizations.deny') }}">
                @csrf
                @method('DELETE')
                <input type="hidden" name="state" value="{{ $request->state }}">
                <input type="hidden" name="client_id" value="{{ $client->id }}">
                <input type="hidden" name="auth_token" value="{{ $authToken }}">
                <button type="submit">Cancel</button>
            </form>
            <form method="post" action="{{ route('passport.authorizations.approve') }}">
                @csrf
                <input type="hidden" name="state" value="{{ $request->state }}">
                <input type="hidden" name="client_id" value="{{ $client->id }}">
                <input type="hidden" name="auth_token" value="{{ $authToken }}">
                <button class="approve" type="submit">Allow access</button>
            </form>
        </div>
        <p class="fine">You can revoke this app's access later. Your Core-X password is never shared with it.</p>
    </main>
</body>
</html>
