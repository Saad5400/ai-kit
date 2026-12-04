<?php

namespace Saad\AiKit\Gateway;

use RuntimeException;

/**
 * Carries an approved-and-resumed tool's failure to laravel/ai's resume
 * loop with a message already passed through the kit's expose policy
 * ({@see ToolCallGuardLoop::executeTool()}) — the only text of the failure
 * the model sees.
 */
final class ResumedToolFailed extends RuntimeException {}
