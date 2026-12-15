<?php

namespace App\Core\Services\WebsiteIntegrity;

use App\Domains\Housebuilder\WebsiteIntegrity\HousebuilderDevelopmentCheckSuite;
use Illuminate\Contracts\Container\Container;
use InvalidArgumentException;

/**
 * Maps a monitor configuration's "profile" to its check suite.
 */
final class CheckSuiteRegistry
{
    public const DEFAULT_PROFILE = HousebuilderDevelopmentCheckSuite::PROFILE;

    /** @var array<string, class-string<WebsiteCheckSuite>> */
    private const SUITES = [
        HousebuilderDevelopmentCheckSuite::PROFILE => HousebuilderDevelopmentCheckSuite::class,
    ];

    public function __construct(private Container $container) {}

    /**
     * @param  array<string, mixed>  $config
     */
    public function forConfig(array $config): WebsiteCheckSuite
    {
        $profile = is_string($config['profile'] ?? null) ? $config['profile'] : self::DEFAULT_PROFILE;
        $class = self::SUITES[$profile] ?? null;

        if ($class === null) {
            throw new InvalidArgumentException("Unknown website integrity profile '{$profile}'.");
        }

        return $this->container->make($class);
    }

    /**
     * @return list<string>
     */
    public static function profiles(): array
    {
        return array_keys(self::SUITES);
    }
}
