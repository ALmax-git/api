<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <title>Sign in to Core-X</title>
    <style>
        :root { color-scheme: dark; font-family: Inter, ui-sans-serif, system-ui, sans-serif; background: #050914; color: #edf4ff; }
        * { box-sizing: border-box; }
        body { min-height: 100vh; margin: 0; display: grid; place-items: center; padding: 24px; background: radial-gradient(ellipse at 50% 0, #12334a 0, #050914 52%); }
        main { width: min(100%, 440px); padding: 34px; border: 1px solid #26364b; border-radius: 22px; background: #0b1220; box-shadow: 0 28px 90px #0008; }
        .brand { display: flex; align-items: center; gap: 12px; margin-bottom: 30px; }
        .mark { width: 42px; height: 42px; display: grid; place-items: center; border-radius: 13px; color: #06111a; background: #48d7e8; font-size: 19px; font-weight: 800; }
        .brand strong { display: block; font-size: 15px; letter-spacing: .04em; }
        .brand span { color: #93a4bb; font-size: 12px; }
        h1 { margin: 0 0 8px; font-size: 27px; letter-spacing: -.03em; }
        .intro { margin: 0 0 24px; color: #9badc4; font-size: 14px; line-height: 1.6; }
        label { display: block; margin: 16px 0 7px; color: #c8d4e5; font-size: 13px; font-weight: 600; }
        input { width: 100%; padding: 13px 14px; border: 1px solid #33465e; border-radius: 11px; color: #f6f9ff; background: #080e19; font: inherit; }
        input:focus { border-color: #48d7e8; outline: 3px solid #48d7e833; }
        .remember { display: flex; align-items: center; gap: 9px; margin: 17px 0 20px; color: #9badc4; font-size: 13px; }
        .remember input { width: auto; accent-color: #48d7e8; }
        button { width: 100%; padding: 13px; border: 0; border-radius: 11px; color: #05121a; background: #48d7e8; font: inherit; font-weight: 750; cursor: pointer; }
        button:hover { background: #78e5ef; }
        .error { margin: 8px 0 0; color: #ff9b9b; font-size: 13px; }
        .foot { margin: 20px 0 0; color: #7588a2; font-size: 11px; line-height: 1.6; text-align: center; }
        @media (max-width: 480px) { main { padding: 26px 22px; } }
    </style>
</head>
<body>
    <main>
        <div class="brand"><div class="mark" aria-hidden="true">X</div><div><strong>CORE-X ACCOUNT</strong><span>One identity for your connected apps</span></div></div>
        <h1>Sign in to Core-X</h1>
        <p class="intro">Use your Core-X account to continue. Your password is sent only to Core-X.</p>
        <form method="post" action="{{ route('login.store') }}">
            @csrf
            <label for="email">Email address</label>
            <input id="email" name="email" type="email" autocomplete="username" value="{{ old('email') }}" required autofocus>
            @error('email')<p class="error" role="alert">{{ $message }}</p>@enderror
            <label for="password">Password</label>
            <input id="password" name="password" type="password" autocomplete="current-password" required>
            @error('password')<p class="error" role="alert">{{ $message }}</p>@enderror
            <label class="remember"><input name="remember" type="checkbox" value="1"> Keep me signed in</label>
            <button type="submit">Continue securely</button>
        </form>
        <p class="foot">Only active Core-X accounts can sign in. Connected apps receive the profile fields you approve.</p>
    </main>
</body>
</html>
