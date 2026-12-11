@if (session('status'))
    <div class="auth-message auth-message--status" role="status">{{ session('status') }}</div>
@endif
@if ($errors->any())
    <div id="auth-errors" class="auth-message auth-message--error" role="alert">
        <ul>
            @foreach ($errors->all() as $error)
                <li>{{ $error }}</li>
            @endforeach
        </ul>
    </div>
@endif
