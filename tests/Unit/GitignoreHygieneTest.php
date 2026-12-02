<?php

/**
 * Unit::GitignoreHygieneTest.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Tests\Unit\Plugins\Scrobbler\Lastfm;

use PHPUnit\Framework\TestCase;

/**
 * The committed composer.lock IS the audited artifact: the S440 CI gate runs
 * `composer audit --locked` against the tracked lock, so the lock must never
 * sit in .gitignore. An ignore line there is a latent gate trap — a
 * delete-plus-regenerate cycle leaves the new lock untracked and silently
 * excluded from normal add flows, and only the composer-audit job would
 * notice while the test job happily resolves lockless.
 *
 * phlix-lastfm-025 adds the second half of the hygiene law: the `.claude`
 * section must stay RE-INCLUDABLE. The section replaced by S-lastfm-16
 * excluded the directory itself (`.claude/`), and git never descends into an
 * excluded directory — every `!.claude/...` negation under it is inert, which
 * is how the versioned rule docs sat silently untracked from the day they
 * were written. The pins below are behavioral (git ls-files + git
 * check-ignore --no-index) AND textual, so any shape that re-breaks
 * re-inclusion fails loudly: an exact `.claude/` directory exclusion, or a
 * `.claude/*` block whose rules negation (`!.claude/rules/*`) cannot lift the
 * `rules` DIRECTORY itself. Skills and hooks stay ignored local tooling;
 * their negations left with the fix.
 */
final class GitignoreHygieneTest extends TestCase
{
    /** The three versioned project rules that must be tracked and not ignored. */
    private const TRACKED_RULES = [
        'static-analysis.md',
        'plugin-lifecycle.md',
        'security-audit.md',
    ];

    public function testGitignoreNeverIgnoresTheAuditedComposerLock(): void
    {
        $lines = file(__DIR__ . '/../../.gitignore', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        self::assertIsArray($lines, '.gitignore must be readable from the repo root');

        $entries = [];
        foreach ($lines as $line) {
            $trimmed = trim($line);
            if ($trimmed === '' || str_starts_with($trimmed, '#')) {
                continue;
            }
            $entries[] = $trimmed;
        }

        self::assertStringNotContainsString(
            'composer.lock',
            implode("\n", $entries),
            'the tracked, audited composer.lock must not have an ignore entry',
        );
    }

    /**
     * The rule docs are convention, not scratch state: each of the three must
     * be tracked in git (S-lastfm-16) and must not be matched by an ignore
     * rule. ls-files proves the tracked fact; check-ignore --no-index proves
     * the PATTERN is genuinely re-includable rather than a silently inert
     * negation — without --no-index a tracked path masks the rules, which is
     * exactly the blind spot that let the old inert section survive.
     */
    public function testClaudeRulesAreTrackedAndNotIgnored(): void
    {
        $root = dirname(__DIR__, 2);

        foreach (self::TRACKED_RULES as $rule) {
            $path = '.claude/rules/' . $rule;
            $out = [];
            $rc = 0;
            exec('git -C ' . escapeshellarg($root) . ' ls-files --error-unmatch ' . escapeshellarg($path), $out, $rc);
            self::assertSame(
                0,
                $rc,
                $path . ' is not tracked — an inert ignore section, or the file was never added',
            );

            $probe = [];
            $rc = 0;
            exec(
                'git -C ' . escapeshellarg($root) . ' check-ignore -q --no-index ' . escapeshellarg($path),
                $probe,
                $rc,
            );
            self::assertSame(
                1,
                $rc,
                $path . ' matches an ignore rule — the negation is inert; git never descends into an excluded dir',
            );
        }
    }

    /**
     * Skills are generic local tooling, not repo convention (phlix-lastfm-025
     * ruling): everything under .claude except the versioned rules (and the
     * forward-looking settings.json negation) stays ignored.
     */
    public function testClaudeSkillsStayIgnored(): void
    {
        $root = dirname(__DIR__, 2);

        $probe = [];
        $rc = 0;
        exec(
            'git -C ' . escapeshellarg($root) . ' check-ignore -q --no-index '
                . escapeshellarg('.claude/skills/hygiene-probe.md'),
            $probe,
            $rc,
        );
        self::assertSame(0, $rc, '.claude/skills/ content must stay ignored — only rules are versioned');
    }

    /**
     * Form guard: the section must use the directory-lift shape
     * (`.claude/*` + `!.claude/rules/`). The two historical failures are pinned
     * out: the exact `.claude/` directory exclusion, and the `!.claude/rules/*`
     * file-glob that cannot lift the excluded directory.
     */
    public function testClaudeIgnoreSectionIsReincludable(): void
    {
        $lines = file(__DIR__ . '/../../.gitignore', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        self::assertIsArray($lines, '.gitignore must be readable from the repo root');

        $entries = [];
        foreach ($lines as $line) {
            $trimmed = trim($line);
            if ($trimmed === '' || str_starts_with($trimmed, '#')) {
                continue;
            }
            $entries[] = $trimmed;
        }

        self::assertNotContains('.claude/', $entries, 'exact .claude/ exclusion makes every negation under it inert');
        self::assertContains('.claude/*', $entries, '.claude content is ignored except what the negations lift');
        self::assertContains(
            '!.claude/settings.json',
            $entries,
            'the settings.json negation is the agreed convention',
        );
        self::assertContains('!.claude/rules/', $entries, 'rules need a DIRECTORY negation, not a file glob');
        self::assertNotContains(
            '!.claude/rules/*',
            $entries,
            'a file-glob negation cannot re-include anything: the rules directory itself stays excluded',
        );
        self::assertNotContains('!.claude/skills/', $entries, 'skills are local tooling and no longer carry a negation');
        self::assertNotContains('!.claude/hooks/', $entries, 'hooks are local tooling and no longer carry a negation');
    }
}
