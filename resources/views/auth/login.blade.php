<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Sign In - FlowerTrack IMS</title>

    @vite(['resources/css/app.css', 'resources/css/login.css', 'resources/js/login.js'])
    @include('shared.media-tools')
</head>

<body class="login-page">
    <main class="login-card">
        <img class="login-logo" src="{{ asset('images/gemmas-logo.png') }}" alt="Gemma's Flower Shop">

        @if (session('status'))
            <div class="alert alert-success small" role="status" data-notification="success">
                {{ session('status') }}
            </div>
        @endif

        @if ($errors->any())
            <div class="alert alert-danger small" role="alert">
                {{ $errors->first() }}
            </div>
        @endif

        <form method="POST" action="{{ route('login.store') }}">
            @csrf

            <div class="login-field">
                <label for="email" class="form-label fw-semibold">
                    Email
                </label>

                <input
                    type="email"
                    id="email"
                    name="email"
                    class="form-control"
                    value="{{ old('email') }}"
                    maxlength="254"
                    autocomplete="username"
                    required
                    autofocus
                >
            </div>

            <div class="login-field">
                <label for="password" class="form-label fw-semibold">
                    Password
                </label>

                <div class="login-password">
                    <input
                        type="password"
                        id="password"
                        name="password"
                        class="form-control"
                        autocomplete="current-password"
                        required
                    >
                    <button type="button" class="login-toggle" aria-label="Show password" aria-controls="password" hidden>
                        <i class="bi bi-eye" aria-hidden="true"></i>
                    </button>
                </div>
            </div>

            <button type="submit" class="btn btn-success w-100">
                Sign In
            </button>
        </form>
    </main>
    @include('components.loading')
</body>
</html>
