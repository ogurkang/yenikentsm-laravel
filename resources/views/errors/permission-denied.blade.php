<!doctype html>
<html lang="tr">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ $notice['title'] }} | Yenikent Su Market</title>
</head>
<body>
    <main>
        <h1>{{ $notice['title'] }}</h1>
        <p><a href="{{ url('/') }}">Ana sayfaya dön</a></p>
        <dialog id="permission-notice" open aria-labelledby="notice-title" aria-describedby="notice-message notice-resolution">
            <h2 id="notice-title">{{ $notice['title'] }}</h2>
            <p id="notice-message">{{ $notice['message'] }}</p>
            <p id="notice-resolution">{{ $notice['resolution'] }}</p>
            <form method="dialog">
                <button autofocus>Kapat</button>
            </form>
        </dialog>
    </main>
    <script>
        const notice = document.getElementById('permission-notice');
        if (typeof notice.showModal === 'function') {
            notice.removeAttribute('open');
            notice.showModal();
        }
    </script>
</body>
</html>
