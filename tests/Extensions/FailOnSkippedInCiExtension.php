<?php

declare(strict_types=1);

namespace Tests\Extensions;

use PHPUnit\Event\Code\TestMethod;
use PHPUnit\Event\Test\Skipped;
use PHPUnit\Event\Test\SkippedSubscriber;
use PHPUnit\Runner\Extension\Extension;
use PHPUnit\Runner\Extension\Facade;
use PHPUnit\Runner\Extension\ParameterCollection;
use PHPUnit\TextUI\Configuration\Configuration;

/**
 * Fails the test run if any test is skipped, but only when
 * FAIL_ON_SKIPPED_IN_CI is set to a truthy value in the environment.
 *
 * This exists because integration tests for the governance Redis
 * store call markTestSkipped() when Redis is unreachable, so that
 * developers without a local Redis can still run the unit suite. In
 * CI the Redis service is mandatory, and a skip means the integration
 * tests did not actually run. That must fail the build.
 *
 * The extension is registered in phpunit.xml. Locally, without the
 * environment variable, it does nothing.
 */
final class FailOnSkippedInCiExtension implements Extension
{
    public function bootstrap(
        Configuration $configuration,
        Facade $facade,
        ParameterCollection $parameters,
    ): void {
        $env = getenv('FAIL_ON_SKIPPED_IN_CI');

        if ($env === false || $env === '' || $env === '0') {
            return;
        }

        $facade->registerSubscriber(new class implements SkippedSubscriber
        {
            public function notify(Skipped $event): void
            {
                $test = $event->test();

                $name = $test instanceof TestMethod
                    ? $test->className().'::'.$test->methodName()
                    : $test->name();

                fwrite(
                    STDERR,
                    PHP_EOL.'SKIPPED IN CI (FAIL_ON_SKIPPED_IN_CI=1): '.$name.PHP_EOL,
                );
                fwrite(STDERR, 'Reason: '.$event->message().PHP_EOL);

                // Exit immediately. The exit code is nonzero, so the
                // CI step fails and the run is red.
                exit(1);
            }
        });
    }
}
