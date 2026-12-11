@php
    $percent = $total > 0 ? (int) round(100 * $uploaded / $total) : 0;
@endphp
<div @class(['registration-progress', 'registration-progress--complete' => $total > 0 && $uploaded === $total])>
    <a href="{{ $href }}" class="registration-progress-label">OR / CR uploads <strong>{{ $uploaded }} / {{ $total }}</strong></a>
    <div class="registration-progress-track" @if($total > 0) role="progressbar" aria-label="{{ $label }}" aria-valuemin="0" aria-valuemax="{{ $total }}" aria-valuenow="{{ $uploaded }}" aria-valuetext="{{ $uploaded }} of {{ $total }} OR / CR documents uploaded ({{ $percent }}%)" @endif>
        <span class="registration-progress-fill" style="width: {{ $percent }}%"></span>
    </div>
    <span class="registration-progress-note">{{ $note }}</span>
</div>
