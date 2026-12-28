<?php

declare(strict_types=1);

/**
 * Offline test runner for Phase 1 PHPUnit test classes when vendor/bin/phpunit
 * has not yet been downloaded via `composer install`.
 * When `vendor/bin/phpunit` is installed, run `vendor/bin/phpunit` directly.
 */

require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'vendor' . DIRECTORY_SEPARATOR . 'autoload.php';

spl_autoload_register(static function (string $class): void {
    if (str_starts_with($class, 'Tests\\')) {
        $rel = str_replace('\\', DIRECTORY_SEPARATOR, substr($class, 6)) . '.php';
        $path = __DIR__ . DIRECTORY_SEPARATOR . $rel;
        if (is_file($path)) {
            require_once $path;
        }
    }
});

if (!class_exists(\PHPUnit\Framework\TestCase::class)) {
    eval('
    namespace PHPUnit\Framework;
    use RuntimeException;
    abstract class TestCase {
        public int $assertions = 0;
        protected function setUp(): void {}
        protected function tearDown(): void {}
        public function __runSetup(): void { $this->setUp(); }
        public function __runTearDown(): void { $this->tearDown(); }
        protected function assertSame(mixed $expected, mixed $actual, string $msg = ""): void {
            $this->assertions++;
            if ($expected !== $actual) {
                throw new RuntimeException(($msg !== "" ? $msg . " | " : "") . "Failed assertSame: expected " . var_export($expected, true) . ", got " . var_export($actual, true));
            }
        }
        protected function assertNotSame(mixed $expected, mixed $actual, string $msg = ""): void {
            $this->assertions++;
            if ($expected === $actual) {
                throw new RuntimeException(($msg !== "" ? $msg . " | " : "") . "Failed assertNotSame");
            }
        }
        protected function assertTrue(mixed $condition, string $msg = ""): void {
            $this->assertSame(true, $condition, $msg !== "" ? $msg : "Expected true");
        }
        protected function assertFalse(mixed $condition, string $msg = ""): void {
            $this->assertSame(false, $condition, $msg !== "" ? $msg : "Expected false");
        }
        protected function assertNull(mixed $actual, string $msg = ""): void {
            $this->assertSame(null, $actual, $msg !== "" ? $msg : "Expected null");
        }
        protected function assertNotNull(mixed $actual, string $msg = ""): void {
            $this->assertions++;
            if ($actual === null) {
                throw new RuntimeException($msg !== "" ? $msg : "Expected non-null value");
            }
        }
        protected function assertCount(int $expectedCount, array $haystack, string $msg = ""): void {
            $this->assertSame($expectedCount, count($haystack), $msg !== "" ? $msg : "Count mismatch");
        }
        protected function assertArrayHasKey(string|int $key, array $array, string $msg = ""): void {
            $this->assertions++;
            if (!array_key_exists($key, $array)) {
                throw new RuntimeException($msg !== "" ? $msg : "Missing array key: " . (string) $key);
            }
        }
        protected function assertGreaterThanOrEqual(int|float $expected, int|float $actual, string $msg = ""): void {
            $this->assertions++;
            if ($actual < $expected) {
                throw new RuntimeException($msg !== "" ? $msg : "Expected >= $expected, got $actual");
            }
        }
        protected function assertStringContainsString(string $needle, string $haystack, string $msg = ""): void {
            $this->assertions++;
            if (!str_contains($haystack, $needle)) {
                throw new RuntimeException($msg !== "" ? $msg : "String does not contain: $needle");
            }
        }
        protected function assertStringNotContainsString(string $needle, string $haystack, string $msg = ""): void {
            $this->assertions++;
            if (str_contains($haystack, $needle)) {
                throw new RuntimeException($msg !== "" ? $msg : "String unexpectedly contains: $needle");
            }
        }
        protected function assertDoesNotMatchRegularExpression(string $pattern, string $string, string $msg = ""): void {
            $this->assertions++;
            if (preg_match($pattern, $string) === 1) {
                throw new RuntimeException($msg !== "" ? $msg : "String matched forbidden regex: $pattern");
            }
        }
        protected function assertFileExists(string $path, string $msg = ""): void {
            $this->assertions++;
            if (!is_file($path)) {
                throw new RuntimeException($msg !== "" ? $msg : "File does not exist: $path");
            }
        }
    }
    ');
}

$testClasses = [
    \Tests\PdoSecurityAndDatabaseTest::class,
    \Tests\CsrfAndRouterTest::class,
    \Tests\SessionAndRbacTest::class,
    \Tests\MarcUploadValidatorTest::class,
    \Tests\AuthControllerTest::class,
    \Tests\Phase2SearchIlsBookTest::class,
    \Tests\Phase3MemberFeedbackTest::class,
    \Tests\Phase4AdminAnalyticsTest::class,
    \Tests\KohaHoldTest::class,
    \Tests\Phase5AcademicToolsTest::class,
    \Tests\MarcFormatterTest::class,
    \Tests\Phase6KohaSyncTest::class,
    \Tests\Phase7UxEngagementTest::class,
    \Tests\Phase8SystemUpdaterTest::class,
    \Tests\CoinsMetadataTest::class,
    \Tests\QrSlipAndKioskTest::class,
    \Tests\SmartQueryHelperTest::class,
    \Tests\PurchaseSuggestionAndRenewAllTest::class,
    \Tests\AiDiscoveryFeaturesTest::class,
    \Tests\KohaItemShelfMapTest::class,
];

$totalTests = 0;
$totalAssertions = 0;
$failures = [];

foreach ($testClasses as $className) {
    $ref = new ReflectionClass($className);
    foreach ($ref->getMethods(ReflectionMethod::IS_PUBLIC) as $method) {
        if (!str_starts_with($method->getName(), 'test')) {
            continue;
        }
        $totalTests++;
        $instance = $ref->newInstance();
        try {
            $instance->__runSetup();
            $method->invoke($instance);
            $instance->__runTearDown();
            $totalAssertions += $instance->assertions;
            echo sprintf("[PASS] %s::%s (%d assertions)\n", $className, $method->getName(), $instance->assertions);
        } catch (Throwable $e) {
            try {
                $instance->__runTearDown();
            } catch (Throwable) {
            }
            $failures[] = sprintf("%s::%s -> %s", $className, $method->getName(), $e->getMessage());
            echo sprintf("[FAIL] %s::%s -> %s\n", $className, $method->getName(), $e->getMessage());
        }
    }
}

echo sprintf("\nSummary: %d tests, %d assertions, %d failures.\n", $totalTests, $totalAssertions, count($failures));
exit($failures === [] ? 0 : 1);
