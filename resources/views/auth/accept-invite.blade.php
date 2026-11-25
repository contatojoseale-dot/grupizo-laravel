@php
    $translatedCopy = is_array($invite)
        ? array_pad(explode(':organization', __('auth.invite.organization', ['organization' => ':organization']), 2), 2, '')
        : ['', ''];
@endphp
<x-layouts.auth :page-title="__('auth.invite.title')" :page-description="__('auth.invite.description')">
    <div class="form-heading">
        <h2>{{ is_array($invite) ? __('auth.invite.invited') : __('auth.invite.unavailable') }}</h2>
        <p>
            @if (is_array($invite))
                {{ $translatedCopy[0] }}<strong>{{ $invite['organization_name'] }}</strong>{{ $translatedCopy[1] }}
            @else
                {{ __('auth.invite.expired') }}
            @endif
        </p>
    </div>
    @if ($errorsList !== [])
        <div class="alert alert-error" role="alert">
            @foreach ($errorsList as $error)
                <p>{{ $error }}</p>
            @endforeach
        </div>
    @endif
    @if (is_array($invite))
        <form method="post" action="{{ route('invite.accept.store') }}" class="auth-form">
            @csrf
            <label class="field"><span>{{ __('common.name') }}</span><input value="{{ $invite['invited_name'] }}" disabled></label>
            <label class="field"><span>{{ __('common.email') }}</span><input value="{{ $invite['email'] }}" disabled></label>
            <label class="field"><span>{{ $existingUser ? __('auth.invite.current_password') : __('auth.register.create_password') }}</span><input type="password" name="password" required minlength="8" maxlength="128" autocomplete="{{ $existingUser ? 'current-password' : 'new-password' }}"></label>
            @if (!$existingUser)
                <label class="field"><span>{{ __('auth.invite.confirm_password') }}</span><input type="password" name="password_confirmation" required minlength="8" maxlength="128" autocomplete="new-password"></label>
            @endif
            <input type="hidden" name="selector" value="{{ $selector }}">
            <input type="hidden" name="token" value="{{ $token }}">
            <button data-busy-label="{{ __('common.feedback.actions.confirming') }}" class="button button-primary" type="submit">{{ __('auth.invite.submit') }}</button>
        </form>
    @endif
    <p class="form-switch"><a href="{{ route('login') }}">{{ __('auth.invite.back') }}</a></p>
    @push('scripts')
        <script src="{{ \App\Support\AssetVersion::scriptUrl('invitation-link.js') }}" defer></script>
    @endpush
</x-layouts.auth>
