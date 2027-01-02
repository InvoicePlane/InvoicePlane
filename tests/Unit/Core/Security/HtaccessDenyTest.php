<?php

namespace Tests\Unit\Core\Security;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Structural tests for the shipped `htaccess` template (Apache).
 *
 * GHSA-597g-v5cf-ffgj: the template did not deny dotfiles, so a baremetal
 * install served the whole Git tree (.git/config carries the remote URLs and
 * history; .env/.htpasswd-style files carry credentials). The test extracts
 * the dotfile RewriteRule from the template and exercises its pattern against
 * sample request paths, so it fails when the rule is missing or broken rather
 * than when the file merely changed shape.
 */
#[Group('security')]
class HtaccessDenyTest extends TestCase
{
    private function htaccessContents(): string
    {
        $path = dirname(__DIR__, 4) . '/htaccess';
        self::assertFileExists($path, 'The shipped htaccess template must exist.');

        return (string) file_get_contents($path);
    }

    /**
     * The dotfile deny rule's rewrite pattern, or null when the template has none.
     */
    private function dotfileRulePattern(): ?string
    {
        foreach (preg_split('/\R/', $this->htaccessContents()) as $line) {
            $line = trim($line);
            if ($line === '' || str_starts_with($line, '#')) {
                continue;
            }
            if (preg_match('/^RewriteRule\s+(\S+)\s+-\s+\[R=404/', $line, $m) && str_starts_with($m[1], '(^|/)\.')) {
                return $m[1];
            }
        }

        return null;
    }

    #[Test]
    public function it_denies_dotfile_paths_including_git(): void
    {
        $pattern = $this->dotfileRulePattern();
        self::assertNotNull($pattern, 'The htaccess template must carry a dotfile deny rule (GHSA-597g-v5cf-ffgj).');

        // The rule is a bare pattern without delimiters; wrap it for preg_match.
        $matches = static function (string $path) use ($pattern): int {
            return preg_match('#' . $pattern . '#', $path) === false ? -1 : preg_match('#' . $pattern . '#', $path);
        };

        foreach (['.git', '.git/config', '.git/HEAD', 'foo/.git', '.env', '.htpasswd', 'storage/.ssh', '.well-knownX'] as $denied) {
            self::assertSame(1, $matches($denied), sprintf("'%s' must match the dotfile deny rule.", $denied));
        }

        foreach (['index.php', 'application', 'uploads', '.well-known', '.well-known/acme-challenge/token.txt', 'sub/index.php'] as $allowed) {
            self::assertSame(0, $matches($allowed), sprintf("'%s' must NOT match the dotfile deny rule.", $allowed));
        }
    }

    #[Test]
    public function the_deny_rule_answers_404_and_is_scoped_to_this_directory(): void
    {
        $contents = $this->htaccessContents();

        // The dotfile rule must live inside the mod_rewrite module block, so it
        // only applies where rewriting is available, and must answer 404.
        self::assertMatchesRegularExpression(
            '/<IfModule\s+mod_rewrite\.c>.*RewriteRule\s+\(\^\|\/\)\\\..*?\[R=404,L\].*?<\/IfModule>/s',
            $contents,
            'The dotfile deny rule must sit inside the mod_rewrite block with the R=404 flag.'
        );
    }
}