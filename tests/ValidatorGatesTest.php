<?php

use PHPUnit\Framework\TestCase;
use SrtValidator\ScriptChecker;
use SrtValidator\SrtTranslationValidator;

/**
 * Gate behaviour introduced for the field-report fixes: same-language
 * passthrough (--source-lang / script fallback), music cues as non-content,
 * and the advisory near-verbatim measurement. Self-contained synthetic
 * fixtures, so it runs in CI without the local example files.
 */
class ValidatorGatesTest extends TestCase
{
    private $tmp;
    private $validator;

    protected function setUp(): void
    {
        $this->tmp = sys_get_temp_dir() . '/srt-validator-gates-' . uniqid();
        mkdir($this->tmp, 0700, true);
        $this->validator = new SrtTranslationValidator();
    }

    protected function tearDown(): void
    {
        foreach (glob($this->tmp . '/*.srt') ?: [] as $file) {
            unlink($file);
        }
        if (is_dir($this->tmp)) {
            rmdir($this->tmp);
        }
    }

    public function testBaseLanguageNormalization(): void
    {
        $this->assertSame('es', ScriptChecker::baseLanguage('es-mx'));
        $this->assertSame('es', ScriptChecker::baseLanguage('ES-MX'));
        $this->assertSame('pt', ScriptChecker::baseLanguage('pt_BR'));
        $this->assertSame('de', ScriptChecker::baseLanguage('de'));
        $this->assertSame('zh', ScriptChecker::baseLanguage('zh-tw'));
    }

    public function testBaseLanguageCanonicalizesCodeFamiliesViaLingua(): void
    {
        // ISO 639-2/3 and legacy codes resolve to their ISO 639-1 form.
        $this->assertSame('de', ScriptChecker::baseLanguage('deu'));
        $this->assertSame('de', ScriptChecker::baseLanguage('ger'));
        $this->assertSame('fr', ScriptChecker::baseLanguage('fra'));
        $this->assertSame('cs', ScriptChecker::baseLanguage('ces'));
        $this->assertSame('zh', ScriptChecker::baseLanguage('zho'));
        $this->assertSame('he', ScriptChecker::baseLanguage('iw'));
        $this->assertSame('sr', ScriptChecker::baseLanguage('sr-Latn'));
    }

    public function testBaseLanguageKeepsCodesWithoutIso639_1Distinct(): void
    {
        // Cebuano and Filipino have no ISO 639-1 code: they must stay
        // distinct so same-language comparisons can never match them.
        $ceb = ScriptChecker::baseLanguage('ceb');
        $fil = ScriptChecker::baseLanguage('fil');

        $this->assertNotSame($ceb, $fil);
        $this->assertNotSame('', $ceb);
        $this->assertNotSame('', $fil);
    }

    public function testBaseLanguageUnparseableInputFallsBackLowercased(): void
    {
        $this->assertSame('???', ScriptChecker::baseLanguage(' ??? '));
    }

    public function testScriptGateRunsForIso639ThreeLetterInput(): void
    {
        // "zho" previously missed the language map and silently skipped the
        // script gate; canonicalized it runs with the Chinese allow-list.
        $result = (new ScriptChecker())->check(
            [['lines' => ['你好世界']]],
            'zho'
        );

        $this->assertNotNull($result);
        $this->assertSame(0, $result['foreign_chars']);
    }

    public function testSameLanguagePassthroughByDeclaration(): void
    {
        // An unchanged English copy offered as an "en" translation: with the
        // source language declared equal to the target, the verbatim gate
        // must be skipped (job 45224 scenario).
        $source = $this->writeSrt('source.en.srt', [
            [0, 2, 'Hello there my friend'],
            [2, 4, 'How are you today'],
            [4, 6, 'I am fine thank you'],
        ]);
        $copy = $this->writeSrt('copy.en.srt', [
            [0, 2, 'Hello there my friend'],
            [2, 4, 'How are you today'],
            [4, 6, 'I am fine thank you'],
        ]);

        $this->validator->setSourceLanguage('en');
        $result = $this->validator->validate($source, $copy, 'en');

        $this->assertTrue($result['valid'], 'A same-language passthrough with a declared source must pass');
        $this->assertSame(0, $result['error_count']);
        $this->assertSame(1.0, $result['quality']['ratios']['verbatim_copy'], 'The copy is still measured as verbatim');
        $passthrough = array_filter($result['defects'], fn ($d) => $d['type'] === 'same_language_passthrough');
        $this->assertCount(1, $passthrough);
        $this->assertSame('warning', reset($passthrough)['severity']);
        $this->assertCount(
            0,
            array_filter($result['defects'], fn ($d) => $d['type'] === 'untranslated_copy'),
            'The verbatim gate must not fire for a passthrough'
        );

        // Without the declaration the same copy is an untranslated failure.
        $this->validator->setSourceLanguage(null);
        $result = $this->validator->validate($source, $copy, 'en');
        $this->assertFalse($result['valid']);
        $this->assertCount(
            1,
            array_filter($result['defects'], fn ($d) => $d['type'] === 'untranslated_copy'),
            'Without a declared source language an unchanged copy must fail'
        );
    }

    public function testSameLanguagePassthroughInferredFromSourceScript(): void
    {
        // Bulgarian source offered as a "bg" translation, nothing declared:
        // the Cyrillic source script itself proves the passthrough.
        $captions = [
            [0, 2, 'Здравей свят, как си днес'],
            [2, 4, 'Аз съм добре, благодаря'],
            [4, 6, 'Какво правиш сега'],
        ];
        $source = $this->writeSrt('source.srt', $captions);
        $copy = $this->writeSrt('copy.srt', $captions);

        $result = $this->validator->validate($source, $copy, 'bg');

        $this->assertTrue($result['valid'], 'A same-script passthrough must pass without --source-lang');
        $this->assertSame(0, $result['error_count']);
        $this->assertCount(1, array_filter($result['defects'], fn ($d) => $d['type'] === 'same_language_passthrough'));
    }

    public function testLatinSourceIntoNonLatinTargetStillFails(): void
    {
        // English source unchanged, but the target is Bulgarian: the script
        // fallback must NOT fire (the source has no Cyrillic), so the
        // verbatim copy is a genuine untranslated failure (job 44924 shape).
        $captions = [
            [0, 2, 'Hello there my friend'],
            [2, 4, 'How are you today'],
            [4, 6, 'I am fine thank you'],
        ];
        $source = $this->writeSrt('source.srt', $captions);
        $copy = $this->writeSrt('copy.srt', $captions);

        $result = $this->validator->validate($source, $copy, 'bg');

        $this->assertFalse($result['valid'], 'A Latin verbatim copy into a non-Latin target must fail');
        $this->assertCount(1, array_filter($result['defects'], fn ($d) => $d['type'] === 'untranslated_copy'));
        $this->assertCount(0, array_filter($result['defects'], fn ($d) => $d['type'] === 'same_language_passthrough'));
    }

    public function testDeclaredDifferentLanguageKeepsGateArmed(): void
    {
        // English source, Dutch target, English copy: declaring the source
        // language arms the gate instead of defusing it.
        $captions = [
            [0, 2, 'Hello there my friend'],
            [2, 4, 'How are you today'],
            [4, 6, 'I am fine thank you'],
        ];
        $source = $this->writeSrt('source.srt', $captions);
        $copy = $this->writeSrt('copy.srt', $captions);

        $this->validator->setSourceLanguage('en');
        $result = $this->validator->validate($source, $copy, 'nl');

        $this->assertFalse($result['valid']);
        $this->assertCount(1, array_filter($result['defects'], fn ($d) => $d['type'] === 'untranslated_copy'));
    }

    public function testMusicCuesAreNotContentLoss(): void
    {
        // Music-only cues dropped at the end of the file: not content loss,
        // not even a merge warning (job 44925 scenario).
        $source = $this->writeSrt('source.srt', [
            [0, 2, 'Hello there my friend'],
            [2, 4, 'How are you today'],
            [4, 6, '♪♪'],
            [6, 8, '♪ ♪ ♪'],
        ]);
        $translation = $this->writeSrt('translation.srt', [
            [0, 2, 'Hallo daar mijn vriend'],
            [2, 4, 'Hoe gaat het vandaag'],
        ]);

        $result = $this->validator->validate($source, $translation, 'nl');

        $this->assertTrue($result['valid'], 'Dropped music cues must not fail the job');
        $this->assertSame(0, $result['error_count']);
        $this->assertSame(0, $result['warning_count']);
        $this->assertSame(0.0, $result['quality']['ratios']['content_loss']);
        $this->assertCount(0, array_filter($result['defects'], fn ($d) => $d['type'] === 'missing_caption'));
        $this->assertCount(0, array_filter($result['defects'], fn ($d) => $d['type'] === 'merged_captions'));
    }

    public function testDroppedDialogueStillCountsAmongMusicCues(): void
    {
        // The same tail, but a dialogue caption is dropped together with the
        // music cues: only the dialogue caption may count as missing.
        $source = $this->writeSrt('source.srt', [
            [0, 2, 'Hello there my friend'],
            [2, 4, '♪♪'],
            [4, 6, 'Goodbye my dear friend'],
            [6, 8, '♪ ♪ ♪'],
        ]);
        $translation = $this->writeSrt('translation.srt', [
            [0, 2, 'Hallo daar mijn vriend'],
        ]);

        $result = $this->validator->validate($source, $translation, 'nl');

        $missing = array_filter($result['defects'], fn ($d) => $d['type'] === 'missing_caption');
        $this->assertCount(1, $missing, 'Only the dialogue caption is content');
        $this->assertSame(0.5, $result['quality']['ratios']['content_loss']);
        $this->assertFalse($result['valid']);
    }

    public function testEditedCopyFailsDistinctFromVerbatimCopy(): void
    {
        // A lightly edited copy: not exactly verbatim, but ~98% similar.
        // It must fail as an edited_copy - a different failure mode than a
        // pure untranslated_copy (model tweaked the source vs. returned it).
        // The fixture is deliberately LARGE (> 5000 chars of copy text): a
        // corpus that small-sample mode could not language-diagnose would
        // demote the near-verbatim gate instead (see the small-corpus tests).
        $cues = [];
        $edited = [];
        for ($i = 0; $i < 90; $i++) {
            $start = $i * 3.0;
            $cues[] = [$start, $start + 2.8, "English dialogue sentence number $i which carries enough words to fill the copy corpus"];
            $edited[] = [$start, $start + 2.8, "English dialogue sentence number $i which holds enough words to fill the copy corpus"];
        }
        $source = $this->writeSrt('source.srt', $cues);
        $editedFile = $this->writeSrt('edited.srt', $edited);
        $exact = $this->writeSrt('exact.srt', $cues);

        $result = $this->validator->validate($source, $editedFile, 'nl');
        $this->assertFalse($result['valid'], 'A lightly edited copy must fail the near-verbatim gate');
        $this->assertCount(1, array_filter($result['defects'], fn ($d) => $d['type'] === 'edited_copy'));
        $this->assertCount(0, array_filter($result['defects'], fn ($d) => $d['type'] === 'untranslated_copy'));
        $this->assertSame(0.0, $result['quality']['ratios']['verbatim_copy'], 'An edited pair is not exactly verbatim');
        $this->assertGreaterThan(0.9, $result['quality']['ratios']['near_verbatim_copy']);
        $this->assertSame(0.5, $result['quality']['thresholds']['near_verbatim_copy']);

        // The pure copy fails as untranslated_copy, never as edited_copy.
        $result = $this->validator->validate($source, $exact, 'nl');
        $this->assertFalse($result['valid']);
        $this->assertCount(1, array_filter($result['defects'], fn ($d) => $d['type'] === 'untranslated_copy'));
        $this->assertCount(0, array_filter($result['defects'], fn ($d) => $d['type'] === 'edited_copy'));

        // The threshold is overridable: with the near-verbatim limit at 100%
        // the edited pair stays usable.
        $this->validator->setMaxNearVerbatimRatio(1.0);
        $result = $this->validator->validate($source, $editedFile, 'nl');
        $this->assertTrue($result['valid'], 'A raised near-verbatim limit must let the edited pair pass');
    }

    public function testSmallCopyCorpusPartialCopyStaysWarning(): void
    {
        // Production error #29 pattern: a 4-cue YTS watermark file (nl->en).
        // 3 cues are brand boilerplate that reads the same in both
        // languages, one cue is genuinely paraphrased (Find -> Visit). The
        // copy corpus is ~100 bytes, far below the 5000-char language-
        // detection floor: indeterminate. A majority of copies proves
        // nothing there, so the finding demotes to a warning and the file
        // stays usable.
        $source = $this->writeSrt('yts-source.srt', [
            [30.0, 36.0, 'Provided by YTS.LT'],
            [36.5, 42.0, 'Find the official YIFY movies site at https://YTS.LT'],
            [1830.0, 1836.0, 'Downloaded from YTS.LT'],
            [3630.0, 3636.0, 'Download more movies for free from YTS.LT'],
        ]);
        $translation = $this->writeSrt('yts-translation.srt', [
            [30.0, 36.0, 'Provided by YTS.LT'],
            [36.5, 42.0, 'Visit the official YIFY movies site at https://YTS.LT'],
            [1830.0, 1836.0, 'Downloaded from YTS.LT'],
            [3630.0, 3636.0, 'Download more movies for free from YTS.LT'],
        ]);

        $result = $this->validator->validate($source, $translation, 'en');

        $this->assertTrue($result['valid'], 'A tiny boilerplate file must not fail as an untranslated copy');
        $copies = array_values(array_filter($result['defects'], fn ($d) => $d['type'] === 'untranslated_copy'));
        $this->assertCount(1, $copies, 'The copy observation stays visible');
        $this->assertSame('warning', $copies[0]['severity']);
        $this->assertStringContainsString('too small', $copies[0]['message']);
        $this->assertSame(0.75, $result['quality']['ratios']['verbatim_copy']);
        $this->assertSame(0.9, $result['quality']['thresholds']['verbatim_copy']);
        $this->assertNull($result['quality']['thresholds']['near_verbatim_copy']);
    }

    public function testSmallCopyCorpusFullCopyStillFails(): void
    {
        // Same tiny size, but every cue came back word-for-word: that is a
        // genuine small passthrough, and the raised bar (>= 90% verbatim)
        // still fails it.
        $captions = [
            [0.0, 2.0, 'Hello there my friend'],
            [2.0, 4.0, 'How are you today'],
            [4.0, 6.0, 'I am fine thank you'],
            [6.0, 8.0, 'And how are you doing'],
        ];
        $source = $this->writeSrt('small-source.srt', $captions);
        $copy = $this->writeSrt('small-copy.srt', $captions);

        $result = $this->validator->validate($source, $copy, 'nl');

        $this->assertFalse($result['valid'], 'A full verbatim copy fails even on the raised small-sample bar');
        $copies = array_values(array_filter($result['defects'], fn ($d) => $d['type'] === 'untranslated_copy'));
        $this->assertCount(1, $copies);
        $this->assertSame('error', $copies[0]['severity']);
        $this->assertSame(0.9, $result['quality']['thresholds']['verbatim_copy']);
    }

    public function testSmallEditedCopyStaysWarning(): void
    {
        // Three lightly edited cues (0% verbatim, 100% near-verbatim): the
        // similarity score is dominated by shared boilerplate on short
        // cues, so in small-sample mode near-verbatim can never fail the
        // file - the finding demotes to a warning.
        $cues = [];
        $edited = [];
        for ($i = 0; $i < 3; $i++) {
            $start = $i * 3.0;
            $cues[] = [$start, $start + 2.8, "The quick brown fox number $i jumps over the lazy dog near the river bank"];
            $edited[] = [$start, $start + 2.8, "The quick brown fox number $i jumps over the lazy dog near the river banks"];
        }
        $source = $this->writeSrt('small-edited-source.srt', $cues);
        $editedFile = $this->writeSrt('small-edited.srt', $edited);

        $result = $this->validator->validate($source, $editedFile, 'nl');

        $this->assertTrue($result['valid'], 'Near-verbatim similarity cannot fail a small-sample file');
        $copies = array_values(array_filter($result['defects'], fn ($d) => $d['type'] === 'edited_copy'));
        $this->assertCount(1, $copies, 'The edited-copy observation stays visible');
        $this->assertSame('warning', $copies[0]['severity']);
        $this->assertNull($result['quality']['thresholds']['near_verbatim_copy']);
    }

    /**
     * @param list<array{0: float, 1: float, 2: string}> $captions
     */
    private function writeSrt(string $name, array $captions): string
    {
        $path = $this->tmp . '/' . $name;
        $blocks = [];
        foreach ($captions as $i => [$start, $end, $text]) {
            $blocks[] = ($i + 1) . "\n"
                . sprintf('%s --> %s', $this->tc($start), $this->tc($end))
                . "\n" . $text . "\n";
        }
        file_put_contents($path, implode("\n", $blocks));
        return $path;
    }

    private function tc(float $seconds): string
    {
        $ms = (int)round(($seconds - (int)$seconds) * 1000);
        return sprintf('%02d:%02d:%02d,%03d', 0, intdiv((int)$seconds, 60), (int)$seconds % 60, $ms);
    }

    /**
     * A 12-cue English source plus a translation that merges cues #4 and
     * #9-#10 into their neighbours (25% merged). $text factory receives the
     * 0-based cue index and returns that cue's translated text.
     *
     * @param callable(int): string $text
     * @return array{0: string, 1: string} source path, translation path
     */
    private function mergeFixture(callable $text, string $translationName): array
    {
        $source = $this->writeSrt('source.en.srt', array_map(
            fn (int $i): array => [$i * 2, $i * 2 + 2, "English dialogue line number " . ($i + 1) . " with some words"],
            range(0, 11)
        ));

        // Drop cues #4 (index 3) and #9-#10 (indices 8, 9): the remaining
        // nine translation cues anchor exactly, the holes are merges.
        $kept = array_filter(range(0, 11), fn (int $i): bool => !in_array($i, [3, 8, 9], true));
        $translation = $this->writeSrt($translationName, array_map(
            fn (int $i): array => [$i * 2, $i * 2 + 2, $text($i)],
            array_values($kept)
        ));

        return [$source, $translation];
    }

    public function testMergedCaptionMessagesUseSingularAndPluralGrammar(): void
    {
        [$source, $translation] = $this->mergeFixture(
            fn (int $i): string => '日本語のセリフ' . ($i + 1),
            'translation.ja.srt'
        );
        $this->validator->setSourceLanguage('en');

        $result = $this->validator->validate($source, $translation, 'ja');

        // array_values: merge_timing defects may interleave with the
        // merged_captions ones; key gaps would fail the identical check.
        $messages = array_map(
            fn (array $d): string => $d['message'],
            array_values(array_filter($result['defects'], fn (array $d): bool => $d['type'] === 'merged_captions'))
        );
        $this->assertSame([
            'Original caption #4 is merged into translation caption #4',
            'Original captions #9-10 are merged into translation caption #8',
        ], $messages);
    }

    public function testMergesAreAdvisoryForDenseTargets(): void
    {
        // 25% merged into a dense target (en -> ja): merging is
        // re-segmentation style, never a fault on its own - reported as a
        // ratio, but the verdict gate stays off unless explicitly set.
        [$source, $translation] = $this->mergeFixture(
            fn (int $i): string => '日本語のセリフ' . ($i + 1),
            'translation.ja.srt'
        );
        $this->validator->setSourceLanguage('en');

        $result = $this->validator->validate($source, $translation, 'ja');

        $this->assertTrue($result['valid']);
        $this->assertSame(0.25, $result['quality']['ratios']['merged']);
        $this->assertNull($result['quality']['thresholds']['merged']);
    }

    public function testMergesAreAdvisoryWithoutDeclaredSourceLanguage(): void
    {
        // No --source-lang: detection is irrelevant to the merge verdict -
        // merging is advisory for every language pair.
        [$source, $translation] = $this->mergeFixture(
            fn (int $i): string => '日本語のセリフ' . ($i + 1),
            'translation.ja.srt'
        );

        $result = $this->validator->validate($source, $translation, 'ja');

        $this->assertTrue($result['valid']);
        $this->assertNull($result['quality']['thresholds']['merged']);
    }

    public function testMergesAreAdvisoryForSameDensityPairs(): void
    {
        // en -> de: both default profile (42 cpl). 25% merged stays
        // advisory - real content loss is the content_loss gate's job.
        [$source, $translation] = $this->mergeFixture(
            fn (int $i): string => 'Deutsche Dialogzeile Nummer ' . ($i + 1) . ' mit einigen Wörtern',
            'translation.de.srt'
        );
        $this->validator->setSourceLanguage('en');

        $result = $this->validator->validate($source, $translation, 'de');

        $this->assertTrue($result['valid']);
        $this->assertSame(0.25, $result['quality']['ratios']['merged']);
        $this->assertNull($result['quality']['thresholds']['merged']);
    }

    public function testBackwardMergeMissingTheUnionFailsWhenUnreadable(): void
    {
        // The 2026-11 complaint class (en->de, deepl2, jobs 48137/48165):
        // DeepL fuses three sources into the cue keeping the LAST source's
        // timing - it starts 4s after the sources' union and needs 3x the
        // cps limit. The union miss plus manufactured reading load must
        // fail the file, not just warn.
        $source = $this->writeSrt('source.en.srt', array_map(
            fn (int $i): array => [$i * 2, $i * 2 + 2, 'English dialogue line number ' . ($i + 1) . ' with some words'],
            range(0, 5)
        ));
        // Translation caption #2 [6-8] keeps source #4's timing while
        // carrying #2-#4: union [2-8] missed by 4s at the start.
        $translation = $this->writeSrt('translation.de.srt', [
            [0, 2, 'Deutsche Dialogzeile Nummer eins mit einigen Woertern'],
            [6, 8, 'Dies ist eine deutlich laengere deutsche Dialogzeile, die drei urspruengliche Untertitelzeilen zu einer einzigen Caption zusammenfasst und dadurch viel zu schnell zu lesen ist'],
            [8, 10, 'Deutsche Dialogzeile Nummer fuenf mit einigen Woertern'],
            [10, 12, 'Deutsche Dialogzeile Nummer sechs mit einigen Woertern'],
        ]);

        $result = $this->validator->validate($source, $translation, 'de');

        $this->assertFalse($result['valid']);
        $this->assertContains('merge_timing', $result['quality']['failed_gates']);
        $this->assertSame(0.25, $result['quality']['ratios']['merge_timing']);
        $this->assertSame(0.0005, $result['quality']['thresholds']['merge_timing']);

        $mergeTiming = array_values(array_filter(
            $result['defects'],
            fn (array $d): bool => $d['type'] === 'merge_timing'
        ));
        $this->assertCount(1, $mergeTiming);
        $this->assertSame('error', $mergeTiming[0]['severity']);
        $this->assertSame(2, $mergeTiming[0]['translation_caption']);
        $this->assertSame(2, $mergeTiming[0]['source_start_caption']);
        $this->assertSame(4, $mergeTiming[0]['source_end_caption']);
        $this->assertSame(4.0, $mergeTiming[0]['start_offset']);
        $this->assertSame(0.0, $mergeTiming[0]['end_offset']);
        $this->assertGreaterThan($mergeTiming[0]['cps_limit'], $mergeTiming[0]['cps']);
    }

    public function testBackwardMergeMissingTheUnionStaysAWarningWhenReadable(): void
    {
        // Same union miss, but the merged text stays readable: timing
        // sloppiness in the gray band is reported, never fatal. Some
        // mergers are okay - only manufactured unreadability gates.
        $source = $this->writeSrt('source.en.srt', array_map(
            fn (int $i): array => [$i * 2, $i * 2 + 2, 'English dialogue line number ' . ($i + 1) . ' with some words'],
            range(0, 5)
        ));
        $translation = $this->writeSrt('translation.de.srt', [
            [0, 2, 'Deutsche Dialogzeile Nummer eins mit einigen Woertern'],
            [6, 8, 'Kurze deutsche Zeile'],
            [8, 10, 'Deutsche Dialogzeile Nummer fuenf mit einigen Woertern'],
            [10, 12, 'Deutsche Dialogzeile Nummer sechs mit einigen Woertern'],
        ]);

        $result = $this->validator->validate($source, $translation, 'de');

        $this->assertTrue($result['valid']);
        $this->assertSame([], $result['quality']['failed_gates']);
        $this->assertSame(0.0, $result['quality']['ratios']['merge_timing']);
        $this->assertSame(0.0005, $result['quality']['thresholds']['merge_timing']);

        $mergeTiming = array_values(array_filter(
            $result['defects'],
            fn (array $d): bool => $d['type'] === 'merge_timing'
        ));
        $this->assertCount(1, $mergeTiming);
        $this->assertSame('warning', $mergeTiming[0]['severity']);
    }

    public function testSingleUnreadableMergeIsToleratedInVeryLargeFiles(): void
    {
        // Threshold semantics: 0.05% lets one marginal cue pass in files
        // of ~2500 captions while a single cue still fails normal files
        // (the complaint jobs carry 1-14 such cues in 1100-2000 cues).
        $source = $this->writeSrt('source.en.srt', array_map(
            fn (int $i): array => [$i * 2, $i * 2 + 2, 'English dialogue line number ' . ($i + 1) . ' with some words'],
            range(0, 2499)
        ));
        $captions = array_map(
            fn (int $i): array => [$i * 2, $i * 2 + 2, 'Deutsche Dialogzeile Nummer ' . ($i + 1) . ' mit einigen Woertern'],
            array_values(array_filter(range(0, 2499), fn (int $i): bool => !in_array($i, [10, 11, 12], true)))
        );
        // Splice the fused cue (sources #11-#13, keeps #13's timing) in
        // at its chronological position.
        array_splice($captions, 10, 0, [[24, 26, 'Dies ist eine deutlich laengere deutsche Dialogzeile, die drei urspruengliche Untertitelzeilen zu einer einzigen Caption zusammenfasst und dadurch viel zu schnell zu lesen ist']]);
        $translation = $this->writeSrt('translation.de.srt', $captions);

        $result = $this->validator->validate($source, $translation, 'de');

        $this->assertTrue($result['valid']);
        $this->assertSame(0.0004, $result['quality']['ratios']['merge_timing']);
        $errors = array_filter(
            $result['defects'],
            fn (array $d): bool => $d['type'] === 'merge_timing' && $d['severity'] === 'error'
        );
        $this->assertCount(1, $errors, 'The error-tier defect stays visible even when the ratio tolerates it');
    }

    public function testVerboseTargetMergingIsAdvisory(): void
    {
        // ja -> en, production error #6 pattern (2026-09-21): short Japanese
        // fragments legitimately merge into full English lines (~13% on real
        // jobs). 25% merged must stay advisory - the translation did nothing
        // wrong, and real loss is measured by content_loss.
        $jaSource = $this->writeSrt('source.ja.srt', array_map(
            fn (int $i): array => [$i * 2, $i * 2 + 2, '日本語のセリフ' . ($i + 1)],
            range(0, 11)
        ));
        $kept = array_filter(range(0, 11), fn (int $i): bool => !in_array($i, [3, 8, 9], true));
        $enTranslation = $this->writeSrt('translation.en.srt', array_map(
            fn (int $i): array => [$i * 2, $i * 2 + 2, "English dialogue line number " . ($i + 1) . " with some words"],
            array_values($kept)
        ));
        $this->validator->setSourceLanguage('ja');

        $result = $this->validator->validate($jaSource, $enTranslation, 'en');

        $this->assertTrue($result['valid']);
        $this->assertSame(0.25, $result['quality']['ratios']['merged']);
        $this->assertNull($result['quality']['thresholds']['merged']);
    }

    public function testMixedLanguageSourceExcludesLegitimateCopies(): void
    {
        // Production error #20 pattern: the "English" source contains a
        // large block already written in the target language. A correct
        // translation leaves that block unchanged - those pairs are exempt
        // (the copy corpus detects nl and real translation work exists in
        // the English cues), so the file must NOT fail as a passthrough.
        $cues = [];
        $translation = [];
        for ($i = 0; $i < 40; $i++) {
            $start = $i * 6.0;
            $cues[] = [$start, $start + 5.5, "English dialogue line number $i with several fairly common words in it"];
            $translation[] = [$start, $start + 5.5, "Nederlandse dialoog regel nummer $i met verschillende veelvoorkomende woorden erin"];
        }
        for ($i = 40; $i < 100; $i++) {
            $start = $i * 6.0;
            $cues[] = [$start, $start + 5.5, "Dit is een nederlandse bronregel met nummer $i die al volledig in de doeltaal is geschreven"];
            $translation[] = [$start, $start + 5.5, "Dit is een nederlandse bronregel met nummer $i die al volledig in de doeltaal is geschreven"];
        }
        $source = $this->writeSrt('mixed-source.srt', $cues);
        $translationFile = $this->writeSrt('mixed-translation.srt', $translation);

        $result = $this->validator->validate($source, $translationFile, 'nl');

        $this->assertTrue($result['valid'], 'Legitimately unchanged target-language cues must not fail the file');
        $this->assertNotEmpty(
            array_filter($result['defects'], fn (array $d): bool => $d['type'] === 'mixed_language_source'),
            'The mixed-source correction must stay visible'
        );
    }

    public function testSourceAlreadyInTargetLanguagePassesWithAttribution(): void
    {
        // Production errors #23/#39 pattern: a Finnish file submitted into
        // an en->fi (or plain fi->fi) job - the "translation" is a copy of
        // a source that is already in the target language, with NO real
        // translation work anywhere. The mixed-source exemption must not
        // apply (there is no work), but this is wrong input, not a model
        // failure: the copy gates are skipped, the file passes, and the
        // language mismatch gets its own attribution warning.
        $cues = [];
        for ($i = 0; $i < 60; $i++) {
            $start = $i * 6.0;
            $cues[] = [$start, $start + 5.5, "Tämä on suomenkielinen lause numero $i, jossa on riittävästi sanoja mittaamista varten."];
        }
        $source = $this->writeSrt('fi-source.srt', $cues);
        $translation = $this->writeSrt('fi-translation.srt', $cues);

        $result = $this->validator->validate($source, $translation, 'fi');

        $this->assertTrue($result['valid'], 'A same-language request is wrong input, not a model failure');
        $this->assertNotEmpty(
            array_filter($result['defects'], fn (array $d): bool => $d['type'] === 'source_already_in_target_language'),
            'The language mismatch must be reported explicitly'
        );
        $this->assertCount(0, array_filter($result['defects'], fn (array $d): bool => $d['type'] === 'untranslated_copy'), 'The copy gate must stay skipped');
        $this->assertNull($result['quality']['thresholds']['verbatim_copy'], 'The verbatim ratio is advisory while a passthrough');
    }

    public function testUndeclaredCopyInSourceLanguageStillFails(): void
    {
        // The control that keeps the #23/#39 flip honest: a realistic-size
        // wholesale copy whose text stays in the SOURCE language is a real
        // model failure (the Gemini wholesale-passthrough class) - the
        // corpus verdict comes back false, no passthrough fires, and the
        // copy gate keeps failing it.
        $cues = [];
        for ($i = 0; $i < 150; $i++) {
            $start = $i * 2.0;
            $cues[] = [$start, $start + 1.9, "I do not know what happened last night, but he said we would be home late number $i"];
        }
        $source = $this->writeSrt('en-source.srt', $cues);
        $copy = $this->writeSrt('en-copy.srt', $cues);

        $result = $this->validator->validate($source, $copy, 'de');

        $this->assertFalse($result['valid'], 'A wholesale untranslated copy into another language must keep failing');
        $this->assertNotEmpty(array_filter($result['defects'], fn (array $d): bool => $d['type'] === 'untranslated_copy'));
        $this->assertCount(0, array_filter($result['defects'], fn (array $d): bool => $d['type'] === 'source_already_in_target_language'), 'English copy text is not the German target: no same-language attribution');
        $this->assertCount(0, array_filter($result['defects'], fn (array $d): bool => $d['type'] === 'same_language_passthrough'));
    }

    public function testExplicitMergeRatioReactivatesTheGate(): void
    {
        [$source, $translation] = $this->mergeFixture(
            fn (int $i): string => '日本語のセリフ' . ($i + 1),
            'translation.ja.srt'
        );
        $this->validator->setSourceLanguage('en');
        $this->validator->setMaxMergeRatio(0.05);

        $result = $this->validator->validate($source, $translation, 'ja');

        $this->assertFalse($result['valid']);
        $this->assertSame(0.05, $result['quality']['thresholds']['merged']);
        $this->assertContains('merged 25.00% exceeds the threshold 5.00%', $result['quality']['reasons']);
    }

    /**
     * Error #4 class (2026-10-27): a source cue whose text is split by a
     * whitespace-only line, orphaning the sentence continuation where a
     * timestamp belongs. The pipeline leaks the fragment verbatim into the
     * translation, where the format gate orphans it again.
     */
    private function writeInheritedCorruptionPair(string $orphanInTranslation): array
    {
        $source = $this->tmp . '/inherited-source.it.srt';
        file_put_contents($source, implode("\n", [
            '1',
            '00:00:01,000 --> 00:00:03,000',
            'prima riga del source',
            '',
            '2',
            '00:00:03,100 --> 00:00:05,000',
            'seconda riga del source',
            ' ',
            'the orphan continuation text',
            '',
            '3',
            '00:00:05,100 --> 00:00:07,000',
            'terza riga del source',
            '',
            '',
        ]));

        $translation = $this->tmp . '/inherited-target.ja.srt';
        file_put_contents($translation, implode("\n", [
            '1',
            '00:00:01,000 --> 00:00:03,000',
            '最初の行です',
            '',
            '2',
            '00:00:03,100 --> 00:00:05,000',
            '二番目の行です',
            ' ',
            $orphanInTranslation,
            '',
            '3',
            '00:00:05,100 --> 00:00:07,000',
            '三番目の行です',
            '',
            '',
        ]));

        return [$source, $translation];
    }

    public function testSourceInheritedCorruptionIsAttributedNotModelBlamed(): void
    {
        [$source, $translation] = $this->writeInheritedCorruptionPair('the orphan continuation text');

        $result = $this->validator->validate($source, $translation, 'ja');

        $this->assertTrue(
            $result['valid'],
            'Input-error rule: a proven source-caused break must not fail the verdict - the uploader pays, the model is not blamed'
        );

        $types = array_column($result['defects'], 'type');
        $this->assertContains('invalid_format', $types, 'The format error is still reported');
        $this->assertContains('source_corruption_inherited', $types, 'The inherited corruption is attributed');

        $inherited = array_values(array_filter(
            $result['defects'],
            fn (array $d): bool => $d['type'] === 'source_corruption_inherited'
        ))[0];
        $this->assertSame('warning', $inherited['severity'], 'Attribution must not fail the model twice');
        $this->assertSame([9], $inherited['source_lines'], 'The orphan line sits at source line 9');
        $this->assertNotEmpty($inherited['translation_lines']);

        $this->assertTrue($this->validator->hasDefect('source_corruption_inherited'));
    }

    public function testCleanSourceKeepsFormatFailureModelSide(): void
    {
        // Error #28 shape: the orphan fragment is target-language text with
        // no source counterpart - a translation-side failure.
        [$source, $translation] = $this->writeInheritedCorruptionPair('ここは翻訳側の抜け行です');

        // Replace the source with a clean version of the same cues.
        $cleanSource = $this->tmp . '/clean-source.it.srt';
        file_put_contents($cleanSource, implode("\n", [
            '1',
            '00:00:01,000 --> 00:00:03,000',
            'prima riga del source',
            '',
            '2',
            '00:00:03,100 --> 00:00:05,000',
            'seconda riga del source',
            '',
            '3',
            '00:00:05,100 --> 00:00:07,000',
            'terza riga del source',
            '',
            '',
        ]));

        $result = $this->validator->validate($cleanSource, $translation, 'ja');

        $this->assertFalse($result['valid']);
        $types = array_column($result['defects'], 'type');
        $this->assertContains('invalid_format', $types);
        $this->assertNotContains('source_corruption_inherited', $types, 'No source counterpart - no inheritance');
        $this->assertFalse($this->validator->hasDefect('source_corruption_inherited'));
    }

    public function testBothFilesBrokenChargesTheInput(): void
    {
        // Operator rule (2026-12-03): both files broken = input error, the
        // customer pays. A verbatim line match is only needed for the
        // line-precise attribution warning, never for the verdict.
        [$source, $translation] = $this->writeInheritedCorruptionPair('ein ganz anderer satz');

        $result = $this->validator->validate($source, $translation, 'ja');

        $this->assertTrue($result['valid'], 'Input-error rule: a defective source charges the job to the input');
        $types = array_column($result['defects'], 'type');
        $this->assertContains('invalid_format', $types, 'The format error is still reported');
        $this->assertNotContains('source_corruption_inherited', $types, 'Only a verbatim match proves the line-precise inheritance');
        $this->assertContains('source_defective', $types, 'The defective source is recorded');
    }

    /**
     * Error #78 class (2026-11-30, cs->sl): the source's timing line itself
     * is malformed - a broken arrow ("00:10:36,447 - -> 00:10:41,043"). The
     * engine echoes it fused with cue index and text into its own malformed
     * timing line, so no whole-line verbatim match can exist; the
     * attribution correlates on the timestamp values instead.
     */
    private function writeBrokenArrowPair(string $sourceTimingLine): array
    {
        $source = $this->tmp . '/broken-arrow-source.cs.srt';
        file_put_contents($source, implode("\n", [
            '109',
            '00:10:32,151 --> 00:10:38,071',
            'Musel jsem mu říct, že i dospělí',
            'dělají občas chyby.',
            '',
            '110',
            $sourceTimingLine,
            '- Nehraj si před těma dětma na filosofa.',
            'Prostě dělej svou práci.',
            '',
            '111',
            '00:10:41,369 --> 00:10:45,681',
            'Není třeba být filozofický vychovatel.',
            '',
            '',
        ]));

        $translation = $this->tmp . '/broken-arrow-target.sl.srt';
        file_put_contents($translation, implode("\n", [
            '113',
            '00:10:32,151 --> 00:10:38,071',
            'Moral sem mu povedati, da tudi odrasli',
            'včasih delajo napake.',
            '',
            '110 00:10:36,447 - -> 00:10:41,043 – Ne',
            'igraj se pred temi otroki na filozofa.',
            'Preprosto opravljaj svoje delo.',
            '',
            '114',
            '00:10:41,369 --> 00:10:45,681',
            'Ni treba biti filozofski vzgojitelj.',
            '',
            '',
        ]));

        return [$source, $translation];
    }

    public function testBrokenTimingEchoIsAttributedToTheSource(): void
    {
        [$source, $translation] = $this->writeBrokenArrowPair('00:10:36,447 - -> 00:10:41,043');

        $result = $this->validator->validate($source, $translation, 'sl');

        $this->assertTrue(
            $result['valid'],
            'Input-error rule: the echoed broken timing must not fail the verdict - the uploader pays'
        );

        $types = array_column($result['defects'], 'type');
        $this->assertContains('invalid_format', $types, 'The format error is still reported');
        $this->assertContains('source_corruption_inherited', $types, 'The echoed broken timing is attributed to the source');

        $inherited = array_values(array_filter(
            $result['defects'],
            fn (array $d): bool => $d['type'] === 'source_corruption_inherited'
        ))[0];
        $this->assertSame('warning', $inherited['severity'], 'Attribution must not fail the model twice');
        $this->assertSame([7], $inherited['source_lines'], 'The broken source timing line sits at source line 7');
        $this->assertSame([6], $inherited['translation_lines'], 'The fused echo line sits at translation line 6');

        $this->assertTrue($this->validator->hasDefect('source_corruption_inherited'));
    }

    public function testInheritedCorruptionPlusEngineErrorStillChargesInput(): void
    {
        // Operator rule (2026-12-03): the input is defective, so the job is
        // charged to the input even when the engine also broke something -
        // the engine's contribution stays visible in the warnings.
        [$source, $translation] = $this->writeBrokenArrowPair('00:10:36,447 - -> 00:10:41,043');

        // Append a genuinely engine-broken cue: target-language orphan text
        // with no counterpart in the source (error #28 class).
        file_put_contents($translation, "115\nnapačno podvojena vrstica brez izvora\n", FILE_APPEND);

        $result = $this->validator->validate($source, $translation, 'sl');

        $this->assertTrue(
            $result['valid'],
            'Input-error rule: the defective source charges the job to the input even when the engine also broke something'
        );
        $types = array_column($result['defects'], 'type');
        $this->assertContains('invalid_format', $types, 'The engine-caused error is still reported as a warning');
        $this->assertContains('source_corruption_inherited', $types, 'The broken arrow is still attributed');
        $this->assertTrue($this->validator->hasDefect('source_corruption_inherited'));
    }

    public function testBrokenTimingWithoutMalformedSourceCounterpartStaysModelSide(): void
    {
        // The same fused echo in the translation, but the source timing is
        // valid: identical timestamps alone prove nothing - only a
        // MALFORMED source timing line correlates.
        [$source, $translation] = $this->writeBrokenArrowPair('00:10:36,447 --> 00:10:41,043');

        $result = $this->validator->validate($source, $translation, 'sl');

        $this->assertFalse($result['valid']);
        $types = array_column($result['defects'], 'type');
        $this->assertContains('invalid_format', $types);
        $this->assertNotContains(
            'source_corruption_inherited',
            $types,
            'A valid source timing never correlates - the break is model-side'
        );
    }
}
