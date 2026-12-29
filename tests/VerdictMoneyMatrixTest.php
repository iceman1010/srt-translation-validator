<?php

use PHPUnit\Framework\TestCase;
use SrtValidator\SrtTranslationValidator;

/**
 * THE EXECUTABLE SPECIFICATION OF THE VERDICT / BILLING SEMANTICS.
 *
 * `valid` is a billing bit, not a quality score (operator rule, 2026-12-03;
 * see AGENTS.md "Verdict Semantics — MONEY-CRITICAL" and
 * docs/knowledge/models/deepl.md "POLICY CHANGED 2026-12-03"):
 *
 *   valid=true  -> the customer is charged and covers the engine cost.
 *   valid=false -> the operator absorbs the full engine cost
 *                  (the engine vendor is paid on every job, always; there
 *                  is NO other billing mechanism - nothing reads warnings).
 *
 * THE RULE: input errors never fail the verdict; only the engine's own
 * failures fail it.
 *
 *   CUSTOMER PAYS (valid):
 *   V1  everything clean
 *   V2  source format-INVALID + translation broken (both broken = input
 *       charge; format defects downgraded to warnings)
 *   V3  source format-valid but fragile AND the break provably sits at the
 *       fragile spot (empty-cue ±2s window, index fusion, timing echo)
 *   V4  source broken/unreadable, translation clean (verdict skipped)
 *   V5  same-language request (wrong input, not an engine failure)
 *   V6  textless (timing-only) source, unchanged copy (user-confirmed
 *       2026-12-29 after #227: nothing to translate, input artifact,
 *       recorded with a specific input warning)
 *
 *   OPERATOR ABSORBS (invalid - engine's ledger, never charged to the
 *   customer: charging customers for engine bugs means refunds):
 *   I1  clean source + translation format-broken (engine wrote the bug)
 *   I2  clean source + engine re-segmentation failure (merge gate)
 *   I3  clean source + wholesale untranslated copy
 *   I6  unreadable source + broken translation (unattributable)
 *
 * Boundary (anti-refund): a fragile source shape FAR from the break (e.g.
 * an empty cue hours away) never excuses engine breakage.
 *
 * MONEY-CRITICAL DISCIPLINE: every test below answers "who pays?". If a
 * change makes any test here fail, the change moves money between the
 * customer and the operator. NEVER edit these tests to make a change pass
 * without the user's explicit confirmation of the new billing behavior.
 * Full reasoning chain (why each row exists, how to re-derive the answer
 * for a novel case): docs/knowledge/verdict-policy.md.
 */
class VerdictMoneyMatrixTest extends TestCase
{
    private $tmp;
    private $validator;

    protected function setUp(): void
    {
        $this->tmp = sys_get_temp_dir() . '/srt-money-matrix-' . uniqid();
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

    // ------------------------------------------------------------------
    // CUSTOMER PAYS (valid=true)
    // ------------------------------------------------------------------

    public function testRowV1_CustomerPays_EverythingClean(): void
    {
        $source = $this->writeSrt('v1-src.en.srt', [
            [0.0, 2.0, 'Hello there my friend'],
            [2.1, 4.0, 'How are you today'],
            [4.1, 6.0, 'I am fine thank you'],
        ]);
        $translation = $this->writeSrt('v1-tgt.de.srt', [
            [0.0, 2.0, 'Hallo mein Freund'],
            [2.1, 4.0, 'Wie geht es dir heute'],
            [4.1, 6.0, 'Mir geht es gut danke'],
        ]);

        $result = $this->validator->validate($source, $translation, 'de');

        $this->assertTrue($result['valid'], 'V1: clean job - the customer pays');
    }

    public function testRowV2_CustomerPays_BothFilesBrokenWithLineProof(): void
    {
        // #4-class shape: the source cue text is split by a whitespace-only
        // line, the translation leaks the fragment verbatim. Source is
        // format-INVALID -> input charge with line-precise attribution.
        [$source, $translation] = $this->inheritedPair('the orphan continuation text');

        $result = $this->validator->validate($source, $translation, 'ja');

        $this->assertTrue($result['valid'], 'V2: both files broken - the uploader pays, not the operator');
        $types = array_column($result['defects'], 'type');
        $this->assertContains('source_corruption_inherited', $types, 'Line-precise attribution is reported');
    }

    public function testRowV2_CustomerPays_BothFilesBrokenWithoutLineProof(): void
    {
        // Operator rule: "both files broken = input charge" even without a
        // verbatim line match - the correlation only sharpens the report.
        [$source, $translation] = $this->inheritedPair('ein ganz anderer satz');

        $result = $this->validator->validate($source, $translation, 'ja');

        $this->assertTrue($result['valid'], 'V2: both files broken without a match - the uploader still pays');
        $types = array_column($result['defects'], 'type');
        $this->assertContains('source_defective', $types, 'The defective source is recorded as the charge owner');
        $this->assertNotContains('source_corruption_inherited', $types, 'No line proof - no line-precise claim');
    }

    public function testRowV3_CustomerPays_FragileSourceBreakAtTheFragileSpot(): void
    {
        // #42-class shape: source is format-VALID but cue 2 has no text;
        // the translation whitespace-splits exactly there. Only the proven
        // correlation downgrades (the source has no format errors).
        $source = $this->tmp . '/v3-src.en.srt';
        file_put_contents($source, "1\n00:00:01,000 --> 00:00:02,000\nFirst line of text.\n\n2\n00:00:02,100 --> 00:00:03,500\n\n3\n00:00:03,600 --> 00:00:05,000\nThird cue text here.\n");
        $translation = $this->tmp . '/v3-tgt.es.srt';
        file_put_contents($translation, "1\r\n00:00:01,000 --> 00:00:02,000\r\ntranslated first\r\n \r\ntranslated third\r\n\r\n3\r\n00:00:03,600 --> 00:00:05,000\r\ntercera traducida\r\n");

        $result = $this->validator->validate($source, $translation, 'es');

        $this->assertTrue($result['valid'], 'V3: the break sits at the empty cue - the uploader pays');
        $types = array_column($result['defects'], 'type');
        $this->assertContains('source_corruption_inherited', $types, 'The empty-cue correlation attributes the break');
    }

    public function testRowV4_CustomerPays_SourceBrokenTranslationClean(): void
    {
        $source = $this->tmp . '/v4-src.srt';
        file_put_contents($source, "this is not a subtitle file at all\njust some random text\n");
        $translation = $this->writeSrt('v4-tgt.de.srt', [
            [0.0, 2.0, 'Hallo mein Freund'],
            [2.1, 4.0, 'Wie geht es dir heute'],
        ]);

        $result = $this->validator->validate($source, $translation, 'de');

        $this->assertTrue($result['valid'], 'V4: broken input, clean translation - the verdict is skipped, the customer pays');
        $types = array_column($result['defects'], 'type');
        $this->assertContains('source_parse_failed', $types, 'The broken source is reported');
    }

    public function testRowV5_CustomerPays_SameLanguageRequest(): void
    {
        $source = $this->writeSrt('v5-src.en.srt', [
            [0.0, 2.0, 'Hello there my friend'],
            [2.1, 4.0, 'How are you today'],
        ]);
        $translation = $this->writeSrt('v5-tgt.en.srt', [
            [0.0, 2.0, 'Hello there my friend'],
            [2.1, 4.0, 'How are you today'],
        ]);
        $this->validator->setSourceLanguage('en');

        $result = $this->validator->validate($source, $translation, 'en');

        $this->assertTrue($result['valid'], 'V5: same-language request is wrong input, not an engine failure - the customer pays');
        $this->assertSame(0, $result['error_count'], 'A passthrough must not fail the job');
    }

    public function testRowV6_CustomerPays_TextlessTimingOnlySource(): void
    {
        // #227-class shape (2026-12-29): a cue-timing skeleton with zero
        // text lines (raw production bytes: CRLF), "translated" to a
        // byte-identical file. The engine had nothing to translate - an
        // unchanged copy is the correct output. User-confirmed billing:
        // the customer pays, with a specific input warning.
        $skeleton = "1\r\n00:00:34,498 --> 00:00:38,439\r\n\r\n2\r\n00:00:39,376 --> 00:00:44,390\r\n\r\n3\r\n00:01:11,338 --> 00:01:16,679\r\n";
        $source = $this->tmp . '/v6-src.en.srt';
        $translation = $this->tmp . '/v6-tgt.fi.srt';
        file_put_contents($source, $skeleton);
        file_put_contents($translation, $skeleton);

        $result = $this->validator->validate($source, $translation, 'fi');

        $this->assertTrue($result['valid'], 'V6: a textless source has nothing to translate - the customer pays');
        $this->assertSame(0, $result['error_count'], 'The verbatim gates must not fire on a textless input');
        $types = array_column($result['defects'], 'type');
        $this->assertContains('source_textless', $types, 'the specific input warning must be present');
        $this->assertNotContains('untranslated_copy', $types, 'verbatim is the correct output here, not a defect');
        $this->assertNotContains('source_parse_failed', $types, 'the file is format-valid - not a parse failure');
    }

    public function testRowV6_TextlessSourceWithAnyTextStaysUnderNormalGates(): void
    {
        // Strictness guard: a source with ANY text (even a lone music
        // note) is NOT textless - the normal gates keep applying.
        $source = $this->tmp . '/v6b-src.en.srt';
        $translation = $this->tmp . '/v6b-tgt.fi.srt';
        file_put_contents($source, "1\n00:00:34,498 --> 00:00:38,439\n♪\n\n2\n00:00:39,376 --> 00:00:44,390\n♪\n");
        file_put_contents($translation, "1\n00:00:34,498 --> 00:00:38,439\n♪\n\n2\n00:00:39,376 --> 00:00:44,390\n♪\n");

        $result = $this->validator->validate($source, $translation, 'fi');

        $types = array_column($result['defects'], 'type');
        $this->assertNotContains('source_textless', $types, 'a music-note-only file is not textless');
    }

    // ------------------------------------------------------------------
    // OPERATOR ABSORBS (valid=false - engine's ledger)
    // ------------------------------------------------------------------

    public function testRowI1_OperatorAbsorbs_CleanSourceEngineFormatBreak(): void
    {
        // #35-class shape: the engine wrote the whitespace-split itself -
        // the source is clean and has no empty cue anywhere near the break.
        $source = $this->tmp . '/i1-src.en.srt';
        file_put_contents($source, "1\n00:00:01,000 --> 00:00:02,000\nFirst line of text.\n\n2\n00:00:02,100 --> 00:00:03,500\nSecond cue text.\n\n3\n00:00:03,600 --> 00:00:05,000\nThird cue text here.\n");
        $translation = $this->tmp . '/i1-tgt.es.srt';
        file_put_contents($translation, "1\r\n00:00:01,000 --> 00:00:02,000\r\ntranslated first\r\n \r\ntranslated third\r\n\r\n3\r\n00:00:03,600 --> 00:00:05,000\r\ntercera traducida\r\n");

        $result = $this->validator->validate($source, $translation, 'es');

        $this->assertFalse($result['valid'], 'I1: engine-caused break - never charged to the customer (refunds)');
        $types = array_column($result['defects'], 'type');
        $this->assertContains('invalid_format', $types, 'The engine bug is reported at error severity');
        $this->assertNotContains('source_corruption_inherited', $types, 'No input excuse');
        $this->assertNotContains('source_defective', $types, 'The source is clean');
    }

    public function testRowI2_OperatorAbsorbs_CleanSourceEngineMergeFailure(): void
    {
        // The production wave class (DeepL backward merges): clean source,
        // the engine merges away 25% of the cues with harmful timing.
        $source = $this->writeSrt('i2-src.en.srt', array_map(
            fn (int $i): array => [$i * 2, $i * 2 + 2, 'English dialogue line number ' . ($i + 1) . ' with some words'],
            range(0, 11)
        ));
        $kept = array_filter(range(0, 11), fn (int $i): bool => !in_array($i, [3, 8, 9], true));
        $translation = $this->writeSrt('i2-tgt.ja.srt', array_map(
            fn (int $i): array => [$i * 2, $i * 2 + 2, '日本語のセリフ' . ($i + 1)],
            array_values($kept)
        ));
        $this->validator->setSourceLanguage('en');
        $this->validator->setMaxMergeRatio(0.05);

        $result = $this->validator->validate($source, $translation, 'ja');

        $this->assertFalse($result['valid'], 'I2: engine merge failure - the operator absorbs, the customer is never charged for engine bugs');
    }

    public function testRowI3_OperatorAbsorbs_CleanSourceWholesaleUntranslatedCopy(): void
    {
        $cues = [];
        for ($i = 0; $i < 150; $i++) {
            $start = $i * 2.0;
            $cues[] = [$start, $start + 1.9, 'I do not know what happened last night, but he said we would be home late number ' . $i];
        }
        $source = $this->writeSrt('i3-src.en.srt', $cues);
        $copy = $this->writeSrt('i3-tgt.en.srt', $cues);

        $result = $this->validator->validate($source, $copy, 'de');

        $this->assertFalse($result['valid'], 'I3: the engine did not translate - the operator absorbs, the customer pays nothing');
        $types = array_column($result['defects'], 'type');
        $this->assertContains('untranslated_copy', $types, 'The untranslated copy gate fails the job');
    }

    public function testRowI6_OperatorAbsorbs_UnreadableSourceTranslationBroken(): void
    {
        // Unattributable: an unreadable source cannot prove the input owns
        // the break - charging the customer here would be a refund risk.
        $translation = $this->tmp . '/i6-tgt.de.srt';
        file_put_contents($translation, "1\nnot a valid timing line\nsome text\n");

        $result = $this->validator->validate($this->tmp . '/nonexistent.srt', $translation, 'de');

        $this->assertFalse($result['valid'], 'I6: unattributable failure stays invalid - the operator absorbs rather than risk refunds');
    }

    // ------------------------------------------------------------------
    // ANTI-REFUND BOUNDARY
    // ------------------------------------------------------------------

    public function testBoundary_FragileShapeFarFromTheBreakNeverExcusesEngineBreakage(): void
    {
        // The source has one empty cue - two HOURS away from the split.
        // Coincidence, not inheritance: the engine's bug is not excused.
        $source = $this->tmp . '/boundary-src.en.srt';
        file_put_contents($source, "1\n00:00:01,000 --> 00:00:02,000\nFirst line of text.\n\n2\n01:59:02,100 --> 01:59:03,500\n\n3\n01:59:03,600 --> 01:59:05,000\nThird cue text here.\n");
        $translation = $this->tmp . '/boundary-tgt.es.srt';
        file_put_contents($translation, "1\r\n00:00:01,000 --> 00:00:02,000\r\ntranslated first\r\n \r\ntranslated third\r\n\r\n3\r\n00:00:03,600 --> 00:00:05,000\r\ntercera traducida\r\n");

        $result = $this->validator->validate($source, $translation, 'es');

        $this->assertFalse($result['valid'], 'Anti-refund: an unrelated fragile shape never charges the customer for an engine bug');
        $types = array_column($result['defects'], 'type');
        $this->assertNotContains('source_corruption_inherited', $types, 'No correlation - no attribution');
        $this->assertNotContains('source_defective', $types, 'The format-valid source is not defective');
    }

    // ------------------------------------------------------------------
    // Fixtures
    // ------------------------------------------------------------------

    /**
     * #4-class pair: a format-invalid source whose cue text is split by a
     * whitespace-only line, and a translation that breaks the same way.
     * $orphanInTranslation controls whether the leaked fragment matches the
     * source verbatim (line proof) or is engine-side text (no proof).
     */
    private function inheritedPair(string $orphanInTranslation): array
    {
        $source = $this->tmp . '/matrix-source.it.srt';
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

        $translation = $this->tmp . '/matrix-target.ja.srt';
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
        $ms = (int) round(($seconds - (int) $seconds) * 1000);
        return sprintf('%02d:%02d:%02d,%03d', 0, intdiv((int) $seconds, 60), (int) $seconds % 60, $ms);
    }
}
