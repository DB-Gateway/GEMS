<?php

$directory = __DIR__;
$read = static function (string $path): array {
    $xml = simplexml_load_file($path);
    if ($xml === false) {
        throw new RuntimeException('Unable to read '.$path);
    }
    $cases = [];
    $types = [];
    foreach ($xml->xpath('//testcase') as $case) {
        $key = (string) $case['class'].'::'.(string) $case['name'];
        $result = ['class' => (string) $case['class'], 'name' => (string) $case['name'], 'status' => 'passed'];
        foreach (['failure', 'error', 'skipped'] as $status) {
            if (isset($case->{$status})) {
                $node = $case->{$status};
                $result += ['type' => (string) $node['type'], 'detail' => trim((string) $node)];
                $result['status'] = $status;
                $type = $status.':'.(string) $node['type'];
                $types[$type] = ($types[$type] ?? 0) + 1;
                break;
            }
        }
        $cases[$key] = $result;
    }
    return ['cases' => $cases, 'types' => $types];
};

$source = $read($directory.'/source.xml');
$integrated = $read($directory.'/integrated.xml');
$counts = static function (array $data): array {
    $result = ['total' => count($data['cases']), 'passed' => 0, 'failure' => 0, 'error' => 0, 'skipped' => 0];
    foreach ($data['cases'] as $case) {
        ++$result[$case['status']];
    }
    return $result;
};
$newFailures = [];
$resolved = [];
$changedTypes = [];
$changedAssertions = [];
$extra = [];
$missing = [];
$signature = static function (array $case): array {
    $detail = str_replace('\\', '/', $case['detail']);
    $detail = str_replace([
        'C:/xampp/htdocs/JR-files/GETMS - Module/modules/GLPS',
        'C:/xampp/htdocs/JR-files/GLPS',
    ], '<app>', $detail);
    $detail = str_replace('http://127.0.0.1:8006', 'http://localhost', $detail);
    preg_match_all('~<app>/tests/[^\r\n]+?\.php:\d+~', $detail, $locations);
    $lines = array_values(array_filter(explode("\n", $detail), static fn (string $line): bool => trim($line) !== ''));

    return ['message' => mb_substr(trim($lines[1] ?? $lines[0] ?? ''), 0, 240), 'assertions' => $locations[0]];
};
foreach ($integrated['cases'] as $key => $case) {
    if (! isset($source['cases'][$key])) {
        $extra[$key] = $case['status'];
        continue;
    }
    $original = $source['cases'][$key];
    if (in_array($case['status'], ['failure', 'error'], true)
        && ! in_array($original['status'], ['failure', 'error'], true)) {
        $newFailures[$key] = $case;
    }
    if (in_array($original['status'], ['failure', 'error'], true)
        && $case['status'] === 'passed') {
        $resolved[$key] = $original;
    }
    if (in_array($case['status'], ['failure', 'error'], true)
        && in_array($original['status'], ['failure', 'error'], true)
        && [$case['status'], $case['type']] !== [$original['status'], $original['type']]) {
        $changedTypes[$key] = ['source' => $original, 'integrated' => $case];
    }
    if (in_array($case['status'], ['failure', 'error'], true)
        && in_array($original['status'], ['failure', 'error'], true)
        && $signature($case) !== $signature($original)) {
        $changedAssertions[$key] = ['source' => $signature($original), 'integrated' => $signature($case)];
    }
}
foreach ($source['cases'] as $key => $case) {
    if (! isset($integrated['cases'][$key])) {
        $missing[$key] = $case['status'];
    }
}
$report = [
    'source' => ['counts' => $counts($source), 'types' => $source['types']],
    'integrated' => ['counts' => $counts($integrated), 'types' => $integrated['types']],
    'new_failures' => $newFailures,
    'resolved_failures' => $resolved,
    'changed_failure_types' => $changedTypes,
    'changed_failure_assertions' => $changedAssertions,
    'extra_integrated_tests' => $extra,
    'missing_integrated_tests' => $missing,
];
file_put_contents($directory.'/comparison.json', json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
echo json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR), PHP_EOL;
