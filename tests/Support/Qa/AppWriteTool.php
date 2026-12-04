<?php

namespace Saad\AiKit\Tests\Support\Qa;

use Saad\AiKit\Approvals\Classified\ClassifiedTool;

enum AppActionType: string
{
    case Delete = 'delete';
}

/**
 * QA H1 repro: catodemy's WriteTool declares its OWN protected
 * `actionType()` returning an enum on a ClassifiedTool subclass. A public
 * kit method of that name made this class fail to load (fatal).
 */
abstract class AppWriteTool extends ClassifiedTool
{
    abstract protected function actionType(): AppActionType;
}
