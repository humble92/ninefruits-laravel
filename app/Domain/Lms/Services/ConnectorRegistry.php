<?php

namespace App\Domain\Lms\Services;

use App\Domain\Lms\Connectors\BlackboardConnector;
use App\Domain\Lms\Connectors\BrightspaceConnector;
use App\Domain\Lms\Connectors\CanvasConnector;
use App\Domain\Lms\Connectors\MoodleConnector;
use App\Domain\Lms\Connectors\NullConnector;
use App\Domain\Lms\Connectors\OpenEdxConnector;
use App\Domain\Lms\Contracts\LmsConnector;
use App\Domain\Lms\Enums\LmsDriver;
use App\Models\Lms\LmsPlatform;
use Illuminate\Contracts\Container\Container;

/**
 * Driver => connector (docs/lms-integration-guide.md, porting/decisions/0018-lms-connectors.md).
 * Each real driver talks to one platform's own REST API; a platform on a driver without a
 * connector fails loudly at sync time instead of silently doing nothing.
 */
class ConnectorRegistry
{
    /** @var array<string, class-string<LmsConnector>> every LmsDriver case (ConnectorsTest checks it) */
    public const array DRIVERS = [
        'null' => NullConnector::class,
        'moodle' => MoodleConnector::class,
        'openedx' => OpenEdxConnector::class,
        'brightspace' => BrightspaceConnector::class,
        'blackboard' => BlackboardConnector::class,
        'canvas' => CanvasConnector::class,
    ];

    public function __construct(private readonly Container $container) {}

    public function for(LmsPlatform $platform): LmsConnector
    {
        return $this->container->make(self::DRIVERS[$platform->driver->value]);
    }

    public static function isImplemented(LmsDriver $driver): bool
    {
        return array_key_exists($driver->value, self::DRIVERS);
    }
}
