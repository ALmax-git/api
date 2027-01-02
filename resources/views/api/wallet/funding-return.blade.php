<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="color-scheme" content="dark">
    <title>Returning to Core X Wallet</title>
    <style>
        :root { color-scheme: dark; font-family: Inter, ui-sans-serif, system-ui, sans-serif; }
        body { margin: 0; min-height: 100vh; display: grid; place-items: center; background: #0c1119; color: #e8f1f2; }
        main { width: min(100% - 32px, 420px); padding: 28px; border: 1px solid #27343d; border-radius: 20px; background: #121a23; box-shadow: 0 24px 70px #0007; }
        .mark { display: grid; width: 42px; height: 42px; place-items: center; border-radius: 14px; background: #17382f; color: #b7f2d9; font-weight: 800; }
        h1 { margin: 20px 0 8px; font-size: 19px; letter-spacing: -.02em; }
        p { margin: 0; color: #a9b8bf; font-size: 14px; line-height: 1.6; }
        code { display: block; margin-top: 18px; overflow-wrap: anywhere; color: #9be6ca; font-size: 11px; }
        .hint { margin-top: 20px; font-size: 12px; color: #778892; }
    </style>
</head>
<body>
    <main>
        <div class="mark" aria-hidden="true">CX</div>
        <h1>{{ $success ? 'Payment verified' : 'Payment status checked' }}</h1>
        <p>{{ $message }}</p>
        <code>{{ $reference }}</code>
        <p class="hint" id="close-hint">Returning to your Core X wallet…</p>
    </main>
    <script>
        const message = {
            type: 'corex.wallet.funding.return',
            reference: @json($reference),
            success: @json($success),
        };

        if (window.opener && !window.opener.closed) {
            window.opener.postMessage(message, '*');
            window.setTimeout(() => window.close(), 120);
        } else {
            document.getElementById('close-hint').textContent =
                'Payment status is verified. You can close this window.';
        }
    </script>
</body>
</html>
