<?php

declare(strict_types=1);

namespace Glueful\Extensions\Commerce\Tests\Integration\Inventory;

use Glueful\Extensions\Commerce\CommerceServiceProvider;
use Glueful\Extensions\Commerce\Inventory\StockReasonConfigurationException;
use Glueful\Extensions\Commerce\Tests\Support\CommerceTestCase;

/**
 * Cost/barcode/write-off plan, Task 6 (design spec §5.4): an invalid
 * `commerce.stock.adjustment_reasons` fails boot outside production, naming the
 * key. In production Commerce's boot steps only log; the adjustment entry
 * points then fail closed (tested in Task 8).
 */
final class StockReasonsBootTest extends CommerceTestCase
{
    private string $logFile = '';
    private string|false $previousLog = false;

    protected function setUp(): void
    {
        parent::setUp();
        $this->logFile = (string) tempnam(sys_get_temp_dir(), 'commerce-reasons-log');
        $this->previousLog = ini_get('error_log');
        ini_set('error_log', $this->logFile);
    }

    protected function tearDown(): void
    {
        unset($_ENV['APP_ENV']);
        ini_set('error_log', $this->previousLog === false ? '' : $this->previousLog);
        if ($this->logFile !== '' && is_file($this->logFile)) {
            unlink($this->logFile);
        }
        parent::tearDown();
    }

    public function testInvalidConfigFailsBootOutsideProduction(): void
    {
        $_ENV['APP_ENV'] = 'testing';
        $this->configureReasons(['sample' => ['direction' => 'either', 'write_off' => true]]);

        try {
            $this->provider()->boot($this->context);
            self::fail('Boot must fail on an invalid adjustment_reasons config outside production.');
        } catch (StockReasonConfigurationException $e) {
            self::assertStringContainsString('commerce.stock.adjustment_reasons.sample', $e->getMessage());
        }

        self::assertStringContainsString(
            'commerce.stock.adjustment_reasons.sample',
            (string) file_get_contents($this->logFile)
        );
    }

    public function testInvalidConfigOnlyLogsAtBootInProduction(): void
    {
        $_ENV['APP_ENV'] = 'production';
        $this->configureReasons(['sample' => ['direction' => 'either', 'write_off' => true]]);

        $this->provider()->boot($this->context);

        $log = (string) file_get_contents($this->logFile);
        self::assertStringContainsString('[Commerce]', $log);
        self::assertStringContainsString('commerce.stock.adjustment_reasons.sample', $log);
    }

    public function testValidConfigBoots(): void
    {
        $_ENV['APP_ENV'] = 'testing';
        $this->configureReasons([
            'sample' => ['direction' => 'decrease', 'write_off' => true],
            'recount' => ['direction' => 'either'],
        ]);

        $this->provider()->boot($this->context);

        self::assertStringNotContainsString(
            'adjustment_reasons',
            (string) file_get_contents($this->logFile)
        );
    }

    /** @param array<string, mixed> $reasons */
    private function configureReasons(array $reasons): void
    {
        $this->context->mergeConfigDefaults('commerce', ['stock' => ['adjustment_reasons' => $reasons]]);
    }

    private function provider(): CommerceServiceProvider
    {
        return new CommerceServiceProvider($this->contextContainer());
    }
}
