<?php

declare(strict_types=1);

namespace FastForward\Changelog\Tests\Workflow;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Yaml\Yaml;

abstract class WorkflowTestCase extends TestCase
{
    /** Reads the workflow from the revision under test. */
    protected static function workflow(string $name): array
    {
        return Yaml::parseFile(dirname(__DIR__, 2) . '/.github/workflows/' . $name . '.yml');
    }

    /** Reads the composite action from the revision under test. */
    protected static function action(string $name): array
    {
        return Yaml::parseFile(dirname(__DIR__, 2) . '/.github/actions/' . $name . '/action.yml');
    }

    /** Selects a named step so adding authentication cannot silently redirect a fixture to another operation. */
    protected static function step(array $job, string $name): array
    {
        foreach ($job['steps'] as $step) {
            if (($step['name'] ?? null) === $name) {
                return $step;
            }
        }

        self::fail('Missing workflow step: ' . $name);
    }
}
