@php
    $registrationRequest = $relatedRequests->first(fn ($linked) => $linked->request_type === 'LTO Registration Fees'
        && !in_array(strtoupper(trim($linked->status)), ['CANCELLED', 'REJECTED'], true));
    $registrationItem = $registrationRequest?->items->firstWhere('lto_record_id', $rec->id);
    $documents = $rec->wasImportedClosed() ? $rec->importedRegistrationDocuments : ($registrationItem?->registrationDocuments ?? collect());
    $uploaded = $documents->whereIn('document_type', array_keys(\App\Models\VehicleRegistrationDocument::TYPES))->unique('document_type')->count();
    $href = $rec->wasImportedClosed() ? route('lto.show', $rec).'#imported-registration-documents'
        : ($registrationRequest ? route('rfp.show', $registrationRequest).'#registration-documents' : route('lto.show', $rec));
    $note = match (true) {
        $rec->wasImportedClosed() => '',
        $registrationItem?->registration_correction_requested_at !== null => 'Corrections requested',
        $registrationItem?->registrationDocumentsVerified() => '',
        $uploaded === 2 => '',
        $registrationRequest === null => 'No registration request yet',
        default => '',
    };
@endphp
@include('components.registration-progress', ['total' => 2, 'label' => 'OR / CR uploads for vehicle '.$rec->cs_no])
