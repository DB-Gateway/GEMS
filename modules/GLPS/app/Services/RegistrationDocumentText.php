<?php

namespace App\Services;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use RuntimeException;
use Smalot\PdfParser\Config;
use Smalot\PdfParser\Parser;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;
use Throwable;

/** Extract document text locally. Uploaded document content never becomes a command. */
class RegistrationDocumentText
{
    private const MAX_FILE_BYTES = 10 * 1024 * 1024;

    private const MAX_TEXT_BYTES = 512 * 1024;

    private const OCR_CACHE_VERSION = 'v3';

    private const OCR_CACHE_TTL_SECONDS = 900;

    public function __construct(private readonly RegistrationDocumentImage $images) {}

    public function extract(string $path, string $mimeType): string
    {
        $path = realpath($path) ?: '';
        if ($path === '' || ! is_file($path) || ! is_readable($path) || filesize($path) > self::MAX_FILE_BYTES) {
            throw new RuntimeException('The registration document is unreadable or exceeds 10 MB. Upload a readable OR/CR file.');
        }

        if (! in_array($mimeType, ['application/pdf', 'image/jpeg', 'image/png'], true)) {
            throw new RuntimeException('Upload an OR/CR document as PDF, JPG/JPEG, or PNG.');
        }

        $maxPages = max(1, min(5, (int) config('registration-documents.ocr.max_pages', 3)));
        if ($mimeType === 'application/pdf') {
            $document = null;
            try {
                $parserConfig = new Config;
                $parserConfig->setRetainImageContent(false);
                $parserConfig->setDecodeMemoryLimit(32 * 1024 * 1024);
                $parserConfig->setMaxNestingDepth(100);
                $document = (new Parser([], $parserConfig))->parseFile($path);
            } catch (Throwable) {
                // Poppler can still read some scanned PDFs that the text parser cannot.
            }

            if ($document !== null) {
                if (count($document->getPages()) > $maxPages) {
                    throw new RuntimeException("The registration document exceeds {$maxPages} pages. Upload only the OR or CR pages.");
                }

                try {
                    $text = $this->cleanText($document->getText());
                    if ($this->hasRegistrationFields($text)) {
                        return $text;
                    }
                } catch (Throwable) {
                    // Image-only or unsupported text falls through to local OCR.
                }
            }
        } else {
            $dimensions = @getimagesize($path);
            if ($dimensions === false || $dimensions[0] * $dimensions[1] > 25000000) {
                throw new RuntimeException('The OR/CR image is unreadable or too large. Upload a clear image of up to 25 megapixels.');
            }
        }

        if (! config('registration-documents.ocr.enabled', true)) {
            throw new RuntimeException('This OR/CR needs OCR. Ask the system administrator to enable local registration document OCR.');
        }

        $tesseract = $this->executable('tesseract', 'REGISTRATION_OCR_TESSERACT');
        $languages = (string) config('registration-documents.ocr.languages', 'eng+spa');
        if (! preg_match('/\A[a-zA-Z0-9_]+(?:\+[a-zA-Z0-9_]+)*\z/', $languages)) {
            throw new RuntimeException('Registration OCR languages are invalid. Ask the system administrator to check REGISTRATION_OCR_LANGUAGES.');
        }

        $pdftoppm = $mimeType === 'application/pdf'
            ? $this->executable('pdftoppm', 'REGISTRATION_OCR_PDFTOPPM')
            : null;
        $tessdata = trim((string) config('registration-documents.ocr.tessdata', ''));
        $cacheKey = $this->ocrCacheKey($path, $mimeType, $languages, $tessdata, $maxPages);
        if ($cacheKey !== null) {
            $cachedText = $this->readCachedText($cacheKey);
            if ($cachedText !== null) {
                return $cachedText;
            }
        }

        $deadline = microtime(true) + max(5, min(90, (int) config('registration-documents.ocr.timeout', 45)));
        $directory = $this->temporaryDirectory();

        try {
            $images = [$path];
            if ($mimeType === 'application/pdf') {
                $this->runProcess([
                    $pdftoppm, '-f', '1', '-l', (string) ($maxPages + 1),
                    '-r', '300', '-scale-to', '3500', '-gray', '-png', $path, $directory.DIRECTORY_SEPARATOR.'page',
                ], $deadline, 'The PDF could not be read for OR/CR verification. Upload an unencrypted, readable PDF.');

                $images = glob($directory.DIRECTORY_SEPARATOR.'page-*.png') ?: [];
                natsort($images);
                if (count($images) > $maxPages) {
                    throw new RuntimeException("The registration document exceeds {$maxPages} pages. Upload only the OR or CR pages.");
                }
                if ($images === []) {
                    throw new RuntimeException('No readable pages were found in the OR/CR PDF. Upload a clear scan.');
                }
            }

            $text = [];
            $identifierLanguages = in_array('eng', explode('+', $languages), true) ? 'eng' : $languages;
            foreach ($images as $index => $rawImage) {
                $image = $this->images->prepare($rawImage, $directory.DIRECTORY_SEPARATOR.'prepared-'.$index.'.png');
                $output = $directory.DIRECTORY_SEPARATOR.'text-'.$index;
                $command = [$tesseract, $image, $output, '-l', $languages, '--psm', '3', '--dpi', '300', '-c', 'preserve_interword_spaces=1'];
                if ($tessdata !== '') {
                    array_push($command, '--tessdata-dir', $tessdata);
                }
                array_push($command, 'txt', 'tsv');
                $this->runProcess($command, $deadline, 'OCR could not read the OR/CR. Upload a clear scan, or ask the administrator to check Tesseract and the configured language data.', 4);
                $result = $output.'.txt';
                if (! is_file($result) || filesize($result) > self::MAX_TEXT_BYTES) {
                    throw new RuntimeException('OCR did not produce readable OR/CR text. Upload a clearer document.');
                }
                $pageText = file_get_contents($result);
                $tsv = $output.'.tsv';
                if (is_file($tsv) && filesize($tsv) <= 4 * self::MAX_TEXT_BYTES) {
                    $buildHocrCommand = static function (string $crop, int $mode) use ($tesseract, $identifierLanguages, $tessdata): array {
                        $command = [$tesseract, $crop, 'stdout', '-l', $identifierLanguages, '--psm', (string) $mode, '--dpi', '300'];
                        if ($tessdata !== '') {
                            array_push($command, '--tessdata-dir', $tessdata);
                        }
                        array_push(
                            $command,
                            '-c', 'tessedit_char_whitelist=ABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789',
                            '-c', 'load_system_dawg=0',
                            '-c', 'load_freq_dawg=0',
                            '-c', 'load_number_dawg=0',
                            '-c', 'load_punc_dawg=0',
                            '-c', 'load_bigram_dawg=0',
                            '-c', 'load_unambig_dawg=0',
                            '-c', 'hocr_char_boxes=1',
                            '-c', 'lstm_choice_mode=2',
                            'hocr',
                        );

                        return $command;
                    };

                    $pageText = $this->images->refine(
                        $image,
                        $pageText,
                        file_get_contents($tsv),
                        $directory,
                        function (string $crop, int $mode, bool $identifiers) use ($tesseract, $languages, $identifierLanguages, $tessdata, $deadline): string {
                            $lang = $identifiers ? $identifierLanguages : $languages;
                            $command = [$tesseract, $crop, 'stdout', '-l', $lang, '--psm', (string) $mode, '--dpi', '300'];
                            if ($tessdata !== '') {
                                array_push($command, '--tessdata-dir', $tessdata);
                            }
                            if ($identifiers) {
                                array_push(
                                    $command,
                                    '-c', 'tessedit_char_whitelist=ABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789',
                                    '-c', 'load_system_dawg=0',
                                    '-c', 'load_freq_dawg=0',
                                    '-c', 'load_number_dawg=0',
                                    '-c', 'load_punc_dawg=0',
                                    '-c', 'load_bigram_dawg=0',
                                    '-c', 'load_unambig_dawg=0',
                                );
                            }

                            return $this->runProcess($command, $deadline, 'OCR could not read a registration document field. Upload a clearer scan.');
                        },
                        $rawImage,
                        null,
                        function (array $jobs) use ($buildHocrCommand, $deadline): array {
                            if ($jobs === [] || ($deadline - microtime(true)) <= 1.5) {
                                return array_fill(0, count($jobs), '');
                            }
                            $commands = array_map(
                                static fn (array $job): array => $buildHocrCommand($job['path'], $job['mode']),
                                $jobs
                            );

                            return $this->runProcessesParallel($commands, $deadline, 'OCR could not read a registration document field. Upload a clearer scan.');
                        },
                    );
                }
                $text[] = $pageText;
            }

            $text = $this->cleanText(implode("\n\n", $text));
            if (! preg_match('/[\p{L}\p{N}]/u', $text)) {
                throw new RuntimeException('No text could be read from this OR/CR. Upload a clear, upright scan.');
            }
            if ($cacheKey !== null) {
                $this->writeCachedText($cacheKey, $text);
            }

            return $text;
        } finally {
            foreach (glob($directory.DIRECTORY_SEPARATOR.'*') ?: [] as $file) {
                if (is_file($file) || is_link($file)) {
                    @unlink($file);
                }
            }
            @rmdir($directory);
        }
    }

    private function cleanText(string $text): string
    {
        if (strlen($text) > self::MAX_TEXT_BYTES) {
            throw new RuntimeException('The OR/CR contains too much text. Upload only the registration document pages.');
        }

        // Keep horizontal spacing: CR tables have multiple labels above one row of values.
        return trim(str_replace(["\r\n", "\r", "\0", "\f"], ["\n", "\n", '', "\n"], $text));
    }

    private function hasRegistrationFields(string $text): bool
    {
        // A scan may have only a selectable watermark/footer. That is not its
        // registration text layer, so let OCR read the actual page contents.
        foreach ([
            '/\b(?:NAME|RECEIVED\s+FROM)\b/iu',
            '/\bADDRESS\b/iu',
            '/\bPLATE\s*(?:NO\.?|NUMBER|#)?\b/iu',
            '/\b(?:MV[\s-]*FILE|FILE)\s*(?:NO\.?|NUMBER|#)\b/iu',
        ] as $field) {
            if (! preg_match($field, $text)) {
                return false;
            }
        }

        return ! preg_match('/\bCERTIFICATE\s+OF\s+REGISTRATION\b/iu', $text)
            || (preg_match('/\bENGINE\b/iu', $text) && preg_match('/\bCHASS?IS\b/iu', $text));
    }

    private function executable(string $name, string $setting): string
    {
        $configured = trim((string) config('registration-documents.ocr.'.$name, ''));
        $private = storage_path('app/private/ocr-tools/'.($name === 'pdftoppm' ? 'poppler/bin/pdftoppm' : 'tesseract/tesseract').(PHP_OS_FAMILY === 'Windows' ? '.exe' : ''));
        $executable = $configured !== '' ? $configured : (is_file($private) ? $private : (new ExecutableFinder)->find($name));

        if (! $executable || (strpbrk($executable, '/\\') !== false && ! is_file($executable))) {
            throw new RuntimeException("This OR/CR needs local OCR. Ask the system administrator to install {$name} and set {$setting}.");
        }

        return $executable;
    }

    private function temporaryDirectory(): string
    {
        $directory = storage_path('app/private/registration-ocr/'.bin2hex(random_bytes(16)));
        if (! @mkdir($directory, 0700, true) && ! is_dir($directory)) {
            throw new RuntimeException('The server cannot create private OCR working files. Ask the system administrator to check storage permissions.');
        }

        return $directory;
    }

    private function runProcess(array $command, float $deadline, string $failureMessage, int $threads = 1): string
    {
        $remaining = $deadline - microtime(true);
        if ($remaining <= 0) {
            throw new RuntimeException('OR/CR text verification timed out. Upload a clear document with fewer pages.');
        }

        try {
            $process = new Process($command, null, ['OMP_THREAD_LIMIT' => (string) $threads], null, min(30, $remaining));
            $process->run();
        } catch (Throwable $exception) {
            throw new RuntimeException($failureMessage, 0, $exception);
        }

        if (! $process->isSuccessful()) {
            throw new RuntimeException($failureMessage);
        }

        return $process->getOutput();
    }

    /**
     * Execute multiple short OCR commands concurrently while strictly enforcing the shared deadline.
     *
     * @param  list<list<string>>  $commands
     * @return list<string>
     */
    private function runProcessesParallel(array $commands, float $deadline, string $failureMessage): array
    {
        if (count($commands) === 1) {
            return [$this->runProcess($commands[0], $deadline, $failureMessage)];
        }

        $remaining = $deadline - microtime(true);
        if ($remaining <= 0) {
            throw new RuntimeException('OR/CR text verification timed out. Upload a clear document with fewer pages.');
        }

        $processes = [];
        try {
            foreach ($commands as $index => $command) {
                $process = new Process($command, null, ['OMP_THREAD_LIMIT' => '1'], null, min(20, $remaining));
                $process->start();
                $processes[$index] = $process;
            }

            while (true) {
                $running = false;
                foreach ($processes as $process) {
                    if ($process->isRunning()) {
                        $running = true;
                        $process->checkTimeout();
                    }
                }
                if (! $running) {
                    break;
                }
                if (microtime(true) >= $deadline) {
                    throw new RuntimeException('OR/CR text verification timed out. Upload a clear document with fewer pages.');
                }
                usleep(3000);
            }

            $outputs = [];
            foreach ($processes as $index => $process) {
                if (! $process->isSuccessful()) {
                    throw new RuntimeException($failureMessage);
                }
                $outputs[$index] = $process->getOutput();
            }

            return $outputs;
        } catch (RuntimeException $exception) {
            throw $exception;
        } catch (Throwable $exception) {
            throw new RuntimeException($failureMessage, 0, $exception);
        } finally {
            foreach ($processes as $process) {
                if ($process->isRunning()) {
                    $process->stop(0);
                }
            }
        }
    }

    private function ocrCacheKey(string $path, string $mimeType, string $languages, string $tessdata, int $maxPages): ?string
    {
        $fileHash = @hash_file('sha256', $path);
        if ($fileHash === false) {
            return null;
        }

        return 'registration_ocr:'.self::OCR_CACHE_VERSION.':'.hash(
            'sha256',
            implode('|', [$fileHash, $mimeType, $languages, $tessdata, (string) $maxPages])
        );
    }

    private function readCachedText(string $cacheKey): ?string
    {
        try {
            $payload = Cache::get($cacheKey);
            if (! is_string($payload) || $payload === '') {
                return null;
            }
            $text = Crypt::decryptString($payload);
            if ($text === '' || strlen($text) > self::MAX_TEXT_BYTES || ! preg_match('/[\p{L}\p{N}]/u', $text)) {
                return null;
            }

            return $text;
        } catch (Throwable) {
            return null;
        }
    }

    private function writeCachedText(string $cacheKey, string $text): void
    {
        try {
            Cache::put($cacheKey, Crypt::encryptString($text), self::OCR_CACHE_TTL_SECONDS);
        } catch (Throwable) {
            // Cache unavailability must never fail local OCR.
        }
    }
}
