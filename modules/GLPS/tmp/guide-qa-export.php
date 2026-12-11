<?php

require dirname(__DIR__).'/vendor/autoload.php';

$app = require dirname(__DIR__).'/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
Illuminate\Support\Facades\DB::connection()->enableQueryLog();
$book = (new App\Services\VehicleTemplate)->create();
$target = __DIR__.'/guide-qa.xlsx';
(new PhpOffice\PhpSpreadsheet\Writer\Xlsx($book))->save($target);
$queries = Illuminate\Support\Facades\DB::getQueryLog();
$queryTypes = array_unique(array_map(fn ($query) => strtoupper(strtok(ltrim($query['query']), ' ')), $queries));
$vehicle = $book->getSheetByName('Vehicle - Guide');
$sections = [];
for ($row = 5; $row <= $vehicle->getHighestDataRow(); $row++) {
    $brand = (string) $vehicle->getCell("A{$row}")->getValue();
    if (in_array($brand, ['FUSO', 'iCAR'], true)) {
        $sections[$brand][] = $row;
    }
}
echo json_encode(['path' => $target, 'sheets' => $book->getSheetNames(), 'data_rows' => $vehicle->getHighestDataRow(), 'sections' => $sections, 'database_query_types' => array_values($queryTypes)], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
