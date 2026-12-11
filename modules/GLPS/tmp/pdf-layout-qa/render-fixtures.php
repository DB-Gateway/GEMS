<?php

require dirname(__DIR__, 2).'/vendor/autoload.php';
$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

$outputDirectory = dirname(__DIR__).'/pdfs';
if (! is_dir($outputDirectory)) {
    mkdir($outputDirectory, 0777, true);
}
$service = app(App\Services\RfpPdf::class);
foreach ([false, true] as $hasPlateRequest) {
    $vehicle = new App\Models\LtoRecord([
        'brand' => 'HONDA', 'branch' => 'HONDA MAKATI', 'region' => 'NCR',
        'customer' => 'Sample Vehicle Owner', 'cs_no' => 'CS-00123', 'engine_no' => 'ENG-00123',
        'chassis_no' => 'VIN-00123', 'model' => 'CITY 1.5 RS CVT',
        'lto_fee' => 5817, 'pnp_fee' => 200, 'misc_fee' => 150,
    ]);
    $snapshot = $vehicle->getAttributes();
    if ($hasPlateRequest) {
        $snapshot['additional_fees'] = [[
            'item_name' => 'Regular Plate Request', 'plate_number' => '', 'amount' => '123.45',
        ]];
    }
    $total = 6167 + ($hasPlateRequest ? 123.45 : 0);
    $item = new App\Models\PaymentRequestItem([
        'lto_record_id' => 1, 'item_description' => 'Registration fees', 'amount' => $total, 'unit_snapshot' => $snapshot,
    ]);
    $item->setRelation('record', $vehicle);
    $rfp = new App\Models\PaymentRequest([
        'rfp_number' => 'RFP-QA-001', 'request_series_code' => 'HON NCR 10 099 26',
        'request_type' => 'LTO Registration Fees', 'requested_date' => '2026-10-26',
        'from_region' => 'NCR', 'brand' => 'HONDA', 'check_pay_to' => 'AUGUSTO CEASAR CRUZ',
        'payment_mode' => 'Check', 'total_amount' => $total, 'status' => 'For Approval',
        'rate_snapshot' => ['branch' => 'HONDA MAKATI', 'processing_channel' => 'Gateway Liaison'],
    ]);
    $rfp->forceFill(['created_at' => '2026-10-26 10:00:00']);
    $rfp->setRelation('requestedBy', new App\Models\User(['name' => 'Sample LTO Staff']));
    $rfp->setRelation('items', new Illuminate\Database\Eloquent\Collection([$item]));
    $name = $hasPlateRequest ? 'with-plate-request' : 'without-plate-request';
    file_put_contents($outputDirectory.'/'.$name.'.pdf', $service->render($rfp));
    echo $name." exported\n";
}
