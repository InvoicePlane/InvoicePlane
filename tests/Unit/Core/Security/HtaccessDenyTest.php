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

    /**
     * The rewrite pattern of the first R=404 rule whose pattern starts with $prefix, or null.
     */
    private function rulePatternStartingWith(string $prefix): ?string
    {
        foreach (preg_split('/\R/', $this->htaccessContents()) as $line) {
            $line = trim($line);
            if ($line === '' || str_starts_with($line, '#')) {
                continue;
            }
            if (preg_match('/^RewriteRule\s+(\S+)\s+-\s+\[R=404/', $line, $m) && str_starts_with($m[1], $prefix)) {
                return $m[1];
            }
        }

        return null;
    }

    /** @param string[] $paths */
    private function patternMatches(array $paths, string $pattern): array
    {
        $out = [];
        foreach ($paths as $path) {
            $out[$path] = preg_match('#' . $pattern . '#', $path);
        }

        return $out;
    }

    #[Test]
    public function it_denies_private_folders_in_htaccess(): void
    {
        /*
         * Regression for GHSA-83qx-qhxp-crhc: without these rules every file
         * that exists is served to anyone, without logging in. The Apache
         * patterns are relative to the folder the file is in; trailing dots and
         * spaces are caught by the [.\x20]* tail (Windows path tricks).
         */

        /* Arrange */
        $pattern = $this->rulePatternStartingWith('^(application|vendor|');
        self::assertNotNull($pattern, 'The htaccess template must carry a private-folder deny rule (GHSA-83qx-qhxp-crhc).');

        /* Act + Assert: denied */
        $denied = $this->patternMatches([
            'application', 'application/config', 'application/config/config.php', 'vendor', 'vendor/autoload.php',
            'storage', 'resources', 'node_modules', 'tests', 'uploads/import', 'uploads/import/x.csv',
            'uploads/archive', 'uploads/customer_files', 'uploads/temp', 'application.', 'application ',
        ], $pattern);
        foreach ($denied as $path => $match) {
            self::assertSame(1, $match, sprintf("'%s' must match the private-folder deny rule.", $path));
        }

        /* Assert: allowed */
        $allowed = $this->patternMatches(['index.php', 'assets', 'uploads', 'uploads/index.html', 'applicationx', 'docs/readme.md'], $pattern);
        foreach ($allowed as $path => $match) {
            self::assertSame(0, $match, sprintf("'%s' must NOT match the private-folder deny rule.", $path));
        }
    }

    #[Test]
    public function it_denies_project_files_and_configuration_backups_in_htaccess(): void
    {
        /* Arrange */
        $pattern = $this->rulePatternStartingWith('^(composer\.');
        self::assertNotNull($pattern, 'The htaccess template must carry a project-file deny rule (GHSA-83qx-qhxp-crhc).');

        /* Act + Assert: denied — including ipconfig.php and every copy of it */
        $denied = $this->patternMatches([
            'composer.json', 'composer.lock', 'package.json', 'package-lock.json', 'yarn.lock', 'readme.md',
            'phpunit.xml', 'phpcs.xml', 'phpstan.neon', 'phpstan-baseline.neon', 'pint.json', 'rector.php',
            'Gruntfile.js', 'docker-compose.yml', 'compose.yml', 'crowdin.yml', 'Dockerfile', 'Makefile',
            'playwright.config.js', 'htaccess', 'web.config', 'ipconfig.php', 'ipconfig.php.bak', 'ipconfig.php~',
            'LICENSE.txt',
        ], $pattern);
        foreach ($denied as $path => $match) {
            self::assertSame(1, $match, sprintf("'%s' must match the project-file deny rule.", $path));
        }

        /* Assert: allowed — anything below a subdirectory, and the front controller */
        $allowed = $this->patternMatches(['index.php', 'assets/app.js', 'docs/readme.md', 'application/config.php'], $pattern);
        foreach ($allowed as $path => $match) {
            self::assertSame(0, $match, sprintf("'%s' must NOT match the project-file deny rule.", $path));
        }
    }

    #[Test]
    public function it_denies_php_files_except_the_front_controller_in_htaccess(): void
    {
        /*
         * The front-controller allow rule must stand BEFORE the PHP deny rule:
         * Apache applies rules in order, and the allow rule carries [L].
         */

        /* Arrange */
        $contents = $this->htaccessContents();
        $allowPos = strpos($contents, 'RewriteRule ^index\.php(/|$) - [L]');
        $denyPattern = $this->rulePatternStartingWith('\.php');

        /* Assert */
        self::assertNotSame(false, $allowPos, 'The front-controller allow rule must exist.');
        self::assertNotNull($denyPattern, 'The htaccess template must carry a PHP deny rule (GHSA-83qx-qhxp-crhc).');

        $denyPos = strpos($contents, $denyPattern);
        self::assertLessThan($denyPos, $allowPos, 'The front-controller allow rule must stand before the PHP deny rule.');

        $denied = $this->patternMatches(['wp-login.php', 'config.php', 'uploads/x.php', 'x.php.'], $denyPattern);
        foreach ($denied as $path => $match) {
            self::assertSame(1, $match, sprintf("'%s' must match the PHP deny rule.", $path));
        }
    }
}
