<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>@yield('title', 'Results') · vector-lite benchmark</title>
    <link rel="stylesheet" href="{{ asset('css/app.css') }}?v={{ filemtime(public_path('css/app.css')) }}">
</head>
<body>
<header class="topbar">
    <a class="brand" href="{{ route('dashboard') }}">vector-lite <span>benchmark</span></a>
    <nav class="nav">
        <a href="{{ route('dashboard') }}" @class(['active' => request()->routeIs('dashboard')])>Results</a>
        <a href="{{ route('compare') }}" @class(['active' => request()->routeIs('compare')])>vector-lite versions</a>
        <a href="{{ route('runs.create') }}" @class(['active' => request()->routeIs('runs.create')])>Run</a>
        <a href="{{ route('runs.index') }}" @class(['active' => request()->routeIs('runs.index', 'runs.show')])>History</a>
        <a href="{{ route('status') }}" @class(['active' => request()->routeIs('status')])>Setup</a>
    </nav>
    <div class="right small muted">
        <a href="https://github.com/ThaKladd/vector-lite-benchmark">GitHub</a> ·
        <a href="https://github.com/ThaKladd/vector-lite">vector-lite</a>
    </div>
</header>
<main>
    @yield('content')
</main>
@stack('scripts')
</body>
</html>
