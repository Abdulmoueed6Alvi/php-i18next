<?php

declare(strict_types=1);

namespace I18next\Tests;

use I18next\Tests\Support\CompatRunner;
use PHPUnit\Framework\TestCase;

/**
 * Runs the same scenarios through i18next 27.2.15 (Node) and through this
 * library, and expects the same answer for every call. Skipped without node
 * and `npm install` in tests/js, unless I18NEXT_REQUIRE_JS=1.
 *
 * I18NEXT_SEEDS picks the random seeds ("1,2,3" by default; ranges like
 * "1-50" work), I18NEXT_CASES the cases per seed (300).
 */
final class JsCompatTest extends TestCase
{
    protected function setUp(): void
    {
        if (CompatRunner::node() === null) {
            $this->markTestSkipped('needs node and `npm install` in tests/js');
        }
    }

    /** @param list<array<string, mixed>> $cases */
    private function compare(array $cases): int
    {
        [$calls, $bad] = CompatRunner::compare($cases);
        if ($bad !== []) {
            $this->fail(count($bad) . " calls differ from i18next; first:\n" . $bad[0]);
        }
        return $calls;
    }

    public function testHandWrittenScenarios(): void
    {
        $cases = CompatRunner::nodeJson('compat.mjs', __DIR__ . '/fixtures/scenarios.json');
        $this->assertGreaterThan(200, $this->compare($cases));
    }

    public function testRandomScenarios(): void
    {
        $count = (string) (getenv('I18NEXT_CASES') ?: '300');
        foreach (explode(',', getenv('I18NEXT_SEEDS') ?: '1,2,3') as $part) {
            $bounds = explode('-', trim($part), 2);
            for ($seed = (int) $bounds[0]; $seed <= (int) ($bounds[1] ?? $bounds[0]); $seed++) {
                $this->assertGreaterThan(1000, $this->compare(CompatRunner::nodeJson('compat.mjs', '--random', (string) $seed, $count)));
            }
        }
    }
}
