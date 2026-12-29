<?php

namespace SrtValidator;

use Done\Subtitles\Subtitles;
use LanguageDetection\Language;

final class SrtTranslationValidator
{
    /** Captions per language-detection chunk. */
    private const CHUNK_SIZE = 500;
    /** Chunk step size: chunks overlap by 50% for better coverage. */
    private const CHUNK_STEP = 250;
    /** Captions skipped at the start and end of the file (credits, intros, logos). */
    private const GUARD_CAPTIONS = 10;
    /** Minimum chunk size in characters for reliable language detection. */
    private const MIN_CHUNK_CHARS = 5000;
    /** Minimum detection confidence to report a wrong-language chunk. */
    private const MIN_CONFIDENCE = 0.35;
    /** Upper bound for the concatenated copy-corpus sample (plenty for one detection). */
    private const COPY_CORPUS_MAX_CHARS = 50000;
    /**
     * The mixed-source copy exemption requires proof that the file also
     * contains real translation work: at least this many non-copy pairs...
     */
    private const MIXED_SOURCE_MIN_TRANSLATED = 5;
    /** ...and at least this share of compared pairs. */
    private const MIXED_SOURCE_MIN_TRANSLATED_SHARE = 0.10;

    /**
     * Copy-gate bar for files whose copy corpus is too small for language
     * detection (below MIN_CHUNK_CHARS - the corpus check returns
     * "indeterminate"). A majority of copies proves nothing on a tiny
     * sample, so only near-total verbatim agreement fails the file; the
     * near-verbatim similarity NEVER gates there because URLs and brand
     * names dominate it on short boilerplate cues (production error #29: a
     * 4-cue YTS watermark file scored 100% near-verbatim while one cue was
     * genuinely paraphrased). Everything below the bar stays visible as
     * warnings.
     */
    private const SMALL_CORPUS_VERBATIM_RATIO = 0.90;

    /** Maximum caption text length kept in missing-caption defects. */
    private const TEXT_PREVIEW_LENGTH = 100;

    /**
     * Longest run of source captions absorbed between two anchored
     * translation cues that is still classified as a merge. Longer runs are
     * treated as real content loss. Real-world re-segmenters merge 2-3
     * captions; a longer gap means the translator dropped content.
     */
    private const MAX_MERGE_SPAN = 3;

    /**
     * Content-loss gate. The distribution in production is bimodal: DeepL
     * merge/pairing artifacts sit at 0.4-1.3% (errors #3, #9, #10), real
     * truncation (pipeline crash, API cutoff) at 10%+. The threshold sits
     * in the empty middle - it must catch wholesale loss, not count merge
     * noise. The per-caption missing_caption warnings stay fully visible.
     */
    private const DEFAULT_MAX_LOSS_RATIO = 0.05;
    private const DEFAULT_MAX_DRIFT_RATIO = 0.02;
    private const DEFAULT_MAX_VERBATIM_RATIO = 0.50;
    private const DEFAULT_MAX_NEAR_VERBATIM_RATIO = 0.50;

    /**
     * Merge-timing tier factor: a merged caption that misses its sources'
     * union AND needs more than this multiple of the profile cps limit is
     * error severity (manufactured unreadability - the engine fused text
     * without fusing time). Below it the union violation is a warning:
     * timing sloppiness that is still readable. Calibration 2026-11-02
     * (complaint jobs 48137/48165, en->de, deepl2): every viewer-visible
     * backward merge ran at 1.47-5.9x the limit; nothing real sat in the
     * 1.0-1.25x band, which therefore stays warnings.
     */
    private const MERGE_TIMING_ERROR_FACTOR = 1.25;

    /**
     * Verdict gate for manufactured unreadability: the share of translation
     * captions carrying an error-tier merge_timing defect may not exceed
     * this. 0.05% means a single such cue fails any file up to ~2000
     * captions - one 90+ cps flash IS the customer complaint, so singles
     * must fail - while very large files tolerate one marginal cue.
     */
    private const DEFAULT_MAX_MERGE_TIMING_RATIO = 0.0005;

    /**
     * Small foreign-script allowance: stray scientific notation (Bayer
     * designations like "Tau Ceti" -> Greek letters), math or physics
     * symbols legitimately survive translation. A real wrong-language
     * translation scores orders of magnitude higher, so 1% still catches it.
     */
    private const DEFAULT_MAX_SCRIPT_RATIO = 0.01;

    /**
     * Reading-speed tier factor: a caption needing this multiple of the
     * profile cps limit counts into pacing_error_share and reads "far
     * above" in its message. Density is advisory by policy (2026-10-26):
     * it never decides the verdict in any mode - the per-caption defects
     * are warnings and the pacing share thresholds are null.
     */
    private const READING_SPEED_ERROR_FACTOR = 5.0;

    /**
     * Share of SOURCE cues carrying non-dialogue pollution (markup blobs,
     * annotation markers). Informational: a polluted source makes the
     * reading load suspect as inherited, which is one more reason pacing
     * must not decide the verdict.
     */
    private const SOURCE_POLLUTION_SHARE = 0.01;

    /**
     * A cue is exempt from reading-speed flagging when its aligned source
     * cue already runs at this fraction of the source language's cps limit:
     * pacing that close to the limit leaves the translator no headroom, so
     * even a faithful rendering will exceed the (much lower) target limit.
     */
    private const SOURCE_OVERLOAD_FACTOR = 0.8;

    /** Minimum cue duration (seconds) a caption needs to count for CPS. */
    private const MIN_CPS_DURATION = 0.2;

    /**
     * A pair at least this similar to its source (after normalization)
     * counts as near-verbatim: lightly edited, no real translation work.
     */
    private const NEAR_VERBATIM_SIMILARITY = 90.0;

    /**
     * Minimum share of source letters in the target's characteristic script
     * for the script-based same-language fallback: below it, a few stray
     * foreign letters must not turn the job into a "passthrough".
     */
    private const PASSTHROUGH_SCRIPT_SHARE = 0.10;

    private Language $languageDetector;
    private SubtitleFormatValidator $formatValidator;
    private ScriptChecker $scriptChecker;
    private float $timestampTolerance = 0.5;

    private float $maxLossRatio = self::DEFAULT_MAX_LOSS_RATIO;
    private float $maxDriftRatio = self::DEFAULT_MAX_DRIFT_RATIO;
    private float $maxVerbatimRatio = self::DEFAULT_MAX_VERBATIM_RATIO;
    private float $maxNearVerbatimRatio = self::DEFAULT_MAX_NEAR_VERBATIM_RATIO;
    private float $maxScriptRatio = self::DEFAULT_MAX_SCRIPT_RATIO;
    private float $maxMergeTimingRatio = self::DEFAULT_MAX_MERGE_TIMING_RATIO;
    /** Explicit merge tolerance override; null = derive it from the language pair. */
    private ?float $mergeRatioOverride = null;
    /** null = no error-count gate (ratio thresholds decide alone). */
    private ?int $maxErrors = null;
    private bool $strict = false;

    /** Result of the most recent validate() call, for the probe methods. */
    private ?array $lastResult = null;

    /**
     * Which ratio gates can make a given defect type the reason a file
     * failed. A defect type absent here (or mapping to gates that did not
     * fire) is advisory: it can never be the reason `valid` is false.
     */
    private const DEFECT_TYPE_GATES = [
        'invalid_format' => ['invalid_format'],
        'untranslated_copy' => ['verbatim_copy', 'near_verbatim_copy'],
        'edited_copy' => ['verbatim_copy', 'near_verbatim_copy'],
        'missing_caption' => ['content_loss'],
        'timestamp_mismatch' => ['timestamp_drift'],
        'reading_speed' => ['pacing_error_share', 'pacing_over_limit_share'],
        'unexpected_script' => ['unexpected_script'],
        'merge_timing' => ['merge_timing'],
    ];

    /**
     * Declared language of the source file (base code), when known from the
     * job request. When it matches the target language, the verbatim gates
     * are skipped: a same-language passthrough is expected, not a failure.
     */
    private ?string $sourceLanguage = null;

    /**
     * The detector is injectable because the plain `new Language()`
     * constructor does not work inside a PHAR archive: its resource loader
     * uses glob(), which cannot expand patterns over the phar:// stream
     * wrapper and silently yields zero tokens. The CLI therefore builds a
     * PHAR-safe detector and passes it in.
     */
    public function __construct(?Language $languageDetector = null)
    {
        $this->languageDetector = $languageDetector ?? new Language();
        $this->formatValidator = new SubtitleFormatValidator();
        $this->scriptChecker = new ScriptChecker();
    }

    public function setTimestampTolerance(float $seconds): void
    {
        $this->timestampTolerance = $seconds;
    }

    /** Fail on any error-severity defect instead of judging by ratios. */
    public function setStrict(bool $strict): void
    {
        $this->strict = $strict;
    }

    /** @param float|null $ratio null keeps the current value */
    public function setMaxLossRatio(?float $ratio): void
    {
        if ($ratio !== null) {
            $this->maxLossRatio = $ratio;
        }
    }

    public function setMaxDriftRatio(?float $ratio): void
    {
        if ($ratio !== null) {
            $this->maxDriftRatio = $ratio;
        }
    }

    public function setMaxMergeRatio(?float $ratio): void
    {
        if ($ratio !== null) {
            $this->mergeRatioOverride = $ratio;
        }
    }

    public function setMaxVerbatimRatio(?float $ratio): void
    {
        if ($ratio !== null) {
            $this->maxVerbatimRatio = $ratio;
        }
    }

    public function setMaxNearVerbatimRatio(?float $ratio): void
    {
        if ($ratio !== null) {
            $this->maxNearVerbatimRatio = $ratio;
        }
    }

    public function setMaxScriptRatio(?float $ratio): void
    {
        if ($ratio !== null) {
            $this->maxScriptRatio = $ratio;
        }
    }

    /**
     * Fail when the number of error-severity defects exceeds this count,
     * regardless of the ratio thresholds. null disables the gate (default:
     * the thresholds decide alone).
     */
    public function setMaxErrors(?int $count): void
    {
        $this->maxErrors = $count;
    }

    /**
     * Declares the language of the source file (e.g. from the job request).
     * When it matches the expected translation language, the verbatim and
     * near-verbatim gates are skipped: the job is a same-language
     * passthrough, so an unchanged copy is not a translation failure.
     */
    public function setSourceLanguage(?string $language): void
    {
        $this->sourceLanguage = $language !== null && $language !== ''
            ? ScriptChecker::baseLanguage($language)
            : null;
    }

    /**
     * Compares a translation against its original and returns a result array:
     * ['valid' => bool, 'defects' => list<array>, 'error_count' => int,
     * 'warning_count' => int, 'quality' => array]. Each defect carries a
     * 'type', a 'severity' ('error' or 'warning') and type-specific fields
     * (see README for the catalog).
     *
     * 'valid' answers "is this translation usable?": it is true when no
     * quality ratio exceeds its threshold (or, in strict mode, when there
     * are no error-severity defects at all). Harmless re-segmentation
     * (merged/split captions) is reported as warnings and never fails.
     */
    public function validate(string $originalPath, string $translationPath, string $expectedLanguage): array
    {
        $originalFormat = $this->formatValidator->validateFile($originalPath);
        $translationFormat = $this->formatValidator->validateFile($translationPath);

        // The translation is the artefact under review. Input-error rule
        // (operator, 2026-12-03): the engine vendor is paid on every job
        // regardless, and the customer is charged only on valid=true, so a
        // failure caused by the input must not stay valid=false (pure
        // operator loss, and mass-uploading corrupt files would drain the
        // account). Three cases:
        // - source FORMAT-INVALID: both files broken = input charge, the
        //   customer pays (every translation format error is downgraded);
        // - source format-VALID but fragile: input charge only where the
        //   proven correlation attributes the breakage to the fragile spot
        //   (#38/#42 classes) - an unrelated fragile shape never excuses
        //   engine breakage (no refunds for engine bugs);
        // - source unreadable: an unknown/pipeline failure, stays invalid.
        if ($translationFormat['format'] === null || !$translationFormat['valid']) {
            $defects = $this->formatDefects($translationFormat);

            // Error #4 class: the corruption that breaks the translation may
            // sit in the source file itself (inherited, not model-caused).
            // The line-precise attribution is reported when provable.
            $inherited = $this->inheritedCorruptionDefect(
                $originalFormat,
                $translationFormat,
                $originalPath,
                $translationPath
            );
            if ($inherited !== null) {
                $defects[] = $inherited;
            }

            if (($originalFormat['format'] ?? null) !== null && empty($originalFormat['valid'])) {
                $this->downgradeInputCausedFormatErrors($defects);
                if ($inherited === null) {
                    $defects[] = $this->sourceDefectiveDefect($originalFormat);
                }
            } elseif ($inherited !== null) {
                $this->downgradeInheritedFormatErrors($defects, $inherited);
            }

            return $this->buildResult($defects);
        }
        $defects = [];

        // The source file is the user's input and sits outside the model's
        // mandate: a malformed source is reported as an informational warning
        // and the verdict is skipped, never turned into a translation failure.
        if ($originalFormat['format'] === null || !$originalFormat['valid']) {
            $defects[] = $this->sourceParseFailedDefect($originalFormat);
            return $this->buildResult($defects);
        }

        // Error #38 class visibility: a valid source may still carry the
        // index-fusion corruption (cue text fused with the next cue's
        // sequence number). The translation survived it this time, but the
        // fragile shape is recorded for intake and tooling.
        foreach (($originalFormat['warnings'] ?? []) as $sourceWarning) {
            if (($sourceWarning['subtype'] ?? '') === 'index_fused_into_text') {
                $defects[] = [
                    'type' => 'source_timing_fusion',
                    'severity' => 'warning',
                    'message' => sprintf(
                        "Source line %d: cue text is fused with the next cue's sequence number (missing line break) - source-side corruption, inspect the translation around this cue",
                        (int) $sourceWarning['line']
                    ),
                ];
            }
        }

        // Compare on cue structure regardless of the container type.
        if ($originalFormat['format'] !== $translationFormat['format']) {
            $defects[] = [
                'type' => 'format_mismatch',
                'severity' => 'warning',
                'message' => sprintf(
                    'Container format differs between source (%s) and translation (%s); compared on cue structure',
                    $originalFormat['format'],
                    $translationFormat['format']
                ),
            ];
        }

        $original = $this->parseSubtitles($originalPath);
        $translation = $this->parseSubtitles($translationPath);
        if ($original === null) {
            // A format-valid source the subtitle library still cannot
            // parse is, in practice, the textless (timing-only) class
            // (#227: 448 perfect cue skeletons, zero text lines - the
            // 1.x library refuses such files outright while the 0.3.x
            // line parses them into empty-text cues). When raw-content
            // textlessness is proven, say THAT instead of a misleading
            // parse failure; either way the verdict is skipped and the
            // customer pays (input artifact, not an engine failure).
            if ($this->rawContentIsTextless($originalPath)) {
                $defects[] = [
                    'type' => 'source_textless',
                    'severity' => 'warning',
                    'message' => 'Source file is format-valid but contains no text to translate (timing-only input) - an unchanged copy is the correct output for a textless source; verbatim/untranslated gates skipped, customer pays',
                ];
            } else {
                $defects[] = $this->sourceParseFailedDefect($originalFormat, true);
            }
            return $this->buildResult($defects);
        }
        if ($translation === null) {
            return $this->buildResult(array_merge($defects, [[
                'type' => 'invalid_format',
                'severity' => 'error',
                'message' => 'Failed to parse translation file after format validation passed'
            ]]));
        }

        $originalBlocks = $original->getInternalFormat();
        $translationBlocks = $translation->getInternalFormat();

        $aligner = new CaptionAligner();
        $events = $aligner->align($originalBlocks, $translationBlocks, $this->timestampTolerance);
        [$alignmentDefects, $stats] = $this->alignmentDefects($events, $originalBlocks, $translationBlocks, $expectedLanguage);

        $partial = $this->detectPartialTranslation($translationBlocks, $expectedLanguage);

        $defects = array_merge($defects, $alignmentDefects, $partial['defects']);

        // Same-language passthrough: when the source is already in the
        // target language (declared via --source-lang, evident from its
        // script, or - for undeclared Latin pairs - proven by the copy
        // corpus itself), a verbatim copy is expected output, not a
        // failure. The job was wrong input, not a bad translation.
        $passthrough = $this->isSameLanguagePassthrough($originalBlocks, $expectedLanguage);
        if ($passthrough) {
            $defects[] = [
                'type' => 'same_language_passthrough',
                'severity' => 'warning',
                'message' => 'Source file is already written in the target language; '
                    . 'verbatim/untranslated gates skipped (same-language passthrough)',
            ];
        } elseif (!empty($stats['copy_corpus_target'])
            && $stats['copy_pairs_excluded'] === 0
            && $stats['compared_pairs'] > 0
            && $stats['copy_pairs'] / $stats['compared_pairs'] >= 0.5) {
            // Production errors #23/#39 class: nothing was declared, the
            // script cannot tell Latin pairs apart, but the copy corpus
            // itself determinately detects as the target language and no
            // real translation work exists anywhere in the file
            // (copy_pairs_excluded stayed 0). The request was
            // same-language all along - wrong input, not a model failure -
            // so the copy gates are skipped and the file passes with the
            // attribution below. A genuine untranslated copy (source
            // language != target) keeps its corpus verdict of false and
            // still fails; an indeterminate corpus changes nothing.
            $passthrough = true;
            $defects[] = [
                'type' => 'source_already_in_target_language',
                'severity' => 'warning',
                'message' => sprintf(
                    '%d of %d aligned captions are verbatim copies and their text detects as the target language (%s) - the source file was already in the target language (degenerate same-language request); wrong input, not a model failure, so the copy gates are skipped',
                    $stats['copy_pairs'],
                    $stats['compared_pairs'],
                    $expectedLanguage
                ),
                'copy_pairs' => $stats['copy_pairs'],
            ];
        }

        // Textless (timing-only) source: cues exist but there is no text
        // anywhere (production error #227: a 448-cue timing skeleton with
        // zero text lines arrived as an en->fi job). The engine had
        // nothing to translate - returning the cue skeleton unchanged IS
        // the correct output for this input - so the verbatim gates are
        // meaningless here and must never fail the file. Operator ruling
        // 2026-12-29: input artifact, the customer pays, recorded with a
        // specific input warning.
        if ($this->isTextlessSource($originalBlocks)) {
            $defects[] = [
                'type' => 'source_textless',
                'severity' => 'warning',
                'message' => sprintf(
                    'Source file contains %d cues but no text to translate (timing-only input) - an unchanged copy is the correct output for a textless source; verbatim/untranslated gates skipped, customer pays',
                    count($originalBlocks)
                ),
            ];
            $passthrough = true;
        }

        // Mixed-language source: copy pairs whose text is predominantly the
        // target language already were excluded from the verbatim gates
        // (they are source cues legitimately passing through unchanged).
        // Say so loudly instead of silently shifting the numbers.
        if ($stats['copy_pairs_excluded'] > 0) {
            $defects[] = [
                'type' => 'mixed_language_source',
                'severity' => 'warning',
                'message' => sprintf(
                    '%d aligned captions are verbatim/near-verbatim copies whose text is already predominantly in the target language (%s) - mixed-language source, excluded from the copy gates',
                    $stats['copy_pairs_excluded'],
                    $expectedLanguage
                ),
                'copy_pairs_excluded' => $stats['copy_pairs_excluded'],
            ];
        }

        // Copy-gate thresholds: with an INDETERMINATE copy corpus (too
        // small for language detection) a majority of copies proves
        // nothing, so only near-total verbatim agreement (>= 0.9) may fail
        // the file, and near-verbatim similarity never gates (URLs and
        // brand names dominate it on short cues - production error #29).
        // Everything else keeps the operator's thresholds.
        // NOTE: `??` cannot be used here - it would collapse the indeterminate
        // null into the "not target" default and silently disable the mode.
        $smallCopySample = array_key_exists('copy_corpus_target', $stats)
            && $stats['copy_corpus_target'] === null;
        $verbatimGate = $passthrough ? null
            : ($smallCopySample
                ? max(self::SMALL_CORPUS_VERBATIM_RATIO, $this->maxVerbatimRatio)
                : $this->maxVerbatimRatio);
        $nearVerbatimGate = $passthrough ? null
            : ($smallCopySample ? null : $this->maxNearVerbatimRatio);

        if (!$passthrough && $stats['compared_pairs'] > 0 && $stats['verbatim_ratio'] > $this->maxVerbatimRatio) {
            $verbatimError = $verbatimGate !== null && $stats['verbatim_ratio'] > $verbatimGate;
            $defects[] = [
                'type' => 'untranslated_copy',
                'severity' => $verbatimError ? 'error' : 'warning',
                'message' => sprintf(
                    '%d of %d aligned captions are verbatim copies of the source (%.1f%%)%s - this appears to be an untranslated copy',
                    $stats['identical_pairs'],
                    $stats['compared_pairs'],
                    $stats['verbatim_ratio'] * 100,
                    $verbatimError ? '' : '; copy corpus too small for language diagnosis, only near-total agreement fails'
                ),
                'identical_pairs' => $stats['identical_pairs'],
                'compared_pairs' => $stats['compared_pairs'],
                'ratio' => $stats['verbatim_ratio']
            ];
        } elseif (!$passthrough
            && $stats['compared_pairs'] > 0
            && $stats['near_verbatim_ratio'] > $this->maxNearVerbatimRatio
        ) {
            // The exact-copy gate did not fire, but the translation is still
            // dominated by near-identical pairs: the model returned the
            // source with light cosmetic editing.
            $nearError = $nearVerbatimGate !== null && $stats['near_verbatim_ratio'] > $nearVerbatimGate;
            $defects[] = [
                'type' => 'edited_copy',
                'severity' => $nearError ? 'error' : 'warning',
                'message' => sprintf(
                    '%d of %d aligned captions are identical or nearly identical (>=90%% similar) to the source (%.1f%%), but only %.1f%% are exactly identical%s - this appears to be an edited, untranslated copy',
                    $stats['identical_pairs'] + $stats['near_verbatim_pairs'],
                    $stats['compared_pairs'],
                    $stats['near_verbatim_ratio'] * 100,
                    $stats['verbatim_ratio'] * 100,
                    $nearError ? '' : '; copy corpus too small for language diagnosis, near-verbatim similarity cannot fail it'
                ),
                'identical_pairs' => $stats['identical_pairs'],
                'near_identical_pairs' => $stats['near_verbatim_pairs'],
                'compared_pairs' => $stats['compared_pairs'],
                'ratio' => $stats['near_verbatim_ratio']
            ];
        }

        $script = $this->scriptChecker->check($translationBlocks, $expectedLanguage, $originalBlocks);
        $scriptRatio = ($script !== null && $script['letters'] > 0)
            ? round($script['foreign_chars'] / $script['letters'], 4)
            : 0.0;

        // Merge tolerance: merging is re-segmentation style, not a quality
        // fault - a low-cpl source (ja, 13 cpl) merging into a high-cpl
        // target (en, 42 cpl) is expected model behavior (production error
        // #6). Whether content actually disappeared is measured directly by
        // the content_loss ratio, so the merged ratio is advisory unless
        // the operator explicitly re-activates the gate.
        $mergeThreshold = $this->mergeRatioOverride;

        if ($script !== null && $scriptRatio > $this->maxScriptRatio) {
            $scriptSummary = implode(', ', array_map(
                static fn (string $name, int $count): string => "{$name} ({$count})",
                array_keys($script['scripts']),
                $script['scripts']
            ));
            $defects[] = [
                'type' => 'unexpected_script',
                'severity' => 'error',
                'message' => sprintf(
                    '%d of %d letters (%.2f%%) are written in a script that does not belong to language %s: %s. Example characters: %s',
                    $script['foreign_chars'],
                    $script['letters'],
                    $scriptRatio * 100,
                    $expectedLanguage,
                    $scriptSummary,
                    implode(' ', $script['examples'])
                ),
                'foreign_chars' => $script['foreign_chars'],
                'total_letters' => $script['letters'],
                'scripts' => $script['scripts'],
                'examples' => implode(' ', $script['examples']),
                'language' => $expectedLanguage,
                'ratio' => $scriptRatio
            ];
        }

        // Aligned source cue per translation cue (match/drift/split events),
        // used to exempt reading-speed problems inherited from the source.
        $alignedSource = [];
        foreach ($events as $event) {
            if (isset($event['translation_index'], $event['source_index'])) {
                $alignedSource[$event['translation_index']] = $event['source_index'];
            }
        }

        $readingSpeed = $this->readingSpeedDefects($translationBlocks, $expectedLanguage, $originalBlocks, $alignedSource);
        foreach ($readingSpeed['defects'] as $defect) {
            $defects[] = $defect;
        }

        // Pacing is advisory by policy (2026-10-26): density warnings are
        // information for humans, never a reason to reject the translation.
        // The shares stay reported below so the information is not lost.
        $pollutionShare = $this->sourcePollutionShare($originalBlocks);
        $errorTier = 0;
        $overLimit = count($readingSpeed['defects']);
        foreach ($readingSpeed['defects'] as $defect) {
            if ($defect['cps_limit'] > 0
                && $defect['cps'] / $defect['cps_limit'] > self::READING_SPEED_ERROR_FACTOR) {
                $errorTier++;
            }
        }
        $captionCount = max(1, count($translationBlocks));

        return $this->buildResult($defects, [
            'source_captions' => $stats['source_captions'],
            // Denominator for per-caption defects (e.g. reading_speed):
            // without it, a defect count alone is impossible to interpret.
            'translation_captions' => count($translationBlocks),
            'aligned_pairs' => $stats['aligned_pairs'],
            'partial_chars_analyzed' => $partial['analyzed_chars'],
            'ratios' => [
                'content_loss' => $stats['loss_ratio'],
                'timestamp_drift' => $stats['drift_ratio'],
                // Advisory only (detector output is decoration, never a
                // verdict): reported for humans, threshold null.
                'partial_translation' => $partial['analyzed_chars'] > 0
                    ? round($partial['wrong_chars'] / $partial['analyzed_chars'], 4)
                    : 0.0,
                'merged' => $stats['merge_ratio'],
                // Share of captions with an error-tier merge_timing
                // defect (union miss AND unreadable). Small by design:
                // one manufactured flash IS a customer complaint.
                'merge_timing' => round($stats['merge_timing_harm'] / $captionCount, 4),
                'verbatim_copy' => $stats['verbatim_ratio'],
                'near_verbatim_copy' => $stats['near_verbatim_ratio'],
                // Advisory: share of copy pairs excluded as mixed-source
                // (their corpus detects as the target language).
                'target_language_copy_share' => $stats['copy_pairs'] > 0
                    ? round($stats['copy_pairs_excluded'] / $stats['copy_pairs'], 4)
                    : 0.0,
                'unexpected_script' => $scriptRatio,
                // Advisory: the peak factor is reported for inspection;
                // pacing never gates the verdict.
                'reading_speed' => $readingSpeed['peak'],
                'pacing_error_share' => round($errorTier / $captionCount, 4),
                'pacing_over_limit_share' => round($overLimit / $captionCount, 4),
                'source_pollution_share' => round($pollutionShare, 4),
                'unaligned' => $stats['source_captions'] > 0
                    ? round(1 - $stats['aligned_pairs'] / $stats['source_captions'], 4)
                    : 0.0,
            ],
            'thresholds' => [
                'content_loss' => $this->maxLossRatio,
                'timestamp_drift' => $this->maxDriftRatio,
                'partial_translation' => null,
                'merged' => $mergeThreshold,
                'merge_timing' => $this->maxMergeTimingRatio,
                // Advisory while a passthrough: an unchanged copy is the
                // expected output, so neither copy ratio gates anything.
                // Small-sample mode (indeterminate corpus) raises the
                // verbatim bar and drops the near gate (see above).
                'verbatim_copy' => $verbatimGate,
                'near_verbatim_copy' => $nearVerbatimGate,
                'target_language_copy_share' => null,
                'unexpected_script' => $this->maxScriptRatio,
                'reading_speed' => null,
                // Advisory by policy (2026-10-26): density never fails a
                // translation. Both shares stay reported for humans.
                'pacing_error_share' => null,
                'pacing_over_limit_share' => null,
                'source_pollution_share' => null,
                'unaligned' => null,
            ],
            // Line-length statistics stay informational; pacing is gated by
            // the share ratios above.
            'readability' => $this->readabilityStats($translationBlocks),
            'max_errors' => $this->maxErrors,
            'strict' => $this->strict,
        ]);
    }

    /**
     * Whether the last validate() call failed BECAUSE of this defect type:
     * the verdict is false and a gate attributable to the type actually
     * fired (quality.failed_gates). Error-severity defects alone are not
     * enough - several files carry error-tier defects yet stay valid under
     * the share gates. Unknown defect types probe by their own name.
     *
     * @throws \LogicException when validate() has not run yet
     */
    public function isFailing(string $defectType): bool
    {
        $result = $this->lastResult
            ?? throw new \LogicException('isFailing() requires a prior validate() call');

        if ($result['valid']) {
            return false;
        }

        $gates = self::DEFECT_TYPE_GATES[$defectType] ?? [$defectType];
        if (array_intersect($gates, $result['quality']['failed_gates'] ?? []) !== []) {
            return true;
        }

        // Strict mode and the max_errors gate fail on error-severity
        // defects directly: this type is a cause when it has any.
        if (($result['quality']['strict'] ?? false) || isset($result['quality']['max_errors'])) {
            return $this->hasDefect($defectType, 'error');
        }

        return false;
    }

    /**
     * Whether the last validate() call produced at least one defect of this
     * type, optionally restricted to a severity ('error'/'warning').
     * Presence is independent of the verdict: advisory defects count too.
     *
     * @throws \LogicException when validate() has not run yet
     */
    public function hasDefect(string $defectType, ?string $severity = null): bool
    {
        $result = $this->lastResult
            ?? throw new \LogicException('hasDefect() requires a prior validate() call');

        foreach ($result['defects'] as $defect) {
            if (($defect['type'] ?? '') !== $defectType) {
                continue;
            }
            if ($severity === null || ($defect['severity'] ?? null) === $severity) {
                return true;
            }
        }
        return false;
    }

    /**
     * Dominant language of the given captions, or null when it cannot be
     * determined. Best-effort sampling: hearing-impaired annotations and
     * music cues are skipped, the sample is capped.
     *
     * @param list<array{lines: list<string>}> $blocks
     */
    private function detectDominantLanguage(array $blocks): ?string
    {
        $sample = '';
        foreach ($blocks as $block) {
            $text = trim(ReadabilityChecker::plainText(implode(' ', $block['lines'])));
            if (mb_strlen($text) < 3 || preg_match('/^\[.*\]$/', $text) || preg_match('/♪|♫/', $text)) {
                continue;
            }
            $sample .= ' ' . $text;
            if (mb_strlen($sample) >= 8000) {
                break;
            }
        }

        $sample = trim($sample);
        if ($sample === '') {
            return null;
        }

        try {
            $detections = $this->languageDetector->detect($sample)->close();
        } catch (\Throwable $e) {
            return null;
        }
        if (!$detections) {
            return null;
        }

        return ScriptChecker::baseLanguage((string)array_key_first($detections));
    }

    /**
     * Assembles the result array: severity counts, the verdict and, when the
     * comparison ran, the quality block with the failure reasons.
     *
     * MONEY-CRITICAL: `valid` is a billing bit (see AGENTS.md, "Verdict
     * Semantics - MONEY-CRITICAL", and docs/knowledge/verdict-policy.md
     * for the full reasoning chain): valid=true means the customer is
     * charged and covers the engine cost; valid=false means the operator
     * absorbs it (the engine vendor is paid either way - nothing else
     * reads the warnings). Input-caused failures must arrive here with
     * their defects already downgraded to warnings (the input-error rule
     * in validate()); only the engine's own failures fail the verdict.
     * Executable specification: tests/VerdictMoneyMatrixTest.php - never
     * change verdict semantics without the user's explicit confirmation.
     *
     * @param list<array> $defects
     * @param array<string, mixed>|null $quality
     * @return array<string, mixed>
     */
    private function buildResult(array $defects, ?array $quality = null): array
    {
        $errorCount = 0;
        $warningCount = 0;
        foreach ($defects as $defect) {
            if (($defect['severity'] ?? 'error') === 'warning') {
                $warningCount++;
            } else {
                $errorCount++;
            }
        }

        $reasons = [];
        $failedGates = [];
        if ($quality !== null) {
            [$reasons, $failedGates] = $this->verdictReasons($quality['ratios'], $quality['thresholds'], $errorCount);
            $quality['reasons'] = $reasons;
            $quality['failed_gates'] = $failedGates;
        } elseif ($errorCount > 0) {
            // Unreadable/invalid file: the format gate is the failure.
            $reasons = ['subtitle format is invalid'];
            $failedGates = ['invalid_format'];
        }

        $result = [
            'valid' => $reasons === [],
            'defects' => $defects,
            'error_count' => $errorCount,
            'warning_count' => $warningCount,
            'quality' => $quality ?? [
                'reasons' => $reasons,
                'failed_gates' => $failedGates,
            ],
        ];

        $this->lastResult = $result;
        return $result;
    }

    /** @return list<string> */
    /**
     * Human-readable verdict reasons plus, in parallel, the machine-readable
     * list of ratio gates that fired (quality.failed_gates) - the probes
     * isFailing()/hasDefect() work on that list instead of parsing strings.
     *
     * Under strict mode or a max_errors breach the failing "gates" are the
     * error-severity defect types themselves, since those are what caused
     * the failure.
     *
     * @return array{0: list<string>, 1: list<string>} [reasons, failed_gates]
     */
    private function verdictReasons(array $ratios, array $thresholds, int $errorCount): array
    {
        if ($this->strict) {
            return $errorCount > 0
                ? [["strict mode: {$errorCount} error-severity defect(s)"], []]
                : [[], []];
        }

        $reasons = [];
        $failedGates = [];
        if ($this->maxErrors !== null && $errorCount > $this->maxErrors) {
            $reasons[] = sprintf(
                '%d error-severity defects exceed the limit of %d',
                $errorCount,
                $this->maxErrors
            );
        }
        foreach ($ratios as $name => $value) {
            $threshold = $thresholds[$name] ?? null;
            if ($threshold === null || $value <= $threshold) {
                continue;
            }
            $reasons[] = sprintf(
                '%s %.2f%% exceeds the threshold %.2f%%',
                str_replace('_', ' ', $name),
                $value * 100,
                $threshold * 100
            );
            $failedGates[] = $name;
        }
        return [$reasons, $failedGates];
    }

    private function formatDefects(array $formatResult): array
    {
        if (empty($formatResult['errors'])) {
            return [['type' => 'invalid_format', 'severity' => 'error', 'message' => 'Subtitle file could not be read or parsed']];
        }

        $defects = [];
        foreach ($formatResult['errors'] as $error) {
            $defects[] = [
                'type' => 'invalid_format',
                'severity' => 'error',
                'subtype' => $error['subtype'],
                'line' => $error['line'],
                'message' => $error['message']
            ];
        }
        return $defects;
    }

    /**
     * Error #4 class (found 2026-10-27): a corrupt source file - e.g. cue
     * text split by a whitespace-only line, orphaning the sentence
     * continuation where a timestamp belongs - leaks verbatim into the
     * translation and fails its format gate. Detected precisely: the source
     * must itself be format-invalid AND the orphan lines flagged in the
     * translation must appear verbatim (trimmed) among the source's raw
     * lines. Only a verbatim match attributes the corruption to the source;
     * the same orphan shape with a clean source stays a model-side failure
     * (error #28, hu->sl, target-language fragment without a source
     * counterpart). A format-VALID source is not automatically clean: two
     * more signatures attribute structurally - the index fusion of error
     * #38 and the empty-cue split of error #42 (see the branches below).
     * A malformed source correlates two ways: orphan lines that appear
     * verbatim, and - for broken timing lines that engines echo fused with
     * index and text - matching timestamp values (error #78, cs->sl).
     *
     * Emits a warning (never an error) recording the line-precise
     * attribution: under the input-error rule (2026-12-03) the verdict
     * passes on any defective source (see sourceIsDefective) - the proven
     * correlation only sharpens the report. hasDefect(
     * 'source_corruption_inherited') still distinguishes the class.
     *
     * @param array{format: string|null, valid: bool, errors: list<array{line: int, subtype: string, message: string}>} $sourceFormat
     * @param array{format: string|null, valid: bool, errors: list<array{line: int, subtype: string, message: string}>} $translationFormat
     * @return array<string, mixed>|null the source_corruption_inherited defect, or null when the corruption is not provably inherited
     */
    private function inheritedCorruptionDefect(
        array $sourceFormat,
        array $translationFormat,
        string $originalPath,
        string $translationPath
    ): ?array {
        // Error #38 class: a format-VALID source can still carry the
        // corruption as an index_fused_into_text warning - cue text fused
        // with the next cue's sequence number by a lost line break. Any
        // engine translates the fused fragment and breaks its own output
        // structure on it, so the translation's format failure is
        // inherited structurally even though no verbatim line match can
        // exist (the fragment arrives translated).
        if (!empty($sourceFormat['valid'])) {
            $fusionLines = [];
            foreach (($sourceFormat['warnings'] ?? []) as $warning) {
                if (($warning['subtype'] ?? '') === 'index_fused_into_text') {
                    $fusionLines[] = (int) ($warning['line'] ?? 0);
                }
            }
            if ($fusionLines !== []) {
                return [
                    'type' => 'source_corruption_inherited',
                    'severity' => 'warning',
                    'message' => sprintf(
                        "source cue text is fused with the next cue's sequence number (first at source line %d) - a missing line break in the upload; the translation's format failure is inherited from the source, not a model failure - input errors do not fail the verdict",
                        $fusionLines[0]
                    ),
                    'source_lines' => $fusionLines,
                ];
            }
            // No fusion either: a format-valid source can still carry the
            // third signature - empty, text-less cues (error #42 class).
            return $this->emptyCueSplitDefect($sourceFormat, $translationFormat, $originalPath, $translationPath);
        }

        // An unreadable source cannot be inspected for verbatim matches.
        if (($sourceFormat['format'] ?? null) === null) {
            return null;
        }

        $orphanLineNumbers = [];
        foreach ($translationFormat['errors'] ?? [] as $error) {
            if (in_array($error['subtype'] ?? '', ['missing_timestamp', 'stray_text', 'malformed_timestamp'], true)) {
                $orphanLineNumbers[] = (int) ($error['line'] ?? 0);
            }
        }
        if ($orphanLineNumbers === []) {
            return null;
        }

        $translationLines = @file($translationPath, FILE_IGNORE_NEW_LINES);
        $sourceLines = @file($originalPath, FILE_IGNORE_NEW_LINES);
        if ($translationLines === false || $sourceLines === false) {
            return null;
        }

        $sourceLines = array_map('trim', $sourceLines);
        $sourceIndex = array_flip($sourceLines);

        $matchedTranslationLines = [];
        $matchedSourceLines = [];
        foreach (array_unique($orphanLineNumbers) as $lineNumber) {
            $text = trim($translationLines[$lineNumber - 1] ?? '');
            if ($text === '' || !isset($sourceIndex[$text])) {
                continue;
            }
            $matchedTranslationLines[] = $lineNumber;
            $sourcePosition = array_search($text, $sourceLines, true);
            if ($sourcePosition !== false) {
                $matchedSourceLines[] = $sourcePosition + 1;
            }
        }

        // Error #78 class (2026-11-30, cs->sl): no verbatim match can exist
        // when the corruption is a broken timing line - the engine echoes it
        // fused with cue index and text into its own malformed timing line.
        // Correlate on timestamp values instead.
        [$echoTranslationLines, $echoSourceLines] = $this->malformedTimingEchoMatches(
            $sourceFormat,
            $translationFormat,
            $translationLines,
            $sourceLines,
            $matchedTranslationLines
        );
        $verbatimCount = count($matchedTranslationLines);
        $echoCount = count($echoTranslationLines);
        $matchedTranslationLines = array_merge($matchedTranslationLines, $echoTranslationLines);
        $matchedSourceLines = array_merge($matchedSourceLines, $echoSourceLines);

        if ($matchedTranslationLines === []) {
            return null;
        }

        $parts = [];
        if ($verbatimCount > 0) {
            $parts[] = sprintf(
                '%d orphan line(s) flagged in the translation appear verbatim in the malformed source file',
                $verbatimCount
            );
        }
        if ($echoCount > 0) {
            $parts[] = sprintf(
                "%d malformed timing line(s) in the translation carry the source's own broken timing line",
                $echoCount
            );
        }

        return [
            'type' => 'source_corruption_inherited',
            'severity' => 'warning',
            'message' => sprintf(
                '%s (first matched at source line %d): the corruption is inherited from the source, not a model failure - input errors do not fail the verdict',
                implode(' and ', $parts),
                $matchedSourceLines[0] ?? 0
            ),
            'translation_lines' => $matchedTranslationLines,
            'source_lines' => $matchedSourceLines,
        ];
    }

    /**
     * Error #78 class (2026-11-30, cs->sl): the SOURCE's timing line itself
     * is malformed - a broken arrow ("00:10:36,447 - -> 00:10:41,043").
     * The engine echoes the broken timing inside its own malformed output
     * line, with cue index and translated text fused around it
     * ("110 00:10:36,447 - -> 00:10:41,043 - Ne ..."), so no whole-line
     * verbatim match can exist. The correlation matches timestamp VALUES:
     * a translation malformed_timestamp error carrying a timestamp that
     * also sits in a source malformed_timestamp line is provably inherited
     * (an independently broken output timing would not reproduce the
     * source's exact millisecond values, and valid source timings are
     * never considered - only lines the format gate itself rejected).
     *
     * @param array{format: string|null, valid: bool, errors: list<array{line: int, subtype: string, message: string}>} $sourceFormat
     * @param array{format: string|null, valid: bool, errors: list<array{line: int, subtype: string, message: string}>} $translationFormat
     * @param list<string> $translationLines raw translation file lines (already trimmed here)
     * @param list<string> $sourceLines raw source file lines (already trimmed here)
     * @param list<int> $alreadyMatched translation line numbers attributed by the verbatim pass, skipped here
     * @return array{list<int>, list<int>} [translation line numbers, source line numbers]
     */
    private function malformedTimingEchoMatches(
        array $sourceFormat,
        array $translationFormat,
        array $translationLines,
        array $sourceLines,
        array $alreadyMatched
    ): array {
        $sourceTimestamps = [];
        foreach (($sourceFormat['errors'] ?? []) as $error) {
            if (($error['subtype'] ?? '') !== 'malformed_timestamp') {
                continue;
            }
            $lineNumber = (int) ($error['line'] ?? 0);
            $raw = trim($sourceLines[$lineNumber - 1] ?? '');
            foreach ($this->timestampTokens($raw) as $token) {
                $sourceTimestamps[$token] ??= $lineNumber;
            }
        }
        if ($sourceTimestamps === []) {
            return [[], []];
        }

        $matchedTranslationLines = [];
        $matchedSourceLines = [];
        foreach (($translationFormat['errors'] ?? []) as $error) {
            if (($error['subtype'] ?? '') !== 'malformed_timestamp') {
                continue;
            }
            $lineNumber = (int) ($error['line'] ?? 0);
            if (in_array($lineNumber, $alreadyMatched, true)) {
                continue;
            }
            $raw = trim($translationLines[$lineNumber - 1] ?? '');
            foreach ($this->timestampTokens($raw) as $token) {
                if (isset($sourceTimestamps[$token])) {
                    $matchedTranslationLines[] = $lineNumber;
                    $matchedSourceLines[] = $sourceTimestamps[$token];
                    break;
                }
            }
        }

        return [$matchedTranslationLines, $matchedSourceLines];
    }

    /**
     * @return list<string> every HH:MM:SS(.|,)mmm token on the line, milliseconds normalised to a dot
     */
    private function timestampTokens(string $line): array
    {
        if (!preg_match_all('/\d{1,2}:\d{2}:\d{2}[.,]\d{1,3}/', $line, $matches)) {
            return [];
        }
        return array_map(
            static fn (string $token): string => str_replace(',', '.', $token),
            $matches[0]
        );
    }

    /**
     * Input-error rule (operator, 2026-12-03) for format-VALID but fragile
     * sources: downgrades only the translation format defects that the
     * proven correlation attributes to the input (#38 index fusion, #42
     * empty-cue split). The attribution carries the matched translation
     * line numbers where the correlation is line-precise; only those
     * defects are downgraded. The structural #38 class carries no line
     * list - the lost line break explains the whole breakage - so every
     * format defect is downgraded. Anything NOT attributed keeps error
     * severity and still fails the verdict: an engine-caused break is
     * never excused (no charging customers for engine bugs, no refunds).
     *
     * @param list<array<string, mixed>> $defects
     * @param array<string, mixed> $inherited
     */
    private function downgradeInheritedFormatErrors(array &$defects, array $inherited): void
    {
        $attributedLines = $inherited['translation_lines'] ?? [];
        foreach ($defects as &$defect) {
            if (($defect['type'] ?? '') !== 'invalid_format' || ($defect['severity'] ?? '') !== 'error') {
                continue;
            }
            if ($attributedLines === [] || in_array($defect['line'] ?? null, $attributedLines, true)) {
                $defect['severity'] = 'warning';
                $defect['message'] .= ' [input error: inherited from the source - does not fail the verdict]';
            }
        }
        unset($defect);
    }

    /**
     * Downgrades every translation format defect to a warning: under the
     * input-error rule the source is defective, so the format failure does
     * not fail the verdict - the customer pays for the job. The defects
     * stay in the report (severity warning) so the operator still sees
     * what broke.
     *
     * @param list<array<string, mixed>> $defects
     */
    private function downgradeInputCausedFormatErrors(array &$defects): void
    {
        foreach ($defects as &$defect) {
            if (($defect['type'] ?? '') !== 'invalid_format' || ($defect['severity'] ?? '') !== 'error') {
                continue;
            }
            $defect['severity'] = 'warning';
            $defect['message'] .= ' [input error: the source file is defective - does not fail the verdict]';
        }
        unset($defect);
    }

    /**
     * The input-error marker for a format-INVALID source with no
     * line-precise inheritance match: both files are broken, so the job is
     * charged to the input (the verdict passes, the customer pays) and the
     * report records which side owns the breakage.
     *
     * @param array{format: string|null, valid: bool, errors?: list<array{line: int, subtype: string, message: string}>} $sourceFormat
     * @return array<string, mixed>
     */
    private function sourceDefectiveDefect(array $sourceFormat): array
    {
        $errors = $sourceFormat['errors'] ?? [];

        return [
            'type' => 'source_defective',
            'severity' => 'warning',
            'message' => sprintf(
                'the source file itself failed the format check (%d error(s), first at line %d): the translation format failure is charged to the input - input errors do not fail the verdict',
                count($errors),
                (int) ($errors[0]['line'] ?? 0)
            ),
        ];
    }

    /**
     * Error #42 class (found 2026-11-27, uk->es): a format-VALID source can
     * carry empty, text-less cues - timing-only blocks, each reported by the
     * format validator as an empty_cue warning. Engines merge the cues
     * around an empty one, and that merge can leave a whitespace-only line
     * in the middle of the output cue's text block; the parser ends the cue
     * there and the following translated lines orphan (missing_timestamp).
     * No verbatim match can exist - the corrupting line is whitespace and
     * the source defect is an absence - so the attribution correlates
     * structurally: a whitespace-split orphan in the translation must sit
     * in the merge window of an empty source cue (its start within +/- 2
     * seconds of the split cue's timing). A truly empty separator line is
     * NOT this shape (plain stray text, errors #28/#35), and the same split
     * over a source without a nearby empty cue stays model-side.
     *
     * Emits the same source_corruption_inherited warning as the other
     * inheritance branches, and the input-error rule applies: the attributed
     * errors are downgraded (see downgradeInputCausedFormatErrors) and do
     * not fail the verdict.
     *
     * @param array{format: string|null, valid: bool, errors: list<array{line: int, subtype: string, message: string}>, warnings?: list<array{line: int, subtype: string, message: string}>} $sourceFormat
     * @param array{format: string|null, valid: bool, errors: list<array{line: int, subtype: string, message: string}>} $translationFormat
     * @return array<string, mixed>|null the source_corruption_inherited defect, or null when the corruption is not provably inherited
     */
    private function emptyCueSplitDefect(
        array $sourceFormat,
        array $translationFormat,
        string $originalPath,
        string $translationPath
    ): ?array {
        $translationLines = @file($translationPath, FILE_IGNORE_NEW_LINES);
        $sourceLines = @file($originalPath, FILE_IGNORE_NEW_LINES);
        if ($translationLines === false || $sourceLines === false) {
            return null;
        }

        // The empty_cue warnings carry the block's starting line - its
        // timing line - so the merge window comes straight from the source.
        $emptyCues = [];
        foreach (($sourceFormat['warnings'] ?? []) as $warning) {
            if (($warning['subtype'] ?? '') !== 'empty_cue') {
                continue;
            }
            $lineNumber = (int) ($warning['line'] ?? 0);
            $interval = $this->timingLineSeconds($sourceLines[$lineNumber - 1] ?? '');
            if ($interval !== null) {
                $emptyCues[] = ['line' => $lineNumber, 'interval' => $interval];
            }
        }
        if ($emptyCues === []) {
            return null;
        }

        $matchedTranslationLines = [];
        $matchedSourceLines = [];
        foreach (($translationFormat['errors'] ?? []) as $error) {
            if (!in_array($error['subtype'] ?? '', ['missing_timestamp', 'stray_text'], true)) {
                continue;
            }
            $orphanLine = (int) ($error['line'] ?? 0);
            // The split: the line above the orphan is whitespace-only - not
            // a true cue separator, a text block torn in two by stray spaces.
            $previous = $translationLines[$orphanLine - 2] ?? null;
            if ($previous === null || preg_match('/^[ \t]+\r?$/', $previous) !== 1) {
                continue;
            }
            // The split cue's own timing line sits above its text lines;
            // a blank line before one means the shape is not ours.
            $timingLine = null;
            for ($k = $orphanLine - 3; $k >= 0; $k--) {
                $candidate = $translationLines[$k];
                if (trim($candidate) === '') {
                    break;
                }
                if (strpos($candidate, '-->') !== false) {
                    $timingLine = $candidate;
                    break;
                }
            }
            $interval = $timingLine === null ? null : $this->timingLineSeconds($timingLine);
            if ($interval === null) {
                continue;
            }
            foreach ($emptyCues as $cue) {
                if ($cue['interval'][0] >= $interval[0] - 2.0 && $cue['interval'][0] <= $interval[1] + 2.0) {
                    $matchedTranslationLines[] = $orphanLine;
                    $matchedSourceLines[] = $cue['line'];
                    break;
                }
            }
        }

        if ($matchedTranslationLines === []) {
            return null;
        }

        return [
            'type' => 'source_corruption_inherited',
            'severity' => 'warning',
            'message' => sprintf(
                '%d orphan line(s) in the translation follow a whitespace-only line that splits a cue in two, and the source has an empty, text-less cue at that same spot (first at source line %d): the engine merged around the empty cue and its output structure broke - inherited from the source, not a model failure - input errors do not fail the verdict',
                count($matchedTranslationLines),
                $matchedSourceLines[0] ?? 0
            ),
            'translation_lines' => array_values(array_unique($matchedTranslationLines)),
            'source_lines' => array_values(array_unique($matchedSourceLines)),
        ];
    }

    /**
     * @param string $line a raw SRT/WebVTT timing line
     * @return array{float, float}|null [start, end] in seconds, null when the line is not a timing line
     */
    private function timingLineSeconds(string $line): ?array
    {
        if (!preg_match('/(\d{1,2}):(\d{2}):(\d{2})[,.](\d{1,3})\s*-->\s*(\d{1,2}):(\d{2}):(\d{2})[,.](\d{1,3})/', $line, $m)) {
            return null;
        }
        $seconds = static function (string $h, string $i, string $s, string $ms): float {
            return ((int) $h) * 3600 + ((int) $i) * 60 + ((int) $s) + ((int) str_pad($ms, 3, '0')) / 1000;
        };
        return [
            $seconds($m[1], $m[2], $m[3], $m[4]),
            $seconds($m[5], $m[6], $m[7], $m[8]),
        ];
    }

    /**
     * The source file is the user's input, not the model's output. When it is
     * malformed or unreadable, the translation cannot be judged against it, so
     * the comparison is skipped and only an informational warning is emitted --
     * never a translation failure. $afterValidation covers the rare case where
     * the source passed format validation but still could not be parsed.
     */
    private function sourceParseFailedDefect(array $formatResult, bool $afterValidation = false): array
    {
        $message = 'Source file is malformed or unreadable; translation verdict skipped';
        if ($afterValidation) {
            $message = 'Source file could not be parsed as subtitles after format validation passed; translation verdict skipped';
        } elseif (!empty($formatResult['errors'])) {
            $details = array_map(
                static fn (array $e): string => (string)($e['message'] ?? ''),
                array_slice($formatResult['errors'], 0, 3)
            );
            $message .= ': ' . implode('; ', $details);
        }
        return ['type' => 'source_parse_failed', 'severity' => 'warning', 'message' => $message];
    }

    private function parseSubtitles(string $path): ?Subtitles
    {
        try {
            return SubtitleLoader::loadFile($path);
        } catch (\Throwable $e) {
            return null;
        }
    }

    /**
     * Turns alignment events into defects and per-file statistics.
     *
     * Policy: gaps between two anchored cues of at most MAX_MERGE_SPAN
     * source captions are merges (warning); anything else a re-segmenter
     * would not produce is real content loss (error). Anchored pairs only
     * fail when their timing actually drifts beyond the tolerance.
     *
     * @param list<array<string, mixed>> $events
     * @param list<array{start: float, end: float, lines: list<string>}> $originalBlocks
     * @param list<array{start: float, end: float, lines: list<string>}> $translationBlocks
     * @param string $expectedLanguage target language, for the copy-corpus
     *        mixed-source decision (see copyCorpusIsTargetLanguage())
     * @return array{0: list<array>, 1: array{source_captions: int, content_captions: int, aligned_pairs: int, loss_ratio: float, drift_ratio: float, merge_ratio: float, merge_timing_violations: int, merge_timing_harm: int, verbatim_ratio: float, near_verbatim_ratio: float, identical_pairs: int, near_verbatim_pairs: int, compared_pairs: int, copy_pairs: int, copy_pairs_excluded: int, copy_corpus_target: bool|null}}
     */
    private function alignmentDefects(array $events, array $originalBlocks, array $translationBlocks, string $expectedLanguage): array
    {
        $defects = [];
        $pairs = 0;
        $driftedPairs = 0;
        $missingCaptions = 0;
        $mergedCaptions = 0;
        $mergeTimingViolations = 0;
        $mergeTimingHarm = 0;
        $identicalPairs = 0;
        $nearVerbatimPairs = 0;
        $comparedPairs = 0;
        // Verbatim/near-verbatim pairs are collected as texts first: whether
        // they count depends on the copy-corpus language decision below.
        $copyPairs = [];
        // translation index -> its paired source index (match/drift). The
        // merge branch needs the absorbing cue's own source caption to
        // compute the union span of everything the cue carries.
        $matchedSourceOf = [];

        // Normalized source text per caption, computed once: pairs whose
        // source normalizes to nothing (music cues "♪♪", "[music]", "...")
        // carry no translatable content and are excluded from the verbatim
        // and loss/merge bookkeeping.
        $sourceTexts = [];
        $contentCaptions = 0;
        foreach ($originalBlocks as $i => $block) {
            $sourceTexts[$i] = $this->normalizeForComparison(implode(' ', $block['lines']));
            if ($sourceTexts[$i] !== '') {
                $contentCaptions++;
            }
        }

        foreach ($events as $event) {
            switch ($event['kind']) {
                case 'match':
                case 'drift':
                    $pairs++;
                    $i = $event['source_index'];
                    $j = $event['translation_index'];
                    $matchedSourceOf[$j] = $i;

                    // Verbatim-copy measurement: a pair whose translation
                    // equals the source after normalization carried no
                    // translation work. Pairs with no translatable text
                    // ("...", "♪") are skipped. Pairs that are merely
                    // lightly edited (high similarity, not equal) count as
                    // near-verbatim.
                    $sourceText = $sourceTexts[$i];
                    if ($sourceText !== '') {
                        $translationText = $this->normalizeForComparison(implode(' ', $translationBlocks[$j]['lines']));
                        $comparedPairs++;
                        if ($sourceText === $translationText) {
                            $copyPairs[] = ['kind' => 'identical', 'text' => $sourceText];
                        } else {
                            similar_text($sourceText, $translationText, $similarity);
                            if ($similarity >= self::NEAR_VERBATIM_SIMILARITY) {
                                $copyPairs[] = ['kind' => 'near', 'text' => $sourceText];
                            }
                        }
                    }

                    if ($event['start_diff'] <= $this->timestampTolerance
                        && $event['end_diff'] <= $this->timestampTolerance) {
                        break;
                    }

                    $driftedPairs++;
                    $defects[] = [
                        'type' => 'timestamp_mismatch',
                        'severity' => 'error',
                        'message' => 'Caption #' . ($i + 1) . ' has timestamp drift',
                        'caption_number' => $i + 1,
                        'original_start' => $originalBlocks[$i]['start'],
                        'translation_start' => $translationBlocks[$j]['start'],
                        'start_diff' => $event['start_diff'],
                        'original_end' => $originalBlocks[$i]['end'],
                        'translation_end' => $translationBlocks[$j]['end'],
                        'end_diff' => $event['end_diff']
                    ];
                    break;

                case 'gap':
                    $indices = array_values(array_filter(
                        $event['source_indices'],
                        fn (int $i): bool => $sourceTexts[$i] !== ''
                    ));

                    // Only non-content cues (music, dots, annotations) were
                    // dropped or condensed: not content loss, not even a
                    // merge warning.
                    if ($indices === []) {
                        break;
                    }

                    $interior = $event['after_translation_index'] !== null
                        && $event['before_translation_index'] !== null;

                    if ($interior && count($indices) <= self::MAX_MERGE_SPAN) {
                        $mergedCaptions += count($indices);
                        $first = $indices[0] + 1;
                        $last = $indices[count($indices) - 1] + 1;
                        $single = $first === $last;
                        $defects[] = [
                            'type' => 'merged_captions',
                            'severity' => 'warning',
                            'message' => sprintf(
                                'Original caption%s #%s %s merged into translation caption #%d',
                                $single ? '' : 's',
                                $single ? $first : "{$first}-{$last}",
                                $single ? 'is' : 'are',
                                $event['before_translation_index'] + 1
                            ),
                            'source_start_caption' => $first,
                            'source_end_caption' => $last,
                            'translation_caption' => $event['before_translation_index'] + 1,
                            'caption_count' => count($indices)
                        ];

                        // Union-span verification: a real merge fuses the
                        // text AND the display window. When the merged cue
                        // does not cover the union of its sources (beyond
                        // the pairing tolerance), the engine manufactured
                        // reading load - same text, less time. This is the
                        // defect class behind the 2026-11 en->de deepl2
                        // complaints (backward merges keeping the last
                        // source's start): the union says the cue owes the
                        // viewer seconds its timing does not deliver.
                        // Error tier only when the resulting load exceeds
                        // MERGE_TIMING_ERROR_FACTOR x the cps limit; a
                        // readable-but-sloppy span stays a warning.
                        $absorber = $event['before_translation_index'];
                        $ownSource = $matchedSourceOf[$absorber] ?? null;
                        $unionSources = $event['source_indices'];
                        if ($ownSource !== null) {
                            $unionSources[] = $ownSource;
                        }
                        $unionStart = PHP_FLOAT_MAX;
                        $unionEnd = 0.0;
                        foreach ($unionSources as $unionIndex) {
                            $unionStart = min($unionStart, $originalBlocks[$unionIndex]['start']);
                            $unionEnd = max($unionEnd, $originalBlocks[$unionIndex]['end']);
                        }
                        $mergedCue = $translationBlocks[$absorber];
                        $deficit = max(
                            $mergedCue['start'] - $unionStart,
                            $unionEnd - $mergedCue['end']
                        );
                        if ($deficit > $this->timestampTolerance) {
                            $mergeTimingViolations++;
                            $chars = ReadabilityChecker::plainLength(implode(' ', $mergedCue['lines']));
                            $duration = $mergedCue['end'] - $mergedCue['start'];
                            $cps = $duration > 0.0 ? $chars / $duration : PHP_FLOAT_MAX;
                            $cpsLimit = 0.0;
                            try {
                                $cpsLimit = ReadabilityProfile::for($expectedLanguage)['cps'];
                            } catch (\Throwable $e) {
                                // Unreadable profiles file: the union
                                // violation is still real timing evidence,
                                // but there is no cps tier to compare to.
                            }
                            $harm = $cpsLimit > 0.0
                                && $cps > self::MERGE_TIMING_ERROR_FACTOR * $cpsLimit;
                            if ($harm) {
                                $mergeTimingHarm++;
                            }
                            $defects[] = [
                                'type' => 'merge_timing',
                                'severity' => $harm ? 'error' : 'warning',
                                'message' => sprintf(
                                    'Caption #%d carries merged captions #%d-%d but displays for %.1fs of their %.1fs combined span and needs %.1f cps to read (limit %.1f cps)',
                                    $absorber + 1,
                                    $event['source_indices'][0] + 1,
                                    ($ownSource ?? $event['source_indices'][count($event['source_indices']) - 1]) + 1,
                                    $duration,
                                    $unionEnd - $unionStart,
                                    $cps,
                                    $cpsLimit
                                ),
                                'translation_caption' => $absorber + 1,
                                'source_start_caption' => $event['source_indices'][0] + 1,
                                'source_end_caption' => ($ownSource ?? $event['source_indices'][count($event['source_indices']) - 1]) + 1,
                                'start_offset' => round($mergedCue['start'] - $unionStart, 3),
                                'end_offset' => round($unionEnd - $mergedCue['end'], 3),
                                'deficit' => round($deficit, 3),
                                'cps' => $cps,
                                'cps_limit' => $cpsLimit
                            ];
                        }
                        break;
                    }

                    foreach ($indices as $i) {
                        $missingCaptions++;
                        $originalText = implode(' ', $originalBlocks[$i]['lines']);
                        $defects[] = [
                            'type' => 'missing_caption',
                            'severity' => 'warning',
                            'message' => 'Caption #' . ($i + 1) . ' is missing in translation',
                            'caption_number' => $i + 1,
                            'original_text' => substr($originalText, 0, self::TEXT_PREVIEW_LENGTH)
                        ];
                    }
                    break;

                case 'split_part':
                    $defects[] = [
                        'type' => 'split_captions',
                        'severity' => 'warning',
                        'message' => 'Original caption #' . ($event['source_index'] + 1)
                            . ' is split across multiple translation captions',
                        'source_caption' => $event['source_index'] + 1,
                        'translation_caption' => $event['translation_index'] + 1
                    ];
                    break;

                case 'extra':
                    $defects[] = [
                        'type' => 'extra_caption',
                        'severity' => 'warning',
                        'message' => 'Translation caption #' . ($event['translation_index'] + 1)
                            . ' has no counterpart in the original',
                        'translation_caption' => $event['translation_index'] + 1
                    ];
                    break;
            }
        }

        // Mixed-source correction, decided ONCE over the whole copy corpus
        // (all identical/near-verbatim texts concatenated - kilobytes, a
        // reliable language-detection sample, unlike per-cue detection of
        // short captions). Target-dominant copy text alone is not enough:
        // the file must ALSO show real translation work elsewhere, otherwise
        // it is a source that is already entirely in the target language
        // (production errors #23/#39: a Finnish file submitted as en->fi,
        // a plain fi->fi request) - which validate() then treats as a
        // same-language passthrough (wrong input, not a model failure)
        // instead of a copy-gate failure. A null verdict (indeterminate
        // corpus - too small to detect) is handled by the copy gates, which
        // raise their bar for near-total verbatim agreement instead.
        $excludedCopies = 0;
        $corpusIsTarget = $copyPairs === []
            ? false
            : $this->copyCorpusIsTargetLanguage($copyPairs, $expectedLanguage);
        if ($corpusIsTarget === true) {
            $workPairs = $comparedPairs - count($copyPairs);
            if ($workPairs >= self::MIXED_SOURCE_MIN_TRANSLATED
                && $workPairs >= self::MIXED_SOURCE_MIN_TRANSLATED_SHARE * $comparedPairs) {
                $excludedCopies = count($copyPairs);
            }
        }
        if (!$excludedCopies) {
            foreach ($copyPairs as $copy) {
                if ($copy['kind'] === 'identical') {
                    $identicalPairs++;
                } else {
                    $nearVerbatimPairs++;
                }
            }
        }

        $sourceCount = count($originalBlocks);

        return [$defects, [
            'source_captions' => $sourceCount,
            'content_captions' => $contentCaptions,
            'aligned_pairs' => $pairs,
            // Loss and merge ratios are measured over content captions:
            // music cues and annotations are outside the dialogue contract.
            'loss_ratio' => $contentCaptions > 0 ? round($missingCaptions / $contentCaptions, 4) : 0.0,
            'drift_ratio' => $pairs > 0 ? round($driftedPairs / $pairs, 4) : 0.0,
            'merge_ratio' => $contentCaptions > 0 ? round($mergedCaptions / $contentCaptions, 4) : 0.0,
            'merge_timing_violations' => $mergeTimingViolations,
            'merge_timing_harm' => $mergeTimingHarm,
            'identical_pairs' => $identicalPairs,
            'near_verbatim_pairs' => $nearVerbatimPairs,
            'compared_pairs' => $comparedPairs,
            'verbatim_ratio' => $comparedPairs > 0 ? round($identicalPairs / $comparedPairs, 4) : 0.0,
            'near_verbatim_ratio' => $comparedPairs > 0
                ? round(($identicalPairs + $nearVerbatimPairs) / $comparedPairs, 4)
                : 0.0,
            'copy_pairs' => count($copyPairs),
            'copy_pairs_excluded' => $excludedCopies,
            'copy_corpus_target' => $corpusIsTarget,
        ]];
    }

    /**
     * Whether the source file is already written in the target language.
     *
     * Primary signal: the declared source language (job request). Fallback
     * for non-Latin targets when nothing was declared: the source is
     * substantially written in the target's characteristic script (Cyrillic
     * for bg, kana for ja, ...). Latin-written targets get no fallback
     * here - script cannot distinguish English from Dutch; for those the
     * copy-corpus evidence in validate() decides instead (see the
     * source_already_in_target_language branch for errors #23/#39).
     *
     * @param list<array{lines: list<string>}> $sourceBlocks
     */
    /**
     * A textless (timing-only) source: cues exist, but not a single line
     * carries any non-whitespace text (#227 class - a cue-timing
     * skeleton stripped of its text before upload). Strict by design:
     * anything with ANY text (even a lone music note) stays under the
     * normal gates; only literally textless files take this path.
     *
     * @param list<array{start: float, end: float, lines: list<string>}> $blocks
     */
    private function isTextlessSource(array $blocks): bool
    {
        if ($blocks === []) {
            return false;
        }
        foreach ($blocks as $block) {
            foreach (($block['lines'] ?? []) as $line) {
                if (trim((string) $line) !== '') {
                    return false;
                }
            }
        }

        return true;
    }

    /**
     * Textlessness proven from the RAW file content (vendor-independent):
     * drop cue-number lines, timing lines and blank lines - anything
     * left is text. Used when the subtitle library refuses a
     * format-valid file, to distinguish the textless class (#227) from
     * genuine corruption.
     */
    private function rawContentIsTextless(string $path): bool
    {
        $content = @file_get_contents($path);
        if ($content === false) {
            return false;
        }
        foreach (preg_split('/\r\n|\r|\n/', $content) ?: [] as $line) {
            $line = trim($line);
            if ($line === ''
                || preg_match('/^\d+$/', $line) === 1
                || preg_match('/^\d{1,2}:\d{2}:\d{2}[,.]\d{1,3}\s*-->\s*\d{1,2}:\d{2}:\d{2}[,.]\d{1,3}$/', $line) === 1
            ) {
                continue;
            }
            return false; // found text
        }

        return true;
    }

    private function isSameLanguagePassthrough(array $sourceBlocks, string $targetLanguage): bool
    {
        $target = ScriptChecker::baseLanguage($targetLanguage);

        if ($this->sourceLanguage !== null) {
            return $this->sourceLanguage === $target;
        }

        $characteristic = ScriptChecker::characteristicScripts($target);
        if ($characteristic === null || $characteristic === []) {
            return false;
        }

        $profile = $this->scriptChecker->scriptProfile($sourceBlocks);
        $total = array_sum($profile);
        if ($total <= 0) {
            return false;
        }
        foreach ($characteristic as $script) {
            if (($profile[$script] ?? 0) / $total >= self::PASSTHROUGH_SCRIPT_SHARE) {
                return true;
            }
        }
        return false;
    }

    /**
     * Reduces caption text to comparable characters: lowercase letters and
     * digits only, with markup tags, brackets and punctuation stripped, so a
     * translated line never compares equal to its source by accident.
     */
    private function normalizeForComparison(string $text): string
    {
        $text = mb_strtolower($text, 'UTF-8');
        $text = preg_replace('/<[^>]+>/', ' ', $text);
        $text = preg_replace('/\[[^\]]*\]/', ' ', $text);
        $text = preg_replace('/[^\p{L}\p{N}]+/u', ' ', $text);
        return trim((string)preg_replace('/\s+/', ' ', $text));
    }

    /**
     * Chunked language detection over the translation. Returns the defects
     * plus the character totals used for the partial-translation ratio.
     *
     * Advisory only: the detector's label is decoration and never fails the
     * verdict (the defect is a warning and the ratio's threshold is null).
     * Language tags are compared on their base code, so a regional target
     * ("es-mx") matches its base detection ("es").
     *
     * @param list<array{lines: list<string>}> $blocks
     * @return array{defects: list<array>, wrong_chars: int, analyzed_chars: int}
     */
    private function detectPartialTranslation(array $blocks, string $expectedLanguage): array
    {
        $expectedLanguage = ScriptChecker::baseLanguage($expectedLanguage);

        $defects = [];
        $wrongChars = 0;
        $analyzedChars = 0;
        $endIndex = count($blocks) - self::GUARD_CAPTIONS;

        for ($chunkStart = self::GUARD_CAPTIONS; $chunkStart < $endIndex; $chunkStart += self::CHUNK_STEP) {
            $chunkEnd = min($chunkStart + self::CHUNK_SIZE, $endIndex);
            $chunkText = $this->collectChunkText($blocks, $chunkStart, $chunkEnd);

            if (strlen($chunkText) < self::MIN_CHUNK_CHARS) {
                continue;
            }

            $analyzedChars += strlen($chunkText);

            $detections = $this->languageDetector->detect($chunkText)->close();
            if (!$detections) {
                continue;
            }

            $detectedLanguage = ScriptChecker::baseLanguage((string)array_key_first($detections));
            $confidence = reset($detections);

            if ($detectedLanguage !== $expectedLanguage && $confidence > self::MIN_CONFIDENCE) {
                $wrongChars += strlen($chunkText);
                $defects[] = [
                    'type' => 'partial_translation',
                    'severity' => 'warning',
                    'message' => 'Large block (captions ' . ($chunkStart + 1) . "-{$chunkEnd}) detected as {$detectedLanguage} instead of {$expectedLanguage} - " . ($chunkEnd - $chunkStart) . ' captions, ' . strlen($chunkText) . ' chars',
                    'start_caption' => $chunkStart + 1,
                    'end_caption' => $chunkEnd,
                    'detected_language' => $detectedLanguage,
                    'confidence' => $confidence,
                    'chunk_chars' => strlen($chunkText),
                    'chunk_captions' => $chunkEnd - $chunkStart
                ];
            }
        }

        return ['defects' => $defects, 'wrong_chars' => $wrongChars, 'analyzed_chars' => $analyzedChars];
    }

    /**
     * Whether the verbatim/near-verbatim copy pairs of a file are
     * predominantly written in the TARGET language already. One detection
     * over the concatenated copy text decides for the whole file:
     * target-dominant copy text means a mixed-language source whose cues
     * legitimately pass through translation unchanged; source-dominant copy
     * text is a real untranslated passthrough. The corpus is kilobytes of
     * text - a reliable sample, unlike per-cue detection of short captions.
     *
     * Tri-state: null means INDETERMINATE - too little copy text to judge
     * (below MIN_CHUNK_CHARS) or a failed detection. The caller then raises
     * the copy-gate bar instead of trusting a majority of copies on a tiny
     * sample. null is NOT "not target": a detected source-dominant corpus
     * returns false and the gates behave as before.
     *
     * @param list<array{kind: string, text: string}> $copyPairs
     */
    private function copyCorpusIsTargetLanguage(array $copyPairs, string $expectedLanguage): ?bool
    {
        $expectedLanguage = ScriptChecker::baseLanguage($expectedLanguage);

        $corpus = '';
        foreach ($copyPairs as $copy) {
            $corpus .= ' ' . $copy['text'];
            if (strlen($corpus) >= self::COPY_CORPUS_MAX_CHARS) {
                break;
            }
        }
        if (strlen($corpus) < self::MIN_CHUNK_CHARS) {
            return null;
        }

        try {
            $detections = $this->languageDetector->detect($corpus)->close();
        } catch (\Throwable $e) {
            return null;
        }
        if (!$detections) {
            return null;
        }

        $detectedLanguage = ScriptChecker::baseLanguage((string) array_key_first($detections));
        return $detectedLanguage === $expectedLanguage
            && (float) reset($detections) > self::MIN_CONFIDENCE;
    }

    /**
     * Per-caption reading-speed check over the translation cues. A caption
     * whose text needs more than the language profile's cps limit to read
     * is a warning; beyond READING_SPEED_ERROR_FACTOR times the limit the
     * text cannot realistically be read within its display time and the
     * message says "far above". The defect is ALWAYS warning-severity:
     * pacing is advisory by policy (2026-10-26) and must never decide the
     * verdict, not even under strict mode or a max_errors limit.
     *
     * Inheritance exemption: when a cue's aligned source caption already
     * runs at SOURCE_OVERLOAD_FACTOR (80%) or more of its own language's
     * cps limit, the reading load predates the translation - a translator
     * cannot fix the source's timing - so the cue is not flagged at all
     * and never counts into the peak. Only captions the translation made
     * worse than their source count.
     *
     * Uses the same counting rules as readabilityStats(): characters of
     * the caption text joined by spaces, cues shorter than
     * MIN_CPS_DURATION skipped. An unreadable profiles file disables the
     * gate (the readability audit reports that loudly already).
     *
     * @param list<array{start: float, end: float, lines: list<string>}> $blocks
     * @param list<array{start: float, end: float, lines: list<string>}> $sourceBlocks
     * @param array<int, int> $alignedSource translation index -> source index
     * @return array{defects: list<array<string, mixed>>, peak: float}
     *         peak = worst non-exempt caption's cps as a multiple of the
     *         limit (1.0 = exactly at the limit; 0.0 when nothing measurable)
     */
    private function readingSpeedDefects(array $blocks, string $language, array $sourceBlocks, array $alignedSource): array
    {
        try {
            $limit = ReadabilityProfile::for($language)['cps'];
            $sourceLanguage = $this->sourceLanguage ?? $this->detectDominantLanguage($sourceBlocks);
            $sourceLimit = ReadabilityProfile::for($sourceLanguage)['cps'];
        } catch (\Throwable $e) {
            return ['defects' => [], 'peak' => 0.0];
        }

        $defects = [];
        $peak = 0.0;

        foreach ($blocks as $index => $block) {
            $chars = ReadabilityChecker::plainLength(implode(' ', $block['lines']));
            $duration = $block['end'] - $block['start'];
            if ($chars === 0 || $duration < self::MIN_CPS_DURATION) {
                continue;
            }

            $cps = $chars / $duration;
            if ($cps <= $limit) {
                continue;
            }

            if ($this->sourceIsOverloaded($sourceBlocks, $alignedSource, $index, $sourceLimit)) {
                continue;
            }

            $factor = $cps / $limit;
            if ($factor > $peak) {
                $peak = $factor;
            }

            $error = $factor > self::READING_SPEED_ERROR_FACTOR;
            $defects[] = [
                'type' => 'reading_speed',
                'severity' => 'warning',
                'message' => sprintf(
                    'Caption #%d needs %.1f cps to read within its %.1fs display time, %s the %.1f cps limit of the %s profile',
                    $index + 1,
                    $cps,
                    $duration,
                    $error ? 'far above' : 'above',
                    $limit,
                    $language !== '' ? $language : 'default'
                ),
                'caption_number' => $index + 1,
                'cps' => round($cps, 1),
                'cps_limit' => $limit,
                'duration' => round($duration, 3),
            ];
        }

        return ['defects' => $defects, 'peak' => round($peak, 4)];
    }

    /**
     * Whether the source caption aligned to the given translation index
     * already runs at SOURCE_OVERLOAD_FACTOR (80%) or more of the source
     * language's cps limit: the reading load is inherited from the source,
     * not introduced by the translation. Cues without an aligned source
     * caption are never exempt.
     *
     * @param list<array{start: float, end: float, lines: list<string>}> $sourceBlocks
     * @param array<int, int> $alignedSource
     */
    private function sourceIsOverloaded(array $sourceBlocks, array $alignedSource, int $index, float $sourceLimit): bool
    {
        $sourceIndex = $alignedSource[$index] ?? null;
        if ($sourceIndex === null || !isset($sourceBlocks[$sourceIndex])) {
            return false;
        }

        $source = $sourceBlocks[$sourceIndex];
        $chars = ReadabilityChecker::plainLength(implode(' ', $source['lines']));
        $duration = $source['end'] - $source['start'];

        return $chars > 0
            && $duration >= self::MIN_CPS_DURATION
            && $chars / $duration >= self::SOURCE_OVERLOAD_FACTOR * $sourceLimit;
    }

    /**
     * Share of source cues carrying annotation pollution: a leading "*"
     * marker or a "???" sequence - the fansub convention observed in
     * production (error #2, 2026-09-19: editorial annotations and embedded
     * research notes in the source). Only plain-text markers qualify:
     * markup tags are stripped at parse time by newer subtitle libraries,
     * so they would make this check behave differently per installed
     * variant. Above SOURCE_POLLUTION_SHARE this demotes the pacing
     * verdict to advisory.
     *
     * @param list<array{lines: list<string>}> $sourceBlocks
     */
    private function sourcePollutionShare(array $sourceBlocks): float
    {
        $count = count($sourceBlocks);
        if ($count === 0) {
            return 0.0;
        }

        $polluted = 0;
        foreach ($sourceBlocks as $block) {
            $text = implode(' ', $block['lines']);
            if (preg_match('/(^|\s)\*/u', $text) || str_contains($text, '???')) {
                $polluted++;
            }
        }

        return $polluted / $count;
    }

    /**
     * Reading-speed and line-length statistics over the translation cues.
     * Purely informational: the values are reported in the quality block but
     * never generate defects or affect the verdict.
     *
     * @param list<array{start: float, end: float, lines: list<string>}> $blocks
     * @return array{avg_cps: float, max_cps: float, max_cps_caption: int|null, max_cpl: int, max_cpl_caption: int|null}
     */
    private function readabilityStats(array $blocks): array
    {
        $totalChars = 0;
        $totalDuration = 0.0;
        $maxCps = 0.0;
        $maxCpsCaption = null;
        $maxCpl = 0;
        $maxCplCaption = null;

        foreach ($blocks as $index => $block) {
            foreach ($block['lines'] as $line) {
                $length = ReadabilityChecker::plainLength($line);
                if ($length > $maxCpl) {
                    $maxCpl = $length;
                    $maxCplCaption = $index + 1;
                }
            }

            $chars = ReadabilityChecker::plainLength(implode(' ', $block['lines']));
            $duration = $block['end'] - $block['start'];
            if ($chars === 0 || $duration < self::MIN_CPS_DURATION) {
                continue;
            }

            $cps = $chars / $duration;
            $totalChars += $chars;
            $totalDuration += $duration;
            if ($cps > $maxCps) {
                $maxCps = $cps;
                $maxCpsCaption = $index + 1;
            }
        }

        return [
            'avg_cps' => $totalDuration > 0 ? round($totalChars / $totalDuration, 1) : 0.0,
            'max_cps' => round($maxCps, 1),
            'max_cps_caption' => $maxCpsCaption,
            'max_cpl' => $maxCpl,
            'max_cpl_caption' => $maxCplCaption,
        ];
    }

    /**
     * Concatenates the caption text of a chunk, skipping lines that carry no
     * translatable language: very short lines, hearing-impaired annotations
     * in [brackets] and music symbols.
     */
    private function collectChunkText(array $blocks, int $start, int $end): string
    {
        $text = '';
        for ($i = $start; $i < $end; $i++) {
            $line = trim(implode(' ', $blocks[$i]['lines']));
            if (strlen($line) < 3) {
                continue;
            }
            if (preg_match('/^\[.*\]$/', $line)) {
                continue;
            }
            if (preg_match('/♪|♫/', $line)) {
                continue;
            }
            $text .= ' ' . $line;
        }
        return trim($text);
    }
}
