@php
    $viewer = $viewer ?? auth()->user();
@endphp
@if($viewer && ($viewer->isAdmin() || $viewer->isPmManager()))
    <div class="workflow-undo-row in-house-undo-row">
        <span>Need to correct this step? Saved files and entered details will be retained.</span>
        <form method="POST"
              action="{{ route('requests.in-house.workflow.undo', ['propertyRequest' => $propertyRequest, 'stage' => $stage]) }}"
              data-admin-password-form
              data-action-title="Undo {{ $label }}"
              data-action-description="{{ $cascadeMessage ?? 'Saved files and entered details will be retained.' }}">
            @csrf
            @method('PATCH')
            <input type="hidden" name="current_password" data-admin-password-field>
            <button class="button button-undo" type="submit" aria-label="Undo {{ $label }}">
                <span aria-hidden="true">&#8630;</span> Undo {{ $label }}
            </button>
        </form>
    </div>
@endif
