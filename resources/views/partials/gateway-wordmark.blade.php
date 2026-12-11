<span class="gateway-wordmark{{ ($animated ?? false) ? ' gateway-wordmark--animated' : '' }}" aria-hidden="true">
    <span class="gateway-wordmark__art">
        <span class="gateway-wordmark__reveal">
            <img class="gateway-wordmark__image" src="{{ asset('images/gateway-wordmark-with-trademark.svg') }}" alt="" width="455" height="114">
        </span>
        <span class="gateway-wordmark__cursor"></span>
    </span>
    <span class="gateway-wordmark__property">
        <span class="gateway-wordmark__property-letters">@foreach (str_split('PROPERTY') as $letter)<span class="gateway-wordmark__property-letter">{{ $letter }}</span>@endforeach</span>
        <span class="gateway-wordmark__property-cursor"></span>
    </span>
</span>
