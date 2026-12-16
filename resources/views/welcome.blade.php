<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta http-equiv="X-UA-Compatible" content="IE=edge">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="theme-color" content="#f4f8fb">
    <title>Bigbyte Aqua Ventures | Bot Keeping</title>
    <style>
        :root {
            color-scheme: light;
            --navy: #142b61;
            --blue: #203c96;
            --teal: #0c8794;
            --ink: #1d2a3b;
            --muted: #65748a;
        }

        * { box-sizing: border-box; }

        html, body { min-height: 100%; }

        body {
            margin: 0;
            background: #f4f8fb;
            color: var(--ink);
            font-family: "Segoe UI", Arial, sans-serif;
            -webkit-font-smoothing: antialiased;
        }

        .page {
            position: relative;
            display: flex;
            min-height: 100vh;
            flex-direction: column;
            overflow: hidden;
            background:
                radial-gradient(ellipse at 83% 48%, rgba(73, 189, 197, .14), transparent 34%),
                linear-gradient(135deg, #f8fbfd 0%, #f0f6fa 100%);
        }

        .page::before, .page::after {
            position: absolute;
            z-index: 0;
            border: 1px solid rgba(32, 60, 150, .08);
            border-radius: 50%;
            content: "";
            pointer-events: none;
        }

        .page::before { width: 530px; height: 530px; right: -210px; top: -245px; }
        .page::after { width: 390px; height: 390px; left: -260px; bottom: -220px; }

        .site-header, main, .site-footer { position: relative; z-index: 1; }

        .site-header {
            display: flex;
            width: min(1160px, calc(100% - 64px));
            min-height: 94px;
            align-items: center;
            justify-content: space-between;
            margin: 0 auto;
            border-bottom: 1px solid rgba(20, 43, 97, .09);
        }

        .brand {
            color: var(--navy);
            font-size: 15px;
            font-weight: 700;
            letter-spacing: .01em;
            text-decoration: none;
        }

        .header-login {
            display: inline-flex;
            min-height: 44px;
            align-items: center;
            justify-content: center;
            padding: 0 20px;
            border: 1px solid rgba(32, 60, 150, .22);
            border-radius: 8px;
            color: var(--blue);
            font-size: 14px;
            font-weight: 650;
            text-decoration: none;
            transition: background .18s ease, border-color .18s ease;
        }

        .header-login:hover { background: #fff; border-color: rgba(32, 60, 150, .45); }

        main {
            display: grid;
            width: min(1160px, calc(100% - 64px));
            flex: 1;
            grid-template-columns: minmax(0, 1.1fr) minmax(320px, .9fr);
            align-items: center;
            gap: 56px;
            margin: 0 auto;
            padding: 68px 0 80px;
        }

        .eyebrow {
            display: inline-flex;
            align-items: center;
            gap: 10px;
            margin: 0 0 24px;
            color: var(--teal);
            font-size: 12px;
            font-weight: 750;
            letter-spacing: .14em;
            text-transform: uppercase;
        }

        .eyebrow::before { width: 25px; height: 2px; background: currentColor; content: ""; }

        h1 {
            max-width: 640px;
            margin: 0;
            color: var(--navy);
            font-size: clamp(42px, 5.1vw, 68px);
            font-weight: 700;
            letter-spacing: -.045em;
            line-height: 1.08;
        }

        .intro {
            max-width: 530px;
            margin: 24px 0 0;
            color: var(--muted);
            font-size: 18px;
            line-height: 1.7;
        }

        .actions { display: flex; flex-wrap: wrap; align-items: center; gap: 18px; margin-top: 34px; }

        .primary-button {
            display: inline-flex;
            min-height: 54px;
            align-items: center;
            justify-content: center;
            gap: 12px;
            padding: 0 23px;
            border: 0;
            border-radius: 9px;
            background: var(--blue);
            box-shadow: 0 9px 22px rgba(32, 60, 150, .2);
            color: #fff;
            font-size: 15px;
            font-weight: 700;
            text-decoration: none;
            transition: transform .18s ease, background .18s ease, box-shadow .18s ease;
        }

        .primary-button:hover {
            transform: translateY(-2px);
            background: #172f7c;
            box-shadow: 0 12px 25px rgba(32, 60, 150, .26);
        }

        .primary-button:focus-visible, .header-login:focus-visible {
            outline: 3px solid rgba(12, 135, 148, .45);
            outline-offset: 3px;
        }

        .primary-button svg { width: 17px; height: 17px; }

        .action-note { color: #77869a; font-size: 13px; }

        .logo-panel {
            display: flex;
            min-height: 440px;
            align-items: center;
            justify-content: center;
            padding: 34px;
            border: 1px solid rgba(255, 255, 255, .9);
            border-radius: 24px;
            background: rgba(255, 255, 255, .78);
            box-shadow: 0 28px 70px rgba(35, 62, 104, .1), 0 3px 12px rgba(35, 62, 104, .04);
        }

        .logo-panel img { display: block; width: min(100%, 360px); height: auto; border-radius: 10px; }

        .site-footer {
            width: min(1160px, calc(100% - 64px));
            margin: 0 auto;
            padding: 21px 0 25px;
            border-top: 1px solid rgba(20, 43, 97, .09);
            color: #8491a2;
            font-size: 12px;
        }

        @media (max-width: 760px) {
            .site-header, main, .site-footer { width: min(100% - 40px, 540px); }
            .site-header { min-height: 78px; }
            main { grid-template-columns: 1fr; gap: 40px; padding: 62px 0 54px; }
            .intro { font-size: 16px; }
            .logo-panel { min-height: 0; padding: 24px; }
            .logo-panel img { width: min(100%, 300px); }
        }

        @media (max-width: 420px) {
            .brand { max-width: 180px; font-size: 13px; }
            .header-login { min-height: 40px; padding: 0 14px; font-size: 13px; }
            h1 { font-size: 42px; }
            .actions { align-items: flex-start; flex-direction: column; }
        }

        @media (prefers-reduced-motion: reduce) {
            *, *::before, *::after { scroll-behavior: auto !important; transition-duration: .01ms !important; }
        }
    </style>
</head>
<body>
    <div class="page">
        <header class="site-header">
            <a class="brand" href="{{ url('/') }}">Bigbyte Aqua Ventures</a>
            <a class="header-login" href="{{ url('/login') }}">Sign in</a>
        </header>

        <main>
            <section aria-labelledby="page-title">
                <p class="eyebrow">Bot Keeping</p>
                <h1 id="page-title">Keep your business moving.</h1>
                <p class="intro">A clear place to manage your day-to-day operations, keep records organized, and stay focused on what comes next.</p>
                <div class="actions">
                    <a class="primary-button" href="{{ url('/login') }}">
                        Sign in to your account
                        <svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="M5 12h14m-6-6 6 6-6 6" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"/></svg>
                    </a>
                    <span class="action-note">Secure access for your team</span>
                </div>
            </section>

            <aside class="logo-panel" aria-label="Bigbyte Aqua Ventures logo">
                <img src="{{ asset('bigbyte-logo.jpg') }}" alt="Bigbyte Aqua Ventures Corporation">
            </aside>
        </main>

        <footer class="site-footer">&copy; {{ date('Y') }} Bigbyte Aqua Ventures Corporation</footer>
    </div>
</body>
</html>
