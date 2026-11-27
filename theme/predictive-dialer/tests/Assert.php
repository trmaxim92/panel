<?php
declare(strict_types=1);

final class Assert
{
    private static int $passed = 0;
    private static int $failed = 0;
    /** @var list<string> */
    private static array $errors = [];

    public static function reset(): void
    {
        self::$passed = 0;
        self::$failed = 0;
        self::$errors = [];
    }

    public static function true(bool $cond, string $msg): void
    {
        if ($cond) {
            self::$passed++;
            echo "  OK  $msg\n";
            return;
        }
        self::$failed++;
        self::$errors[] = $msg;
        echo "  FAIL $msg\n";
    }

    public static function same(mixed $expected, mixed $actual, string $msg): void
    {
        self::true($expected === $actual, $msg . ' (expected ' . var_export($expected, true) . ', got ' . var_export($actual, true) . ')');
    }

    public static function notNull(mixed $v, string $msg): void
    {
        self::true($v !== null, $msg);
    }

    public static function summary(): int
    {
        echo "\nPassed: " . self::$passed . "  Failed: " . self::$failed . "\n";
        if (self::$errors) {
            echo "Failures:\n";
            foreach (self::$errors as $e) {
                echo "  - $e\n";
            }
        }
        return self::$failed === 0 ? 0 : 1;
    }
}
