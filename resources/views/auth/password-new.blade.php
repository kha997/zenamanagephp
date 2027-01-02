@extends('auth.password-layout')

@section('title', 'Choose a new password')

@section('content')
    <div id="link-missing" class="alert alert-error" role="alert" hidden>This link is incomplete. Please open it again from the email, or request a new one.</div>
    <noscript><div class="alert alert-error">Please turn on JavaScript to choose a new password.</div></noscript>

    <form method="POST" action="{{ route('password.reset.store') }}" id="new-password-form" hidden>
        @csrf
        <input type="hidden" name="token">
        <div class="form-group">
            <label for="email">Email</label>
            <input type="email" id="email" name="email" autocomplete="username" readonly required>
        </div>
        <div class="form-group">
            <label for="password">New password</label>
            <input type="password" id="password" name="password" autocomplete="new-password" aria-describedby="password-hint" required>
            <p class="hint" id="password-hint">At least 8 characters, with an uppercase and a lowercase letter, a number and a special character.</p>
        </div>
        <div class="form-group">
            <label for="password_confirmation">Repeat the new password</label>
            <input type="password" id="password_confirmation" name="password_confirmation" autocomplete="new-password" required>
        </div>
        <button type="submit" class="btn">Change Password</button>
    </form>
    <p class="links"><a href="{{ route('password.reset') }}">Request a new link</a></p>

    <script>
        // The link carries its token after the '#', which browsers never send to a server. It is kept for this tab only, so that
        // the form survives an error page, and taken out of the address bar and the history.
        (function () {
            var key = 'zena-password-reset';
            var form = document.getElementById('new-password-form');
            var missing = document.getElementById('link-missing');
            function read() {
                var link = window.location.hash.slice(1);
                if (link) {
                    sessionStorage.setItem(key, link);
                    history.replaceState(null, '', window.location.pathname);
                } else {
                    link = sessionStorage.getItem(key) || '';
                }
                var values = new URLSearchParams(link);
                var complete = Boolean(values.get('token') && values.get('email'));
                form.elements.token.value = values.get('token') || '';
                form.elements.email.value = values.get('email') || '';
                form.hidden = !complete;
                missing.hidden = complete;
            }
            read();
            // A newer link opened in this same tab changes only the part after the '#', without loading the page again.
            window.addEventListener('hashchange', read);
        })();
    </script>
@endsection
