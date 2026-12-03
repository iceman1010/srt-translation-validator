<?php

namespace SrtValidator;

use LanguageDetection\Language;

/**
 * Command-line front end for the subtitle translation validator.
 *
 * Expects exactly two positional arguments (the original and the translated
 * subtitle file), compares them, and prints a human-readable report. The
 * expected translation language is auto-detected unless given with --lang.
 */
final class Cli
{
    public const EXIT_OK = 0;
    public const EXIT_DEFECTS = 1;
    public const EXIT_ERROR = 2;

    private const AUTO_DETECT_MIN_CHARS = 500;
    private const REPORT_WIDTH = 66;

    public static function run(array $argv): int
    {
        $options = self::parseOptions(array_slice($argv, 1));

        if ($options === null) {
            return self::fail('unknown option or missing option value', in_array('--json', array_slice($argv, 1), true), true);
        }

        $json = $options['json'];

        if ($options['help']) {
            echo self::usage();
            return self::EXIT_OK;
        }

        if ($options['version']) {
            echo self::versionString() . "\n";
            return self::EXIT_OK;
        }

        if ($options['update'] !== null) {
            return self::update($options['update'] === '' ? null : $options['update']);
        }

        $files = $options['files'];

        if ($options['readability']) {
            return self::runReadability($files, $options);
        }

        if (count($files) !== 2) {
            return self::fail(sprintf('expected exactly two subtitle files, got %d', count($files)), $json, true);
        }

        [$original, $translation] = $files;

        foreach ([$original, $translation] as $path) {
            if (!is_file($path) || !is_readable($path)) {
                return self::fail('file does not exist or is not readable: ' . $path, $json);
            }
        }

        $detector = self::createLanguageDetector();

        $lang = $options['lang'] ?? self::autoDetectLanguage($translation, $detector);
        if ($lang === null) {
            return self::fail("could not auto-detect the language of '{$translation}'. Pass the expected language with --lang", $json);
        }

        $validator = new SrtTranslationValidator($detector);
        $validator->setTimestampTolerance($options['tolerance']);
        $validator->setStrict($options['strict']);
        $validator->setMaxLossRatio($options['max_loss_ratio']);
        $validator->setMaxDriftRatio($options['max_drift_ratio']);
        $validator->setSourceLanguage($options['source_lang']);
        $validator->setMaxMergeRatio($options['max_merge_ratio']);
        $validator->setMaxVerbatimRatio($options['max_verbatim_ratio']);
        $validator->setMaxNearVerbatimRatio($options['max_near_verbatim_ratio']);
        $validator->setMaxScriptRatio($options['max_script_ratio']);
        $validator->setMaxErrors($options['max_errors']);

        $result = $validator->validate($original, $translation, $lang);

        echo $json
            ? self::renderJson($original, $translation, $lang, $options['tolerance'], $result)
            : self::renderReport($original, $translation, $lang, $options['tolerance'], $result);

        return $result['valid'] ? self::EXIT_OK : self::EXIT_DEFECTS;
    }

    /**
     * Single-file readability audit: lists every caption that exceeds the
     * readability limits. Purely advisory - the verdict and defect machinery
     * are not involved, but the file's format-gate verdict IS reported (a
     * structurally invalid file must not read as a clean advisory report).
     * Exit code is 0 only when no caption is problematic AND the file
     * passed the format check.
     */
    private static function runReadability(array $files, array $options): int
    {
        $json = $options['json'];

        if (count($files) !== 1) {
            return self::fail(sprintf('--readability expects exactly one subtitle file, got %d', count($files)), $json, true);
        }
        $file = $files[0];

        if (!is_file($file) || !is_readable($file)) {
            return self::fail('file does not exist or is not readable: ' . $file, $json);
        }

        try {
            $blocks = SubtitleLoader::loadFile($file)->getInternalFormat();
        } catch (\Throwable $e) {
            return self::fail('could not parse the subtitle file: ' . $file, $json);
        }

        // Profile lookup needs a language: explicit --lang wins, otherwise
        // the file's dominant language is detected.
        $lang = $options['lang'] ?? self::autoDetectLanguage($file, self::createLanguageDetector());

        try {
            $checker = new ReadabilityChecker();
            $analysis = $checker->analyze(
                $blocks,
                $options['max_cps'],
                $options['max_cpl'],
                $options['max_lines'],
                $lang,
                self::structureSummary((new SubtitleFormatValidator())->validateFile($file))
            );
        } catch (\Throwable $e) {
            // Profile loading fails loudly (missing/corrupt profiles file);
            // surface that as a usage error instead of an uncaught crash.
            return self::fail('readability audit failed: ' . $e->getMessage(), $json);
        }

        // Ordering and listing limits only affect what is printed, never the
        // file-wide stats or the exit code.
        $problems = $analysis['problems'];
        if ($options['worst_first']) {
            self::sortProblemsWorstFirst($problems);
        }
        $limit = $options['limit'];
        $shown = $limit !== null ? array_slice($problems, 0, $limit) : $problems;
        $truncated = $limit !== null && count($problems) > $limit;

        echo $json
            ? self::renderReadabilityJson($file, $analysis, $shown, $truncated)
            : self::renderReadabilityReport($file, $analysis, $shown, $truncated);

        // The audit stays advisory, but a structurally invalid file is a
        // real defect: the format check failed, so the file is likely
        // undeliverable no matter how comfortable its captions read.
        $structureValid = $analysis['structure']['valid'] ?? true;

        return (empty($analysis['problems']) && $structureValid) ? self::EXIT_OK : self::EXIT_DEFECTS;
    }

    /**
     * Compact format-gate verdict for the readability report: the valid
     * flag plus every parse error, so a broken file cannot present itself
     * as merely advisory reading-comfort findings.
     *
     * @param array{valid: bool, errors?: list<array{line: int, subtype: string, message: string}>} $formatResult
     * @return array{valid: bool, errors: list<array{line: int, subtype: string, message: string}>}
     */
    private static function structureSummary(array $formatResult): array
    {
        return [
            'valid' => (bool) ($formatResult['valid'] ?? false),
            'errors' => $formatResult['errors'] ?? [],
        ];
    }

    /**
     * Orders problems for triage: the most serious first - critical before
     * minor, then fastest reading speed, then caption number as a stable tie.
     *
     * @param list<array> $problems
     */
    private static function sortProblemsWorstFirst(array &$problems): void
    {
        usort($problems, static function (array $a, array $b): int {
            if ($a['severity'] !== $b['severity']) {
                return $a['severity'] === 'critical' ? -1 : 1;
            }
            $ca = $a['cps'] ?? null;
            $cb = $b['cps'] ?? null;
            if ($ca !== null && $cb !== null && $ca !== $cb) {
                return $ca < $cb ? 1 : -1;
            }
            if ($ca !== null) {
                return -1;
            }
            if ($cb !== null) {
                return 1;
            }
            return $a['caption'] <=> $b['caption'];
        });
    }

    /**
     * Reports a usage or environment error as JSON (machine mode) or as a
     * human-readable stderr message, and returns the error exit code.
     */
    private static function fail(string $message, bool $json, bool $showUsage = false): int
    {
        if ($json) {
            echo self::encodeJson(['error' => $message]);
            return self::EXIT_ERROR;
        }

        self::stderr("Error: {$message}.\n");
        if ($showUsage) {
            self::stderr("\n" . self::usage());
        }
        return self::EXIT_ERROR;
    }

    public static function versionString(): string
    {
        return 'srt-translation-validator v' . self::version();
    }

    /**
     * Self-update for the PHAR build: fetches the latest (or a specific)
     * release from GitHub and replaces the running archive with it.
     */
    private static function update(?string $targetVersion): int
    {
        $pharPath = \Phar::running(false);
        if (empty($pharPath)) {
            self::stderr("Error: --update can only be used with the PHAR build.\n");
            return self::EXIT_DEFECTS;
        }

        $repo = self::releaseRepo();
        $ctx = stream_context_create(['http' => [
            'header' => 'User-Agent: srt-translation-validator',
            'timeout' => 30,
        ]]);

        echo "Current version: " . self::version() . "\n";

        if ($targetVersion !== null && $targetVersion !== '') {
            $targetVersion = ltrim($targetVersion, 'v');
            $apiUrl = "https://api.github.com/repos/{$repo}/releases/tags/v{$targetVersion}";
        } else {
            $apiUrl = "https://api.github.com/repos/{$repo}/releases/latest";
        }

        $json = @file_get_contents($apiUrl, false, $ctx);
        if ($json === false) {
            echo ($targetVersion !== null && $targetVersion !== '')
                ? "Error: Version v{$targetVersion} not found.\n"
                : "Error: Failed to fetch release info from GitHub.\n";
            return self::EXIT_DEFECTS;
        }

        $release = json_decode($json, true);

        if (isset($release['message']) && $release['message'] === 'Not Found') {
            echo "Error: Version v{$targetVersion} not found.\n";
            return self::EXIT_DEFECTS;
        }

        $latestTag = $release['tag_name'] ?? '';
        if ($latestTag === '') {
            echo "Error: Could not determine version.\n";
            return self::EXIT_DEFECTS;
        }

        echo "Target version: {$latestTag}\n";

        if ($targetVersion === null && 'v' . self::version() === $latestTag) {
            echo "Already up to date.\n";
            return self::EXIT_OK;
        }

        $downloadUrl = null;
        foreach ($release['assets'] ?? [] as $asset) {
            if (($asset['name'] ?? '') === 'srt-translation-validator.phar') {
                $downloadUrl = $asset['browser_download_url'] ?? null;
                break;
            }
        }
        if ($downloadUrl === null) {
            echo "Error: PHAR asset not found in release {$latestTag}.\n";
            return self::EXIT_DEFECTS;
        }

        echo "Downloading {$latestTag}...\n";
        $tmpFile = tempnam(sys_get_temp_dir(), 'srt-update-');
        if (!file_put_contents($tmpFile, file_get_contents($downloadUrl))) {
            echo "Error: Download failed.\n";
            @unlink($tmpFile);
            return self::EXIT_DEFECTS;
        }

        $header = file_get_contents($tmpFile, false, null, 0, 64);
        if (!str_contains($header, 'php')) {
            echo "Error: Downloaded file does not appear to be a valid PHAR.\n";
            @unlink($tmpFile);
            return self::EXIT_DEFECTS;
        }

        if (!is_writable($pharPath)) {
            echo "Error: Cannot write to {$pharPath}\n";
            echo "Run with sudo: sudo php " . basename($pharPath) . " --update\n";
            @unlink($tmpFile);
            return self::EXIT_DEFECTS;
        }

        if (!@rename($tmpFile, $pharPath)) {
            echo "Error: Failed to replace PHAR.\n";
            @unlink($tmpFile);
            return self::EXIT_DEFECTS;
        }

        chmod($pharPath, 0755);

        echo "Updated to {$latestTag}.\n";
        return self::EXIT_OK;
    }

    /**
     * The GitHub repository the tool is released from ("owner/repo"). Injected
     * into the PHAR stub at build time; falls back for manually built archives.
     */
    private static function releaseRepo(): string
    {
        if (defined('SRT_RELEASE_REPO') && constant('SRT_RELEASE_REPO') !== '') {
            return constant('SRT_RELEASE_REPO');
        }
        return 'iceman1010/srt-translation-validator';
    }

    public static function version(): string
    {
        $version = defined('SRT_VALIDATOR_VERSION') ? constant('SRT_VALIDATOR_VERSION') : null;
        if ($version === null) {
            $versionFile = __DIR__ . '/../VERSION';
            $version = is_file($versionFile) ? trim((string)file_get_contents($versionFile)) : 'dev';
        }
        return $version !== '' ? $version : 'dev';
    }

    public static function usage(): string
    {
        $executable = basename($_SERVER['argv'][0] ?? 'srt-validator');
        return <<<TXT
Subtitle Translation Validator
Compares an original subtitle file against a translation and reports defects.

USAGE:
  {$executable} <original-file> <translation-file> [options]
  {$executable} <subtitle-file> --readability [options]

POSITIONAL ARGUMENTS:
  original-file       The reference subtitle file (SRT or WebVTT).
  translation-file    The subtitle file being validated (SRT or WebVTT).
  subtitle-file       A single subtitle file for the --readability audit (SRT or WebVTT).

OPTIONS:
  -l, --lang=CODE     Expected language of the translation (ISO 639-1, e.g. de).
                      Default: auto-detected from the translation text.
      --source-lang=CODE
                      Declared language of the original file, e.g. from the
                      job request. When it matches --lang, the verbatim/
                      untranslated gates are skipped (same-language
                      passthrough). Optional; for non-Latin targets this is
                      inferred from the source script automatically.
  -t, --tolerance=SEC Timestamp drift tolerance in seconds (default: 0.5).
  -j, --json          Output the report as JSON (machine-readable, for
                      scripts, agents and LLMs). Exit codes are unchanged.
      --readability   Readability audit of a single subtitle file: list every
                      caption that is too fast, too long or has too many
                      lines. Purely advisory; no verdict or defects.
      --max-cps=F     Max characters per second for --readability
                      (default: 20.0).
      --max-cpl=N     Max characters per line for --readability
                      (default: 42).
      --max-lines=N   Max lines per caption for --readability
                      (default: 2).
      --limit=N       Cap the readability listing to the first N problematic
                      captions (default: show all). The file-wide stats and
                      problems_by_type still cover every caption.
      --worst-first   In the readability listing, order problems for triage:
                      critical before minor, then fastest reading speed first.
      --strict        Fail on any error-severity defect, ignoring the
                       quality-ratio thresholds below.
       --max-loss-ratio=F      Max share of source captions with no
                               translation at all (default: 0.01).
        --max-drift-ratio=F    Max share of aligned captions with timestamp
                                drift beyond the tolerance (default: 0.02).
        --max-merge-ratio=F    Max share of source captions merged into
                                neighbouring translation captions
                                (default: 0.10).
         --max-verbatim-ratio=F Max share of aligned captions that may be
                                 verbatim copies of the source, i.e. no
                                 translation happened (default: 0.50).
         --max-near-verbatim-ratio=F
                                 Max share of aligned captions that may be
                                 identical or >=90% similar to the source;
                                 catches copies with light cosmetic edits
                                 (default: 0.50).
        --max-script-ratio=F   Max share of translation letters that may be
                                written in a script foreign to the target
                                language, e.g. Cyrillic in Hungarian
                                (default: 0, zero tolerance).
        --max-errors=N         Fail when more than N error-severity defects
                                are found, regardless of the ratios
                                (default: no limit).
  -h, --help          Show this help.
  -V, --version       Print the version and exit.
      --update[=ver]  Self-update the PHAR to the latest release (or to the
                      given version, e.g. --update=1.0.1). PHAR build only.

The verdict answers "is this translation usable?": captions that a
re-segmenting engine (e.g. DeepL) merely merged or split are reported as
warnings and never fail on their own; the ratios above decide how much
content loss, timestamp drift or wrong-language text is still tolerable.

EXIT CODES:
  0  The translation is usable (no threshold exceeded / no errors).
  1  The translation is not usable, or a --update failed.
  2  Usage error, or the validator could not run.

EXAMPLES:
  {$executable} original.srt translation.de.srt -l de
  {$executable} original.en.srt translated.srt
  {$executable} -t 0.2 -l de Movie.en.srt Movie.pt.srt
  {$executable} Movie.de.srt --readability
  {$executable} Movie.de.srt --readability --json --max-cps 15
  {$executable} Movie.de.srt --readability --limit 50 --worst-first

EXIT CODES for --readability:
  0  Every caption is within the readability limits.
  1  At least one caption exceeds a readability limit.
  2  Usage error, or the file could not be read or parsed.

NOTE: captions shorter than 0.2s carry no reliable reading-speed value; they
are counted in "Captions" but excluded from the cps stats and "Avg reading
speed".

TXT;
    }

    private static function parseOptions(array $args): ?array
    {
        $options = [
            'help' => false,
            'version' => false,
            'update' => null,
            'json' => false,
            'readability' => false,
            'lang' => null,
            'source_lang' => null,
            'tolerance' => 0.5,
            'strict' => false,
            'max_loss_ratio' => null,
            'max_drift_ratio' => null,
            'max_merge_ratio' => null,
            'max_verbatim_ratio' => null,
            'max_near_verbatim_ratio' => null,
            'max_script_ratio' => null,
            'max_errors' => null,
            'max_cps' => null,
            'max_cpl' => null,
            'max_lines' => null,
            'limit' => null,
            'worst_first' => false,
            'files' => [],
        ];

        // Normalize "--opt=value" into "--opt" + "value" so every option is
        // handled as one flag-with-value pattern.
        $normalized = [];
        foreach ($args as $arg) {
            if (strpos($arg, '--') === 0 && strpos($arg, '=') !== false) {
                $normalized[] = substr($arg, 0, (int)strpos($arg, '='));
                $normalized[] = substr($arg, (int)strpos($arg, '=') + 1);
            } else {
                $normalized[] = $arg;
            }
        }

        $count = count($normalized);
        for ($i = 0; $i < $count; $i++) {
            $arg = $normalized[$i];

            if ($arg === '--help' || $arg === '-h') {
                $options['help'] = true;
                continue;
            }

            if ($arg === '--version' || $arg === '-V') {
                $options['version'] = true;
                continue;
            }

            if ($arg === '--json' || $arg === '-j') {
                $options['json'] = true;
                continue;
            }

            if ($arg === '--readability') {
                $options['readability'] = true;
                continue;
            }

            $readabilityLimits = [
                '--max-cps' => 'max_cps',
                '--max-cpl' => 'max_cpl',
                '--max-lines' => 'max_lines',
            ];
            if (isset($readabilityLimits[$arg])) {
                $value = $normalized[++$i] ?? '';
                if ($arg === '--max-lines') {
                    if (!ctype_digit($value) || (int)$value < 1) {
                        return null;
                    }
                    $options['max_lines'] = (int)$value;
                } else {
                    if (!is_numeric($value) || (float)$value < 0) {
                        return null;
                    }
                    $options[$readabilityLimits[$arg]] = (float)$value;
                }
                continue;
            }

            if ($arg === '--limit') {
                $value = $normalized[++$i] ?? '';
                if (!ctype_digit($value) || (int)$value < 1) {
                    return null;
                }
                $options['limit'] = (int)$value;
                continue;
            }

            if ($arg === '--worst-first') {
                $options['worst_first'] = true;
                continue;
            }

            if ($arg === '--strict') {
                $options['strict'] = true;
                continue;
            }

            $ratioOptions = [
                '--max-loss-ratio' => 'max_loss_ratio',
                '--max-drift-ratio' => 'max_drift_ratio',
                '--max-merge-ratio' => 'max_merge_ratio',
                '--max-verbatim-ratio' => 'max_verbatim_ratio',
                '--max-near-verbatim-ratio' => 'max_near_verbatim_ratio',
                '--max-script-ratio' => 'max_script_ratio',
            ];
            if (isset($ratioOptions[$arg])) {
                $value = $normalized[++$i] ?? '';
                if (!is_numeric($value) || (float)$value < 0 || (float)$value > 1) {
                    return null;
                }
                $options[$ratioOptions[$arg]] = (float)$value;
                continue;
            }

            if ($arg === '--max-errors') {
                $value = $normalized[++$i] ?? '';
                if (!ctype_digit($value)) {
                    return null;
                }
                $options['max_errors'] = (int)$value;
                continue;
            }

            if ($arg === '--update') {
                // An optional version may follow; only consume it when it
                // looks like one, so filenames are never eaten.
                $next = $normalized[$i + 1] ?? null;
                if ($next !== null && preg_match('/^v?\d+(\.\d+)*$/', $next)) {
                    $options['update'] = ltrim($next, 'v');
                    $i++;
                } else {
                    $options['update'] = '';
                }
                continue;
            }

            if ($arg === '--lang' || $arg === '-l') {
                $value = $normalized[++$i] ?? '';
                if ($value === '') {
                    return null;
                }
                $options['lang'] = strtolower($value);
                continue;
            }

            if ($arg === '--source-lang') {
                $value = $normalized[++$i] ?? '';
                if ($value === '') {
                    return null;
                }
                $options['source_lang'] = strtolower($value);
                continue;
            }

            if ($arg === '--tolerance' || $arg === '-t') {
                $value = $normalized[++$i] ?? '';
                if (!is_numeric($value) || (float)$value < 0) {
                    return null;
                }
                $options['tolerance'] = (float)$value;
                continue;
            }

            if ($arg !== '' && $arg[0] === '-') {
                return null; // unknown option
            }

            $options['files'][] = $arg;
        }

        return $options;
    }

    /**
     * Detects the dominant language of a subtitle file so the CLI can be used
     * without an explicit --lang.
     */
    private static function autoDetectLanguage(string $translationPath, ?Language $detector): ?string
    {
        if ($detector === null) {
            return null;
        }

        try {
            $subtitles = SubtitleLoader::loadFile($translationPath);
        } catch (\Throwable $e) {
            return null;
        }

        $sample = '';
        foreach ($subtitles->getInternalFormat() as $block) {
            $text = trim(implode(' ', $block['lines']));
            if (strlen($text) < 3) {
                continue;
            }
            if (preg_match('/^\[.*\]$/', $text)) {
                continue;
            }
            if (preg_match('/♪|♫/', $text)) {
                continue;
            }
            $sample .= ' ' . $text;
            if (strlen($sample) >= self::AUTO_DETECT_MIN_CHARS * 40) {
                break;
            }
        }
        $sample = trim($sample);

        if (strlen($sample) < self::AUTO_DETECT_MIN_CHARS) {
            return null;
        }

        try {
            $result = $detector->detect($sample)->close();
        } catch (\Throwable $e) {
            return null;
        }

        $top = array_key_first($result);
        return $top !== null ? strtolower($top) : null;
    }

    /**
     * Builds a Language detector whose token resources are loaded by directory
     * iteration instead of glob().
     *
     * glob() cannot expand wildcard patterns against the phar:// stream wrapper,
     * so the plain `new Language()` constructor silently ends up with zero
     * tokens when this tool runs from inside a PHAR archive. Directory
     * iteration works over both regular paths and phar://.
     */
    private static function createLanguageDetector(): ?Language
    {
        $dir = __DIR__ . '/../vendor/patrickschur/language-detection/resources';
        if (!is_dir($dir)) {
            return null;
        }

        $tokens = [];
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS)
        );
        foreach ($iterator as $file) {
            if (!$file->isFile() || $file->getExtension() !== 'php') {
                continue;
            }
            $resources = require $file->getPathname();
            if (!is_array($resources)) {
                continue;
            }
            foreach ($resources as $lang => $ngrams) {
                if (is_array($ngrams)) {
                    $tokens[$lang] = array_flip($ngrams);
                }
            }
        }

        if (empty($tokens)) {
            return null;
        }

        return new class($tokens) extends Language {
            /** @param array<string, array<int, int>> $tokens */
            public function __construct(array $tokens)
            {
                $this->tokens = $tokens;
            }
        };
    }

    /**
     * Machine-readable JSON report for scripts, agents and LLMs. Exit codes
     * carry the verdict (0 = valid, 1 = defects, 2 = error), so consumers can
     * rely on either the JSON fields or the process exit code.
     */
    private static function renderJson(string $original, string $translation, string $lang, float $tolerance, array $result): string
    {
        $defects = array_values($result['defects'] ?? []);

        $byType = [];
        foreach ($defects as $defect) {
            $type = $defect['type'] ?? 'unknown';
            $byType[$type] = ($byType[$type] ?? 0) + 1;
        }
        ksort($byType);

        $data = [
            'valid' => (bool)$result['valid'],
            'result' => $result['valid'] ? 'passed' : 'failed',
            'original' => $original,
            'translation' => $translation,
            'language' => $lang,
            'timestamp_tolerance' => $tolerance,
            'defect_count' => count($defects),
            'error_count' => (int)($result['error_count'] ?? 0),
            'warning_count' => (int)($result['warning_count'] ?? 0),
            'defects_by_type' => $byType,
            'defects' => $defects,
        ];

        if (isset($result['quality'])) {
            $data['quality'] = $result['quality'];
        }

        return self::encodeJson($data);
    }

    private static function encodeJson(array $data): string
    {
        return json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n";
    }

    private static function renderReport(string $original, string $translation, string $lang, float $tolerance, array $result): string
    {
        $bar = str_repeat('=', self::REPORT_WIDTH);
        $dash = str_repeat('-', self::REPORT_WIDTH);

        $out = $bar . "\n";
        $out .= '  Subtitle Translation Validator' . "\n";
        $out .= $bar . "\n\n";

        $out .= self::line('Original', $original);
        $out .= self::line('Translation', $translation);
        $out .= self::line('Expected language', $lang);
        $out .= self::line('Timestamp tolerance', rtrim(rtrim(sprintf('%.3f', $tolerance), '0'), '.') . 's');
        if (!empty($result['quality']['strict'])) {
            $out .= self::line('Mode', 'strict (any error fails)');
        }
        $out .= "\n";

        if (isset($result['quality']['ratios'])) {
            $out .= '  Quality' . "\n";
            $out .= $dash . "\n";
            foreach ($result['quality']['ratios'] as $name => $ratio) {
                $threshold = $result['quality']['thresholds'][$name] ?? null;
                $label = str_replace('_', ' ', $name) . ':';
                $out .= $threshold === null
                    ? sprintf('  %-19s %5.1f%%  (advisory)' . "\n", $label, $ratio * 100)
                    : sprintf('  %-19s %5.1f%%  (max %.1f%%)' . "\n", $label, $ratio * 100, $threshold * 100);
            }
            $maxErrors = $result['quality']['max_errors'] ?? null;
            if ($maxErrors !== null) {
                $out .= sprintf('  %-19s %d' . "\n", 'error limit:', $maxErrors);
            }
            $readability = $result['quality']['readability'] ?? null;
            if ($readability !== null) {
                $out .= sprintf(
                    '  %-19s %.1f cps avg, %.1f cps max (caption #%d)' . "\n",
                    'reading speed:',
                    $readability['avg_cps'],
                    $readability['max_cps'],
                    $readability['max_cps_caption']
                );
                $out .= sprintf(
                    '  %-19s %d chars max (caption #%d)' . "\n",
                    'line length:',
                    $readability['max_cpl'],
                    $readability['max_cpl_caption']
                );
            }
            $out .= "\n";
        }

        $defects = $result['defects'];

        if (empty($defects)) {
            $out .= '  No defects found. The translation appears to be OK.' . "\n\n";
            $out .= $bar . "\n";
            $out .= '  RESULT: PASSED' . "\n";
            $out .= $bar . "\n";
            return $out;
        }

        $out .= sprintf('  Defects (%d)' . "\n", count($defects));
        $out .= $dash . "\n\n";

        $number = 0;
        foreach ($defects as $defect) {
            $number++;
            $out .= self::renderDefect($number, $defect);
            $out .= "\n";
        }

        $out .= $bar . "\n";
        if ($result['valid']) {
            $out .= sprintf(
                '  RESULT: PASSED - translation is usable (%d error(s), %d warning(s) within limits)' . "\n",
                $result['error_count'] ?? 0,
                $result['warning_count'] ?? 0
            );
            foreach ($result['defects'] as $defect) {
                if (in_array($defect['type'] ?? '', ['source_corruption_inherited', 'source_defective'], true)) {
                    $out .= '  * input-error rule: the format failure is charged to the input - '
                        . 'the verdict does not fail the translation' . "\n";
                    break;
                }
            }
        } else {
            $out .= sprintf(
                '  RESULT: FAILED - %d error(s), %d warning(s)' . "\n",
                $result['error_count'] ?? 0,
                $result['warning_count'] ?? 0
            );
            foreach (($result['quality']['reasons'] ?? []) as $reason) {
                $out .= '  * ' . $reason . "\n";
            }
        }
        $out .= $bar . "\n";

        return $out;
    }

    private static function renderReadabilityJson(string $file, array $analysis, array $shown, bool $truncated): string
    {
        return self::encodeJson([
            'file' => $file,
            'mode' => 'readability',
            'language' => $analysis['language'],
            'captions' => $analysis['captions'],
            'analyzed' => $analysis['analyzed'],
            'avg_cps' => $analysis['avg_cps'],
            'max_cps' => $analysis['max_cps'],
            'max_cps_caption' => $analysis['max_cps_caption'],
            'max_cpl' => $analysis['max_cpl'],
            'max_cpl_caption' => $analysis['max_cpl_caption'],
            'thresholds' => $analysis['thresholds'],
            'structure' => $analysis['structure'],
            'problem_count' => count($analysis['problems']),
            'problems_by_type' => $analysis['problems_by_type'],
            'truncated' => $truncated,
            'shown' => count($shown),
            'problems' => $shown,
        ]);
    }

    private static function renderReadabilityReport(string $file, array $analysis, array $shown, bool $truncated): string
    {
        $bar = str_repeat('=', self::REPORT_WIDTH);
        $dash = str_repeat('-', self::REPORT_WIDTH);
        $total = count($analysis['problems']);

        $out = $bar . "\n";
        $out .= '  Readability Audit' . "\n";
        $out .= $bar . "\n\n";

        $out .= self::line('File', $file);
        if ($analysis['language'] !== null) {
            $out .= self::line('Language', $analysis['language']);
        }
        $out .= self::line('Captions', (string)$analysis['captions']);
        $out .= self::line('Avg reading speed', sprintf('%.1f cps', $analysis['avg_cps']));
        $out .= self::line('Max reading speed', sprintf('%.1f cps (caption #%d)', $analysis['max_cps'], $analysis['max_cps_caption']));
        $t = $analysis['thresholds'];
        $out .= self::line('Limits', sprintf('%.0f cps, %d chars/line, %d lines', $t['max_cps'], $t['max_cpl'], $t['max_lines']));
        $out .= self::line('Problematic captions', (string)$total);
        $out .= "\n";

        // A structurally invalid file must never read as a clean advisory
        // report: the format failure is announced before the comfort
        // findings, which are secondary to "this file is undeliverable".
        $structure = $analysis['structure'] ?? null;
        $structureInvalid = $structure !== null && !$structure['valid'];
        if ($structureInvalid) {
            $errorCount = count($structure['errors']);
            $out .= sprintf(
                "  *** STRUCTURE: INVALID - this file failed the format check (%d parse error%s)\n",
                $errorCount,
                $errorCount === 1 ? '' : 's'
            );
            foreach ($structure['errors'] as $error) {
                $out .= sprintf('      - line %d %s: %s' . "\n", $error['line'], $error['subtype'], $error['message']);
            }
            $out .= "  The file is likely undeliverable; the findings below are advisory reading-comfort only.\n\n";
        }

        if ($total === 0) {
            $out .= '  No readability problems found.' . "\n\n";
            $out .= $bar . "\n";
            $out .= $structureInvalid
                ? '  RESULT: READABLE - BUT STRUCTURALLY INVALID' . "\n"
                : '  RESULT: READABLE' . "\n";
            $out .= $bar . "\n";
            return $out;
        }

        $out .= sprintf('  Problematic captions (%d)' . "\n", $total);
        if ($truncated) {
            $out .= sprintf('  Showing %d of %d (--limit %d). Use --worst-first for triage.' . "\n", count($shown), $total, count($shown));
        }
        $out .= $dash . "\n\n";

        $number = 0;
        foreach ($shown as $problem) {
            $number++;
            $out .= sprintf(
                '  %d. caption #%d  [%s]  [%s --> %s]  (%.1fs, %d chars)' . "\n",
                $number,
                $problem['caption'],
                $problem['severity'],
                self::formatTimecode($problem['start_seconds']),
                self::formatTimecode($problem['end_seconds']),
                $problem['duration_seconds'],
                $problem['chars']
            );
            foreach ($problem['issues'] as $issue) {
                $out .= self::readabilityIssueLine($issue);
            }
            foreach ($problem['lines'] as $line) {
                if ($line !== '') {
                    $out .= '     | ' . $line . "\n";
                }
            }
            $out .= "\n";
        }

        $out .= $bar . "\n";
        $resultLine = sprintf('  RESULT: %d problematic caption(s) found', $total);
        if ($structureInvalid) {
            $resultLine .= ' - FILE IS STRUCTURALLY INVALID';
        }
        $out .= $resultLine . "\n";
        $out .= $bar . "\n";

        return $out;
    }

    private static function line(string $label, string $value): string
    {
        return sprintf('  %-19s %s' . "\n", $label . ':', $value);
    }

    private static function readabilityIssueLine(array $issue): string
    {
        $severity = isset($issue['severity']) ? $issue['severity'] . ' - ' : '';
        switch ($issue['type']) {
            case 'reading_speed':
                return sprintf('     - %sreading speed %.1f cps exceeds the %.1f cps limit' . "\n", $severity, $issue['value'], $issue['limit']);
            case 'line_length':
                return sprintf('     - %sline length %d chars exceeds the %d chars limit' . "\n", $severity, $issue['value'], $issue['limit']);
            case 'line_count':
                return sprintf('     - %s%d lines exceeds the %d lines limit' . "\n", $severity, $issue['value'], $issue['limit']);
        }
        return '     - ' . $issue['type'] . "\n";
    }

    private static function renderDefect(int $number, array $defect): string
    {
        $type = strtoupper(str_replace('_', ' ', $defect['type']));

        $meta = [$defect['severity'] ?? 'error'];
        if (!empty($defect['subtype'])) {
            $meta[] = $defect['subtype'];
        }
        if (isset($defect['line']) && (int)$defect['line'] > 0) {
            $meta[] = 'line ' . $defect['line'];
        }
        if (isset($defect['caption_number'])) {
            $meta[] = 'caption #' . $defect['caption_number'];
        }

        $out = sprintf('  %d. %s', $number, $type);
        if ($meta) {
            $out .= ' [' . implode(', ', $meta) . ']';
        }
        $out .= "\n";

        if (!empty($defect['message'])) {
            $out .= self::wrap('  ' . $defect['message']) . "\n";
        }

        $details = [];

        if ($defect['type'] === 'timestamp_mismatch') {
            $details[] = 'original   : ' . self::formatTimecode($defect['original_start']) . ' --> ' . self::formatTimecode($defect['original_end']);
            $details[] = 'translation: ' . self::formatTimecode($defect['translation_start']) . ' --> ' . self::formatTimecode($defect['translation_end']);
            $details[] = sprintf(
                'drift      : start %+.3fs, end %+.3fs',
                $defect['start_diff'],
                $defect['end_diff']
            );
        }

        if ($defect['type'] === 'partial_translation') {
            $details[] = sprintf(
                'detected "%s" with confidence %.2f in captions %d-%d (%s chars)',
                $defect['detected_language'],
                $defect['confidence'],
                $defect['start_caption'],
                $defect['end_caption'],
                number_format($defect['chunk_chars'])
            );
        }

        if (!empty($defect['original_text'])) {
            $details[] = 'original text: ' . $defect['original_text'];
        }

        foreach ($details as $detail) {
            $out .= self::wrap('    ' . $detail) . "\n";
        }

        return $out;
    }

    private static function formatTimecode(float $seconds): string
    {
        $negative = $seconds < 0;
        $seconds = abs($seconds);

        $h = (int)floor($seconds / 3600);
        $m = (int)floor(($seconds % 3600) / 60);
        $s = (int)floor($seconds % 60);
        $ms = (int)round(($seconds - floor($seconds)) * 1000);

        if ($ms === 1000) {
            $ms = 0;
            $s++;
            if ($s === 60) {
                $s = 0;
                $m++;
                if ($m === 60) {
                    $m = 0;
                    $h++;
                }
            }
        }

        return sprintf('%s%02d:%02d:%02d,%03d', $negative ? '-' : '', $h, $m, $s, $ms);
    }

    private static function wrap(string $text): string
    {
        $text = trim($text);
        $indent = '';
        if (preg_match('/^(\s+)/', $text, $m)) {
            $indent = $m[1];
        }
        $wrapped = wordwrap($text, 100, "\n", false);
        return $indent . str_replace("\n", "\n" . $indent, $wrapped);
    }

    private static function stderr(string $message): void
    {
        fwrite(STDERR, $message);
    }
}