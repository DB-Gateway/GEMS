<?php

namespace App\Services;

use GdImage;

/** Improve scan legibility without using the entered vehicle values as OCR hints. */
class RegistrationDocumentImage
{
    public function __construct(private readonly RegistrationIdentifierOcr $identifiers = new RegistrationIdentifierOcr) {}

    public function prepare(string $path, string $output): string
    {
        $size = @getimagesize($path);
        if (! extension_loaded('gd') || ! $size || $size[0] * $size[1] > 10000000) {
            return $path;
        }
        $scale = min(3, 3200 / max($size[0], $size[1]));
        $source = $this->open($path, $size[2]);
        if (! $source) {
            return $path;
        }
        try {
            if ($scale >= 1.25) {
                // IMG_HERMITE avoids PHP GD's bicubic wraparound/staircasing artifacts on small text.
                $image = imagescale($source, (int) round($size[0] * $scale), (int) round($size[1] * $scale), IMG_HERMITE);
                if (! $image) {
                    return $path;
                }
                try {
                    imagefilter($image, IMG_FILTER_GRAYSCALE);

                    // Fast compression level 1 avoids zlib slowdowns and large uncompressed disk writes.
                    return imagepng($image, $output, 1) ? $output : $path;
                } finally {
                    imagedestroy($image);
                }
            }

            imagefilter($source, IMG_FILTER_GRAYSCALE);

            return imagepng($source, $output, 1) ? $output : $path;
        } finally {
            imagedestroy($source);
        }
    }

    /**
     * @param  callable(string, int, bool): string  $readCrop
     * @param  null|callable(string, int): string  $readHocr
     * @param  null|callable(list<array{path: string, mode: int}>): list<string>  $readHocrBatch
     */
    public function refine(
        string $path,
        string $text,
        string $tsv,
        string $directory,
        callable $readCrop,
        ?string $originalPath = null,
        ?callable $readHocr = null,
        ?callable $readHocrBatch = null,
    ): string {
        $size = @getimagesize($path);
        if (! extension_loaded('gd') || ! $size || $size[0] * $size[1] > 10000000) {
            return $text;
        }
        $words = $this->words($tsv);
        $source = null;
        $originalSource = null;
        $originalSize = null;
        if ($originalPath !== null && $originalPath !== $path) {
            $candidateSize = @getimagesize($originalPath);
            if ($candidateSize && $candidateSize[0] * $candidateSize[1] <= 25000000) {
                $originalSize = $candidateSize;
            }
        }
        $cropIndex = 0;

        $hocrBatch = $readHocrBatch ?? ($readHocr !== null
            ? static fn (array $jobs): array => array_map(
                static fn (array $job): string => $readHocr($job['path'], $job['mode']),
                $jobs
            )
            : null);

        $read = function (array $box, int $mode, bool $identifiers = false, bool $invert = false) use ($path, $size, $directory, $readCrop, &$source, &$cropIndex): string {
            $source ??= $this->open($path, $size[2]);
            if (! $source) {
                return '';
            }
            $crop = $this->crop($source, $box, $invert);
            try {
                $output = $directory.'/region-'.($cropIndex++).'.png';
                if (! imagepng($crop, $output, 0)) {
                    return '';
                }

                return trim($readCrop($output, $mode, $identifiers));
            } finally {
                imagedestroy($crop);
            }
        };

        $prepareIdentifierJob = function (array $prepBox, array $cellBounds) use (
            $path, $size, $originalPath, $originalSize, &$source, &$originalSource
        ): ?array {
            if ($originalPath !== null && $originalSize !== null) {
                $originalSource ??= $this->open($originalPath, $originalSize[2]);
            }
            if ($originalSource && $originalSize !== null) {
                $sx = $originalSize[0] / max(1, $size[0]);
                $sy = $originalSize[1] / max(1, $size[1]);
                $minX = (int) floor($cellBounds[0] * $sx);
                $minY = (int) floor($cellBounds[1] * $sy);
                $maxX = (int) ceil($cellBounds[2] * $sx);
                $maxY = (int) ceil($cellBounds[3] * $sy);

                $ox = max($minX, (int) floor($prepBox[0] * $sx) - 4);
                $oy = max($minY, (int) floor($prepBox[1] * $sy) - 3);
                $ox2 = min($maxX, (int) ceil(($prepBox[0] + $prepBox[2]) * $sx) + 4);
                $oy2 = min($maxY, (int) ceil(($prepBox[1] + $prepBox[3]) * $sy) + 3);

                return [
                    'source' => $originalSource,
                    'box' => [$ox, $oy, max(1, $ox2 - $ox), max(1, $oy2 - $oy)],
                ];
            }

            $source ??= $this->open($path, $size[2]);
            if (! $source) {
                return null;
            }
            $cx = max($cellBounds[0], $prepBox[0] - 8);
            $cy = max($cellBounds[1], $prepBox[1] - 6);
            $cx2 = min($cellBounds[2], $prepBox[0] + $prepBox[2] + 8);
            $cy2 = min($cellBounds[3], $prepBox[1] + $prepBox[3] + 6);

            return [
                'source' => $source,
                'box' => [$cx, $cy, max(1, $cx2 - $cx), max(1, $cy2 - $cy)],
            ];
        };

        try {
            // Recover white-on-black CERTIFICATE OF REGISTRATION banner when full-page OCR misses it.
            if (! preg_match('/^\h*CERTIFICATE\h+OF\h+REGISTRATION\b/imu', $text)) {
                $bannerHeaders = $this->findTableHeaders($words, false);
                if (isset($bannerHeaders['CHASSIS']) && (isset($bannerHeaders['ENGINE']) || isset($bannerHeaders['VIN']) || isset($bannerHeaders['FILE']))) {
                    $anchor = $bannerHeaders['PLATE'] ?? $bannerHeaders['ENGINE'] ?? $bannerHeaders['CHASSIS'];
                    $leftX = isset($bannerHeaders['PLATE'])
                        ? $bannerHeaders['PLATE']['x'] - 20
                        : max(0, $anchor['x'] - (int) round($size[0] * 0.25));
                    $title = $read(
                        [$leftX, $anchor['y'] - (int) round($anchor['h'] * 6.0), (int) round($size[0] * 0.44), (int) round($anchor['h'] * 5.2)],
                        6,
                        false,
                        true
                    );
                    if (preg_match('/\bCERTIFICATE\h+OF\h+REGISTRATION\b/iu', $title)) {
                        $text = "CERTIFICATE OF REGISTRATION\n".$text;
                    }
                }
            }

            $refinedTableCells = false;
            $tableValues = [];
            if (preg_match('/^\h*CERTIFICATE\h+OF\h+REGISTRATION\b/imu', $text)) {
                $headers = $this->findTableHeaders($words, $hocrBatch !== null);
                $rowBottomY = $this->findIdentifierRowBottom($words, $headers, $hocrBatch !== null);
                $pendingBatchJobs = [];
                $pendingMeta = [];

                foreach (['ENGINE' => 'CHASSIS', 'CHASSIS' => 'VIN'] as $label => $rightLabel) {
                    if (! isset($headers[$label]) || $rowBottomY === null) {
                        continue;
                    }
                    $left = $headers[$label];
                    $rightX = $this->identifierColumnRightEdge($headers, $words, $label, $rightLabel, $hocrBatch !== null);
                    if ($rightX === null || $rightX <= $left['x']) {
                        continue;
                    }
                    $values = array_values(array_filter($words, fn ($word) => $word['x'] >= $left['x']
                        && $rightX > $word['x'] + $word['w']
                        && $word['y'] > $left['y'] + $left['h']
                        && $rowBottomY > $word['y'] + $word['h']
                        && preg_match('/[A-Z0-9]/', $word['text'])));
                    if (! $values) {
                        continue;
                    }
                    $original = implode(' ', array_column($values, 'text'));
                    $cellBounds = [
                        $left['x'],
                        $left['y'] + $left['h'] + 2,
                        $rightX - 2,
                        $rowBottomY - 2,
                    ];

                    if ($hocrBatch === null) {
                        if (min(array_column($values, 'confidence')) >= 85) {
                            continue;
                        }
                        // Only reread an identifier cell, never a VIN or unrelated note.
                        if (! preg_match('/\A[A-Z0-9,. ]{8,24}\z/D', $original)) {
                            continue;
                        }
                        $x = min(array_column($values, 'x'));
                        $y = min(array_column($values, 'y'));
                        $width = max(array_map(fn ($word) => $word['x'] + $word['w'], $values)) - $x;
                        $height = max(array_map(fn ($word) => $word['y'] + $word['h'], $values)) - $y;
                        $value = $read([$x - 8, $y - 6, $width + 16, $height + 12], 7, true);
                        if (! preg_match('/\A(?=[A-Z0-9]*[A-Z])(?=[A-Z0-9]*[0-9])[A-Z0-9]{8,24}\z/D', $value)) {
                            continue;
                        }
                        $tableValues[$label] = $value;
                        $pattern = implode('\h+', array_map(fn ($word) => preg_quote($word['text'], '/'), $values));
                        $text = preg_replace('/(?<![\p{L}\p{N}])'.$pattern.'(?![\p{L}\p{N}])/u', $value, $text, 1) ?? $text;

                        continue;
                    }

                    if (! preg_match('/\A[A-Z0-9,._|:\-\' ]{6,28}\z/D', $original)) {
                        continue;
                    }
                    $x = min(array_column($values, 'x'));
                    $y = min(array_column($values, 'y'));
                    $width = max(array_map(fn ($word) => $word['x'] + $word['w'], $values)) - $x;
                    $height = max(array_map(fn ($word) => $word['y'] + $word['h'], $values)) - $y;

                    $origScaleY = $originalSize ? ($originalSize[1] / max(1, $size[1])) : 1.0;
                    $origHeight = $height * $origScaleY;
                    $needsRefine = min(array_column($values, 'confidence')) < 96
                        || $origHeight <= 28
                        || count($values) > 1
                        || (bool) preg_match('/[B86GS530O1I2Z,._|:\-\']/', $original);
                    $refinedTableCells = true;

                    if (! $needsRefine) {
                        $clean = preg_replace('/\s+/', '', $original);
                        if (preg_match('/\A(?=[A-Z0-9]*[A-Z])(?=[A-Z0-9]*[0-9])[A-Z0-9]{8,24}\z/D', $clean)) {
                            $tableValues[$label] = $clean;
                        }

                        continue;
                    }

                    $job = $prepareIdentifierJob([$x, $y, $width, $height], $cellBounds);
                    if ($job !== null) {
                        $pendingBatchJobs[$label] = $job;
                        $pendingMeta[$label] = $values;
                    }
                }

                // Run ENGINE and CHASSIS identifier OCR concurrently in batched parallel waves.
                if ($hocrBatch !== null && $pendingBatchJobs !== []) {
                    $batchValues = $this->identifiers->readCells($pendingBatchJobs, $directory, $cropIndex, $hocrBatch);
                    foreach ($batchValues as $label => $value) {
                        if (! preg_match('/\A(?=[A-Z0-9]*[A-Z])(?=[A-Z0-9]*[0-9])[A-Z0-9]{8,24}\z/D', $value)) {
                            continue;
                        }
                        $tableValues[$label] = $value;
                        $pattern = implode('\h+', array_map(fn ($word) => preg_quote($word['text'], '/'), $pendingMeta[$label]));
                        $text = preg_replace('/(?<![\p{L}\p{N}])'.$pattern.'(?![\p{L}\p{N}])/u', $value, $text, 1) ?? $text;
                    }
                }

                // If Tesseract's page layout split any heading out of a visually aligned CR table row
                // (e.g. PLATE NO. moved off the ENGINE/CHASSIS line, causing column shift), bind each
                // visually verified cell value inline to its own heading.
                $rowHeadersAligned = isset($headers['ENGINE'], $headers['CHASSIS'])
                    && abs($headers['ENGINE']['y'] - $headers['CHASSIS']['y']) <= 2 * $headers['ENGINE']['h'];
                $hasPlateOnRow = isset($headers['PLATE'], $headers['ENGINE'])
                    && $headers['ENGINE']['x'] > $headers['PLATE']['x']
                    && abs($headers['ENGINE']['y'] - $headers['PLATE']['y']) <= 2 * $headers['PLATE']['h'];
                $rowFractured = $rowHeadersAligned && ($hasPlateOnRow
                    ? ! preg_match('/\bPLATE\b.*\bENGINE\b.*\bCHASS?IS\b/iu', $text)
                    : ! preg_match('/\bENGINE\b.*\bCHASS?IS\b/iu', $text));
                if ($hocrBatch !== null && $tableValues !== [] && $rowFractured) {
                    if ($hasPlateOnRow && $rowBottomY !== null) {
                        $plateWords = array_values(array_filter($words, fn ($word) => $word['x'] >= $headers['PLATE']['x']
                            && $headers['ENGINE']['x'] > $word['x'] + $word['w']
                            && $word['y'] > $headers['PLATE']['y'] + $headers['PLATE']['h']
                            && $rowBottomY > $word['y'] + $word['h']
                            && preg_match('/[A-Z0-9]/', $word['text'])));
                        if ($plateWords !== []) {
                            usort($plateWords, fn ($a, $b) => $a['x'] <=> $b['x']);
                            $plateText = implode(' ', array_column($plateWords, 'text'));
                            $text = preg_replace('/(\bPLATE\h*(?:NO\.?|NUMBER))(?=\h*$|\h{2,})/imu', '$1: '.$plateText, $text, 1) ?? $text;
                        }
                    }
                    if (isset($tableValues['ENGINE'])) {
                        $text = preg_replace('/(\bENGINE\h*(?:NO\.?|NUMBER))(?=\h*$|\h{2,})/imu', '$1: '.$tableValues['ENGINE'], $text, 1) ?? $text;
                    }
                    if (isset($tableValues['CHASSIS'])) {
                        $text = preg_replace('/(\bCHASS?IS\h*(?:NO\.?|NUMBER))(?=\h*$|\h{2,})/imu', '$1: '.$tableValues['CHASSIS'], $text, 1) ?? $text;
                    }
                }
            }

            // Also refine inline ENGINE NO. / CHASSIS NO. values printed on ORs or single-column CRs.
            if ($hocrBatch !== null && ! $refinedTableCells) {
                $text = $this->refineInlineIdentifiers($words, $text, $size, $directory, $cropIndex, $prepareIdentifierJob, $hocrBatch);
            }

            if (preg_match('/^\h*CERTIFICATE\h+OF\h+REGISTRATION\b/imu', $text)) {
                foreach ($words as $heading) {
                    if (strtoupper(trim($heading['text'], ' .:')) !== 'COLOR') {
                        continue;
                    }
                    // Read the entire color cell separately: CR colors can occupy two lines.
                    $right = array_filter($words, fn ($word) => $word['x'] > $heading['x'] + $heading['w']
                        && abs($word['y'] - $heading['y']) < $heading['h'] / 2);
                    $below = array_filter($words, fn ($word) => $word['y'] > $heading['y'] + 2 * $heading['h']
                        && abs($word['x'] - $heading['x']) < 3 * $heading['h']
                        && strtoupper(trim($word['text'], ' .:')) === 'SERIES');
                    if (! $right || ! $below) {
                        continue;
                    }
                    $left = $heading['x'];
                    $top = $heading['y'] + (int) ceil($heading['h'] * .7) + 3;
                    $rightEdge = min(array_column($right, 'x')) - 10;
                    $bottom = min(array_column($below, 'y')) - 12;
                    if ($rightEdge <= $left || $bottom <= $top || $bottom - $top > 10 * $heading['h']) {
                        continue;
                    }
                    $cellWords = array_values(array_filter($words, fn ($word) => $word['x'] >= $left
                        && $rightEdge >= $word['x'] + $word['w'] && $word['y'] >= $top && $bottom >= $word['y'] + $word['h']));
                    if (! $cellWords) {
                        continue;
                    }
                    // Skip re-reading a crisp, confident, single-line uppercase color cell.
                    $minColorConf = min(array_column($cellWords, 'confidence'));
                    $ySpan = max(array_column($cellWords, 'y')) - min(array_column($cellWords, 'y'));
                    $joinedColor = implode(' ', array_column($cellWords, 'text'));
                    if ($minColorConf >= 90 && $ySpan <= (int) round($heading['h'] * 0.6)
                        && preg_match('/^[A-Z][A-Z\h\/-]{2,120}$/D', $joinedColor)) {
                        break;
                    }
                    $color = $read([$left, $top, $rightEdge - $left, $bottom - $top], 6);
                    $color = preg_replace('/\s+/u', ' ', trim($color));
                    if (! preg_match('/^[A-Z][A-Z\h\/-]{2,120}$/D', $color)) {
                        continue;
                    }
                    $pattern = implode('\s+', array_map(fn ($word) => preg_quote($word['text'], '/'), $cellWords));
                    $text = preg_replace('/(?<![\p{L}\p{N}])'.$pattern.'(?![\p{L}\p{N}])/u', $color, $text, 1) ?? $text;
                    break;
                }
            }

            if (! preg_match('/^\h*OFFICIAL\h+RECEIPT\b/imu', $text)) {
                foreach ($words as $word) {
                    if (strtoupper($word['text']) !== 'RECEIVED') {
                        continue;
                    }
                    // White receipt titles on a dark box can disappear in page segmentation.
                    // OCR the printed title above RECEIVED FROM; do not infer it from a filename.
                    $title = $read([$word['x'] - 20, $word['y'] - 5 * $word['h'], (int) ($size[0] * .25), (int) ($word['h'] * 4.5)], 6, false, true);
                    if (preg_match('/\bOFFICIAL\h+RECEIPT\b/u', $title)) {
                        $text = "OFFICIAL RECEIPT\n".$text;
                    }
                    break;
                }
            }

            // Recover an underlined bold customer name under RECEIVED FROM if full-page layout analysis dropped it.
            if (preg_match('/^\h*OFFICIAL\h+RECEIPT\b/imu', $text)
                && preg_match('/(\bRECEIVED\h+FROM\b[^\n]*\n)(\s*(?=\bADDRESS\b))/iu', $text)) {
                $receivedWord = null;
                foreach ($words as $word) {
                    if (strtoupper($word['text']) === 'RECEIVED') {
                        $receivedWord = $word;
                        break;
                    }
                }
                if ($receivedWord !== null) {
                    $addressWord = null;
                    foreach ($words as $word) {
                        if (strtoupper(trim($word['text'], ' .:')) === 'ADDRESS'
                            && $word['y'] > $receivedWord['y'] + $receivedWord['h']
                            && $word['y'] < $receivedWord['y'] + 12 * $receivedWord['h']) {
                            $addressWord = $word;
                            break;
                        }
                    }
                    if ($addressWord !== null) {
                        $bandTop = $receivedWord['y'] + $receivedWord['h'] + 2;
                        $bandHeight = $addressWord['y'] - $bandTop - 2;
                        if ($bandHeight > 8) {
                            $recovered = $read(
                                [max(0, $receivedWord['x'] - 20), $bandTop, (int) round($size[0] * 0.65), $bandHeight],
                                6
                            );
                            $recovered = preg_replace('/\s+/u', ' ', trim($recovered)) ?? '';
                            if ($recovered !== '' && preg_match('/[\p{L}]/u', $recovered)) {
                                $text = preg_replace(
                                    '/(\bRECEIVED\h+FROM\b[^\n]*\n)(\s*(?=\bADDRESS\b))/iu',
                                    '$1'.$recovered."\n".'$2',
                                    $text,
                                    1
                                ) ?? $text;
                            }
                        }
                    }
                }
            }

            return $text;
        } finally {
            if ($source) {
                imagedestroy($source);
            }
            if ($originalSource) {
                imagedestroy($originalSource);
            }
        }
    }

    /**
     * Locate CR identifier table headings (PLATE, ENGINE, CHASSIS, VIN, FILE).
     *
     * @return array<string, array{x: int, y: int, w: int, h: int, confidence: float, text: string}>
     */
    private function findTableHeaders(array $words, bool $fuzzy): array
    {
        $headers = [];
        foreach ($words as $word) {
            $label = strtoupper(trim($word['text'], ' []|.,:‘’'));
            if (in_array($label, ['PLATE', 'ENGINE', 'CHASSIS', 'VIN', 'FILE'], true) && ! isset($headers[$label])) {
                $headers[$label] = $word;
            } elseif ($fuzzy && $label === 'CHASIS' && ! isset($headers['CHASSIS'])) {
                $headers['CHASSIS'] = $word;
            }
        }

        return $headers;
    }

    private function findIdentifierRowBottom(array $words, array $headers, bool $fuzzy): ?int
    {
        if (isset($headers['FILE'])) {
            return $headers['FILE']['y'];
        }
        if (! $fuzzy) {
            return null;
        }
        $anchor = $headers['ENGINE'] ?? $headers['CHASSIS'] ?? null;
        if (! $anchor) {
            return null;
        }
        $candidates = [];
        foreach ($words as $word) {
            $label = strtoupper(trim($word['text'], ' []|.,:‘’'));
            if (! in_array($label, ['FILE', 'FEE', 'VEHICLE', 'MAKE', 'BRAND'], true)) {
                continue;
            }
            if ($word['y'] > $anchor['y'] + 2 * $anchor['h'] && $word['y'] < $anchor['y'] + 14 * $anchor['h']) {
                $candidates[] = $word['y'];
            }
        }

        return $candidates !== [] ? min($candidates) : null;
    }

    private function identifierColumnRightEdge(array $headers, array $words, string $label, string $rightLabel, bool $fuzzy): ?int
    {
        $left = $headers[$label];
        if (isset($headers[$rightLabel])) {
            $right = $headers[$rightLabel];
            if ($right['x'] > $left['x'] && abs($right['y'] - $left['y']) <= 2 * $left['h']) {
                return $right['x'];
            }
        }
        if (! $fuzzy || $label !== 'CHASSIS' || ! isset($headers['ENGINE'])) {
            return null;
        }
        $engine = $headers['ENGINE'];
        if ($left['x'] <= $engine['x'] || abs($left['y'] - $engine['y']) > 2 * $engine['h']) {
            return null;
        }
        $colWidth = $left['x'] - $engine['x'];
        $expectedVinX = $left['x'] + $colWidth;

        // Check for a slightly misread VIN heading (e.g. "ve") aligned on the same row.
        foreach ($words as $word) {
            if ($word['x'] > $left['x'] + (int) round($colWidth * 0.75)
                && $word['x'] < $expectedVinX + (int) round($colWidth * 0.25)
                && abs($word['y'] - $left['y']) <= 2 * $left['h']) {
                return $word['x'];
            }
        }

        // Fall back to equal-width column geometry strictly inside CHASSIS (never extending into VIN).
        return $left['x'] + (int) round($colWidth * 0.97);
    }

    /**
     * Refine inline `ENGINE NO: <value>` or `CHASSIS NO: <value>` labels on ORs or non-table layouts concurrently.
     *
     * @param  callable(array, array): ?array  $prepareIdentifierJob
     * @param  callable(list<array{path: string, mode: int}>): list<string>  $hocrBatch
     */
    private function refineInlineIdentifiers(
        array $words,
        string $text,
        array $size,
        string $directory,
        int &$cropIndex,
        callable $prepareIdentifierJob,
        callable $hocrBatch,
    ): string {
        $jobs = [];
        $targets = [];
        $count = count($words);
        for ($i = 0; $i < $count; $i++) {
            $label = strtoupper(trim($words[$i]['text'], ' []|.,:‘’'));
            if (! in_array($label, ['ENGINE', 'CHASSIS', 'CHASIS'], true)) {
                continue;
            }
            $anchor = $words[$i];
            $lineWords = array_values(array_filter($words, fn ($w) => $w['x'] > $anchor['x'] + $anchor['w']
                && abs(($w['y'] + $w['h'] / 2) - ($anchor['y'] + $anchor['h'] / 2)) <= max($anchor['h'], $w['h'])));
            usort($lineWords, fn ($a, $b) => $a['x'] <=> $b['x']);

            $valueWord = null;
            foreach ($lineWords as $candidate) {
                $clean = strtoupper(trim($candidate['text'], ' .:#-'));
                if (in_array($clean, ['NO', 'NUMBER', ''], true)) {
                    continue;
                }
                if (in_array($clean, ['CHASSIS', 'CHASIS', 'VIN', 'PLATE', 'FILE'], true)) {
                    $valueWord = null;
                    break;
                }
                if (preg_match('/\A[A-Z0-9,._|:\-\']{8,24}\z/D', $candidate['text']) && preg_match('/[0-9]/', $candidate['text'])) {
                    $valueWord = $candidate;
                }
                break;
            }
            if (! $valueWord) {
                continue;
            }
            $bounds = [
                max(0, $valueWord['x'] - 12),
                max(0, $valueWord['y'] - 10),
                min($size[0] - 1, $valueWord['x'] + $valueWord['w'] + 12),
                min($size[1] - 1, $valueWord['y'] + $valueWord['h'] + 10),
            ];
            $job = $prepareIdentifierJob([$valueWord['x'], $valueWord['y'], $valueWord['w'], $valueWord['h']], $bounds);
            if ($job !== null) {
                $key = count($jobs);
                $jobs[$key] = $job;
                $targets[$key] = $valueWord['text'];
            }
        }

        if ($jobs === []) {
            return $text;
        }

        $values = $this->identifiers->readCells($jobs, $directory, $cropIndex, $hocrBatch);
        foreach ($values as $key => $value) {
            if (! preg_match('/\A(?=[A-Z0-9]*[A-Z])(?=[A-Z0-9]*[0-9])[A-Z0-9]{8,24}\z/D', $value)) {
                continue;
            }
            $pattern = preg_quote($targets[$key], '/');
            $text = preg_replace('/(?<![\p{L}\p{N}])'.$pattern.'(?![\p{L}\p{N}])/u', $value, $text, 1) ?? $text;
        }

        return $text;
    }

    private function words(string $tsv): array
    {
        $words = [];
        foreach (explode("\n", trim($tsv)) as $line) {
            $cells = explode("\t", rtrim($line, "\r"), 12);
            if (count($cells) !== 12 || $cells[0] !== '5' || trim($cells[11]) === '') {
                continue;
            }
            $words[] = ['x' => (int) $cells[6], 'y' => (int) $cells[7], 'w' => (int) $cells[8], 'h' => (int) $cells[9],
                'confidence' => (float) $cells[10], 'text' => trim($cells[11])];
        }

        return $words;
    }

    private function open(string $path, int $type): GdImage|false
    {
        return match ($type) {
            IMAGETYPE_JPEG => @imagecreatefromjpeg($path),
            IMAGETYPE_PNG => @imagecreatefrompng($path),
            default => false,
        };
    }

    private function crop(GdImage $source, array $box, bool $invert): GdImage
    {
        [$x, $y, $width, $height] = array_map('intval', $box);
        $x = max(0, min(imagesx($source) - 1, $x));
        $y = max(0, min(imagesy($source) - 1, $y));
        $width = max(1, min(imagesx($source) - $x, $width));
        $height = max(1, min(imagesy($source) - $y, $height));
        $image = imagecreatetruecolor($width + 40, $height + 40);
        imagefill($image, 0, 0, $invert ? 0x000000 : 0xFFFFFF);
        imagecopy($image, $source, 20, 20, $x, $y, $width, $height);
        if ($invert) {
            imagefilter($image, IMG_FILTER_NEGATE);
        }

        return $image;
    }
}
