# SRT Translation Validator

A PHP tool that validates subtitle translations. It compares an **original**
subtitle file against its **translation**, aligns the two caption lists on the
timeline and reports these defect types:

| Defect                | Severity | What it detects                                                          |
| --------------------- | -------- | ------------------------------------------------------------------------ |
| `invalid_format`      | error    | Malformed SRT/WebVTT structure (bad or missing timestamp lines, garbage, NUL bytes) |
| `missing_caption`     | warning  | Source captions with no translation counterpart (pairing-derived: merge artifacts look identical to real loss, so this is advisory; music/annotation-only cues are excluded) |
| `partial_translation` | warning  | Large caption blocks detected in the wrong language. **Advisory only** - the detector label is decoration and never fails the verdict |
| `timestamp_mismatch`  | error    | Aligned captions whose start/end times drifted beyond a tolerance       |
| `untranslated_copy`   | error    | Nearly all captions are verbatim copies of the source - the model returned the original untranslated. Skipped when the source is already in the target language (declared, script-evident, or copy-corpus-proven same-language request). On a copy corpus too small for language diagnosis (tiny files), only >= 90% verbatim fails; below that the finding is a warning |
| `edited_copy`         | error/warning | Nearly all captions are identical or >=90% similar to the source, yet not exactly identical - the model returned the original with light cosmetic edits. A different failure mode than `untranslated_copy`. Warning-only when the copy corpus is too small for language diagnosis |
| `unexpected_script`   | error    | Translation letters in a script foreign to the target language (character hallucination, e.g. Cyrillic in Hungarian); letters already spelled that way in the source are exempt |
| `reading_speed`       | warning  | A translation caption whose text needs more than the target language's cps limit to read within its display time (message reads "far above" beyond 5x the limit). Captions whose aligned source cue already runs at >= 80% of its own limit are exempt - a translation cannot fix the source's timing. Pacing is advisory by policy: the defects are always warnings and never fail a file, in any mode |
| `merged_captions`     | warning  | Source captions merged into a neighbouring translation caption (re-segmentation) |
| `merge_timing`        | warning/error | A merged caption whose display window does not cover the union of its sources' windows (deficit beyond the pairing tolerance) - the engine fused text without fusing time. Error tier when the fused text then needs more than 1.25x the target profile's cps limit; a span miss that stays readable is a warning |
| `split_captions`      | warning  | One source caption split across multiple translation captions           |
| `extra_caption`       | warning  | Translation captions with no counterpart in the original                |
| `format_mismatch`     | warning  | Source and translation use different container formats (compared on cue structure anyway) |
| `source_parse_failed` | warning  | The source file itself is malformed; the translation verdict is skipped  |
| `source_corruption_inherited` | warning  | The format corruption that broke the translation comes from the user's input, not a model failure. Input-error rule (2026-12-03): the attributed format defects are downgraded to warnings and do not fail the verdict - the job is charged to the uploader, not the engine and not the operator. Emitted on a verbatim orphan-line match in an equally malformed source, or on a malformed timing line whose timestamp values match a source `malformed_timestamp` error - engines echo a broken source timing such as `00:10:36,447 - -> 00:10:41,043` fused with cue index and text (production error #78), so no verbatim match can exist - or structurally when the source is format-valid but carries one of two fragile shapes: cue text fused with the next cue's sequence number by a lost line break (`index_fused_into_text`, production error #38 - every engine translates the fused fragment and breaks on it), or an empty text-less cue at the spot where the translation is split by a whitespace-only line (production error #42 - the engine merged around the empty cue and its output structure broke). The same shapes with a clean source stay model-side |
| `source_defective` | warning  | The source file itself failed the format check and the translation broke without a line-precise match. Input-error rule (2026-12-03): both files broken = input charge - every translation format defect is downgraded to a warning, the verdict passes and the uploader pays. Emitted only for a source with actual format errors; an unreadable source stays an unattributable pipeline failure (verdict false) |
| `same_language_passthrough` | warning | The source is already written in the target language (declared with `--source-lang`, or evident from its script); the verbatim/untranslated gates are skipped |
| `source_already_in_target_language` | warning | Undeclared same-language request (production errors #23/#39): nothing was declared and the script cannot tell Latin pairs apart, but >= 50% of the aligned captions are verbatim copies whose text determinately detects as the target language, with no real translation work anywhere. Wrong input, not a model failure: the copy gates are skipped and the file passes with this attribution. A genuine untranslated copy (corpus detects as the source language) keeps failing as `untranslated_copy` |
| `source_timing_fusion` | warning  | Source-side `index_fused_into_text` corruption (production error #38: a lost line break fused cue text with the next cue's sequence number) while the translation survived it: the file stays usable, but the fragile source shape is recorded for intake and tooling |

## The verdict: "usable", not "identical"

Translation engines like DeepL routinely **re-segment** subtitles: they merge
2-3 short source captions into one translation caption (or split long ones),
which changes the caption count without losing any content. An index-by-index
comparison misreads that as hundreds of timestamp mismatches and missing
captions. This validator instead **aligns captions on the timeline** first,
then judges the translation by how much is actually wrong:

| Ratio                | Measures                                             | Default limit |
| -------------------- | ---------------------------------------------------- | ------------- |
| `content_loss`       | source captions with no translation counterpart (content captions only - music/annotation cues excluded) | 5% (production loss is bimodal: merge noise at 0.4-1.3%, real truncation at 10%+) |
| `timestamp_drift`    | aligned captions drifting beyond the tolerance       | 2%            |
| `partial_translation`| translation characters detected in the wrong language (base-code comparison: `es-mx` target matches `es` detection) | advisory (no limit) |
| `merged`             | source captions merged into neighbouring captions (content captions only) | advisory (no limit) — re-segmentation style, not a fault; real loss is measured by `content_loss`. `--max-merge-ratio` re-activates the gate |
| `merge_timing`       | translation captions with an error-tier `merge_timing` defect (union miss AND more than 1.25x the cps limit to read) | 0.05% — one such caption fails any file up to ~2000 cues: a single unreadable flash is a customer complaint (2026-11 en→de deepl2 backward merges), not statistical noise. Readable span misses stay warnings and never count |
| `verbatim_copy`      | aligned captions identical to the source             | 50%; raised to 90% when the copy corpus is too small for language diagnosis (tiny/boilerplate files), so only near-total agreement fails |
| `near_verbatim_copy` | aligned captions identical or >= 90% similar to the source (lightly edited passthrough) | 50% (advisory during a same-language passthrough, and always advisory when the copy corpus is too small for language diagnosis - URLs/brand names dominate similarity on short cues) |
| `unexpected_script`  | translation letters in a script foreign to the target language, not counting letters inherited from the source | 1% (small allowance for scientific notation such as Greek letters) |
| `reading_speed`      | worst caption's reading speed as a multiple of the target language's cps profile limit; only captions that are worse than their aligned source cue count (source-inherited overload is exempt) | advisory (no limit) |
| `pacing_error_share` | share of captions that are error-tier (needing more than 5x the limit) | advisory - pacing never fails a file |
| `pacing_over_limit_share` | share of captions that exceed the limit at all (widespread density) | advisory - pacing never fails a file |
| `source_pollution_share` | source cues carrying fansub annotations (leading `*` or `???` markers) | advisory (informational: the reading load may be inherited from the source) |
| `unaligned`          | source captions with no aligned translation pair     | advisory (no limit) |

- A translation is **usable (`valid: true`, exit 0)** when no ratio exceeds
  its limit. Merges and splits are reported as warnings and never fail on
  their own — with one carve-out: a merge that fuses text without fusing
  time (unreadable `merge_timing` errors) fails through its own share gate.
- `--strict` fails on any error-severity defect, ignoring the limits.
- The measured ratios are always included in the report (`quality` block), so
  thresholds can be calibrated from real data. Each limit can be overridden
  per run with `--max-loss-ratio`, `--max-drift-ratio`,
  `--max-merge-ratio`, `--max-verbatim-ratio` and
  `--max-script-ratio` (values between `0` and `1`); `--max-errors` fails a
  run with more than N error-severity defects regardless of the ratios.
- **Adaptive merge tolerance**: when the target language renders the same
  content in fewer characters, merged cues are expected re-segmentation
  rather than sloppiness. Without `--max-merge-ratio`, the `merged` limit
  scales with the language pair's density (from
  `resources/readability-profiles.json`):

      factor    = clamp(source_cpl / target_cpl, 1, 4)
      threshold = min(10% x factor, 40%)

  Example: `en -> ja` is 42 vs 13 chars/line, so the tolerance rises from
  10% to ~32%; `de -> en` stays at 10%. The source language comes from
  `--source-lang` or is detected from the source file (detection never
  feeds the same-language passthrough decision). An explicit
  `--max-merge-ratio` always wins.
- **Same-language passthrough**: when the source file is already written in
  the target language, a verbatim copy is expected output, not a failure.
  Declare the source language with `--source-lang` (e.g. `--source-lang=bg`
  with `-l bg`); for non-Latin targets the validator also infers this from
  the source script automatically (Cyrillic source, `bg` target); and for
  undeclared Latin pairs a full-copy translation whose copy corpus itself
  detects as the target language proves the same thing (errors #23/#39 -
  a `source_already_in_target_language` warning is emitted instead).
  Either way the verbatim gates are skipped.
- **Source vs. model**: the translation is the artefact under review, so
  format failures in the translation fail the job. A malformed *source* is
  the user's input, not the model's failure: it is reported as a
  `source_parse_failed` warning and the verdict is skipped, never failed.
- Reading speed (cps) and line length are measured on the translation and
  reported in the `quality.readability` block (avg/max cps, longest line) as
  pure statistics - they never produce defects or affect the verdict.

This project is used in two different ways, so this README is split in two:

| Who you are                          | Jump to                                          |
| ------------------------------------ | ------------------------------------------------ |
| You just want to check subtitle files from a terminal | [For command-line users](#for-command-line-users) |
| You want to call the validator from your own PHP code | [For PHP developers](#for-php-developers)         |

---

# For command-line users

You don't need to write any code. Download the pre-built `srt-translation-validator.phar`
(a single executable file), run it against the two subtitle files, and read the report.

## Requirements

- PHP 8.0+ on your machine (no Composer, no composer packages needed)
- `mantas-done/subtitles` 1.x or 0.3.10+ — the PHAR bundles its own copy,
  so this only matters when installing the package via Composer into a
  project that pins the 0.3.x line. On 0.3.x the parser is slightly more
  lenient (malformed cues are skipped instead of reported) and SRT
  timestamps written with `.` instead of `,` lose their milliseconds.

## Downloading

Get the PHAR from the **Releases** page of this project's GitHub repository
(each release is named `v1.0.0`, `v1.0.1`, ... and carries the PHAR as an
asset):

```bash
# download srt-translation-validator.phar from the latest release, then:
chmod +x srt-translation-validator.phar
sudo mv srt-translation-validator.phar /usr/local/bin/srt-translation-validator
```

After that, `srt-translation-validator` works as a normal command.

### Installing via Composer

The tool is also on
[Packagist](https://packagist.org/packages/srt/translation-validator), so you can
install it with Composer and get it as a command-line tool without downloading
the PHAR:

```bash
composer global require srt/translation-validator
```

Add Composer's global `bin` directory to your `PATH` (e.g.
`~/.config/composer/vendor/bin` on Linux, `~/.composer/vendor/bin` on macOS),
then run it as `srt-validator`. Or require it in a project for its PHP API and
use `vendor/bin/srt-validator`. Composer installs from the source via git tags;
the PHAR from the Releases page is the always-current compiled build.

## Usage

```bash
srt-translation-validator <original-file> <translation-file> [options]
```

The CLI accepts exactly two positional arguments – the original subtitle file
(also called the reference) and the file being validated (the translation) –
compares them, and prints a human-readable report.

### Options

| Option                 | Description                                                              |
| ---------------------- | ------------------------------------------------------------------------ |
| `-l, --lang=CODE`      | Expected language of the translation (ISO 639-1, e.g. `de`). Default: auto-detected from the translation text. |
| `--source-lang=CODE`   | Declared language of the original file (e.g. from the job request). When it matches `--lang`, the verbatim/untranslated gates are skipped (same-language passthrough). For non-Latin targets this is also inferred from the source script automatically. |
| `-t, --tolerance=SEC`  | Timestamp drift tolerance in seconds (default: `0.5`).                   |
| `-j, --json`           | Print the report as JSON (for scripts, agents and LLMs). Exit codes are unchanged. |
| `--strict`             | Fail on any error-severity defect, ignoring the quality-ratio limits.    |
| `--max-loss-ratio=F`   | Max share of source captions with no translation at all (default: `0.01`). |
| `--max-drift-ratio=F`  | Max share of aligned captions with timestamp drift beyond the tolerance (default: `0.02`). Raise to `1` when re-validating a file repaired by [srt-translation-fixer](../srt-translation-fixer) — its timing repairs are intentional drift (see "Re-validating a repaired file"). |
| `--max-merge-ratio=F`  | Max share of source captions merged into neighbouring captions. Default: derived from the language pair (see "Adaptive merge tolerance"), 0.10 for same-density pairs. |
| `--max-verbatim-ratio=F` | Max share of aligned captions that may be verbatim copies of the source (default: `0.50`). |
| `--max-near-verbatim-ratio=F` | Max share of aligned captions that may be identical or >=90% similar to the source; catches copies with light cosmetic edits as `edited_copy` (default: `0.50`). |
| `--max-script-ratio=F` | Max share of translation letters in a script foreign to the target language, not counting letters inherited from the source (default: `0.01`, a small allowance for legitimate scientific notation such as Greek letters). |
| `--max-errors=N`       | Fail when more than N error-severity defects are found, regardless of the ratios (default: no limit). |
| `--readability`        | Readability audit of a single subtitle file: runs a per-caption check against readability limits and lists every caption that exceeds them. Purely advisory - no verdict, no defects, exit code is 0 when every caption is clean and 1 when problems are found. Takes exactly one file. |
| `--max-cps=F`          | Max characters per second for the `--readability` audit. Default comes from the language profile (20.0 for the default profile). |
| `--max-cpl=N`          | Max characters per line for the `--readability` audit. Default comes from the language profile (42 for the default profile). |
| `--max-lines=N`        | Max lines per caption for the `--readability` audit. Default comes from the language profile (2 for the default profile). |
| `--limit=N`            | Cap the `--readability` listing to the first N problematic captions. File-wide stats and `problems_by_type` still cover every caption (default: show all). |
| `--worst-first`        | In the `--readability` listing, order problems for triage: critical before minor, then fastest reading speed first. |
| `-h, --help`           | Show usage help.                                                         |
| `-V, --version`        | Print the version and exit.                                              |
| `--update[=version]`   | Update the tool to the latest release (or a specific version, e.g. `--update=1.0.1`). |

### Exit codes

| Code | Meaning                                                     |
| ---- | ----------------------------------------------------------- |
| `0`  | The translation is usable (no quality limit exceeded).       |
| `1`  | The translation is not usable (a limit was exceeded, or errors in `--strict` mode). |
| `2`  | Usage error, or the validator could not run.                 |

### Examples

```bash
# Compare and auto-detect the translation language
srt-translation-validator original.srt translation.de.srt

# Explicit expected language
srt-translation-validator original.srt translation.srt -l de

# Stricter timestamp tolerance (100 ms)
srt-translation-validator -t 0.1 -l de Movie.en.srt Movie.pt.srt

# Machine-readable output for scripts, agents and LLMs
srt-translation-validator original.srt translation.srt -l de --json

# Re-validate a file repaired by srt-translation-fixer: its timing
# repairs (reading-time extensions into gaps) are intentional drift,
# so the drift gate is raised instead of tripped
srt-translation-validator original.srt fixed.srt -l de --max-drift-ratio=1
```

### Re-validating a repaired file

The intended pipeline order is: **validate the raw translation** (verdict,
gates, billing on exactly what the engine produced) → **repair** with
[srt-translation-fixer](../srt-translation-fixer) → **deliver the fixed
file**. A fixed file should normally not be re-validated at all — but when
it must be (e.g. a manual spot-check), keep two things in mind:

- Reading-time extensions move cue ends past the `-t` tolerance **by
  design**; with the default `--max-drift-ratio=0.02` the drift gate
  fails exactly the files the fixer helped most. Pass
  `--max-drift-ratio=1` to expect the drift.
- The `timestamp_mismatch` defects then still appear in the report
  (error severity) — they are the repair itself. They do not fail the
  verdict unless `--strict` or `--max-errors` is used.

### JSON output

With `--json` the report is printed as a single JSON object on stdout (nothing
else is written, so it is safe to pipe into `jq` or parse directly). Errors are
reported as `{"error": "..."}` with exit code `2`.

```json
{
    "valid": true,
    "result": "passed",
    "original": "original.srt",
    "translation": "translation.srt",
    "language": "de",
    "timestamp_tolerance": 0.5,
    "defect_count": 2,
    "error_count": 0,
    "warning_count": 2,
    "defects_by_type": {
        "merged_captions": 2
    },
    "defects": [
        {
            "type": "merged_captions",
            "severity": "warning",
            "message": "Original captions #316-317 are merged into translation caption #316",
            "source_start_caption": 316,
            "source_end_caption": 317,
            "translation_caption": 316,
            "caption_count": 2
        }
    ],
    "quality": {
        "source_captions": 765,
        "aligned_pairs": 761,
        "partial_chars_analyzed": 18220,
        "ratios": {
            "content_loss": 0.0,
            "timestamp_drift": 0.0,
            "partial_translation": 0.0,
            "merged": 0.0052,
            "verbatim_copy": 0.0026,
            "near_verbatim_copy": 0.0065,
            "unexpected_script": 0.0,
            "unaligned": 0.0052
        },
        "thresholds": {
            "content_loss": 0.05,
            "timestamp_drift": 0.02,
            "partial_translation": null,
            "merged": null,
            "verbatim_copy": 0.5,
            "near_verbatim_copy": 0.5,
            "unexpected_script": 0.0,
            "unaligned": null
        },
        "readability": {
            "avg_cps": 12.4,
            "max_cps": 21.7,
            "max_cps_caption": 183,
            "max_cpl": 42,
            "max_cpl_caption": 402
        },
        "strict": false,
        "reasons": []
    }
}
```

`valid: false` reports carry non-empty `quality.reasons` naming every exceeded
limit (e.g. `"verbatim copy 70.52% exceeds the threshold 50.00%"`). Ratios
with a `null` threshold (`partial_translation`, `unaligned`) are advisory:
they are measured and reported but never flip the verdict.

### Example report

```
==================================================================
  Subtitle Translation Validator
==================================================================

  Original:           original.srt
  Translation:        translation.nl.srt
  Expected language:  nl
  Timestamp tolerance: 0.5s

  Quality
  ------------------------------------------------------------------
  content loss:         0.0%  (max 1.0%)
  timestamp drift:      0.0%  (max 2.0%)
  partial translation:   0.0%  (advisory)
  merged:               0.5%  (max 10.0%)
  verbatim copy:        0.3%  (max 50.0%)
  near verbatim copy:   0.7%  (max 50.0%)
  unexpected script:    0.0%  (max 0.0%)
  unaligned:            0.5%  (advisory)
  reading speed:      12.4 cps avg, 21.7 cps max (caption #183)
  line length:        42 chars max (caption #402)

  Defects (4)
------------------------------------------------------------------

  1. MERGED CAPTIONS [warning]
Original caption #316 is merged into translation caption #316

  ...

==================================================================
  RESULT: PASSED - translation is usable (0 error(s), 4 warning(s) within limits)
==================================================================
```

A failed validation prints `RESULT: FAILED`, the error/warning counts and one
line per exceeded quality limit.

## Readability audit

Pass `--readability` with **exactly one** subtitle file to list every caption
that is hard to read. It is a separate, advisory mode: no verdict, no defects -
just the captions that exceed the readability limits, with their exact values
against the limits.

```bash
srt-translation-validator Movie.de.srt --readability
srt-translation-validator Movie.de.srt --readability --json   # for scripts/LLMs
srt-translation-validator Movie.de.srt --readability --max-cps 15 --max-cpl 37
srt-translation-validator Movie.de.srt --readability --limit 50 --worst-first
```

Limits are **per-language**, resolved from `resources/readability-profiles.json`
(the file ships with the tool and the PHAR). The language comes from `--lang`
or is auto-detected from the file; codes are canonicalized with
[whitecube/lingua](https://packagist.org/packages/whitecube/lingua), so
`zh`, `zho`, `zh-Hant-TW` and `zh_TW` all resolve to the Chinese profile.
Explicit `--max-cps` / `--max-cpl` / `--max-lines` always override the profile.
Shipped values follow published subtitling standards:

| Profile | Chars/line | Chars/sec | Source |
|---|---:|---:|---|
| default (Latin/Cyrillic/Greek, ...) | 42 | 20.0 | Netflix Latin-script TTSG; BBC uses 37 |
| `zh` | 16 | 9.0 | Netflix Chinese (Simplified & Traditional) TTSG |
| `ja` | 13 | 4.0 | Netflix Japanese TTSG (full-width characters) |

Every other language falls back to the default profile. Adding a language is
a one-line change in the JSON (entries may be partial - only the values that
differ from the default are needed).

Every problem carries a severity: **`critical`** when a value exceeds *twice*
its limit, otherwise **`minor`**. A caption is `critical` when any of its
issues is critical. `--limit N` caps the listing (stats still cover every
caption); `--worst-first` orders the listing for triage - critical first,
then fastest reading speed.

The audit also runs the file through the format check and reports the
verdict: a structurally broken file (production error #42 was exactly this -
a readability report of only length warnings on an undeliverable file) is
announced with a `STRUCTURE: INVALID` banner listing every parse error, and
the RESULT line ends in `FILE IS STRUCTURALLY INVALID`. In `--json`, the
verdict is the `structure` object (`valid` flag + `errors`). The findings
below the banner stay advisory reading-comfort values; the exit code is
non-zero when captions exceed limits *or* the structure is invalid.

Exit codes: `0` every caption is clean, `1` at least one caption exceeds a
limit, `2` usage error or the file could not be read/parsed.

Captions shorter than `0.2s` are too brief to measure reading speed reliably:
they count towards `captions` but are excluded from the cps stats and
`avg_cps` (see `analyzed` in the JSON).

Human-readable output:

```
==================================================================
  Readability Audit
==================================================================

  File:               Movie.de.srt
  Captions:           1834
  Avg reading speed:  12.4 cps
  Max reading speed:  48.6 cps (caption #1485)
  Limits:             20 cps, 42 chars/line, 2 lines
  Problematic captions: 259

  Problematic captions (259)
------------------------------------------------------------------

  1. caption #1485  [critical]  [01:37:06,520 --> 01:37:07,755]  (1.2s, 60 chars)
     - critical - reading speed 48.6 cps exceeds the 20.0 cps limit
     | ICH GLAUBE, WENN DU ES WIRKLICH
     | ERNST MEINST, IHN ZU RETTEN,

...
```

JSON output omits nothing: each problem carries `caption`, `severity`,
`start_seconds`, `end_seconds`, `duration_seconds`, `chars`, `cps`, the full
`text` and an `issues` array (`type`, `value`, `limit`, `severity`), plus a
`problems_by_type` summary and the `thresholds` used. With `--limit`, `shown`
holds the capped count and `truncated` is `true` when problems were dropped;
`problems_by_type` and the stats always describe every caption.

## Updating the tool

```bash
srt-translation-validator --update            # update to the latest release
srt-translation-validator --update=1.0.1      # update to a specific version
```

This fetches the release from GitHub, downloads the new PHAR, sanity-checks it
and atomically replaces the running file. If the file is not writable (e.g.
installed in `/usr/local/bin` as root), run it with `sudo`.

---

# For PHP developers

Call the validation logic directly from your own PHP code via Composer.

## Requirements

- PHP 8.0+
- [Composer](https://getcomposer.org/)
- Extension `mbstring`

## Installation

```bash
composer require srt/translation-validator
```

This also publishes the `srt-validator` binary, so the command-line tool from
the previous section is available in `vendor/bin/` too.

## Full validation

Compare an original subtitle file against its translation, all in one call:

```php
<?php

require 'vendor/autoload.php';

use SrtValidator\SrtTranslationValidator;

$validator = new SrtTranslationValidator();

// Tune timestamp drift tolerance (default is 0.5 seconds)
$validator->setTimestampTolerance(0.2);

// Fail on any error-severity defect instead of judging by ratios
$validator->setStrict(true);

// Override any quality threshold
// (defaults: loss 0.01 / drift 0.02 / merge 0.10 /
//  verbatim 0.50 / near-verbatim 0.50 / script 0.00;
//  partial_translation is advisory)
$validator->setMaxLossRatio(0.02);
$validator->setMaxDriftRatio(0.05);
$validator->setMaxMergeRatio(0.20);
$validator->setMaxVerbatimRatio(0.60);
$validator->setMaxNearVerbatimRatio(0.60);
$validator->setMaxScriptRatio(0.001);

// Declare the source language (e.g. from the job request): when it
// matches the target, the verbatim/untranslated gates are skipped
// (same-language passthrough). For non-Latin targets this is also
// inferred from the source script automatically.
$validator->setSourceLanguage('en');

// Fail when more than N error-severity defects are found,
// regardless of the ratios
$validator->setMaxErrors(10);

$result = $validator->validate(
    'path/to/original.srt',   // reference subtitles
    'path/to/translation.srt', // the translation being checked
    'de'                       // expected translation language
);

if ($result['valid']) {
    echo "Translation is OK.\n";
    exit(0);
}

foreach ($result['defects'] as $i => $defect) {
    printf(
        "%d. [%s] %s\n",
        $i + 1,
        strtoupper(str_replace('_', ' ', $defect['type'])),
        $defect['message']
    );
}
```

### Expecting intentional drift (repaired files)

When the file being validated was repaired by
[srt-translation-fixer](../srt-translation-fixer), timestamp drift is not
engine failure — it is the repair (reading-time extensions into gaps).
Expect it instead of rejecting it:

```php
<?php

require 'vendor/autoload.php';

use SrtValidator\SrtTranslationValidator;

$validator = new SrtTranslationValidator();

// Tolerate drift on every aligned pair: the fixer's timing repairs
// are intentional, not engine drift. Without this, the drift gate
// (2% of pairs by default) rejects exactly the repaired cues.
$validator->setMaxDriftRatio(1.0);

$result = $validator->validate('original.srt', 'fixed.srt', 'de');

if ($result['valid']) {
    // The verdict passes; the timestamp_mismatch defects still listed
    // are the fixer's repairs (error severity, but ratio-judged).
    echo "Repaired file is usable.\n";
}

// To judge the ENGINE rather than the repair, validate the raw
// translation before the fixer runs - that is the intended order:
// validate -> repair -> deliver.
```

### Result structure

`validate()` returns a verdict plus every defect, each tagged with a severity:

```php
[
    'valid'   => false,          // "usable": no quality ratio exceeded
    'error_count'   => 26,
    'warning_count' => 11,
    'defects' => [
        [
            'type'     => 'missing_caption',
            'severity' => 'warning',   // pairing-derived: advisory, never fails
            'message'  => 'Caption #1178 is missing in translation',
            'caption_number' => 1178,
            'original_text' => 'We need to go now.',
        ],
        [
            'type'     => 'merged_captions',
            'severity' => 'warning',
            'message'  => 'Original captions #316-317 are merged into translation caption #316',
            'source_start_caption' => 316,
            'source_end_caption'   => 317,
            'translation_caption' => 316,
            'caption_count' => 2,
        ],
        [
            'type'     => 'partial_translation',
            'severity' => 'warning', // advisory: never fails the verdict
            'message'  => 'Large block (captions 901-1400) detected as en instead of de - ...',
            'start_caption' => 901,
            'end_caption'   => 1400,
            'detected_language' => 'en',
            'confidence'    => 0.88,
        ],
        [
            'type'     => 'timestamp_mismatch',
            'severity' => 'error',
            'caption_number' => 301,
            'message'  => 'Caption #301 has timestamp drift',
            'original_start'     => 1334.627,
            'translation_start'  => 1336.627,
            'start_diff' => 2.0,
        ],
        [
            'type'     => 'invalid_format',
            'severity' => 'error',
            'line'     => 2112,
            'subtype'  => 'missing_timestamp',
            'message'  => 'Line 2112: expected a timing line (...) ...',
        ],
        [
            'type'     => 'unexpected_script',
            'severity' => 'error',
            'message'  => '42 of 18355 letters (0.23%) are written in a script that does not belong to language hu: cyrillic (42). Example characters: д л о',
            'foreign_chars' => 42,
            'total_letters' => 18355,
            'scripts'      => ['cyrillic' => 42],
            'examples'     => 'д л о',
            'language'     => 'hu',
            'ratio'        => 0.0023,
        ],
    ],
    'quality' => [
        'source_captions' => 1834,
        'aligned_pairs'   => 1808,
        'ratios' => [
            'content_loss'        => 0.0149,   // vs thresholds below (content captions only)
            'timestamp_drift'     => 0.0,
            'partial_translation' => 0.0,      // advisory, no threshold
            'merged'              => 0.006,    // advisory, no threshold
            'verbatim_copy'       => 0.0026,
            'near_verbatim_copy'  => 0.0065,
            'unexpected_script'   => 0.0,
            'reading_speed'       => 2.1,      // advisory peak factor, no threshold
            'pacing_error_share'  => 0.002,    // advisory - pacing never fails a file
            'pacing_over_limit_share' => 0.04, // advisory - pacing never fails a file
            'source_pollution_share' => 0.0,   // advisory, informational
            'unaligned'           => 0.0142,   // advisory, no threshold
        ],
        'thresholds' => [
            'content_loss'        => 0.01,
            'timestamp_drift'     => 0.02,
            'partial_translation' => null,
            'merged'              => null,
            'verbatim_copy'       => 0.50,
            'near_verbatim_copy'  => 0.50,
            'unexpected_script'   => 0.0,
            'reading_speed'       => null,
            'pacing_error_share'  => null,     // advisory by policy (2026-10-26)
            'pacing_over_limit_share' => null, // advisory by policy (2026-10-26)
            'source_pollution_share' => null,
            'unaligned'           => null,
        ],
        // Informational reading statistics - never affect the verdict
        'readability' => [
            'avg_cps'         => 12.4,
            'max_cps'         => 21.7,
            'max_cps_caption' => 183,
            'max_cpl'         => 42,
            'max_cpl_caption' => 402,
        ],
        'max_errors' => null,
        'strict'  => false,
        'reasons' => ['content loss 1.36% exceeds the threshold 1.00%'],
        'failed_gates' => ['content_loss'],   // machine-readable failing gates
    ],
]
```

### Probing results in PHP

After a `validate()` call the validator remembers the result and can answer
targeted questions:

```php
$validator->validate($originalPath, $translationPath, 'de');

// Did the file fail BECAUSE of this defect type? (verdict-deciding only)
$validator->isFailing('untranslated_copy');   // true when the verbatim gates fired
$validator->isFailing('reading_speed');       // always false: pacing is advisory

// Did this defect occur at all, regardless of the verdict?
$validator->hasDefect('missing_caption');                // any severity
$validator->hasDefect('partial_translation', 'warning'); // severity-filtered
```

`isFailing()` maps each defect type to the ratio gates that can decide the
verdict (e.g. `untranslated_copy` → `verbatim_copy`/`near_verbatim_copy`,
`reading_speed` → `pacing_*_share`, which are advisory and never fire) and
checks them against the structured
`quality.failed_gates` list — no string parsing of `reasons`. Under strict
mode or a `max_errors` breach it attributes to error-severity defect types
directly (density defects are always warnings, so pacing stays excluded even
there). Both probes throw a `LogicException` when `validate()` has not
run yet.

The captions are aligned on the timeline before comparison (see
`src/CaptionAligner.php`), so re-segmentation by the translation engine is
reported as `merged_captions`/`split_captions` warnings instead of cascades
of false mismatches.

## JSON output from PHP

There is no separate JSON model to learn: the CLI's `--json` output is
exactly the `validate()` array above, run through `json_encode()` with three
flags. In your own code you normally skip JSON entirely and work with the
array - but when you do need the same output (to store a report, feed a
pipeline, or serve it from an API), it is one call:

```php
<?php

require 'vendor/autoload.php';

use SrtValidator\SrtTranslationValidator;

$result = (new SrtTranslationValidator())->validate(
    'path/to/original.srt',
    'path/to/translation.srt',
    'de'
);

// Same encoding the CLI uses. JSON_UNESCAPED_UNICODE keeps umlauts,
// cyrillic etc. readable; drop JSON_PRETTY_PRINT for compact output.
$json = json_encode(
    $result,
    JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
);

file_put_contents('report.json', $json . "\n");

// Or serve it directly:
// header('Content-Type: application/json');
// echo $json;
```

The one difference: the CLI wraps the array in a small envelope before
encoding, adding `result` (`'passed'`/`'failed'`), the file paths, `language`,
`timestamp_tolerance`, `defect_count` and a `defects_by_type` summary. If a
consumer of yours expects that exact CLI shape, replicate it in a few lines:

```php
$defects = array_values($result['defects']);
$byType  = [];
foreach ($defects as $defect) {
    $byType[$defect['type']] = ($byType[$defect['type']] ?? 0) + 1;
}
ksort($byType);

$envelope = [
    'valid'        => (bool)$result['valid'],
    'result'       => $result['valid'] ? 'passed' : 'failed',
    'original'     => 'path/to/original.srt',
    'translation'  => 'path/to/translation.srt',
    'language'     => 'de',
    'defect_count' => count($defects),
    'error_count'   => $result['error_count'],
    'warning_count' => $result['warning_count'],
    'defects_by_type' => $byType,
    'defects'      => $defects,
    'quality'      => $result['quality'],
];
```

The same applies to the readability audit: `ReadabilityChecker::analyze()`
returns an array, and `json_encode($analysis, ...same flags...)` gives you
the `--readability --json` payload.

## Validation of file format only

If you only need to check the SRT/WebVTT structure of one file:

```php
<?php

require 'vendor/autoload.php';

use SrtValidator\SubtitleFormatValidator;

$validator = new SubtitleFormatValidator();

// Content already in memory:
$result = $validator->validateContent($srtContent, 'srt');

// Or a file on disk:
$result = $validator->validateFile('subtitles.srt');

printf(
    "format=%s valid=%s cues=%d\n",
    $result['format'],                  // 'srt' or 'vtt'
    $result['valid'] ? 'yes' : 'no',
    $result['cue_count']
);

foreach ($result['errors'] as $error) {
    printf("  line %d [%s] %s\n", $error['line'], $error['subtype'], $error['message']);
}
```

The format validator understands every widespread SRT/WebVTT variant:
comma or dot milliseconds, sequence numbers on their own or the timing line,
un-numbered cues, `X1:Y1` coordinate extensions, BOM and CRLF/CR line
endings, and for WebVTT: cue identifiers/settings, `NOTE`, `STYLE`, `REGION`
blocks and negative timestamps.

It also inspects `warnings` (non-fatal observations): `index_fused_into_text`
fires when a cue's last text line ends with digits glued without a space, a
bare timing line follows, and the digits equal the next cue's declared
sequence number - a lost line break fused the text and the following cue
index (production error #38; the shape stays format-valid, but every
translation engine trips on it). The check is deliberately strict so text
that merely ends in numbers never triggers it.

## Readability audit from PHP

The advisory per-caption audit behind the `--readability` CLI mode (see
above) is its own class, `ReadabilityChecker`. It never touches the verdict
machinery: give it a subtitle file and get back every caption that exceeds
the limits. Parsing (.srt and .vtt) is built in - no need to touch the
subtitles library yourself:

```php
<?php

require 'vendor/autoload.php';

use SrtValidator\ReadabilityChecker;

// Option 1: bind a file at construction; analyze() then needs no arguments
$checker = new ReadabilityChecker('Movie.de.srt');
$analysis = $checker->analyze();

// Option 2: one-shot on a file
$analysis = (new ReadabilityChecker())->analyzeFile('Movie.de.srt');

// Option 3: content already in memory (downloaded, generated, ...)
$analysis = (new ReadabilityChecker())->analyzeContent($srtString);
```

All three accept the same optional limits - `$maxCps` (float, reading speed
in characters/second, default `20.0`), `$maxCpl` (int, characters per line,
default `42`), `$maxLines` (int, lines per caption, default `2`); pass `null`
(or omit trailing ones) to keep a default:

```php
$analysis = (new ReadabilityChecker())->analyzeFile('Movie.de.srt', 17.0, 37);
```

If you already hold parsed caption blocks (the internal format used
throughout the library), `analyze($blocks)` still runs on them directly -
in that case `structure` stays `null`, since a format verdict needs the raw
file or content string (bound files keep theirs).

Input errors throw instead of returning partial results: a file that does
not exist or is not readable throws `InvalidArgumentException`; content the
parser rejects throws `RuntimeException`.

```php
foreach ($analysis['problems'] as $problem) {
    printf(
        "#%d [%s] %s\n",
        $problem['caption'],   // 1-based caption number
        $problem['severity'],  // 'critical' or 'minor'
        $problem['text']
    );
    foreach ($problem['issues'] as $issue) {
        printf(
            "  - %s: %s exceeds limit %s (%s)\n",
            $issue['type'],    // reading_speed | line_length | line_count
            $issue['value'],
            $issue['limit'],
            $issue['severity']
        );
    }
}

if ($analysis['problems'] === []) {
    echo "Every caption is within the limits.\n";
}
```

The return value also carries the file-wide summary: `captions`, `analyzed`
(captions long enough to measure reading speed — cues under `0.2s` have
`cps` null), `avg_cps`, `max_cps`/`max_cps_caption`, `max_cpl`/
`max_cpl_caption`, `problems_by_type` (counts per issue type) and the
`thresholds` actually used. Severity works as in the CLI: a value above
*twice* its limit is `critical`, otherwise `minor`, and a caption is
`critical` when any of its issues is.

The `--limit` and `--worst-first` CLI options are presentation only — slice
and sort `$analysis['problems']` yourself if you want the same behavior.

## Development

Everything below is for people working on the *validator itself*.

### Building the PHAR

A self-contained `srt-translation-validator.phar` (no Composer needed to run
it) can be built from this repository:

```bash
composer install          # dev dependencies (only needed for tests)
php -d phar.readonly=0 build/build-phar.php
```

or via the Composer script:

```bash
composer run build-phar
```

The PHAR bundles `src/`, `bin/` and the production `vendor/` tree, so it runs
on any machine with PHP 8.0+. The GitHub repository used by `--update` is
auto-detected from the `origin` remote and embedded into the PHAR; override it
in `build/build-phar.php` if needed.

### Running the tests

```bash
composer test
# or
vendor/bin/phpunit tests/
```

The suite contains structure/format tests, library integration tests, and
end-to-end CLI tests. Most are self-contained; the tests that rely on the
large example subtitle files automatically skip when those local fixtures are
not checked out.

### Releasing a new version

The version lives in the `VERSION` file at the repository root (plain semver,
e.g. `1.0.0`). The release process:

1. Bump `VERSION` (patch for fixes, minor for features).
2. Commit the bump **together with** the change, and push to `main`.
3. A GitHub Actions workflow (`.github/workflows/build-phar.yml`) runs the
   tests on PHP 8.1/8.2/8.3 and, **only when `VERSION` changed** compared to
   the latest released tag, builds the PHAR, verifies it, and creates/updates
   the GitHub **Release** `v<VERSION>` with the PHAR attached.

If you push a change without bumping `VERSION`, only the tests run — no PHAR
is built and no release is touched. (Via "Run workflow" in the Actions tab you
can force a rebuild of the current version at any time.)

## Project layout

```
src/                          Library classes (PSR-4: SrtValidator\)
  SrtTranslationValidator.php Full translation validation logic
  SubtitleFormatValidator.php Regex-based SRT/WebVTT structure validation
  CaptionAligner.php          Aligns source/translation captions on the timeline
  ScriptChecker.php           Foreign-script ("character hallucination") detection
  ReadabilityChecker.php      Per-caption readability audit (--readability)
  Cli.php                     CLI parsing, report rendering, --version/--update
bin/srt-validator             Executable command-line entry point
build/build-phar.php          PHAR builder (embeds VERSION + release repo)
VERSION                       Current release version (drives the GitHub release)
examples/                     Local (gitignored) example fixtures + defect files
tests/                        PHPUnit test suite
.github/workflows/            CI + release workflow
AGENTS.md                     Workflow rules for AI agents (git/VERSION are user-owned)
```