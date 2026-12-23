<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta http-equiv="X-UA-Compatible" content="IE=edge">
    <meta name="viewport" content="width=device-width, initial-scale=1">

    <title>Bigbyte Aqua Ventures</title>


    <meta content='width=device-width, initial-scale=1, maximum-scale=1, user-scalable=no' name='viewport'>
	@yield('header_metas')

	@yield('header_style_preload')

    <link href="{{ asset('/assets/css/main.css')}}" rel="stylesheet" type="text/css" />
    <link href="{{ asset('/assets/css/dm-sans.css')}}" rel="stylesheet" type="text/css" />
    <link rel="stylesheet" type="text/css" href="https://cdn.jsdelivr.net/npm/daterangepicker/daterangepicker.css" />
    <link href="{{ asset('/assets/css/jquery-ui-css.css')}}" rel="stylesheet" type="text/css" />
    <style>
        body.sidebar-pinned .main-header {
            position: fixed;
            top: 0;
            right: 0;
            left: 0;
            z-index: 1030;
        }

        body.sidebar-pinned .main-sidebar {
            position: fixed;
            top: 0;
            bottom: 0;
            height: 100vh;
            height: 100dvh;
            min-height: 0;
            overflow: hidden;
        }

        body.sidebar-pinned .main-sidebar > .sidebar {
            height: calc(100vh - 50px);
            height: calc(100dvh - 50px);
            overflow-x: hidden;
            overflow-y: auto;
            overscroll-behavior: contain;
            -webkit-overflow-scrolling: touch;
        }

        body.sidebar-pinned .content-wrapper,
        body.sidebar-pinned .right-side {
            padding-top: 50px;
        }

        @media (max-width: 767px) {
            body.sidebar-pinned .main-sidebar > .sidebar {
                height: calc(100vh - 100px);
                height: calc(100dvh - 100px);
            }

            body.sidebar-pinned .content-wrapper,
            body.sidebar-pinned .right-side {
                padding-top: 100px;
            }
        }
    </style>
    
	@yield('header_style_postload')

</head>
<body class="skin-blue sidebar-pinned @yield('body_classes')">

    <div class="wrapper">
        @include('_includes.header')
        @include('_includes.sidebar')

        @yield('content')

        @include('_includes.footer')
    </div>

</body>
<!-- JavaScripts -->
<script src="{{asset('/assets/js/vendor.js')}}"></script>
<script src="{{asset('/assets/js/jquery-ui.js')}}"></script>
@yield('footer_script_preload')
<script src="{{asset('/assets/js/app.js')}}"></script>
<script src="/assets/js/JsBarcode.all.min.js"></script>
<script>
(function () {
    var sidebar = document.querySelector('.main-sidebar .sidebar');
    var storageKey = 'botkeeping.admin.sidebar.scrollTop';
    if (!sidebar) return;

    function savePosition() {
        try {
            sessionStorage.setItem(storageKey, String(sidebar.scrollTop || 0));
        } catch (error) {
            // Keep sidebar navigation usable when browser storage is unavailable.
        }
    }

    sidebar.addEventListener('scroll', savePosition, { passive: true });
    window.addEventListener('beforeunload', savePosition);
    document.addEventListener('click', function (event) {
        var link = event.target.closest('.main-sidebar a');
        if (!link || link.target === '_blank') return;
        var href = link.getAttribute('href') || '';
        if (href && href !== '#' && href.indexOf('javascript:') !== 0) {
            savePosition();
        }
    }, true);

    document.querySelectorAll('.alert.alert-success').forEach(function (alert) {
        window.setTimeout(function () {
            alert.style.transition = 'opacity 250ms ease';
            alert.style.opacity = '0';
            window.setTimeout(function () {
                if (alert.parentNode) alert.parentNode.removeChild(alert);
            }, 300);
        }, 5000);
    });

    window.addEventListener('load', function () {
        try {
            var savedPosition = parseInt(sessionStorage.getItem(storageKey), 10);
            if (!isNaN(savedPosition) && savedPosition > 0) {
                window.requestAnimationFrame(function () {
                    sidebar.scrollTop = savedPosition;
                });
            }
        } catch (error) {
            // Ignore storage errors and leave the sidebar at its default position.
        }
    });
})();
</script>
@yield('footer_script')
@if(auth()->check() && auth()->user()->hasRole(['user', 'admin']))
<script>
(function () {
    var storageKey = 'bigbyte.pending-order-dings.' + {{ (int) auth()->id() }} + '.' + {{ json_encode(session()->getId()) }};
    var audioUrl = "{{ asset('assets/audio/new_order_ding.mp3') }}";
    var queued = 0;
    var playing = false;
    var waitingForGesture = false;
    var initialized = false;
    var previousIds = {};
    var unlockButton = null;

    function showUnlockButton() {
        if (unlockButton || !document.body) return;
        unlockButton = document.createElement('button');
        unlockButton.type = 'button';
        unlockButton.textContent = 'Enable order sounds';
        unlockButton.setAttribute('aria-label', 'Enable pending order sounds');
        unlockButton.style.cssText = 'position:fixed;right:16px;bottom:16px;z-index:1100;border:0;border-radius:24px;padding:11px 16px;background:#203c96;color:#fff;font:600 14px DM Sans,Arial,sans-serif;box-shadow:0 3px 12px rgba(0,0,0,.24);cursor:pointer';
        unlockButton.addEventListener('click', resumeOnGesture);
        document.body.appendChild(unlockButton);
    }

    function hideUnlockButton() {
        if (!unlockButton) return;
        unlockButton.remove();
        unlockButton = null;
    }

    try {
        var saved = JSON.parse(sessionStorage.getItem(storageKey) || 'null');
        if (saved && Array.isArray(saved.ids)) {
            initialized = true;
            previousIds = saved.ids.reduce(function (result, id) {
                result[String(id)] = true;
                return result;
            }, {});
            queued = Math.max(0, parseInt(saved.queued, 10) || 0);
        }
    } catch (error) {}

    function saveState() {
        try {
            sessionStorage.setItem(storageKey, JSON.stringify({
                ids: Object.keys(previousIds),
                queued: queued
            }));
        } catch (error) {}
    }

    function resumeOnGesture() {
        if (!waitingForGesture) return;
        waitingForGesture = false;
        window.removeEventListener('pointerdown', resumeOnGesture, true);
        window.removeEventListener('keydown', resumeOnGesture, true);
        hideUnlockButton();
        playNext();
    }

    function playNext() {
        if (playing || queued < 1) return;
        playing = true;
        var audio = new Audio(audioUrl);
        var finished = false;
        function finish(success) {
            if (finished) return;
            finished = true;
            if (success) queued -= 1;
            playing = false;
            if (!success) {
                waitingForGesture = true;
                window.addEventListener('pointerdown', resumeOnGesture, true);
                window.addEventListener('keydown', resumeOnGesture, true);
                showUnlockButton();
            }
            saveState();
            if (success) window.setTimeout(playNext, 250);
        }
        audio.addEventListener('ended', function () { finish(true); }, { once: true });
        audio.addEventListener('error', function () { finish(false); }, { once: true });
        audio.play().catch(function () {
            finish(false);
        });
    }

    function poll() {
        fetch("{{ url('bigbyte-app/order-alerts/pending') }}", {
            credentials: 'same-origin',
            cache: 'no-store',
            headers: { 'Accept': 'application/json' }
        }).then(function (response) {
            if (!response.ok) throw new Error('Order alert request failed.');
            return response.json();
        }).then(function (body) {
            var ids = Array.isArray(body.pending_ids) ? body.pending_ids.map(String) : [];
            var recentIds = Array.isArray(body.recent_ids) ? body.recent_ids.map(String) : [];
            var current = {};
            ids.concat(recentIds).forEach(function (id) { current[id] = true; });
            if (!initialized) {
                queued += ids.length;
                initialized = true;
            } else {
                recentIds.forEach(function (id) {
                    if (!previousIds[id]) queued += 1;
                });
            }
            previousIds = current;
            saveState();
            playNext();
        }).catch(function () {});
    }

    poll();
    window.setInterval(poll, 10000);
})();
</script>
@endif
</html>
