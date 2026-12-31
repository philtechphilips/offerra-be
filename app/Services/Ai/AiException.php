<?php

namespace App\Services\Ai;

use RuntimeException;

/**
 * The AI provider could not give a usable answer. Controllers turn this into a clear
 * "try again" response, and nothing is charged for it.
 */
class AiException extends RuntimeException {}
