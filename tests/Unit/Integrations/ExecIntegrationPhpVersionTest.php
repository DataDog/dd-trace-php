<?php

namespace DDTrace\Tests\Unit\Integrations;

use DDTrace\Integrations\Exec\ExecIntegration;
use DDTrace\Tests\Common\BaseTestCase;

/**
 * The exec integration is not loaded on the PHP releases affected by
 * https://github.com/DataDog/dd-trace-php/issues/4650. CI does not run those
 * exact patch releases, so the version check is tested with arbitrary IDs.
 */
final class ExecIntegrationPhpVersionTest extends BaseTestCase
{
    /**
     * @dataProvider phpVersionIdProvider
     */
    public function testIsSupportedPhpVersion($phpVersionId, $expected)
    {
        $this->assertSame($expected, ExecIntegration::isSupportedPhpVersion($phpVersionId));
    }

    public static function phpVersionIdProvider()
    {
        return [
            // affected releases: php/php-src@5da200e
            '8.4.29' => [80429, false],
            '8.5.14' => [80514, false],
            '8.6.1' => [80601, false],
            // the releases right before and after them
            '8.4.28' => [80428, true],
            '8.4.30' => [80430, true],
            '8.5.13' => [80513, true],
            '8.5.15' => [80515, true],
            '8.6.0' => [80600, true],
            '8.6.2' => [80602, true],
            // same patch number on other minor versions
            '8.3.29' => [80329, true],
            '8.4.14' => [80414, true],
            '8.5.29' => [80529, true],
            '8.4.1' => [80401, true],
            '8.5.1' => [80501, true],
            '7.0.0' => [70000, true],
        ];
    }
}
