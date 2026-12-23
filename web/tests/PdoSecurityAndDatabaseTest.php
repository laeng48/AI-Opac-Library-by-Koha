<?php

declare(strict_types=1);

namespace Tests;

use App\Config\Database;
use PDO;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

final class PdoSecurityAndDatabaseTest extends TestCase
{
    public function testDatabaseOptionsEnforceStrictPreparedStatements(): void
    {
        $options = Database::getPdoOptions();

        $this->assertSame(PDO::ERRMODE_EXCEPTION, $options[PDO::ATTR_ERRMODE]);
        $this->assertSame(PDO::FETCH_ASSOC, $options[PDO::ATTR_DEFAULT_FETCH_MODE]);
        $this->assertFalse($options[PDO::ATTR_EMULATE_PREPARES]);
        $this->assertFalse($options[PDO::ATTR_STRINGIFY_FETCHES]);
    }

    public function testAllPhpFilesDeclareStrictTypesAndAvoidSqlInterpolation(): void
    {
        $srcDir = dirname(__DIR__) . DIRECTORY_SEPARATOR . 'src';
        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($srcDir));

        $checkedFiles = 0;
        /** @var SplFileInfo $file */
        foreach ($iterator as $file) {
            if (!$file->isFile() || $file->getExtension() !== 'php') {
                continue;
            }
            $checkedFiles++;
            $content = (string) file_get_contents($file->getPathname());
            $relPath = str_replace($srcDir . DIRECTORY_SEPARATOR, '', $file->getPathname());

            $this->assertStringContainsString(
                'declare(strict_types=1);',
                $content,
                sprintf('Missing declare(strict_types=1); in %s', $relPath)
            );

            // Disallow raw ->query() or ->exec() in production src/
            $this->assertDoesNotMatchRegularExpression(
                '/->(?:query|exec)\s*\(/',
                $content,
                sprintf('Raw PDO query/exec found in %s; use prepared statements only.', $relPath)
            );

            // Disallow double-quoted SQL with variable interpolation inside ->prepare("...$var...")
            $this->assertDoesNotMatchRegularExpression(
                '/->prepare\s*\(\s*"[^"]*\$[a-zA-Z_]/s',
                $content,
                sprintf('Potential SQL string interpolation detected in %s.', $relPath)
            );
        }

        $this->assertGreaterThanOrEqual(10, $checkedFiles);
    }

    public function testLdapAuthServiceUsesRealExtLdapFunctionsWithoutMocks(): void
    {
        $ldapFile = dirname(__DIR__) . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'Services' . DIRECTORY_SEPARATOR . 'LdapAuthService.php';
        $content = (string) file_get_contents($ldapFile);

        foreach ([
            'ldap_connect',
            'ldap_set_option',
            'ldap_start_tls',
            'ldap_bind',
            'ldap_search',
            'ldap_get_entries',
            'ldap_escape',
        ] as $fn) {
            $this->assertStringContainsString($fn, $content, sprintf('LdapAuthService must use real %s()', $fn));
        }

        $this->assertStringNotContainsString('mock', strtolower($content));
        $this->assertStringNotContainsString('demo', strtolower($content));
    }
}
