<?php

declare(strict_types=1);

namespace SmolCms\TestUtils\Chromium;

use PHPUnit\Event\TestRunner\ExecutionFinished;
use PHPUnit\Event\TestRunner\ExecutionFinishedSubscriber;
use PHPUnit\Event\TestSuite\Finished;
use PHPUnit\Event\TestSuite\FinishedSubscriber;
use PHPUnit\Event\TestSuite\Started;
use PHPUnit\Event\TestSuite\StartedSubscriber;
use PHPUnit\Runner\Extension\Extension;
use PHPUnit\Runner\Extension\Facade;
use PHPUnit\Runner\Extension\ParameterCollection;
use PHPUnit\TextUI\Configuration\Configuration;

/**
 * Opens one shared ChromiumBrowser for the frontend PHPUnit test suite and
 * closes it when the suite finishes.
 */
final class FrontendBrowserExtension implements Extension
{
    public const string TEST_SUITE = 'frontend';

    public function bootstrap(Configuration $configuration, Facade $facade, ParameterCollection $parameters): void
    {
        $facade->registerSubscribers(
            new class implements StartedSubscriber {
                public function notify(Started $event): void
                {
                    if ($event->testSuite()->name() === FrontendBrowserExtension::TEST_SUITE) {
                        SharedChromiumBrowser::start();
                    }
                }
            },
            new class implements FinishedSubscriber {
                public function notify(Finished $event): void
                {
                    if ($event->testSuite()->name() === FrontendBrowserExtension::TEST_SUITE) {
                        SharedChromiumBrowser::close();
                    }
                }
            },
            new class implements ExecutionFinishedSubscriber {
                public function notify(ExecutionFinished $event): void
                {
                    SharedChromiumBrowser::close();
                }
            },
        );
    }
}
