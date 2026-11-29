<?php

namespace App\Domain\Lms\Enums;

/**
 * Which connector talks to the platform (ConnectorRegistry). Null records what would be sent
 * without calling anything; the others call the platform's REST API (docs/lms-integration-guide.md).
 */
enum LmsDriver: string
{
    case Null = 'null';
    case Moodle = 'moodle';
    case OpenEdx = 'openedx';
    case Brightspace = 'brightspace';
    case Blackboard = 'blackboard';
    case Canvas = 'canvas';

    public function label(): string
    {
        return __('lms.drivers.'.$this->value);
    }
}
