@extends('auth.password-layout')

@section('title', 'Reset your password')

@section('content')
    <form method="POST" action="{{ route('password.reset.send') }}">
        @csrf
        <div class="form-group">
            <label for="email">Email</label>
            <input type="email" id="email" name="email" value="{{ old('email') }}" autocomplete="username" required>
        </div>
        <button type="submit" class="btn">Send Password Reset Link</button>
    </form>
@endsection
