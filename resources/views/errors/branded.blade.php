@php
    $status = $exception->getStatusCode();
    $pages = [
        400 => ['We couldn’t read that request', 'Go back and check the details before trying again.'],
        401 => ['Sign in to continue', 'You need an active session to open this page.'],
        402 => ['Payment required', 'Complete the payment before continuing.'],
        403 => ['You don’t have access to this page', 'If you need access for your work, ask your administrator to check your permissions.'],
        404 => ['Page not found', 'Check the link or return to the dashboard to find what you need.'],
        405 => ['This action is unavailable here', 'Open the page from the dashboard and use its available actions.'],
        410 => ['This page is no longer available', 'Return to the dashboard for the latest information.'],
        413 => ['The file or request is too large', 'Try again with a smaller upload.'],
        419 => ['Your session has expired', 'Sign in again, then reopen the page and retry your action.'],
        422 => ['Check the details and try again', 'Return to the form and review the information you entered.'],
        429 => ['Too many attempts', 'Wait a moment before trying again.'],
        503 => ['We’ll be back shortly', 'This service is temporarily unavailable. Please try again in a moment.'],
        504 => ['This took longer than expected', 'Wait a moment before checking again.'],
    ];
    [$title, $message] = $pages[$status] ?? ($status >= 500
        ? ['We couldn’t load this page', 'Try again in a moment. If the problem continues, contact your administrator.']
        : ['We couldn’t complete that request', 'Return to the dashboard and try opening the page again.']);
    $signIn = in_array($status, [401, 419], true);
    $canRetry = request()->isMethod('GET') && ($status === 429 || $status >= 500);
@endphp
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <title>{{ $title }} | New World Cargo</title>
    <style>
        :root { color-scheme: light; }
        * { box-sizing: border-box; }
        body {
            margin: 0;
            min-height: 100vh;
            display: grid;
            place-items: center;
            padding: clamp(16px, 5vw, 48px);
            background: radial-gradient(ellipse at top right, #fff4d4, transparent 58%), #f2f6fa;
            color: #012642;
            font: 1rem/1.55 system-ui, -apple-system, "Segoe UI", sans-serif;
        }
        main {
            width: min(100%, 570px);
            border: 1px solid #dce6ee;
            border-top: 4px solid #f4c420;
            border-radius: 16px;
            background: #fff;
            padding: clamp(22px, 6vw, 46px);
        }
        img { width: 150px; height: 60px; display: block; }
        h1 { margin: 20px 0 10px; font-size: clamp(1.6rem, 5vw, 2.3rem); line-height: 1.15; letter-spacing: -.02em; }
        p { margin: 0; }
        .message { color: #40596c; }
        .actions { display: flex; flex-wrap: wrap; gap: 10px; margin: 24px 0 18px; }
        .action {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            min-height: 44px;
            padding: 9px 16px;
            border: 1px solid #abc0cf;
            border-radius: 9px;
            color: #012642;
            font-weight: 650;
            text-decoration: none;
        }
        .primary { background: #012642; border-color: #012642; color: #fff; }
        .primary:hover { background: #17435d; }
        .secondary:hover { background: #edf3f8; }
        .action:focus-visible { outline: 3px solid #976600; outline-offset: 3px; }
        .code { color: #526878; font-size: .85rem; }
    </style>
</head>
<body>
    <main aria-labelledby="error-heading">
        <img src="/assets/lte/cargo-logo.svg" width="150" height="60" alt="New World Cargo">
        <h1 id="error-heading">{{ $title }}</h1>
        <p class="message">{{ $message }}</p>
        <div class="actions">
            @if ($signIn)
                <a class="action primary" href="/en/admin/login">Sign in</a>
            @else
                @if ($canRetry)
                    <a class="action primary" href="">Try again</a>
                @endif
                <a class="action {{ $canRetry ? 'secondary' : 'primary' }}" href="/en/admin/dashboard">Go to dashboard</a>
            @endif
        </div>
        <p class="code">Error {{ $status }}</p>
    </main>
</body>
</html>
