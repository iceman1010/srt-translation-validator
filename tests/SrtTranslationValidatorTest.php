<?php

use PHPUnit\Framework\TestCase;
use SrtValidator\SrtTranslationValidator;

class SrtTranslationValidatorTest extends TestCase
{
    private $validator;
    private $examplesDir;

    protected function setUp(): void
    {
        $this->validator = new SrtTranslationValidator();
        $this->examplesDir = __DIR__ . '/../examples/';

        // The Matrix example files are local-only fixtures (see .gitignore);
        // these integration tests are skipped when they are not checked out.
        if (!is_file($this->examplesDir . 'The.Matrix.1999.Tubi.CC.en.srt')
            || !is_file($this->examplesDir . 'The.Matrix.1999.Tubi.CC.de.srt')) {
            $this->markTestSkipped('Local example fixtures are not present');
        }
    }

    public function testValidTranslation()
    {
        $originalPath = $this->examplesDir . 'The.Matrix.1999.Tubi.CC.en.srt';
        $translationPath = $this->examplesDir . 'The.Matrix.1999.Tubi.CC.de.srt';

        $result = $this->validator->validate($originalPath, $translationPath, 'de');

        $this->assertTrue($result['valid'], 'Valid translation should pass validation');
        // Reading-speed warnings are expected on real broadcast CC flashes;
        // nothing error-severe may remain.
        $this->assertEmpty(
            array_filter($result['defects'], fn ($d) => $d['severity'] === 'error'),
            'Valid translation should have no error-severity defects'
        );
        $this->assertSame(0, $result['error_count']);
        // Denominator for per-caption defects (e.g. reading_speed) must be
        // reported so stored findings are interpretable on their own.
        $this->assertArrayHasKey('translation_captions', $result['quality']);

        foreach ($result['quality']['ratios'] as $name => $ratio) {
            if ($name === 'verbatim_copy' || $name === 'near_verbatim_copy') {
                // Names and short interjections legitimately stay identical
                // (or near-identical) across languages; only a near-total
                // copy may fail.
                $this->assertLessThan(0.2, $ratio, "Ratio {$name} of a real translation must stay small");
                continue;
            }
            if ($name === 'reading_speed') {
                // Broadcast CC flashes legitimately exceed the profile cps
                // limit; the peak factor is advisory information only.
                $this->assertLessThanOrEqual(5.0, $ratio, 'Reading speed of a real translation stays under the error tier');
                continue;
            }
            if ($name === 'pacing_over_limit_share' || $name === 'source_pollution_share') {
                // Same broadcast CC flashes: a few over-limit captions are
                // normal. The pacing shares are advisory - they gate nothing.
                $this->assertLessThan(0.5, $ratio, 'Pacing shares of a real translation stay small');
                continue;
            }
            $this->assertSame(0.0, $ratio, "Ratio {$name} should be zero for a perfect translation");
        }
    }

    public function testMissingCaptionsDefect()
    {
        $originalPath = $this->examplesDir . 'The.Matrix.1999.Tubi.CC.en.srt';
        $translationPath = $this->examplesDir . 'defect_missing_parts.de.srt';

        $result = $this->validator->validate($originalPath, $translationPath, 'de');

        // 25 missing captions = 1.49% loss: below the 5% gate, this is
        // merge/pairing-scale noise, so the file passes - the defects stay
        // fully visible as warnings.
        $this->assertTrue($result['valid'], '1.49% loss is merge noise, not truncation');

        $missing = array_filter($result['defects'], function ($defect) {
            return $defect['type'] === 'missing_caption';
        });

        $this->assertCount(25, $missing);
        // Pairing-derived defects are advisory: a missing caption may be an
        // aligner artifact, so it can never fail the verdict on its own.
        $this->assertSame('warning', reset($missing)['severity']);
        $this->assertSame(0, $result['error_count']);
        // The loss ratio is measured over CONTENT captions only (music cues
        // and annotations are excluded from the denominator).
        $this->assertEqualsWithDelta(0.0149, $result['quality']['ratios']['content_loss'], 0.0005);

        // The removed captions sit in the middle of the file, so nothing
        // may be reported as merged.
        $this->assertCount(0, array_filter($result['defects'], fn ($d) => $d['type'] === 'merged_captions'));
    }

    public function testTimestampDriftIsUsableWithinThreshold()
    {
        // 20 shifted captions out of 1834 (~1% drift) stay within the 2%
        // threshold: the translation is reported as usable, with the
        // individual drift defects still listed for inspection.
        $originalPath = $this->examplesDir . 'The.Matrix.1999.Tubi.CC.en.srt';
        $translationPath = $this->examplesDir . 'defect_timestamp_mismatch.de.srt';

        $result = $this->validator->validate($originalPath, $translationPath, 'de');

        $this->assertTrue($result['valid'], 'Drift within the threshold should stay usable');
        $this->assertGreaterThanOrEqual(15, $result['error_count']);

        $drifts = array_filter($result['defects'], fn ($d) => $d['type'] === 'timestamp_mismatch');
        $this->assertNotEmpty($drifts);
        $this->assertLessThanOrEqual(25, count($drifts));

        foreach ($drifts as $defect) {
            $this->assertSame('error', $defect['severity']);
            // The shift was applied around captions 301-320; the alignment
            // may displace the attribution by a cue or two.
            $this->assertGreaterThanOrEqual(295, $defect['caption_number']);
            $this->assertLessThanOrEqual(325, $defect['caption_number']);
        }
    }

    public function testTimestampDriftFailsInStrictMode()
    {
        $originalPath = $this->examplesDir . 'The.Matrix.1999.Tubi.CC.en.srt';
        $translationPath = $this->examplesDir . 'defect_timestamp_mismatch.de.srt';

        $this->validator->setStrict(true);
        $result = $this->validator->validate($originalPath, $translationPath, 'de');

        $this->assertFalse($result['valid'], 'Strict mode must fail on any error-severity defect');
        $this->assertStringContainsString('strict mode', implode(' ', $result['quality']['reasons']));
    }

    public function testTimestampDriftFailsBelowOverrideThreshold()
    {
        $originalPath = $this->examplesDir . 'The.Matrix.1999.Tubi.CC.en.srt';
        $translationPath = $this->examplesDir . 'defect_timestamp_mismatch.de.srt';

        $this->validator->setMaxDriftRatio(0.005);
        $result = $this->validator->validate($originalPath, $translationPath, 'de');

        $this->assertFalse($result['valid'], 'A stricter threshold must flip the verdict');
        $this->assertStringContainsString('timestamp drift', implode(' ', $result['quality']['reasons']));
    }

    public function testThresholdOverrideCanFlipVerdictToUsable()
    {
        $originalPath = $this->examplesDir . 'The.Matrix.1999.Tubi.CC.en.srt';
        $translationPath = $this->examplesDir . 'defect_missing_parts.de.srt';

        $this->validator->setMaxLossRatio(0.02);
        $result = $this->validator->validate($originalPath, $translationPath, 'de');

        $this->assertTrue($result['valid'], '1.36% loss is tolerable with a 2% threshold');
        $this->assertSame(0, $result['error_count'], 'Missing captions are warnings, never errors');
        $this->assertGreaterThanOrEqual(25, $result['warning_count'], 'The defects are still reported');
    }

    public function testMergedCaptionsAreWarnings()
    {
        // Simulate DeepL-style re-segmentation: remove single captions from
        // the middle of an otherwise perfect translation. The surrounding
        // cues still anchor exactly, so the holes are merges, not loss.
        $original = \SrtValidator\SubtitleLoader::loadFile(
            $this->examplesDir . 'The.Matrix.1999.Tubi.CC.de.srt'
        );
        $blocks = $original->getInternalFormat();
        unset($blocks[600], $blocks[1000]);
        $original->setInternalFormat(array_values($blocks));
        $mergedPath = $this->examplesDir . 'tmp_merged.de.srt';
        $original->save($mergedPath);

        try {
            $result = $this->validator->validate(
                $this->examplesDir . 'The.Matrix.1999.Tubi.CC.en.srt',
                $mergedPath,
                'de'
            );

            $this->assertTrue($result['valid'], 'Harmless re-segmentation must stay usable');
            $this->assertSame(0, $result['error_count']);
            $this->assertGreaterThanOrEqual(2, $result['warning_count']);

            $merges = array_filter($result['defects'], fn ($d) => $d['type'] === 'merged_captions');
            $this->assertCount(2, $merges);
            foreach ($merges as $defect) {
                $this->assertSame('warning', $defect['severity']);
            }
        } finally {
            @unlink($mergedPath);
        }
    }

    public function testTimestampDetectionPrecision()
    {
        $this->validator->setTimestampTolerance(0.1); // 100ms tolerance

        $originalPath = $this->examplesDir . 'The.Matrix.1999.Tubi.CC.en.srt';
        $translationPath = $this->examplesDir . 'The.Matrix.1999.Tubi.CC.de.srt';

        $result = $this->validator->validate($originalPath, $translationPath, 'de');

        $this->assertTrue($result['valid'], 'Valid translation should still be valid with strict tolerance');
        $this->assertEmpty(
            array_filter($result['defects'], fn ($d) => $d['type'] !== 'reading_speed'),
            'No false positives even with strict tolerance'
        );
    }

    public function testPartialTranslationDefect()
    {
        $originalPath = $this->examplesDir . 'The.Matrix.1999.Tubi.CC.en.srt';
        $translationPath = $this->examplesDir . 'defect_partial_translation.de.srt';

        $result = $this->validator->validate($originalPath, $translationPath, 'de');

        $this->assertFalse($result['valid'], 'Half the file as verbatim English must fail validation (untranslated copy)');

        $partialTranslationDefects = array_filter($result['defects'], function ($defect) {
            return $defect['type'] === 'partial_translation';
        });

        $this->assertNotEmpty($partialTranslationDefects, 'Should detect partial translation defects');
        foreach ($partialTranslationDefects as $defect) {
            // Advisory only: the detector label never fails the verdict.
            $this->assertSame('warning', $defect['severity']);
        }
        $this->assertGreaterThan(
            0.05,
            $result['quality']['ratios']['partial_translation'],
            'The wrong-language ratio should still be measured'
        );
        $this->assertNull(
            $result['quality']['thresholds']['partial_translation'],
            'The wrong-language ratio must be advisory (no threshold)'
        );
    }

    public function testRegionalTargetTagMatchesBaseDetection(): void
    {
        // A correct German translation validated with a regional target tag
        // ("de-DE") must not flag partial translation: detection returns the
        // base code and both sides are compared on the base language
        // (the es-mx false-positive scenario, jobs 44919/45205/45207).
        $originalPath = $this->examplesDir . 'The.Matrix.1999.Tubi.CC.en.srt';
        $translationPath = $this->examplesDir . 'The.Matrix.1999.Tubi.CC.de.srt';

        $result = $this->validator->validate($originalPath, $translationPath, 'de-DE');

        $this->assertTrue($result['valid'], 'A regional target tag must not flip the verdict');
        $this->assertCount(
            0,
            array_filter($result['defects'], fn ($d) => $d['type'] === 'partial_translation'),
            'Base-code detection must match a regional target tag'
        );
    }

    public function testNonExistentFiles()
    {
        $result = $this->validator->validate(
            $this->examplesDir . 'nonexistent.srt',
            $this->examplesDir . 'nonexistent.srt',
            'de'
        );

        $this->assertFalse($result['valid']);
        $this->assertNotEmpty($result['defects']);
    }

    public function testMalformedSourceIsNotATranslationFailure(): void
    {
        // Invalid format in the SOURCE file (both plain garbage and real NUL
        // bytes) must never be flagged as a translation error: the verdict is
        // skipped with an informational warning instead.
        foreach (['plain garbage' => "this is not a subtitle file\nat all\n", 'nul bytes' => "1\n00:00:01,000 --> 00:00:03,000\n\x00binary\x00\n"] as $garbage) {
            $source = $this->examplesDir . 'tmp_bad_source.srt';
            file_put_contents($source, $garbage);
            try {
                $result = $this->validator->validate(
                    $source,
                    $this->examplesDir . 'The.Matrix.1999.Tubi.CC.de.srt',
                    'de'
                );

                $this->assertTrue($result['valid'], "A malformed source ({$garbage}) must never fail the translation");
        $this->assertSame(0, $result['error_count']);
                $this->assertSame(1, $result['warning_count']);
                $this->assertSame('source_parse_failed', $result['defects'][0]['type']);
                $this->assertSame('warning', $result['defects'][0]['severity']);
                $this->assertArrayNotHasKey('ratios', $result['quality'], 'No comparison runs against an unreadable source');
            } finally {
                @unlink($source);
            }
        }
    }

    public function testMalformedTranslationStillFails(): void
    {
        $translation = $this->examplesDir . 'tmp_bad_translation.srt';
        file_put_contents($translation, "1\n00:00:01,000 --> 00:00:03,000\n\x00binary\x00\n");
        try {
            $result = $this->validator->validate(
                $this->examplesDir . 'The.Matrix.1999.Tubi.CC.en.srt',
                $translation,
                'de'
            );

            $this->assertFalse($result['valid'], 'A malformed translation must still fail');
            $this->assertGreaterThan(0, $result['error_count']);
            $subtypes = array_map(function ($defect) {
                return $defect['subtype'] ?? null;
            }, $result['defects']);
            $this->assertContains('binary_content', $subtypes, 'NUL bytes in the translation output must be an error');
        } finally {
            @unlink($translation);
        }
    }

    public function testFormatMismatchComparesOnCueStructure(): void
    {
        $origPath = $this->examplesDir . 'tmp_mismatch.en.srt';
        $transPath = $this->examplesDir . 'tmp_mismatch.de.vtt';
        file_put_contents($origPath, "1\n00:00:01,000 --> 00:00:03,000\nHello world\n");
        file_put_contents($transPath, "WEBVTT\n\n00:00:01.000 --> 00:00:03.000\nHallo Welt\n");
        try {
            $result = $this->validator->validate($origPath, $transPath, 'de');

            $this->assertTrue($result['valid'], 'Cue-identical VTT translation of an SRT source must stay usable');
            $this->assertSame(0, $result['error_count']);
            $this->assertSame(1, $result['warning_count']);

            $mismatch = array_filter($result['defects'], function ($defect) {
                return $defect['type'] === 'format_mismatch';
            });
            $this->assertCount(1, $mismatch);
            $this->assertSame('warning', reset($mismatch)['severity']);
        } finally {
            @unlink($origPath);
            @unlink($transPath);
        }
    }

    public function testInvalidFormatDefect()
    {
        $originalPath = $this->examplesDir . 'The.Matrix.1999.Tubi.CC.en.srt';
        $translationPath = $this->examplesDir . 'defect_invalid_format.de.srt';

        $result = $this->validator->validate($originalPath, $translationPath, 'de');

        $this->assertFalse($result['valid'], 'Invalid format should fail validation');

        $invalidFormatDefects = array_filter($result['defects'], function ($defect) {
            return $defect['type'] === 'invalid_format';
        });

        $this->assertNotEmpty($invalidFormatDefects, 'Should detect invalid format defects');

        $subtypes = array_map(function ($defect) {
            return $defect['subtype'] ?? 'unknown';
        }, $invalidFormatDefects);

        $this->assertContains('missing_timestamp', $subtypes, 'Should detect a missing/expected timestamp line');
        $this->assertContains('malformed_timestamp', $subtypes, 'Should detect a malformed timestamp line');
        $this->assertSame(['missing_timestamp', 'missing_timestamp', 'missing_timestamp', 'malformed_timestamp', 'malformed_timestamp'], $subtypes, 'Should pinpoint each individual format error');
    }

    public function testFusedIndexSourceAttributesInheritedCorruption(): void
    {
        // Production error #38 class (en->sv, DeepL): the source's cue text
        // is fused with the next cue's index by a lost line break; the engine
        // translates the fused fragment and its output fails the format
        // gate. The failure must be attributed to the source, not the model.
        $source = $this->examplesDir . 'tmp_fusion_src.srt';
        $translation = $this->examplesDir . 'tmp_fusion_tgt.srt';
        file_put_contents($source, "529\n00:00:01,000 --> 00:00:02,000\nYou can't take it.530\n00:00:02,100 --> 00:00:04,000\n- No stray dogs allowed.\n- This is our job.\n\n530\n00:00:04,100 --> 00:00:05,000\nAre you insane?\n");
        file_put_contents($translation, "529\n00:00:01,000 --> 00:00:02,000\nDu klarar inte av det.530 00:00:02,100 --> \n- Inga herrel\xC3\xB6sa hundar.\n\n530\n00:00:04,100 --> 00:00:05,000\n\xC3\x84r du galen?\n");
        try {
            $result = $this->validator->validate($source, $translation, 'sv');

            $this->assertTrue($result['valid'], 'Input-error rule: the fused-index input error must not fail the verdict');
            $types = array_column($result['defects'], 'type');
            $this->assertContains('invalid_format', $types);
            $this->assertContains('source_corruption_inherited', $types, '#38 class: the format failure must be attributed to the fused source');
            $inherited = array_values(array_filter($result['defects'], function ($d) {
                return $d['type'] === 'source_corruption_inherited';
            }))[0];
            $this->assertSame('warning', $inherited['severity'], 'The attribution is informational: the input error does not fail the verdict');
        } finally {
            @unlink($source);
            @unlink($translation);
        }
    }

    public function testFusedIndexSourceWithCleanTranslationStaysUsableButWarns(): void
    {
        // Same fused source, but the translation survived it: the verdict
        // must not fail on the source's shape, yet the fragile shape has
        // to stay visible for intake and tooling.
        $source = $this->examplesDir . 'tmp_fusion_src2.srt';
        $translation = $this->examplesDir . 'tmp_fusion_tgt2.srt';
        file_put_contents($source, "529\n00:00:01,000 --> 00:00:02,000\nYou can't take it.530\n00:00:02,100 --> 00:00:04,000\n- No stray dogs allowed.\n- This is our job.\n\n530\n00:00:04,100 --> 00:00:05,000\nAre you insane?\n");
        file_put_contents($translation, "529\n00:00:01,000 --> 00:00:02,000\nDu klarar inte av det.\n\n530\n00:00:02,100 --> 00:00:04,000\n- Inga herrel\xC3\xB6sa hundar.\n- Det h\xC3\xA4r \xC3\xA4r v\xC3\xA5rt jobb.\n\n530\n00:00:04,100 --> 00:00:05,000\n\xC3\x84r du galen?\n");
        try {
            $result = $this->validator->validate($source, $translation, 'sv');

            $this->assertTrue($result['valid'], 'A clean translation of a fused source stays usable: ' . json_encode(array_column($result['defects'], 'type')));
            $types = array_column($result['defects'], 'type');
            $this->assertContains('source_timing_fusion', $types, 'The fragile source shape must be surfaced');
        } finally {
            @unlink($source);
            @unlink($translation);
        }
    }

    public function testEmptyCueSourceAttributesWhitespaceSplitTranslation(): void
    {
        // Production error #42 class (uk->es, DeepL): the source carries an
        // empty, text-less cue; the engine merges the cues around it and the
        // merge leaves a whitespace-only line mid-block in the output. The
        // parser ends the cue there and the following translated lines
        // orphan - invalid_format, but the corruption descends from the
        // source's empty cue, not the model. (Translation uses CRLF like the
        // real #42 file; the whitespace line is a single space + CR.)
        $source = $this->examplesDir . 'tmp_emptycue_src.srt';
        $translation = $this->examplesDir . 'tmp_emptycue_tgt.srt';
        file_put_contents($source, "1\n00:00:01,000 --> 00:00:02,000\nFirst line of text.\n\n2\n00:00:02,100 --> 00:00:03,500\n\n3\n00:00:03,600 --> 00:00:05,000\nThird cue text here.\n");
        file_put_contents($translation, "1\r\n00:00:01,000 --> 00:00:02,000\r\ntranslated first\r\n \r\ntranslated third\r\n\r\n3\r\n00:00:03,600 --> 00:00:05,000\r\ntercera traducida\r\n");
        try {
            $result = $this->validator->validate($source, $translation, 'es');

            $this->assertTrue($result['valid'], 'Input-error rule: the empty-cue input error must not fail the verdict');
            $types = array_column($result['defects'], 'type');
            $this->assertContains('invalid_format', $types);
            $this->assertContains('source_corruption_inherited', $types, '#42 class: the whitespace-split failure must be attributed to the empty source cue');
            $inherited = array_values(array_filter($result['defects'], function ($d) {
                return $d['type'] === 'source_corruption_inherited';
            }))[0];
            $this->assertSame('warning', $inherited['severity'], 'The attribution is informational: the input error does not fail the verdict');
        } finally {
            @unlink($source);
            @unlink($translation);
        }
    }

    public function testWhitespaceSplitOverCleanSourceStaysModelSide(): void
    {
        // Error #35 class control: the same whitespace-split translation,
        // but the source has no empty cue at the split's timing - the model
        // wrote the stray line itself. No attribution.
        $source = $this->examplesDir . 'tmp_splitclean_src.srt';
        $translation = $this->examplesDir . 'tmp_splitclean_tgt.srt';
        file_put_contents($source, "1\n00:00:01,000 --> 00:00:02,000\nFirst line of text.\n\n2\n00:00:02,100 --> 00:00:03,500\nSecond cue text.\n\n3\n00:00:03,600 --> 00:00:05,000\nThird cue text here.\n");
        file_put_contents($translation, "1\r\n00:00:01,000 --> 00:00:02,000\r\ntranslated first\r\n \r\ntranslated third\r\n\r\n3\r\n00:00:03,600 --> 00:00:05,000\r\ntercera traducida\r\n");
        try {
            $result = $this->validator->validate($source, $translation, 'es');

            $this->assertFalse($result['valid'], 'The split translation still fails');
            $types = array_column($result['defects'], 'type');
            $this->assertContains('invalid_format', $types);
            $this->assertNotContains('source_corruption_inherited', $types, 'A clean source must not absorb the model\'s whitespace bug');
        } finally {
            @unlink($source);
            @unlink($translation);
        }
    }

    public function testEmptyCueFarFromTheSplitStaysModelSide(): void
    {
        // Correlation control: the source has an empty cue, but nowhere near
        // the whitespace split (here two hours away) - coincidence, not
        // inheritance. No attribution.
        $source = $this->examplesDir . 'tmp_emptycue_far_src.srt';
        $translation = $this->examplesDir . 'tmp_emptycue_far_tgt.srt';
        file_put_contents($source, "1\n00:00:01,000 --> 00:00:02,000\nFirst line of text.\n\n2\n01:59:02,100 --> 01:59:03,500\n\n3\n01:59:03,600 --> 01:59:05,000\nThird cue text here.\n");
        file_put_contents($translation, "1\r\n00:00:01,000 --> 00:00:02,000\r\ntranslated first\r\n \r\ntranslated third\r\n\r\n3\r\n00:00:03,600 --> 00:00:05,000\r\ntercera traducida\r\n");
        try {
            $result = $this->validator->validate($source, $translation, 'es');

            $this->assertFalse($result['valid'], 'The split translation still fails');
            $types = array_column($result['defects'], 'type');
            $this->assertContains('invalid_format', $types);
            $this->assertNotContains('source_corruption_inherited', $types, 'An unrelated distant empty cue must not absorb the model\'s whitespace bug');
        } finally {
            @unlink($source);
            @unlink($translation);
        }
    }
}
